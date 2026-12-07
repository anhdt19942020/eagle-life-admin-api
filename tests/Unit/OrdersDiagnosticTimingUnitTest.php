<?php

namespace Tests\Unit;

use App\Http\Middleware\OrdersDiagnosticTiming;
use App\Models\User;
use App\Services\Orders\OrderIndexTimingTracker;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Mockery;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Tests\TestCase;

class OrdersDiagnosticTimingUnitTest extends TestCase
{
    private const EXPECTED_CONTEXT_KEYS = [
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

    private string $logBasePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logBasePath = sys_get_temp_dir().'/orders-diag-unit-'.uniqid('', true).'.log';
        config([
            'orders.diagnostic_timing.enabled' => false,
            'orders.diagnostic_timing.min_duration_ms' => 0,
            'orders.diagnostic_timing.channel' => 'orders_diagnostic',
            'logging.channels.orders_diagnostic.path' => $this->logBasePath,
            'logging.channels.orders_diagnostic.days' => 7,
            'logging.channels.orders_diagnostic.permission' => 0640,
        ]);
        Log::forgetChannel('orders_diagnostic');
    }

    protected function tearDown(): void
    {
        Log::forgetChannel('orders_diagnostic');
        foreach ($this->diagnosticLogFiles() as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    public function test_flag_is_disabled_by_default_and_acts_as_strict_noop(): void
    {
        $this->assertFalse(config('orders.diagnostic_timing.enabled'));

        Route::middleware(OrdersDiagnosticTiming::class)->get('/_unit/orders-diag-noop', static function () {
            return response()->json(['status' => 'success', 'data' => ['items' => []]]);
        });

        $response = $this->withHeaders([
            'X-Request-Id' => 'client-spoofed-off',
        ])->getJson('/_unit/orders-diag-noop');

        $response->assertOk()
            ->assertExactJson(['status' => 'success', 'data' => ['items' => []]]);

        $this->assertFalse($response->headers->has('X-Request-Id'));
        $this->assertSame([], $this->diagnosticLogFiles());
    }

    public function test_flag_on_writes_valid_json_log_with_0640_permissions_and_correlates_uuidv4(): void
    {
        config(['orders.diagnostic_timing.enabled' => true]);
        Log::forgetChannel('orders_diagnostic');

        Route::middleware(OrdersDiagnosticTiming::class)->get('/_unit/orders-diag-ok', static function (Request $request) {
            $tracker = $request->attributes->get(OrderIndexTimingTracker::REQUEST_ATTRIBUTE);
            if ($tracker instanceof OrderIndexTimingTracker) {
                $tracker->measure('controller_total', static fn () => $tracker->recordPagination(1, 25, 3));
            }

            return response()->json(['status' => 'success']);
        });

        $first = $this->getJson('/_unit/orders-diag-ok')->assertOk();
        $second = $this->withHeaders([
            'X-Request-Id' => 'client-spoofed-id',
        ])->getJson('/_unit/orders-diag-ok')->assertOk();

        $firstHeaderId = $first->headers->get('X-Request-Id');
        $secondHeaderId = $second->headers->get('X-Request-Id');

        $this->assertUuidV4($firstHeaderId);
        $this->assertUuidV4($secondHeaderId);
        $this->assertNotSame($firstHeaderId, $secondHeaderId);
        $this->assertNotSame('client-spoofed-id', $secondHeaderId);

        $records = $this->readDiagnosticRecords();
        $this->assertCount(2, $records);

        $logFiles = $this->diagnosticLogFiles();
        $this->assertCount(1, $logFiles);
        $this->assertSame(0640, fileperms($logFiles[0]) & 0777);

        $expectedIds = [$firstHeaderId, $secondHeaderId];
        foreach ($records as $index => $record) {
            $this->assertSame('orders.index.timing', $record['message']);
            $this->assertSame('orders_diagnostic', $record['channel']);
            $context = $record['context'];
            $this->assertEqualsCanonicalizing(self::EXPECTED_CONTEXT_KEYS, array_keys($context));
            $this->assertSame($expectedIds[$index], $context['request_id']);
            $this->assertSame('/api/orders', $context['route']);
            $this->assertSame(200, $context['status']);
            $this->assertSame(3, $context['result_count']);
            $this->assertGreaterThanOrEqual($context['controller_total_ms'], $context['middleware_to_response_ms']);
        }
    }

    public function test_min_duration_threshold_gates_log_emission(): void
    {
        config([
            'orders.diagnostic_timing.enabled' => true,
            'orders.diagnostic_timing.min_duration_ms' => 999999,
        ]);
        Log::forgetChannel('orders_diagnostic');

        Route::middleware(OrdersDiagnosticTiming::class)->get('/_unit/orders-diag-threshold', static function () {
            return response()->json(['ok' => true]);
        });

        $response = $this->getJson('/_unit/orders-diag-threshold')->assertOk();
        $this->assertUuidV4($response->headers->get('X-Request-Id'));
        $this->assertSame([], $this->readDiagnosticRecords());
    }

    public function test_privacy_and_anti_spoofing_never_leak_headers_query_or_unlisted_roles(): void
    {
        config(['orders.diagnostic_timing.enabled' => true]);
        Log::forgetChannel('orders_diagnostic');

        $customUser = Mockery::mock(User::class)->makePartial();
        $customUser->shouldReceive('hasRole')->andReturn(false);

        Route::middleware(OrdersDiagnosticTiming::class)->get('/_unit/orders-diag-privacy', function (Request $request) use ($customUser) {
            $request->setUserResolver(static fn () => $customUser);

            return response()->json(['ok' => true]);
        });

        $response = $this->withHeaders([
            'Authorization' => 'Bearer super-secret-token-12345',
            'Cookie' => 'session_secret=super-secret-cookie',
            'X-Request-Id' => 'client-spoofed-id',
        ])->getJson('/_unit/orders-diag-privacy?search=pii-secret-term&seller_id=99&buyer_id=88&from_date=2026-08-01&printify_to_date=2026-08-31&no_printify=1&trashed=only&page=2&per_page=15');

        $response->assertOk();
        $headerId = $response->headers->get('X-Request-Id');
        $this->assertUuidV4($headerId);
        $this->assertNotSame('client-spoofed-id', $headerId);

        $raw = $this->readRawDiagnosticLog();
        foreach ([
            'super-secret-token-12345',
            'Bearer',
            'super-secret-cookie',
            'client-spoofed-id',
            'pii-secret-term',
            '_unit/orders-diag-privacy',
        ] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $raw);
        }

        $records = $this->readDiagnosticRecords();
        $this->assertCount(1, $records);
        $context = $records[0]['context'];

        $this->assertSame('other', $context['role_bucket']);
        $this->assertSame('/api/orders', $context['route']);
        $this->assertTrue($context['has_search']);
        $this->assertTrue($context['has_seller_filter']);
        $this->assertTrue($context['has_buyer_filter']);
        $this->assertTrue($context['has_date_filter']);
        $this->assertTrue($context['has_printify_date_filter']);
        $this->assertTrue($context['has_no_printify_filter']);
        $this->assertTrue($context['has_trashed_filter']);
        $this->assertSame(2, $context['page']);
        $this->assertSame(15, $context['per_page']);
    }

    public function test_logger_failure_does_not_break_response(): void
    {
        config(['orders.diagnostic_timing.enabled' => true]);

        $failingLogger = Mockery::mock(LoggerInterface::class);
        $failingLogger->shouldReceive('info')->once()->andThrow(new RuntimeException('Disk full'));
        Log::extend('throwing_diag', fn () => $failingLogger);
        config(['logging.channels.orders_diagnostic' => ['driver' => 'throwing_diag']]);
        Log::forgetChannel('orders_diagnostic');

        Route::middleware(OrdersDiagnosticTiming::class)->get('/_unit/orders-diag-log-fail', static function () {
            return response()->json(['status' => 'success', 'data' => ['ok' => true]]);
        });

        $response = $this->getJson('/_unit/orders-diag-log-fail');

        $response->assertOk()
            ->assertExactJson(['status' => 'success', 'data' => ['ok' => true]]);
        $this->assertUuidV4($response->headers->get('X-Request-Id'));
    }

    public function test_downstream_exception_propagates_and_logs_without_leaking_sql_or_message(): void
    {
        config(['orders.diagnostic_timing.enabled' => true]);
        Log::forgetChannel('orders_diagnostic');

        Route::middleware(OrdersDiagnosticTiming::class)->get('/api/_unit/orders-diag-throw', static function () {
            throw new RuntimeException('SQLSTATE[42S02]: Table missing (SQL: select * from orders where search = secret-sql-bind-value)');
        });

        // 1. Default API exception rendering still attaches correlated X-Request-Id and logs 500 without SQL/bindings.
        $handled = $this->getJson('/api/_unit/orders-diag-throw');
        $handled->assertStatus(500);
        $handledId = $handled->headers->get('X-Request-Id');
        $this->assertUuidV4($handledId);

        // 2. Unhandled mode proves middleware does not swallow downstream exceptions.
        $this->withoutExceptionHandling();
        try {
            $this->getJson('/api/_unit/orders-diag-throw');
            $this->fail('Expected RuntimeException to propagate.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('SQLSTATE[42S02]', $e->getMessage());
        }

        $raw = $this->readRawDiagnosticLog();
        foreach (['SQLSTATE', 'secret-sql-bind-value', 'select * from orders'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $raw);
        }

        $records = $this->readDiagnosticRecords();
        $this->assertCount(2, $records);
        $this->assertSame($handledId, $records[0]['context']['request_id']);
        $this->assertSame(500, $records[0]['context']['status']);
        $this->assertSame(500, $records[1]['context']['status']);
        $this->assertUuidV4($records[1]['context']['request_id']);
        $this->assertEqualsCanonicalizing(self::EXPECTED_CONTEXT_KEYS, array_keys($records[1]['context']));
    }

    /**
     * @return list<string>
     */
    private function diagnosticLogFiles(): array
    {
        $info = pathinfo($this->logBasePath);
        $pattern = $info['dirname'].'/'.$info['filename'].'*';
        $matches = glob($pattern);

        return is_array($matches) ? array_values($matches) : [];
    }

    private function readRawDiagnosticLog(): string
    {
        $content = '';
        foreach ($this->diagnosticLogFiles() as $file) {
            $content .= (string) file_get_contents($file);
        }

        return $content;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readDiagnosticRecords(): array
    {
        $records = [];
        foreach ($this->diagnosticLogFiles() as $file) {
            $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (! is_array($lines)) {
                continue;
            }
            foreach ($lines as $line) {
                $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                $this->assertIsArray($decoded);
                $records[] = $decoded;
            }
        }

        return $records;
    }

    private function assertUuidV4(?string $value): void
    {
        $this->assertIsString($value);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $value,
        );
    }
}
