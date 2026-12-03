<?php

namespace App\Services\Push;

use App\Services\Sync\SyncState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Tells a person something: always stored (the app shows it next time it asks), and pushed to their phones when they
 * allowed it. A push failing never affects the caller; a subscription the push service says is gone is removed.
 */
final class Notifier
{
    /** The server's VAPID keys: made once, kept in the till's database. @return array{private_pem: string, public: string} */
    public static function vapid(): array
    {
        $v = SyncState::get('vapid');
        if (! is_array($v) || empty($v['private_pem'])) {
            $v = WebPush::newKeyPair();
            SyncState::put('vapid', $v);
        }

        return $v;
    }

    /** @param array<string, mixed> $data */
    public static function toStaff(int $staffId, string $kind, string $title, ?string $body = null, array $data = []): int
    {
        $id = DB::table('staff_notifications')->insertGetId(['staff_id' => $staffId, 'kind' => $kind, 'title' => mb_substr($title, 0, 80), 'body' => $body === null ? null : mb_substr($body, 0, 200),
            'data' => $data ? json_encode($data) : null, 'created_at' => now(), 'updated_at' => now()]);
        try {
            self::push($staffId, ['id' => $id, 'kind' => $kind, 'title' => $title, 'body' => $body, 'data' => $data]);
        } catch (Throwable $e) {
            report($e);
        }

        return $id;
    }

    /** @param array<string, mixed> $payload */
    private static function push(int $staffId, array $payload): void
    {
        $subs = DB::table('push_subscriptions')->where('staff_id', $staffId)->get();
        if ($subs->isEmpty()) {
            return;
        }
        $v = self::vapid();
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
        foreach ($subs as $s) {
            try {
                $body = WebPush::encrypt((string) $json, WebPush::unb64($s->p256dh), WebPush::unb64($s->auth));
                $res = Http::withHeaders([
                    'Authorization' => WebPush::vapidHeader($s->endpoint, $v['private_pem'], $v['public'], (string) config('pos.push.subject', 'mailto:support@example.com')),
                    'Content-Encoding' => 'aes128gcm', 'Content-Type' => 'application/octet-stream', 'TTL' => '600', 'Urgency' => 'high',
                ])->timeout(8)->withBody($body, 'application/octet-stream')->post($s->endpoint);
                if (in_array($res->status(), [404, 410], true)) {
                    DB::table('push_subscriptions')->where('id', $s->id)->delete();      // the phone uninstalled the app or revoked permission
                }
            } catch (Throwable) {
                // offline restaurant, or the push service is down: the notification is still waiting in the app
            }
        }
    }
}
