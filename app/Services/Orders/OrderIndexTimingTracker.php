<?php

namespace App\Services\Orders;

/**
 * Collects monotonic hrtime(true) phase durations and builds a strictly
 * allowlisted, zero-PII diagnostic payload for a single GET /api/orders request.
 */
class OrderIndexTimingTracker
{
    public const REQUEST_ATTRIBUTE = '_orders_diagnostic_timing_tracker';

    public const ROUTE = '/api/orders';

    public const ROUTE_SUMMARY = '/api/orders/summary';

    public const ALLOWED_ROUTES = [self::ROUTE, self::ROUTE_SUMMARY];

    public const ALLOWED_ROLE_BUCKETS = ['admin', 'group_leader', 'seller', 'other'];

    public const PHASE_KEYS = [
        'controller_total',
        'filter_setup',
        'q1_seller_stats_agg',
        'q2_seller_stats_users',
        'q3_summary_totals',
        'q4_summary_orders_today',
        'q5_summary_printify_status',
        'q6_q7_paginate_eager',
        'payload_to_array',
        'response_json_build',
    ];

    public const FILTER_KEYS = [
        'has_search',
        'has_seller_filter',
        'has_buyer_filter',
        'has_date_filter',
        'has_printify_date_filter',
        'has_no_printify_filter',
        'has_trashed_filter',
    ];

    /**
     * @var array<string, int>
     */
    private array $phasesNs;

    private ?int $page = null;

    private ?int $perPage = null;

    private ?int $resultCount = null;

    private readonly string $route;

    public function __construct(
        private readonly string $requestId,
        private readonly int $middlewareStartNs,
        string $route = self::ROUTE,
    ) {
        $this->route = in_array($route, self::ALLOWED_ROUTES, true) ? $route : self::ROUTE;
        $this->phasesNs = array_fill_keys(self::PHASE_KEYS, 0);
    }

    public function requestId(): string
    {
        return $this->requestId;
    }

    /**
     * Measure an operation using monotonic hrtime(true) and record its duration even if it throws.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $operation
     * @return TReturn
     */
    public function measure(string $phase, callable $operation): mixed
    {
        $startNs = hrtime(true);

        try {
            return $operation();
        } finally {
            $this->recordPhaseNs($phase, hrtime(true) - $startNs);
        }
    }

    public function recordPhaseNs(string $phase, int $elapsedNs): void
    {
        if (! array_key_exists($phase, $this->phasesNs)) {
            return;
        }

        $this->phasesNs[$phase] += max(0, $elapsedNs);
    }

    public function recordPagination(int $page, int $perPage, int $resultCount): void
    {
        $this->page = max(1, $page);
        $this->perPage = max(1, $perPage);
        $this->resultCount = max(0, $resultCount);
    }

    public function elapsedMiddlewareMs(?int $endNs = null): float
    {
        $stopNs = $endNs ?? hrtime(true);

        return self::nsToMs(max(0, $stopNs - $this->middlewareStartNs));
    }

    /**
     * Assemble the strict allowlist diagnostic payload for logging.
     *
     * @param  array<string, bool>  $filters
     * @return array<string, int|float|string|bool>
     */
    public function buildPayload(
        int $status,
        string $roleBucket,
        array $filters,
        int $fallbackPage,
        int $fallbackPerPage,
        ?int $endNs = null,
    ): array {
        $safeRoleBucket = in_array($roleBucket, self::ALLOWED_ROLE_BUCKETS, true)
            ? $roleBucket
            : 'other';

        $payload = [
            'request_id' => $this->requestId,
            'route' => $this->route,
            'status' => $status,
            'middleware_to_response_ms' => $this->elapsedMiddlewareMs($endNs),
        ];

        foreach (self::PHASE_KEYS as $phase) {
            $payload[$phase.'_ms'] = self::nsToMs($this->phasesNs[$phase]);
        }

        $payload['role_bucket'] = $safeRoleBucket;

        foreach (self::FILTER_KEYS as $filterKey) {
            $payload[$filterKey] = (bool) ($filters[$filterKey] ?? false);
        }

        $payload['page'] = $this->page ?? max(1, $fallbackPage);
        $payload['per_page'] = $this->perPage ?? max(1, $fallbackPerPage);
        $payload['result_count'] = $this->resultCount ?? 0;

        return $payload;
    }

    private static function nsToMs(int $nanoseconds): float
    {
        return round(max(0, $nanoseconds) / 1_000_000, 3);
    }
}
