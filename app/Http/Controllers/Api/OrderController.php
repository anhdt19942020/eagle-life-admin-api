<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\User;
use App\Services\Orders\OrderIndexTimingTracker;
use App\Traits\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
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

            [$query, $with] = $prepared;

            $sellerStats = $this->sellerStatsFor($query, $tracker);

            if ($request->filled('seller_id')) {
                $query->where('seller_id', $request->seller_id);
            }

            $summary = $this->summaryStatsFor($query, $tracker);

            $orders = $this->measurePhase(
                $tracker,
                'q6_q7_paginate_eager',
                fn () => $query->with($with)->latest('ebay_created_at')->paginate($request->per_page ?? 25),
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
            $query->where('seller_id', $request->seller_id);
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
     * @return array{0: Builder<Order>, 1: list<string>}|null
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

        if ($request->query('trashed') === 'only') {
            if (! $user->hasRole('admin')) {
                return null;
            }
            $query->onlyTrashed();
            $with[] = 'deletedBy:id,name,employee_code';
        }

        $this->applyOrderFilters($query, $request);

        return [$query, $with];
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
            $query->where(function ($q) use ($search) {
                $q->where('ebay_order_id', 'like', "%{$search}%")
                  ->orWhere('printify_order_id', 'like', "%{$search}%");
            });
        }

        if ($request->filled('buyer_id')) {
            $query->where('buyer_id', $request->buyer_id);
        }

        if ($request->filled('from_date')) {
            $query->whereDate('ebay_created_at', '>=', $request->from_date);
        }

        if ($request->filled('to_date')) {
            $query->whereDate('ebay_created_at', '<=', $request->to_date);
        }

        if ($request->filled('printify_from_date')) {
            $query->whereDate('printify_created_at', '>=', $request->printify_from_date);
        }

        if ($request->filled('printify_to_date')) {
            $query->whereDate('printify_created_at', '<=', $request->printify_to_date);
        }

        if ($request->has('no_printify') && $request->no_printify) {
            $query->whereNull('orders.printify_order_id');
        }
    }

    /**
     * Order counts + eBay totals per seller within the current visibility + filters (excluding seller_id).
     *
     * @param  Builder<Order>  $query
     * @return list<array{seller_id: int|null, orders_count: int, total_ebay_amount: string, seller: array{id: int, name: string, employee_code: string|null}|null}>
     */
    private function sellerStatsFor(Builder $query, ?OrderIndexTimingTracker $tracker = null): array
    {
        $counts = $this->measurePhase($tracker, 'q1_seller_stats_agg', fn () => (clone $query)
            ->reorder()
            ->leftJoin('order_line_items', 'order_line_items.order_id', '=', 'orders.id')
            ->selectRaw(
                'orders.seller_id as seller_id, '.
                'COUNT(DISTINCT orders.id) as orders_count, '.
                'COALESCE(SUM(order_line_items.total_amount), 0) as total_ebay_amount'
            )
            ->groupBy('orders.seller_id')
            ->orderByDesc('orders_count')
            ->get()
        );

        return $this->measurePhase($tracker, 'q2_seller_stats_users', function () use ($counts) {
            $sellers = User::query()
                ->whereIn('id', $counts->pluck('seller_id')->filter())
                ->get(['id', 'name', 'employee_code'])
                ->keyBy('id');

            return $counts->map(function ($row) use ($sellers) {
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
     * Aggregate totals (orders, line items, eBay amounts) for the current
     * visibility + filters, including seller_id.
     *
     * @param  Builder<Order>  $query
     */
    private function summaryStatsFor(Builder $query, ?OrderIndexTimingTracker $tracker = null): array
    {
        $totals = $this->measurePhase($tracker, 'q3_summary_totals', fn () => (clone $query)
            ->reorder()
            ->leftJoin('order_line_items', 'order_line_items.order_id', '=', 'orders.id')
            ->selectRaw(
                'COUNT(DISTINCT orders.id) as total_orders, '.
                'COUNT(order_line_items.id) as total_line_items, '.
                'COALESCE(SUM(order_line_items.quantity), 0) as total_quantity, '.
                'COALESCE(SUM(order_line_items.total_amount), 0) as total_ebay_amount, '.
                'COALESCE(SUM(order_line_items.shipping_amount), 0) as total_shipping_amount'
            )
            ->first()
        );

        $ordersToday = $this->measurePhase(
            $tracker,
            'q4_summary_orders_today',
            fn () => (clone $query)->reorder()->whereDate('orders.ebay_created_at', today())->count(),
        );

        $printifyStatusCounts = $this->measurePhase($tracker, 'q5_summary_printify_status', fn () => (clone $query)
            ->reorder()
            ->join('printify_orders', 'printify_orders.order_id', '=', 'orders.id')
            ->whereNotNull('printify_orders.status')
            ->selectRaw('printify_orders.status, COUNT(DISTINCT orders.id) as count')
            ->groupBy('printify_orders.status')
            ->pluck('count', 'status')
            ->toArray()
        );

        return [
            'total_orders' => (int) $totals->total_orders,
            'total_line_items' => (int) $totals->total_line_items,
            'total_quantity' => (int) $totals->total_quantity,
            'total_ebay_amount' => number_format((float) $totals->total_ebay_amount, 2, '.', ''),
            'total_shipping_amount' => number_format((float) $totals->total_shipping_amount, 2, '.', ''),
            'orders_today' => $ordersToday,
            'printify_status_counts' => (object) $printifyStatusCounts,
        ];
    }
}
