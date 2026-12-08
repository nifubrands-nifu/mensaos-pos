<?php

namespace App\Services\Notices;

use App\Exceptions\ApiException;
use App\Models\Notice;
use App\Models\Reservation;
use App\Models\RestaurantTable;
use App\Models\Staff;
use App\Services\AuditLogger;
use App\Support\AuditEvents;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Everything the sign-in screen may show before anyone has signed in. This feed is public, so it carries no names,
 * phone numbers, amounts or order details: only what a guest could read off a whiteboard by the door.
 *
 * Sources: manager announcements, today's bookings (with late arrivals flagged) and the licence expiry.
 */
class NoticeService
{
    /** @return array{notices: list<array<string, mixed>>, license: ?array<string, mixed>, server_time: string} */
    public function forLogin(?CarbonInterface $now = null): array
    {
        $now ??= now();
        $items = [];

        foreach (Notice::live($now)->where('show_on_login', true)->orderByDesc('id')->limit(5)->get() as $n) {
            $items[] = [
                'id' => 'n'.$n->id, 'source' => 'announcement', 'level' => $n->level, 'title' => $n->title, 'body' => $n->body,
                'at' => null, 'until' => $n->ends_at?->toIso8601String(),
            ];
        }

        $license = $this->license($now);
        if ($license && in_array($license['state'], ['soon', 'grace', 'expired'], true)) {
            $items[] = [
                'id' => 'license', 'source' => 'license', 'level' => $license['state'] === 'expired' ? 'critical' : 'warning',
                'title' => ['expired' => 'Licence expired', 'grace' => 'Licence ended: grace period'][$license['state']] ?? 'Licence expires soon', 'body' => $license['text'], 'at' => null, 'until' => null,
            ];
        }

        if ($v = $this->versionNotice()) {
            $items[] = $v;
        }

        foreach ($this->bookings($now) as $b) {
            $items[] = $b;
        }

        // Most urgent first: critical, warning, then the rest in the order they were built (bookings are already by time).
        $rank = ['critical' => 0, 'warning' => 1, 'info' => 2];
        usort($items, fn ($a, $b) => ($rank[$a['level']] ?? 2) <=> ($rank[$b['level']] ?? 2));

        return ['notices' => array_slice($items, 0, (int) config('pos.notices.max_on_login', 6)), 'license' => $license, 'logo' => \App\Services\Sync\SyncConfig::logo(), 'hero' => ($h = \App\Services\Sync\SyncConfig::loginImage()) ? '/api/login-image?v='.substr($h['sha1'], 0, 12) : null, 'server_time' => $now->toIso8601String()];
    }

    /** A newer POS version, or this one going out of support, as the Admin portal told the Back Office (and the Back Office told this till). Trading is never blocked by it. */
    private function versionNotice(): ?array
    {
        $v = \App\Services\Sync\SyncState::get('version_info');
        $state = is_array($v) ? (string) ($v['state'] ?? '') : '';
        if (! in_array($state, ['update_available', 'update_due', 'update_required'], true)) {
            return null;
        }
        $latest = $v['latest'] ? ' (version '.$v['latest'].')' : '';

        return ['id' => 'version', 'source' => 'version', 'level' => $state === 'update_available' ? 'info' : ($state === 'update_required' ? 'critical' : 'warning'),
            'title' => $state === 'update_available' ? 'A POS update is available' : ($state === 'update_required' ? 'This POS version is no longer supported' : 'This POS version will stop being supported'),
            'body' => match ($state) {
                'update_available' => 'A newer POS'.$latest.' is ready. Ask your manager or MensaOS support to update this till.'.($v['notes'] ? ' '.$v['notes'] : ''),
                'update_due' => 'Please update this till'.$latest.($v['required_by'] ? ' before '.$v['required_by'] : '').'.',
                default => 'Please update this till'.$latest.'. Selling is not affected.',
            }, 'at' => null, 'until' => null];
    }

