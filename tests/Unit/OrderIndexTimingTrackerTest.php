<?php

namespace Tests\Unit;

use App\Services\Orders\OrderIndexTimingTracker;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class OrderIndexTimingTrackerTest extends TestCase
{
    private const EXPECTED_KEYS = [
        'request_id',
        'route',
        'status',
        'middleware_to_response_ms',
        'controller_total_ms',
        'filter_setup_ms',
        'q1_seller_stats_agg_ms',
        'q2_seller_stats_users_ms',
        'q3_summary_totals_ms',
        'q4_summary_orders_today_ms',
        'q5_summary_printify_status_ms',
        'q6_q7_paginate_eager_ms',
        'payload_to_array_ms',
        'response_json_build_ms',
        'role_bucket',
        'has_search',
        'has_seller_filter',
        'has_buyer_filter',
        'has_date_filter',
        'has_printify_date_filter',
        'has_no_printify_filter',
        'has_trashed_filter',
        'page',
        'per_page',
        'result_count',
    ];

    public function test_builds_strict_allowlist_payload_with_non_negative_timings(): void
    {
        $startNs = hrtime(true);
        $tracker = new OrderIndexTimingTracker('11111111-1111-4111-8111-111111111111', $startNs);

        $result = $tracker->measure('q1_seller_stats_agg', static fn () => 'ok');
        $tracker->recordPhaseNs('controller_total', 1_234_567);
        $tracker->recordPagination(2, 50, 17);

        $endNs = hrtime(true);
        $payload = $tracker->buildPayload(
            status: 200,
            roleBucket: 'admin',
            filters: [
                'has_search' => true,
                'has_date_filter' => true,
                'unexpected_extra' => 'must-be-dropped',
            ],
            fallbackPage: 1,
            fallbackPerPage: 25,
            endNs: $endNs,
        );

        $this->assertSame('ok', $result);
        $this->assertEqualsCanonicalizing(self::EXPECTED_KEYS, array_keys($payload));
        $this->assertSame('11111111-1111-4111-8111-111111111111', $payload['request_id']);
        $this->assertSame('/api/orders', $payload['route']);
        $this->assertSame(200, $payload['status']);
        $this->assertSame('admin', $payload['role_bucket']);
        $this->assertTrue($payload['has_search']);
        $this->assertTrue($payload['has_date_filter']);
        $this->assertFalse($payload['has_seller_filter']);
        $this->assertFalse($payload['has_trashed_filter']);
        $this->assertSame(2, $payload['page']);
        $this->assertSame(50, $payload['per_page']);
        $this->assertSame(17, $payload['result_count']);
        $this->assertSame(1.235, $payload['controller_total_ms']);
        $this->assertGreaterThanOrEqual(0.0, $payload['middleware_to_response_ms']);
        $this->assertGreaterThanOrEqual(0.0, $payload['q1_seller_stats_agg_ms']);
    }

    public function test_coerces_unlisted_role_bucket_unknown_phases_and_clamps_negative_values(): void
    {
        $futureNs = hrtime(true) + 5_000_000;
        $tracker = new OrderIndexTimingTracker('22222222-2222-4222-8222-222222222222', $futureNs);

        $tracker->recordPhaseNs('non_existent_phase', 9_999_999);
        $tracker->recordPhaseNs('filter_setup', -500_000);

        $payload = $tracker->buildPayload(
            status: 403,
            roleBucket: 'super_secret_custom_role',
            filters: [],
            fallbackPage: 0,
            fallbackPerPage: -10,
            endNs: $futureNs - 10_000,
        );

        $this->assertSame('other', $payload['role_bucket']);
        $this->assertSame(0.0, $payload['middleware_to_response_ms']);
        $this->assertSame(0.0, $payload['filter_setup_ms']);
        $this->assertSame(1, $payload['page']);
        $this->assertSame(1, $payload['per_page']);
        $this->assertSame(0, $payload['result_count']);
        $this->assertArrayNotHasKey('non_existent_phase_ms', $payload);
    }

    public function test_measure_records_elapsed_duration_even_when_operation_throws(): void
    {
        $tracker = new OrderIndexTimingTracker('33333333-3333-4333-8333-333333333333', hrtime(true));

        try {
            $tracker->measure('q3_summary_totals', static function (): void {
                throw new RuntimeException('boom');
            });
            $this->fail('Expected RuntimeException to propagate.');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $payload = $tracker->buildPayload(
            status: 500,
            roleBucket: 'seller',
            filters: [],
            fallbackPage: 1,
            fallbackPerPage: 25,
        );

        $this->assertSame(500, $payload['status']);
        $this->assertGreaterThanOrEqual(0.0, $payload['q3_summary_totals_ms']);
    }
}
