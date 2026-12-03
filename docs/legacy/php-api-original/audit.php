<?php
declare(strict_types=1);

/**
 * Writes one immutable audit_log row (Appendix B). Call this from
 * inside the same request that performs the mutation, after the
 * mutation succeeds — never speculatively before.
 *
 * Requires database/migration_001_add_v2_tables.sql to have been run;
 * silently no-ops if the audit_log table doesn't exist yet, so this
 * can be dropped into existing endpoints without a hard dependency
 * on the migration having already happened everywhere it's deployed.
 *
 * @param string   $eventType  e.g. 'order_opened', 'order_closed', 'tab_created'
 * @param int|null $orderId
 * @param array    $payload    event-specific details (kept as JSON, not columns,
 *                              since the shape genuinely differs per event type)
 * @param int|null $authorizingStaffId  set only when a different staff member
 *                                       (e.g. a manager) authorized the actor's action
 */
function log_event(string $eventType, ?int $orderId, array $payload = [], ?int $authorizingStaffId = null): void
{
    try {
        $db = get_db();
        $actorId = $_SESSION['staff_id'] ?? null;

        $stmt = $db->prepare('
            INSERT INTO audit_log (event_type, order_id, actor_staff_id, authorizing_staff_id, payload)
            VALUES (?, ?, ?, ?, ?)
        ');
        $stmt->execute([
            $eventType,
            $orderId,
            $actorId,
            $authorizingStaffId,
            $payload ? json_encode($payload) : null,
        ]);
    } catch (PDOException $e) {
        // Table not migrated yet, or a transient DB issue — audit
        // logging must never take down the actual mutation it's
        // describing. Fail silently rather than throwing.
    }
}