    /** @return list<array<string, mixed>> */
    private function bookings(CarbonInterface $now): array
    {
        $max = (int) config('pos.notices.max_bookings', 5);
        $rows = Reservation::where('status', 'booked')
            ->whereBetween('starts_at', [$now->copy()->startOfDay(), $now->copy()->endOfDay()])
            ->orderBy('starts_at')->get();
        $labels = RestaurantTable::whereIn('id', $rows->pluck('table_ids')->flatten()->filter()->unique())->pluck('label', 'id');

        // Late ones first (they need someone's attention), then what is coming up.
        $late = $rows->filter(fn ($r) => $now->gt($r->starts_at));
        $coming = $rows->reject(fn ($r) => $now->gt($r->starts_at));

        return $late->concat($coming)->take($max)->map(function (Reservation $r) use ($now, $labels) {
            $isLate = $now->gt($r->starts_at);
            $kind = $r->kind === 'banquet' ? 'Banquet' : 'Reservation';
            $where = collect($r->table_ids ?? [])->map(fn ($id) => $labels[$id] ?? null)->filter()->implode(', ');

            return [
                'id' => 'r'.$r->id, 'source' => 'booking', 'kind' => $r->kind, 'level' => $isLate ? 'critical' : 'info',
                'title' => $kind.' ('.$r->guests.')', 'body' => $where !== '' ? $where : null,
                'at' => $r->starts_at->toIso8601String(), 'until' => null,
                'late_minutes' => $isLate ? max(1, (int) $r->starts_at->diffInMinutes($now)) : null,
            ];
        })->values()->all();
    }

    /** @return ?array{expires: string, state: string, days: int, text: string} null when no expiry is configured */
    public function license(?CarbonInterface $now = null): ?array
    {
        $now ??= now();
        $synced = \App\Services\Sync\SyncState::get('license');
        if (is_array($synced) && ($synced['state'] ?? '') !== '' && $synced['state'] !== 'not_required') {
            return $this->fromBackOffice($synced, $now);
        }

        return $this->fromSetting($now);
    }

    /**
     * The licence as the Back Office reported it. The end date is kept, so the countdown and the move from valid to grace to expired carry on offline.
     * The till only ever warns: trading is never stopped by the licence.
     *
     * @param  array<string, mixed>  $l
     * @return ?array<string, mixed>
     */
    private function fromBackOffice(array $l, CarbonInterface $now): ?array
    {
        $state = (string) $l['state'];
        $exp = null;
        try {
            $exp = ! empty($l['expires_at']) ? Carbon::parse($l['expires_at']) : null;
        } catch (\Throwable) {
        }
        if ($exp && in_array($state, ['valid', 'grace', 'expired'], true)) {
            $grace = (int) ($l['grace_days'] ?? 0);
            $state = $now->lt($exp) ? 'valid' : ($now->lt($exp->copy()->addDays($grace)) ? 'grace' : 'expired');
        }
        $days = $exp ? (int) floor($now->diffInDays($exp, false)) : null;
        $warn = (int) config('pos.license.warn_days_synced', 7);
        $date = $exp?->format('j/n/Y');
        [$mapped, $text] = match (true) {
            $state === 'valid' && $days !== null && $days <= $warn => ['soon', 'License expires: '.$date.' ('.max(0, $days).' day(s) left)'],
            $state === 'valid' => ['ok', 'License expires: '.$date],
            $state === 'grace' => ['grace', 'License ended '.$date.'. Renew now: sales carry on, new sites and publishing stop when the grace period ends.'],
            $state === 'expired' => ['expired', 'License expired: '.($date ?? '').'. Sales carry on; contact your MensaOS account manager to renew.'],
            $state === 'setup' => ['soon', (string) ($l['message'] ?: 'No licence yet.')],
            default => ['expired', (string) ($l['message'] ?: 'The licence needs attention. Sales carry on.')],   // revoked, invalid or missing
        };

        // A till that has not been able to confirm its licence for a long time says so, so someone connects it before the end date surprises them.
        $stale = null;
        try {
            $stale = ! empty($l['received_at']) ? (int) floor(Carbon::parse($l['received_at'])->diffInDays($now, true)) : null;
        } catch (\Throwable) {
        }
        if ($stale !== null && $stale >= (int) config('pos.license.stale_days', 30) && $mapped === 'ok') {
            [$mapped, $text] = ['soon', $text.'. This till has not confirmed its licence for '.$stale.' days: connect it to the internet.'];
        }

        return ['expires' => $exp?->toDateString(), 'state' => $mapped, 'days' => $days, 'text' => $text, 'source' => 'back_office', 'confirmed_days_ago' => $stale];
    }

