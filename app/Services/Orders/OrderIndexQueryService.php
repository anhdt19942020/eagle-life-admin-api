<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\User;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Owns visible-order filtering, merged summary aggregation with MariaDB
 * per-statement timeout protection, and deferred-join pagination shared by
 * GET /api/orders, GET /api/orders/summary, and GET /api/orders/daily-summary.
 */
class OrderIndexQueryService
{
    public const STATEMENT_TIMEOUT_SECONDS = 10;

    public const MARIADB_STATEMENT_TIMEOUT_CODE = 1969;

    public const MARIADB_KEY_NOT_FOUND_CODE = 1176;

    public const PRINTIFY_ORDER_STATUS_INDEX = 'printify_orders_order_status_idx';

    public const SQLSTATE_QUERY_INTERRUPTED = '70100';

    /** Printify intent states that mean an order is already on its way to Printify. */
    public const PRINTIFY_IN_FLIGHT_STATES = ['queued', 'processing'];

    /** Printify intent states that mean the last push attempt needs a person. */
    public const PRINTIFY_NEEDS_ATTENTION_STATES = ['failed', 'conflict'];

    /** List tabs: todo = never pushed, failed = push needs attention, running = push in flight. */
    public const QUEUES = ['todo', 'failed', 'running'];

    public const STATEMENT_TIMEOUT_MESSAGE = 'Thống kê đơn hàng mất quá nhiều thời gian xử lý. Vui lòng thử thu hẹp bộ lọc.';

    public function shouldIncludeSummary(Request $request): bool
    {
        if (! $request->has('with_summary')) {
            return true;
        }

        $rawValue = $request->input('with_summary');
        if ($rawValue === null || $rawValue === '') {
            return true;
        }

        return filter_var($rawValue, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== false;
    }

    public function isStatementTimeoutException(QueryException $exception): bool
    {
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);

        return $driverCode === self::MARIADB_STATEMENT_TIMEOUT_CODE
            || (string) $exception->getCode() === self::SQLSTATE_QUERY_INTERRUPTED;
    }

    public function isMissingIndexException(QueryException $exception): bool
    {
        return (int) ($exception->errorInfo[1] ?? 0) === self::MARIADB_KEY_NOT_FOUND_CODE;
    }

    public function buildTimeoutSql(string $sql, int $seconds = self::STATEMENT_TIMEOUT_SECONDS): string
    {
        return sprintf('SET STATEMENT max_statement_time=%d FOR %s', $seconds, $sql);
    }

    /**
     * Build the base index query + eager loads, returning null when a non-admin requests trashed orders.
     *
     * @return array{0: Builder<Order>, 1: list<string>, 2: bool}|null
     */
    public function prepareIndexQuery(Request $request): ?array
    {
        $user = $request->user();
        $query = Order::query()->visibleTo($user);
        $with = [
            'buyer:id,name,employee_code',
            'seller:id,name,employee_code',
            'seller.printifyShops:id,title,printify_shop_id,is_open',
            'lineItems:id,order_id,title',
            'printifyOrder:id,order_id,status,intent_state,has_conflict,last_error,synced_at',
        ];
        $isTrashedOnly = $request->query('trashed') === 'only';

        if ($isTrashedOnly) {
            if (! $user->hasRole('admin')) {
                return null;
            }
            $query->onlyTrashed();
            $with[] = 'deletedBy:id,name,employee_code';
        }

        $this->applyOrderFilters($query, $request);
        $this->applyQueueFilter($query, $request->query('queue'));

        return [$query, $with, $isTrashedOnly];
    }

