<?php

namespace App\Services\Orders;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Emits allowlisted GET /api/orders diagnostic timing records to the isolated
 * diagnostic log channel when the feature flag is enabled.
 */
class OrderIndexDiagnosticLogger
{
    public function isEnabled(): bool
    {
        return (bool) config('orders.diagnostic_timing.enabled', false);
    }

    public function minDurationMs(): float
    {
        return max(0.0, (float) config('orders.diagnostic_timing.min_duration_ms', 0));
    }

    public function channelName(): string
    {
        return (string) config('orders.diagnostic_timing.channel', 'orders_diagnostic');
    }

    public function record(
        Request $request,
        OrderIndexTimingTracker $tracker,
        int $status,
        int $endNs,
    ): void {
        if ($tracker->elapsedMiddlewareMs($endNs) < $this->minDurationMs()) {
            return;
        }

        $payload = $tracker->buildPayload(
            status: $status,
            roleBucket: $this->resolveRoleBucket($request->user()),
            filters: $this->extractFilterFlags($request),
            fallbackPage: $this->parsePositiveInt($request->input('page'), 1),
            fallbackPerPage: $this->parsePositiveInt($request->input('per_page'), 25),
            endNs: $endNs,
        );

        Log::channel($this->channelName())->info('orders.index.timing', $payload);
    }

    private function resolveRoleBucket(mixed $user): string
    {
        if (! $user instanceof User) {
            return 'other';
        }

        // Match Order::scopeVisibleTo role precedence while never emitting unlisted raw role names.
        foreach (['admin', 'group_leader', 'seller'] as $role) {
            if ($user->hasRole($role)) {
                return $role;
            }
        }

        return 'other';
    }

    /**
     * @return array<string, bool>
     */
    private function extractFilterFlags(Request $request): array
    {
        return [
            'has_search' => $request->filled('search'),
            'has_seller_filter' => $request->filled('seller_id'),
            'has_buyer_filter' => $request->filled('buyer_id'),
            'has_date_filter' => $request->filled('from_date') || $request->filled('to_date'),
            'has_printify_date_filter' => $request->filled('printify_from_date') || $request->filled('printify_to_date'),
            'has_no_printify_filter' => $request->has('no_printify') && (bool) $request->input('no_printify'),
            'has_trashed_filter' => $request->query('trashed') === 'only',
        ];
    }

    private function parsePositiveInt(mixed $value, int $default): int
    {
        if (! is_scalar($value) || ! is_numeric((string) $value)) {
            return $default;
        }

        $parsed = (int) $value;

        return $parsed > 0 ? $parsed : $default;
    }
}