    /** @return ?array<string, mixed> The older hand-set date (POS_LICENSE_EXPIRES), for a till that has no licence from a Back Office. */
    private function fromSetting(CarbonInterface $now): ?array
    {
        $raw = config('pos.license.expires');
        if (! $raw) {
            return null;
        }
        try {
            $exp = Carbon::parse($raw)->endOfDay();
        } catch (\Throwable) {
            return null;
        }
        $days = (int) floor($now->diffInDays($exp, false));
        $state = $exp->lt($now) ? 'expired' : ($days <= (int) config('pos.license.warn_days', 30) ? 'soon' : 'ok');

        return [
            'expires' => $exp->toDateString(), 'state' => $state, 'days' => $days,
            'text' => ($state === 'expired' ? 'License expired: ' : 'License expires: ').$exp->format('j/n/Y'),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        $now = now();

        return Notice::orderByDesc('id')->limit(100)->get()->map(fn (Notice $n) => $this->present($n, $now))->all();
    }

    /** @param array<string, mixed> $in */
    public function create(Staff $staff, array $in): Notice
    {
        $n = Notice::create($this->clean($in) + ['created_by_staff_id' => $staff->id]);
        AuditLogger::log(AuditEvents::NOTICE_SAVED, null, ['notice_id' => $n->id, 'title' => $n->title, 'level' => $n->level], null, $staff->id, ['entity_type' => 'notice', 'entity_id' => $n->id]);

        return $n;
    }

    public function remove(Staff $staff, Notice $n): void
    {
        $n->delete();
        AuditLogger::log(AuditEvents::NOTICE_REMOVED, null, ['notice_id' => $n->id, 'title' => $n->title], null, $staff->id, ['entity_type' => 'notice', 'entity_id' => $n->id]);
    }

    /** @return array<string, mixed> */
    public function present(Notice $n, ?CarbonInterface $now = null): array
    {
        $now ??= now();
        $state = $n->ends_at && $n->ends_at->lte($now) ? 'ended' : ($n->starts_at && $n->starts_at->gt($now) ? 'scheduled' : 'showing');

        return [
            'id' => $n->id, 'level' => $n->level, 'title' => $n->title, 'body' => $n->body, 'show_on_login' => $n->show_on_login, 'state' => $state,
            'starts_at' => $n->starts_at?->toIso8601String(), 'ends_at' => $n->ends_at?->toIso8601String(), 'created_at' => $n->created_at?->toIso8601String(),
        ];
    }

    /** @param array<string, mixed> $in @return array<string, mixed> */
    private function clean(array $in): array
    {
        $title = trim((string) ($in['title'] ?? ''));
        if ($title === '') {
            throw new ApiException('Give the announcement a title.', 'BAD_VALUE', 422);
        }
        $start = ! empty($in['starts_at']) ? Carbon::parse($in['starts_at']) : null;
        $end = ! empty($in['ends_at']) ? Carbon::parse($in['ends_at']) : null;
        if ($end && $end->lte($start ?? now())) {
            throw new ApiException('It must end after it starts (and in the future).', 'BAD_VALUE', 422);
        }

        return [
            'level' => in_array($in['level'] ?? 'info', Notice::LEVELS, true) ? ($in['level'] ?? 'info') : 'info',
            'title' => mb_substr($title, 0, 80), 'body' => isset($in['body']) && trim((string) $in['body']) !== '' ? mb_substr(trim((string) $in['body']), 0, 240) : null,
            'starts_at' => $start, 'ends_at' => $end, 'show_on_login' => (bool) ($in['show_on_login'] ?? true),
        ];
    }
}
