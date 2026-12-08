<?php

namespace App\Http\Middleware;

use App\Services\Orders\OrderIndexDiagnosticLogger;
use App\Services\Orders\OrderIndexTimingTracker;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Wraps GET /api/orders to measure route-middleware-to-response hrtime(true)
 * duration, assign a server-generated UUIDv4 X-Request-Id, and emit an
 * allowlisted diagnostic log entry when explicitly enabled via config.
 */
class OrdersDiagnosticTiming
{
    public function __construct(
        private readonly OrderIndexDiagnosticLogger $diagnosticLogger,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->diagnosticLogger->isEnabled()) {
            return $next($request);
        }

        // Always overwrite any client-supplied X-Request-Id with a fresh server UUIDv4.
        $route = $request->routeIs('orders.summary')
            ? OrderIndexTimingTracker::ROUTE_SUMMARY
            : OrderIndexTimingTracker::ROUTE;
        $tracker = new OrderIndexTimingTracker((string) Str::uuid(), hrtime(true), $route);
        $request->attributes->set(OrderIndexTimingTracker::REQUEST_ATTRIBUTE, $tracker);

        try {
            $response = $next($request);
        } catch (Throwable $e) {
            $endNs = hrtime(true);
            $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;
            // Record only numeric status and timings; never pass exception text or SQL bindings.
            $this->recordSafely($request, $tracker, $status, $endNs);

            throw $e;
        }

        $endNs = hrtime(true);
        $this->attachRequestIdSafely($response, $tracker->requestId());
        $this->recordSafely($request, $tracker, $response->getStatusCode(), $endNs);

        return $response;
    }

    private function attachRequestIdSafely(Response $response, string $requestId): void
    {
        try {
            $response->headers->set('X-Request-Id', $requestId, true);
        } catch (Throwable) {
            // Diagnostic header attachment must never fail the API response.
        }
    }

    private function recordSafely(
        Request $request,
        OrderIndexTimingTracker $tracker,
        int $status,
        int $endNs,
    ): void {
        try {
            $this->diagnosticLogger->record($request, $tracker, $status, $endNs);
        } catch (Throwable) {
            // Diagnostic disk/logger failures must never break GET /api/orders.
        }
    }
}