    /**
     * Apply list filters except seller_id (seller filter is applied after seller_stats).
     *
     * @param  Builder<Order>  $query
     */
    public function applyOrderFilters(Builder $query, Request $request): void
    {
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function (Builder $q) use ($search) {
                $q->where('orders.ebay_order_id', 'like', "%{$search}%")
                    ->orWhere('orders.printify_order_id', 'like', "%{$search}%");
            });
        }

        if ($request->filled('buyer_id')) {
            $query->where('orders.buyer_id', $request->buyer_id);
        }

        $this->applyDateRangeFilter(
            $query,
            'orders.ebay_created_at',
            $request->filled('from_date') ? $request->input('from_date') : null,
            $request->filled('to_date') ? $request->input('to_date') : null,
        );

        $this->applyDateRangeFilter(
            $query,
            'orders.printify_created_at',
            $request->filled('printify_from_date') ? $request->input('printify_from_date') : null,
            $request->filled('printify_to_date') ? $request->input('printify_to_date') : null,
        );

        if ($request->has('no_printify') && $request->no_printify) {
            $query->whereNull('orders.printify_order_id');
        }

        if ($request->filled('import_batch_id')) {
            $query->whereIn('orders.id', fn ($items) => $items
                ->select('order_id')
                ->from('order_import_batch_items')
                ->where('order_import_batch_id', (int) $request->input('import_batch_id')));
        }
    }

    /**
     * Narrows the list to one Printify work queue; an unknown or empty queue leaves the query untouched.
     *
     * @param  Builder<Order>  $query
     */
    public function applyQueueFilter(Builder $query, mixed $queue): void
    {
        if (! in_array($queue, self::QUEUES, true)) {
            return;
        }

        $query->whereNull('orders.printify_order_id');

        if ($queue === 'todo') {
            $query->whereDoesntHave('printifyOrder', fn (Builder $attempt) => $attempt
                ->whereIn('intent_state', [...self::PRINTIFY_IN_FLIGHT_STATES, ...self::PRINTIFY_NEEDS_ATTENTION_STATES]));

            return;
        }

        $states = $queue === 'failed' ? self::PRINTIFY_NEEDS_ATTENTION_STATES : self::PRINTIFY_IN_FLIGHT_STATES;
        $query->whereHas('printifyOrder', fn (Builder $attempt) => $attempt->whereIn('intent_state', $states));
    }

    /**
     * Order count per list tab under the current filters (seller, search, dates, import batch).
     *
     * @return array{todo: int, failed: int, running: int, all: int}
     */
    public function queueCounts(Request $request): array
    {
        $base = Order::query()->visibleTo($request->user());
        $this->applyOrderFilters($base, $request);

        if ($request->filled('seller_id')) {
            $base->where('orders.seller_id', $request->input('seller_id'));
        }

        $counts = ['all' => (clone $base)->count()];
        foreach (self::QUEUES as $queue) {
            $scoped = clone $base;
            $this->applyQueueFilter($scoped, $queue);
            $counts[$queue] = $scoped->count();
        }

        return $counts;
    }

    /**
     * Single-pass per-seller aggregates used by both seller_stats and summary totals.
     *
     * @param  Builder<Order>  $query
     * @return Collection<int, object>
     */
    public function aggregateSellerRows(Builder $query, ?OrderIndexTimingTracker $tracker = null): Collection
    {
        return $this->measurePhase($tracker, 'q1_seller_stats_agg', function () use ($query) {
            $aggregateQuery = (clone $query)
                ->reorder()
                ->leftJoin('order_line_items', 'order_line_items.order_id', '=', 'orders.id')
                ->selectRaw(
                    'orders.seller_id as seller_id, '.
                    'COUNT(DISTINCT orders.id) as orders_count, '.
                    'COUNT(order_line_items.id) as line_items_count, '.
                    'COALESCE(SUM(order_line_items.quantity), 0) as total_quantity, '.
                    'COALESCE(SUM(order_line_items.total_amount), 0) as total_ebay_amount, '.
                    'COALESCE(SUM(order_line_items.shipping_amount), 0) as total_shipping_amount'
                )
                ->groupBy('orders.seller_id')
                ->orderByDesc('orders_count');

            return $this->selectWithStatementTimeout($aggregateQuery);
        });
    }

    /**
     * Hydrate seller metadata for the aggregated seller_stats rows.
     *
     * @param  Collection<int, object>  $sellerRows
     * @return list<array{seller_id: int|null, orders_count: int, total_ebay_amount: string, seller: array{id: int, name: string, employee_code: string|null}|null}>
     */
    public function formatSellerStats(Collection $sellerRows, ?OrderIndexTimingTracker $tracker = null): array
    {
        return $this->measurePhase($tracker, 'q2_seller_stats_users', function () use ($sellerRows) {
            if ($sellerRows->isEmpty()) {
                return [];
            }

            $sellerIds = $sellerRows
                ->pluck('seller_id')
                ->filter(static fn (mixed $id): bool => $id !== null)
                ->values();

            $sellers = $sellerIds->isEmpty()
                ? collect()
                : User::query()
                    ->whereIn('id', $sellerIds)
                    ->get(['id', 'name', 'employee_code'])
                    ->keyBy('id');

            return $sellerRows->map(function (object $row) use ($sellers) {
                $seller = $row->seller_id !== null ? $sellers->get($row->seller_id) : null;

                return [
                    'seller_id' => $row->seller_id !== null ? (int) $row->seller_id : null,
                    'orders_count' => (int) $row->orders_count,
                    'total_ebay_amount' => number_format((float) $row->total_ebay_amount, 2, '.', ''),
                    'seller' => $seller ? [
                        'id' => $seller->id,
                        'name' => $seller->name,
                        'employee_code' => $seller->employee_code,
                    ] : null,
                ];
            })->values()->all();
        });
    }

    /**
     * Derive summary totals from the pre-aggregated seller rows, falling back to SQL only
     * when seller_id is non-canonical so semantics match SQL filtering in all edge cases.
     *
     * @param  Builder<Order>  $filteredQuery
     * @param  Collection<int, object>  $sellerRows
     * @return array{total_orders: int, total_line_items: int, total_quantity: int, total_ebay_amount: string, total_shipping_amount: string}
     */
    public function resolveSummaryTotals(
        Builder $filteredQuery,
        Collection $sellerRows,
        Request $request,
        ?OrderIndexTimingTracker $tracker = null,
    ): array {
        return $this->measurePhase($tracker, 'q3_summary_totals', function () use ($filteredQuery, $sellerRows, $request) {
            if ($request->filled('seller_id')) {
                $rawSellerId = $request->input('seller_id');
                if (! is_scalar($rawSellerId) || ! ctype_digit((string) $rawSellerId) || (string) (int) $rawSellerId !== (string) $rawSellerId) {
                    $fallbackQuery = (clone $filteredQuery)
                        ->reorder()
                        ->leftJoin('order_line_items', 'order_line_items.order_id', '=', 'orders.id')
                        ->selectRaw(
                            'COUNT(DISTINCT orders.id) as total_orders, '.
                            'COUNT(order_line_items.id) as total_line_items, '.
                            'COALESCE(SUM(order_line_items.quantity), 0) as total_quantity, '.
                            'COALESCE(SUM(order_line_items.total_amount), 0) as total_ebay_amount, '.
                            'COALESCE(SUM(order_line_items.shipping_amount), 0) as total_shipping_amount'
                        );
                    $totals = $this->selectWithStatementTimeout($fallbackQuery)->first();

                    return $this->formatSummaryTotals($totals);
                }

                $targetSellerId = (int) $rawSellerId;
                $matched = $sellerRows->first(
                    static fn (object $row): bool => $row->seller_id !== null && (int) $row->seller_id === $targetSellerId,
                );

                return $this->formatSummaryTotals($matched);
            }

            $totalOrders = 0;
            $totalLineItems = 0;
            $totalQuantity = 0;
            $totalEbayAmount = 0.0;
            $totalShippingAmount = 0.0;

            foreach ($sellerRows as $row) {
                $totalOrders += (int) $row->orders_count;
                $totalLineItems += (int) $row->line_items_count;
                $totalQuantity += (int) $row->total_quantity;
                $totalEbayAmount += (float) $row->total_ebay_amount;
                $totalShippingAmount += (float) $row->total_shipping_amount;
            }

            return [
                'total_orders' => $totalOrders,
                'total_line_items' => $totalLineItems,
                'total_quantity' => $totalQuantity,
                'total_ebay_amount' => number_format($totalEbayAmount, 2, '.', ''),
                'total_shipping_amount' => number_format($totalShippingAmount, 2, '.', ''),
            ];
        });
    }

    /**
     * Aggregate summary counters (totals, orders_today, printify_status_counts)
     * for the current visibility + filters, including seller_id.
     *
     * @param  Builder<Order>  $query
     * @param  array{total_orders: int, total_line_items: int, total_quantity: int, total_ebay_amount: string, total_shipping_amount: string}  $totals
     */
    public function summaryStatsFor(
        Builder $query,
        array $totals,
        ?OrderIndexTimingTracker $tracker = null,
    ): array {
        $hasOrders = $totals['total_orders'] > 0;

        $ordersToday = $this->measurePhase($tracker, 'q4_summary_orders_today', function () use ($query, $hasOrders) {
            if (! $hasOrders) {
                return 0;
            }

            $todayStart = Carbon::today(config('app.timezone'))->startOfDay();
            $tomorrowStart = $todayStart->copy()->addDay()->startOfDay();

            $todayQuery = (clone $query)
                ->reorder()
                ->where('orders.ebay_created_at', '>=', $todayStart->toDateTimeString())
                ->where('orders.ebay_created_at', '<', $tomorrowStart->toDateTimeString())
                ->selectRaw('COUNT(*) as aggregate');

            return (int) ($this->selectWithStatementTimeout($todayQuery)->first()->aggregate ?? 0);
        });

        $printifyStatusCounts = $this->measurePhase($tracker, 'q5_summary_printify_status', function () use ($query, $hasOrders) {
            if (! $hasOrders) {
                return [];
            }

            $useCoveringHint = in_array($query->getConnection()->getDriverName(), ['mysql', 'mariadb'], true);

            try {
                $rows = $this->selectWithStatementTimeout($this->buildPrintifyStatusQuery($query, $useCoveringHint));
            } catch (QueryException $exception) {
                if (! $useCoveringHint || ! $this->isMissingIndexException($exception)) {
                    throw $exception;
                }

                // Zero-downtime fallback if code deploys before migration completes or after rollback.
                $rows = $this->selectWithStatementTimeout($this->buildPrintifyStatusQuery($query, false));
            }

            return $rows
                ->pluck('count', 'status')
                ->map(static fn (mixed $count): int => (int) $count)
                ->all();
        });

        return [
            'total_orders' => $totals['total_orders'],
            'total_line_items' => $totals['total_line_items'],
            'total_quantity' => $totals['total_quantity'],
            'total_ebay_amount' => $totals['total_ebay_amount'],
            'total_shipping_amount' => $totals['total_shipping_amount'],
            'orders_today' => $ordersToday,
            'printify_status_counts' => (object) $printifyStatusCounts,
        ];
    }

    /**
     * Covering-index count on orders only (no line_items or printify_orders join),
     * used when ?with_summary=0 skips Q1-Q5.
     *
     * @param  Builder<Order>  $query
     */
    public function countFilteredOrders(Builder $query): int
    {
        return (clone $query)->reorder()->count();
    }

    /**
     * Deferred-join pagination: select only page IDs using the covering order index,
     * hydrate full models + relations by primary key, and reuse known total_orders.
     *
     * @param  Builder<Order>  $query
     * @param  list<string>  $with
     */
    public function paginateOrders(
        Builder $query,
        array $with,
        Request $request,
        int $totalOrders,
        bool $isTrashedOnly,
    ): LengthAwarePaginator {
        $page = Paginator::resolveCurrentPage('page');
        $perPage = $this->resolvePerPage($request);
        $offset = ($page - 1) * $perPage;

        if ($totalOrders === 0 || $offset >= $totalOrders) {
            $items = collect();
        } else {
            $pageIds = (clone $query)
                ->reorder()
                // Newest record first, whatever its sale date: the list is mostly used to check fresh CSV imports.
                ->orderByDesc('orders.id')
                ->offset($offset)
                ->limit($perPage)
                ->pluck('orders.id');

            $items = $this->hydrateOrdersByIds($pageIds, $with, $isTrashedOnly);
        }

        return new LengthAwarePaginator(
            items: $items,
            total: $totalOrders,
            perPage: $perPage,
            currentPage: $page,
            options: [
                'path' => Paginator::resolveCurrentPath(),
                'pageName' => 'page',
            ],
        );
    }

    /**
     * Orders count + eBay amount grouped by eBay order date, for trend charts.
     *
     * @return list<array{date: string, orders_count: int, ebay_amount: string}>
     */
    public function dailySummarySeries(Request $request): array
    {
        $query = Order::query()->visibleTo($request->user());
        $this->applyOrderFilters($query, $request);

        if ($request->filled('seller_id')) {
            $query->where('orders.seller_id', $request->seller_id);
        }

        $dailyQuery = $query
            ->reorder()
            ->leftJoin('order_line_items', 'order_line_items.order_id', '=', 'orders.id')
            ->selectRaw(
                'DATE(orders.ebay_created_at) as date, '.
                'COUNT(DISTINCT orders.id) as orders_count, '.
                'COALESCE(SUM(order_line_items.total_amount), 0) as ebay_amount'
            )
            ->whereNotNull('orders.ebay_created_at')
            ->groupBy('date')
            ->orderBy('date');

        $rows = $this->selectWithStatementTimeout($dailyQuery);
        $byDate = $rows->keyBy('date');
        $series = [];
        $cursor = Carbon::parse($request->from_date)->startOfDay();
        $end = Carbon::parse($request->to_date)->startOfDay();

        while ($cursor->lte($end)) {
            $key = $cursor->toDateString();
            $row = $byDate->get($key);

            $series[] = [
                'date' => $key,
                'orders_count' => $row ? (int) $row->orders_count : 0,
                'ebay_amount' => number_format($row ? (float) $row->ebay_amount : 0, 2, '.', ''),
            ];

            $cursor->addDay();
        }

        return $series;
    }

    /**
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    private function buildPrintifyStatusQuery(Builder $query, bool $useCoveringIndexHint): Builder
    {
        $joinTable = $useCoveringIndexHint
            ? DB::raw('printify_orders USE INDEX ('.self::PRINTIFY_ORDER_STATUS_INDEX.')')
            : 'printify_orders';

        return (clone $query)
            ->reorder()
            ->join($joinTable, 'printify_orders.order_id', '=', 'orders.id')
            ->whereNotNull('printify_orders.order_id')
            ->whereNotNull('printify_orders.status')
            ->selectRaw('printify_orders.status, COUNT(DISTINCT orders.id) as count')
            ->groupBy('printify_orders.status');
    }

    /**
     * @param  Builder<Order>  $query
     * @return Collection<int, object>
     */
    private function selectWithStatementTimeout(
        Builder $query,
        int $seconds = self::STATEMENT_TIMEOUT_SECONDS,
    ): Collection {
        $base = $query->toBase();
        $connection = $query->getConnection();

        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return collect($base->get());
        }

        return collect($connection->select(
            $this->buildTimeoutSql($base->toSql(), $seconds),
            $base->getBindings(),
        ));
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $operation
     * @return TReturn
     */
    private function measurePhase(?OrderIndexTimingTracker $tracker, string $phase, callable $operation): mixed
    {
        if ($tracker === null) {
            return $operation();
        }

        return $tracker->measure($phase, $operation);
    }

    /**
     * Apply half-open SARGable date bounds in app timezone, preserving calendar-day boundaries.
     *
     * @param  Builder<Order>  $query
     */
    private function applyDateRangeFilter(Builder $query, string $column, mixed $fromDate, mixed $toDate): void
    {
        $timezone = config('app.timezone');

        if ($fromDate !== null) {
            $this->applyDateBoundary($query, $column, '>=', $fromDate, false, $timezone);
        }

        if ($toDate !== null) {
            $this->applyDateBoundary($query, $column, '<', $toDate, true, $timezone);
        }
    }

    /**
     * @param  Builder<Order>  $query
     */
    private function applyDateBoundary(
        Builder $query,
        string $column,
        string $operator,
        mixed $rawDate,
        bool $exclusiveNextDay,
        string $timezone,
    ): void {
        if (! is_scalar($rawDate)) {
            $query->whereDate($column, $exclusiveNextDay ? '<=' : '>=', $rawDate);

            return;
        }

        try {
            $boundary = Carbon::parse((string) $rawDate, $timezone)->startOfDay();
            if ($exclusiveNextDay) {
                $boundary = $boundary->addDay()->startOfDay();
            }

            $query->where($column, $operator, $boundary->toDateTimeString());
        } catch (InvalidFormatException) {
            // Preserve legacy behavior for unparseable date strings instead of raising a parser exception.
            $query->whereDate($column, $exclusiveNextDay ? '<=' : '>=', $rawDate);
        }
    }

    /**
     * @return array{total_orders: int, total_line_items: int, total_quantity: int, total_ebay_amount: string, total_shipping_amount: string}
     */
    private function formatSummaryTotals(?object $row): array
    {
        if ($row === null) {
            return [
                'total_orders' => 0,
                'total_line_items' => 0,
                'total_quantity' => 0,
                'total_ebay_amount' => '0.00',
                'total_shipping_amount' => '0.00',
            ];
        }

        $ordersCount = $row->orders_count ?? $row->total_orders ?? 0;
        $lineItemsCount = $row->line_items_count ?? $row->total_line_items ?? 0;

        return [
            'total_orders' => (int) $ordersCount,
            'total_line_items' => (int) $lineItemsCount,
            'total_quantity' => (int) $row->total_quantity,
            'total_ebay_amount' => number_format((float) $row->total_ebay_amount, 2, '.', ''),
            'total_shipping_amount' => number_format((float) $row->total_shipping_amount, 2, '.', ''),
        ];
    }

    /**
     * @param  Collection<int, int|string>  $pageIds
     * @param  list<string>  $with
     * @return Collection<int, Order>
     */
    private function hydrateOrdersByIds(Collection $pageIds, array $with, bool $isTrashedOnly): Collection
    {
        if ($pageIds->isEmpty()) {
            return collect();
        }

        $baseQuery = $isTrashedOnly ? Order::onlyTrashed() : Order::query();

        $ordersById = $baseQuery
            ->with($with)
            ->whereIn('orders.id', $pageIds)
            ->get()
            ->keyBy('id');

        return $pageIds
            ->map(static fn (mixed $id): ?Order => $ordersById->get($id))
            ->filter()
            ->values();
    }

    private function resolvePerPage(Request $request): int
    {
        $rawPerPage = $request->input('per_page');
        if ($rawPerPage === null) {
            return 25;
        }

        if (is_scalar($rawPerPage) && is_numeric((string) $rawPerPage)) {
            $parsed = (int) $rawPerPage;
            if ($parsed > 0) {
                return $parsed;
            }
        }

        return (new Order())->getPerPage();
    }
}
