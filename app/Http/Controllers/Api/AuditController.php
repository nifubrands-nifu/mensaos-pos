<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Read-only audit trail for managers. Writes only ever happen server-side, inside the command that changed something. */
class AuditController extends Controller
{
    public function events(Request $request): JsonResponse
    {
        $query = AuditLog::query()
            ->leftJoin('staff as actor', 'actor.id', '=', 'audit_log.actor_staff_id')
            ->leftJoin('staff as authorizer', 'authorizer.id', '=', 'audit_log.authorizing_staff_id')
            ->select('audit_log.*', 'actor.name as actor_name', 'authorizer.name as authorizing_name')
            ->orderByDesc('audit_log.id');

        foreach (['event_type', 'order_id', 'actor_staff_id', 'entity_type', 'entity_id'] as $filter) {
            if ($request->filled($filter)) {
                $query->where("audit_log.{$filter}", $request->input($filter));
            }
        }
        if ($request->filled('from')) {
            $query->where('audit_log.created_at', '>=', $request->date('from'));
        }
        if ($request->filled('to')) {
            $query->where('audit_log.created_at', '<=', $request->date('to'));
        }

        $perPage = min(100, max(1, (int) $request->input('per_page', 50)));
        $page = $query->paginate($perPage);

        return response()->json([
            'ok' => true,
            'events' => collect($page->items())->map(fn ($e) => [
                'id' => $e->id,
                'event_type' => $e->event_type,
                'entity_type' => $e->entity_type,
                'entity_id' => $e->entity_id,
                'order_id' => $e->order_id,
                'actor' => ['id' => $e->actor_staff_id, 'name' => $e->actor_name],
                'authorized_by' => $e->authorizing_staff_id
                    ? ['id' => $e->authorizing_staff_id, 'name' => $e->authorizing_name] : null,
                'reason' => $e->reason,
                'before' => $e->before_json,
                'after' => $e->after_json,
                'payload' => $e->payload,
                'request_id' => $e->request_id,
                'created_at' => $e->created_at?->toIso8601String(),
            ])->values(),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }
}
