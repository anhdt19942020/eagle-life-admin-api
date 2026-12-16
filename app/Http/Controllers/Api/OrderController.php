<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Orders\OrderIndexQueryService;
use App\Services\Orders\OrderIndexTimingTracker;
use App\Traits\ApiResponse;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly OrderIndexQueryService $ordersQuery,
    ) {}

    public function index(Request $request)
    {
        $tracker = $this->resolveTimingTracker($request);

        return $this->measurePhase($tracker, 'controller_total', function () use ($request, $tracker) {
            try {
                $prepared = $this->measurePhase(
                    $tracker,
                    'filter_setup',
                    fn () => $this->ordersQuery->prepareIndexQuery($request),
                );

                if ($prepared === null) {
                    return $this->measurePhase(
                        $tracker,
                        'response_json_build',
                        fn () => $this->error('Chỉ admin được xem đơn đã xoá.', 403),
                    );
                }

                [$query, $with, $isTrashedOnly] = $prepared;

                if (! $this->ordersQuery->shouldIncludeSummary($request)) {
                    if ($request->filled('seller_id')) {
                        $query->where('orders.seller_id', $request->seller_id);
                    }

                    $orders = $this->measurePhase(
                        $tracker,
                        'q6_q7_paginate_eager',
                        function () use ($query, $with, $request, $isTrashedOnly) {
                            $totalOrders = $this->ordersQuery->countFilteredOrders($query);

                            return $this->ordersQuery->paginateOrders($query, $with, $request, $totalOrders, $isTrashedOnly);
                        },
                    );

                    $tracker?->recordPagination(
                        $orders->currentPage(),
                        $orders->perPage(),
                        $orders->count(),
                    );

                    $payload = $this->measurePhase(
                        $tracker,
                        'payload_to_array',
                        static fn () => $orders->toArray(),
                    );

                    return $this->measurePhase(
                        $tracker,
                        'response_json_build',
                        fn () => $this->success($payload, 'Lấy danh sách đơn hàng thành công'),
                    );
                }

                $sellerRows = $this->ordersQuery->aggregateSellerRows($query, $tracker);
                $sellerStats = $this->ordersQuery->formatSellerStats($sellerRows, $tracker);

                if ($request->filled('seller_id')) {
                    $query->where('orders.seller_id', $request->seller_id);
                }

                $totals = $this->ordersQuery->resolveSummaryTotals($query, $sellerRows, $request, $tracker);
                $summary = $this->ordersQuery->summaryStatsFor($query, $totals, $tracker);

                $orders = $this->measurePhase(
                    $tracker,
                    'q6_q7_paginate_eager',
                    fn () => $this->ordersQuery->paginateOrders($query, $with, $request, $totals['total_orders'], $isTrashedOnly),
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
            } catch (QueryException $exception) {
                if (! $this->ordersQuery->isStatementTimeoutException($exception)) {
                    throw $exception;
                }

                return $this->measurePhase(
                    $tracker,
                    'response_json_build',
                    fn () => $this->error(OrderIndexQueryService::STATEMENT_TIMEOUT_MESSAGE, 504),
                );
            }
        });
    }

    public function summary(Request $request)
    {
        $tracker = $this->resolveTimingTracker($request);

        return $this->measurePhase($tracker, 'controller_total', function () use ($request, $tracker) {
            try {
                $prepared = $this->measurePhase(
                    $tracker,
                    'filter_setup',
                    fn () => $this->ordersQuery->prepareIndexQuery($request),
                );

                if ($prepared === null) {
                    return $this->measurePhase(
                        $tracker,
                        'response_json_build',
                        fn () => $this->error('Chỉ admin được xem đơn đã xoá.', 403),
                    );
                }

                [$query] = $prepared;

                $sellerRows = $this->ordersQuery->aggregateSellerRows($query, $tracker);
                $sellerStats = $this->ordersQuery->formatSellerStats($sellerRows, $tracker);

                if ($request->filled('seller_id')) {
                    $query->where('orders.seller_id', $request->seller_id);
                }

                $totals = $this->ordersQuery->resolveSummaryTotals($query, $sellerRows, $request, $tracker);
                $summary = $this->ordersQuery->summaryStatsFor($query, $totals, $tracker);

                $payload = $this->measurePhase(
                    $tracker,
                    'payload_to_array',
                    static fn () => [
                        'seller_stats' => $sellerStats,
                        'summary' => $summary,
                    ],
                );

                return $this->measurePhase(
                    $tracker,
                    'response_json_build',
                    fn () => $this->success($payload, 'Lấy thống kê đơn hàng thành công'),
                );
            } catch (QueryException $exception) {
                if (! $this->ordersQuery->isStatementTimeoutException($exception)) {
                    throw $exception;
                }

                return $this->measurePhase(
                    $tracker,
                    'response_json_build',
                    fn () => $this->error(OrderIndexQueryService::STATEMENT_TIMEOUT_MESSAGE, 504),
                );
            }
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

        try {
            $series = $this->ordersQuery->dailySummarySeries($request);
        } catch (QueryException $exception) {
            if (! $this->ordersQuery->isStatementTimeoutException($exception)) {
                throw $exception;
            }

            return $this->error(OrderIndexQueryService::STATEMENT_TIMEOUT_MESSAGE, 504);
        }

        return $this->success($series, 'Lấy thống kê đơn hàng theo ngày thành công');
    }

    /**
     * GET /orders/queue-counts — order count for each Printify work tab (todo, failed, running, all),
     * under the same visibility and filters as GET /orders except the queue itself.
     */
    public function queueCounts(Request $request)
    {
        return $this->success($this->ordersQuery->queueCounts($request), 'Lấy số đơn theo hàng đợi thành công');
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
}
