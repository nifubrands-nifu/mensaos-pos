<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\AttendanceSession;
use App\Models\Message;
use App\Models\Staff;
use App\Services\Service\SalesFigure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The signed-in employee's own page and messages. Nobody can read another person's page or inbox through here. */
class TeamController extends Controller
{
    public function personal(Request $request): JsonResponse
    {
        $u = $request->user();
        $hours = fn ($from) => round(AttendanceSession::where('staff_id', $u->id)->where('clock_in_at', '>=', $from)->get()
            ->sum(fn ($s) => max(0, $s->clock_in_at->diffInSeconds($s->clock_out_at ?? now()))) / 3600, 2);
        $out = [
            'ok' => true, 'name' => $u->name, 'role' => $u->role,
            'hours_today' => $hours(now()->startOfDay()), 'hours_month' => $hours(now()->startOfMonth()),
            'unread_messages' => Message::where('to_staff_id', $u->id)->whereNull('read_at')->count(),
            'sales_figure' => null, 'wages' => null, 'currency_symbol' => (string) config('pos.currency_symbol', ''),
        ];
        // Wages and the sales figure are behind F_VPSD.
        if ($u->hasPermission('F_VPSD')) {
            $out['sales_figure'] = app(SalesFigure::class)->today($u->id);
            $rate = $u->hourly_rate !== null ? (float) $u->hourly_rate : null;
            $out['wages'] = ['hourly_rate' => $rate !== null ? number_format($rate, 2, '.', '') : null,
                'earned_month' => $rate !== null ? number_format($rate * $out['hours_month'], 2, '.', '') : null];
        }

        return response()->json($out);
    }

    public function messages(Request $request): JsonResponse
    {
        $u = $request->user();
        $sent = $request->query('box') === 'sent';
        $rows = Message::where($sent ? 'from_staff_id' : 'to_staff_id', $u->id)->orderByDesc('id')->limit(100)->get();
        $names = Staff::whereIn('id', $rows->pluck('from_staff_id')->merge($rows->pluck('to_staff_id')))->pluck('name', 'id');

        return response()->json(['ok' => true, 'box' => $sent ? 'sent' : 'inbox', 'unread' => Message::where('to_staff_id', $u->id)->whereNull('read_at')->count(),
            'messages' => $rows->map(fn (Message $m) => [
                'id' => $m->id, 'from' => $names[$m->from_staff_id] ?? '?', 'to' => $names[$m->to_staff_id] ?? '?', 'subject' => $m->subject, 'body' => $m->body,
                'read' => $m->read_at !== null, 'created_at' => $m->created_at?->toIso8601String(),
            ])->values(),
            'recipients' => Staff::where('is_active', true)->where('id', '!=', $u->id)->orderBy('name')->get(['id', 'name'])]);
    }

    public function send(Request $request): JsonResponse
    {
        $in = $request->validate(['to' => ['required', 'array', 'min:1', 'max:50'], 'to.*' => ['integer'], 'subject' => ['nullable', 'string', 'max:120'], 'body' => ['required', 'string', 'min:1', 'max:2000']]);
        $ids = Staff::where('is_active', true)->where('id', '!=', $request->user()->id)->whereIn('id', $in['to'])->pluck('id');
        if ($ids->isEmpty()) {
            throw new ApiException('Choose who to send it to.', 'BAD_VALUE', 422);
        }
        foreach ($ids as $id) {
            Message::create(['from_staff_id' => $request->user()->id, 'to_staff_id' => $id, 'subject' => $in['subject'] ?? null, 'body' => trim($in['body'])]);
        }

        return response()->json(['ok' => true, 'sent_to' => $ids->count()], 201);
    }

    public function read(Request $request, Message $message): JsonResponse
    {
        if ((int) $message->to_staff_id !== (int) $request->user()->id) {
            throw new ApiException('That message is not yours.', 'FORBIDDEN', 403);
        }
        $message->read_at ?? $message->forceFill(['read_at' => now()])->save();

        return response()->json(['ok' => true]);
    }
}
