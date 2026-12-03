<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes one immutable audit_log row (Appendix B). Call it from the same
 * request that performs the mutation, after the mutation succeeds.
 * Audit logging must never take down the mutation it describes, so any
 * failure is logged and swallowed.
 */
class AuditLogger
{
    /**
     * @param  string  $eventType  one of App\Support\AuditEvents
     * @param  array<string, mixed>  $payload  event-specific details (JSON)
     * @param  int|null  $authorizingStaffId  set only when a different staff member
     *                                        (e.g. a manager) authorised the action
     * @param  int|null  $actorStaffId  who acted; defaults to the signed-in staff member.
     *                                  Pass it for events with no POS session yet
     *                                  (attendance clocking, denied sign-ins).
     * @param  array{entity_type?: string, entity_id?: int, reason?: string, before?: array, after?: array}  $context
     *         the common fields every privileged change should carry
     */
    public static function log(
        string $eventType,
        ?int $orderId,
        array $payload = [],
        ?int $authorizingStaffId = null,
        ?int $actorStaffId = null,
        array $context = [],
    ): void {
        try {
            $request = request();

            AuditLog::create([
                'event_type' => $eventType,
                'entity_type' => $context['entity_type'] ?? ($orderId ? 'order' : null),
                'entity_id' => $context['entity_id'] ?? $orderId,
                'order_id' => $orderId,
                'actor_staff_id' => $actorStaffId ?? Auth::id(),
                'authorizing_staff_id' => $authorizingStaffId,
                'reason' => isset($context['reason']) ? mb_substr((string) $context['reason'], 0, 255) : null,
                'before_json' => $context['before'] ?? null,
                'after_json' => $context['after'] ?? null,
                'payload' => $payload ?: null,
                'request_id' => $request?->attributes->get('request_id'),
                'ip_address' => $request?->ip(),
            ]);
        } catch (Throwable $e) {
            Log::warning('Audit log write failed', ['event' => $eventType, 'error' => $e->getMessage()]);
        }
    }
}
