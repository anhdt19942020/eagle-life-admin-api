<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\User;
use App\Services\Orders\OrderIndexTimingTracker;
use App\Traits\ApiResponse;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    use ApiResponse;

    public function index(Request $request)
    {
        $tracker = $this->resolveTimingTracker($request);

        return $this->measurePhase($tracker, 'controller_total', function () use ($request, $tracker) {
            $prepared = $this->measurePhase(
                $tracker,
                'filter_setup',
                fn () => $this->prepareIndexQuery($request),
            );

            if ($prepared === null) {
                return $this->measurePhase(
                    $tracker,
                    'response_json_build',
                    fn () => $this->error('Chỉ admin được xem đơn đã xoá.', 403),
                );
            }

            [$query, $with, $isTrashedOnly] = $prepared;

            $sellerRows = $this->aggregateSellerRows($query, $tracker);
            $sellerStats = $this->formatSellerStats($sellerRows, $tracker);

            if ($request->filled('seller_id')) {
                $query->where('orders.seller_id', $request->seller_id);
            }

            $totals = $this->resolveSummaryTotals($query, $sellerRows, $request, $tracker);
            $summary = $this->summaryStatsFor($query, $totals, $tracker);

            $orders = $this->measurePhase(
                $tracker,
                'q6_q7_paginate_eager',
                fn () => $this->paginateOrders($query, $with, $request, $totals['total_orders'], $isTrashedOnly),
            );

            $tracker?->recordPagination(
                $orders->currentPage(),
                $orders->perPage(),
                $orders->count(),
            );

            $payload = $this->measurePhase($tracker, 'payload_to_array', function () use ($orders, $sellerStats, $summary) {
                $data = $orders->toArray();
                $data['seller_stats'] = $sellerStats;
                $data['summary'] = $summary;

                return $data;
            });

            return $this->measurePhase(
                $tracker,
                'response_json_build',
                fn () => $this->success($payload, 'Lấy danh sách đơn hàng thành công'),
            );
        });
    }

    /**
     * Orders count + eBay amount grouped by eBay order date, for trend charts.
     * Reuses the same visibility, filters, and eBay-amount definition as the
     * list summary so a day's numbers match the totals shown elsewhere.
     */
    public function dailySummary(Request $request)
    {
        $request->validate([
            'from_date' => 'required|date',
            'to_date' => 'required|date|after_or_equal:from_date',
        ]);

        $query = Order::query()->visibleTo($request->user());
        $this->applyOrderFilters($query, $request);

        if ($request->filled('seller_id')) {
            $query->where('orders.seller_id', $request->seller_id);
        }

        $rows = $query
            ->reorder()
            ->leftJoin('order_line_items', 'order_line_items.order_id', '=', 'orders.id')
            ->selectRaw(
                'DATE(orders.ebay_created_at) as date, '.
                'COUNT(DISTINCT orders.id) as orders_count, '.
                'COALESCE(SUM(order_line_items.total_amount), 0) as ebay_amount'
            )
            ->whereNotNull('orders.ebay_created_at')
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        // Fill missing days with zeros so the chart has a continuous x-axis.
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

        return $this->success($series, 'Lấy thống kê đơn hàng theo ngày thành công');
    }

    public function show(Request $request, $id)
    {
        $order = Order::query()
            ->visibleTo($request->user())
            ->with([
                'buyer:id,name,employee_code',
                'seller:id,name,employee_code',
                'seller.printifyShops:id,title,printify_shop_id,is_open',
                'printifyOrder:id,order_id,status,intent_state,has_conflict,last_error,synced_at',
                'fulfillmentAddress',
                'lineItems',
            ])
            ->findOrFail($id);

        return $this->success($order, 'Lấy chi tiết đơn hàng thành công');
    }

    public function update(Request $request, $id)
    {
        $user = $request->user();
        $order = Order::query()->visibleTo($user)->findOrFail($id);

        $request->validate([
            'seller_id' => 'nullable|exists:users,id',
            'buyer_id' => 'nullable|exists:users,id',
        ]);

        if (! $user->hasRole('admin')
            && $request->exists('seller_id')
            && (int) $request->input('seller_id') !== (int) $order->seller_id) {
            throw ValidationException::withMessages([
                'seller_id' => ['Bạn không được thay đổi seller của đơn hàng.'],
            ]);
        }

        $order->update($request->only([
            'seller_id',
            'buyer_id',
        ]));

        return $this->success(
            $order->load([
                'buyer:id,name,employee_code',
                'seller:id,name,employee_code',
                'seller.printifyShops:id,title,printify_shop_id,is_open',
            ]),
            'Cập nhật đơn hàng thành công'
        );
    }

    public function destroy(Request $request, $id)
    {
        $order = Order::query()->visibleTo($request->user())->findOrFail($id);
        $order->forceFill(['deleted_by' => $request->user()->id])->save();
        $order->delete();

        return $this->success(null, 'Xoá đơn hàng thành công');
    }

    public function restore(Request $request, $id)
    {
        if (! $request->user()->hasRole('admin')) {
            return $this->error('Chỉ admin được khôi phục đơn đã xoá.', 403);
        }

        $order = Order::onlyTrashed()->findOrFail($id);
        $order->restore();
        $order->forceFill(['deleted_by' => null])->save();

        return $this->success(
            $order->fresh()->load([
                'buyer:id,name,employee_code',
                'seller:id,name,employee_code',
                'seller.printifyShops:id,title,printify_shop_id,is_open',
            ]),
            'Khôi phục đơn hàng thành công'
        );
    }

    private function resolveTimingTracker(Request $request): ?OrderIndexTimingTracker
    {
        $tracker = $request->attributes->get(OrderIndexTimingTracker::REQUEST_ATTRIBUTE);

        return $tracker instanceof OrderIndexTimingTracker ? $tracker : null;
    }

    /**
     * Execute a controller phase directly when diagnostics are disabled, or time it via hrtime(true).
     *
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
     * Build the base index query + eager loads, returning null when a non-admin requests trashed orders.
     *
     * @return array{0: Builder<Order>, 1: list<string>, 2: bool}|null
     */
    private function prepareIndexQuery(Request $request): ?array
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

        return [$query, $with, $isTrashedOnly];
    }

    /**
     * Apply list filters except seller_id (seller filter is applied after stats).
     *
     * @param  Builder<Order>  $query
     */
    private function applyOrderFilters(Builder $query, Request $request): void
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
     * Single-pass per-seller aggregates used by both seller_stats and summary totals.
     *
     * @param  Builder<Order>  $query
     * @return Collection<int, object>
     */
    private function aggregateSellerRows(Builder $query, ?OrderIndexTimingTracker $tracker = null): Collection
    {
        return $this->measurePhase($tracker, 'q1_seller_stats_agg', fn () => (clone $query)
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
            ->orderByDesc('orders_count')
            ->get()
        );
    }

    /**
     * Hydrate seller metadata for the aggregated seller_stats rows.
     *
     * @param  Collection<int, object>  $sellerRows
     * @return list<array{seller_id: int|null, orders_count: int, total_ebay_amount: string, seller: array{id: int, name: string, employee_code: string|null}|null}>
     */
    private function formatSellerStats(Collection $sellerRows, ?OrderIndexTimingTracker $tracker = null): array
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
    private function resolveSummaryTotals(
        Builder $filteredQuery,
        Collection $sellerRows,
        Request $request,
        ?OrderIndexTimingTracker $tracker = null,
    ): array {
        return $this->measurePhase($tracker, 'q3_summary_totals', function () use ($filteredQuery, $sellerRows, $request) {
            if ($request->filled('seller_id')) {
                $rawSellerId = $request->input('seller_id');
                if (! is_scalar($rawSellerId) || ! ctype_digit((string) $rawSellerId) || (string) (int) $rawSellerId !== (string) $rawSellerId) {
                    $totals = (clone $filteredQuery)
                        ->reorder()
                        ->leftJoin('order_line_items', 'order_line_items.order_id', '=', 'orders.id')
                        ->selectRaw(
                            'COUNT(DISTINCT orders.id) as total_orders, '.
                            'COUNT(order_line_items.id) as total_line_items, '.
                            'COALESCE(SUM(order_line_items.quantity), 0) as total_quantity, '.
                            'COALESCE(SUM(order_line_items.total_amount), 0) as total_ebay_amount, '.
                            'COALESCE(SUM(order_line_items.shipping_amount), 0) as total_shipping_amount'
                        )
                        ->first();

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
     * Aggregate summary counters (totals, orders_today, printify_status_counts)
     * for the current visibility + filters, including seller_id.
     *
     * @param  Builder<Order>  $query
     * @param  array{total_orders: int, total_line_items: int, total_quantity: int, total_ebay_amount: string, total_shipping_amount: string}  $totals
     */
    private function summaryStatsFor(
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

            return (clone $query)
                ->reorder()
                ->where('orders.ebay_created_at', '>=', $todayStart->toDateTimeString())
                ->where('orders.ebay_created_at', '<', $tomorrowStart->toDateTimeString())
                ->count();
        });

        $printifyStatusCounts = $this->measurePhase($tracker, 'q5_summary_printify_status', function () use ($query, $hasOrders) {
            if (! $hasOrders) {
                return [];
            }

            return (clone $query)
                ->reorder()
                ->join('printify_orders', 'printify_orders.order_id', '=', 'orders.id')
                ->whereNotNull('printify_orders.order_id')
                ->whereNotNull('printify_orders.status')
                ->selectRaw('printify_orders.status, COUNT(DISTINCT orders.id) as count')
                ->groupBy('printify_orders.status')
                ->pluck('count', 'status')
                ->toArray();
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
     * Deferred-join pagination: select only page IDs using the covering order index,
     * hydrate full models + relations by primary key, and reuse known total_orders.
     *
     * @param  Builder<Order>  $query
     * @param  list<string>  $with
     */
    private function paginateOrders(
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
                ->orderByDesc('orders.ebay_created_at')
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
