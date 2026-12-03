<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Push\Notifier;
use App\Services\Push\WebPush;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The signed-in person's notifications and their phones' Web Push subscriptions. */
class NotificationController extends Controller
{
    public function key(): JsonResponse
    {
        return response()->json(['ok' => true, 'public_key' => Notifier::vapid()['public']]);
    }

    public function subscribe(Request $r): JsonResponse
    {
        $in = $r->validate(['endpoint' => ['required', 'url', 'max:600'], 'keys.p256dh' => ['required', 'string', 'max:120'], 'keys.auth' => ['required', 'string', 'max:40']]);
        if (! str_starts_with($in['endpoint'], 'https://') || strlen(WebPush::unb64($in['keys']['p256dh'])) !== 65 || strlen(WebPush::unb64($in['keys']['auth'])) < 16) {
            return response()->json(['ok' => false, 'error' => 'That push subscription is not valid.', 'code' => 'BAD_VALUE'], 422);
        }
        DB::table('push_subscriptions')->updateOrInsert(['endpoint_hash' => hash('sha256', $in['endpoint'])], [
            'staff_id' => $r->user()->id, 'endpoint' => $in['endpoint'], 'p256dh' => $in['keys']['p256dh'], 'auth' => $in['keys']['auth'],
            'user_agent' => mb_substr((string) $r->userAgent(), 0, 120), 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function unsubscribe(Request $r): JsonResponse
    {
        $in = $r->validate(['endpoint' => ['required', 'string', 'max:600']]);
        DB::table('push_subscriptions')->where('staff_id', $r->user()->id)->where('endpoint_hash', hash('sha256', $in['endpoint']))->delete();

        return response()->json(['ok' => true]);
    }

    /** Unread first; `after` returns only newer ones so the app can poll cheaply. */
    public function index(Request $r): JsonResponse
    {
        $q = DB::table('staff_notifications')->where('staff_id', $r->user()->id);
        $r->filled('after') && $q->where('id', '>', (int) $r->query('after'));
        $rows = $q->orderByDesc('id')->limit(50)->get()->map(fn ($n) => ['id' => $n->id, 'kind' => $n->kind, 'title' => $n->title, 'body' => $n->body, 'data' => $n->data ? json_decode($n->data, true) : null, 'read' => $n->read_at !== null, 'at' => \Illuminate\Support\Carbon::parse($n->created_at)->toIso8601String()]);

        return response()->json(['ok' => true, 'notifications' => $rows, 'unread' => DB::table('staff_notifications')->where('staff_id', $r->user()->id)->whereNull('read_at')->count()]);
    }

    public function read(Request $r): JsonResponse
    {
        $ids = array_map('intval', (array) $r->input('ids', []));
        $q = DB::table('staff_notifications')->where('staff_id', $r->user()->id)->whereNull('read_at');
        $ids && $q->whereIn('id', $ids);
        $q->update(['read_at' => now()]);

        return response()->json(['ok' => true]);
    }
}
