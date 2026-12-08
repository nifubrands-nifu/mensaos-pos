<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Reservation;
use App\Models\WaitlistEntry;
use App\Services\Host\HostService;
use App\Services\Service\ReservationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The host stand. Needs RESERVATION_MANAGE (same as Banquets & reservations). Every change is a small explicit action. */
class HostController extends Controller
{
    public function __construct(private readonly HostService $host, private readonly ReservationService $reservations) {}

    public function board(): JsonResponse
    {
        return response()->json($this->host->board())->header('Cache-Control', 'no-store');
    }

    public function arrive(Request $r, Reservation $reservation): JsonResponse
    {
        $this->host->arrive($r->user(), $reservation);

        return response()->json($this->host->board());
    }

    public function seat(Request $r, Reservation $reservation): JsonResponse
    {
        $in = $r->validate(['table_ids' => ['nullable', 'array', 'max:12'], 'table_ids.*' => ['integer']]);
        $this->host->seat($r->user(), $reservation, $in['table_ids'] ?? []);

        return response()->json($this->host->board());
    }

    public function noShow(Request $r, Reservation $reservation): JsonResponse
    {
        $in = $r->validate(['reason' => ['nullable', 'string', 'max:250']]);
        $this->host->noShow($r->user(), $reservation, $in['reason'] ?? null);

        return response()->json($this->host->board());
    }

    /** A booking made at the stand (phone call, guest at the door asking for later). */
    public function book(Request $r): JsonResponse
    {
        $in = $r->validate(['customer_name' => ['required', 'string', 'max:120'], 'phone' => ['nullable', 'string', 'max:30'], 'guests' => ['required', 'integer', 'min:1', 'max:100'],
            'starts_at' => ['required', 'date'], 'duration_minutes' => ['nullable', 'integer', 'min:15', 'max:480'], 'comments' => ['nullable', 'string', 'max:500'], 'table_ids' => ['nullable', 'array', 'max:12'], 'table_ids.*' => ['integer']]);
        $this->reservations->create($r->user(), $in + ['kind' => 'reservation']);

        return response()->json($this->host->board(), 201);
    }

    public function walkIn(Request $r): JsonResponse
    {
        $this->host->addWalkIn($r->user(), $r->validate(['name' => ['required', 'string', 'max:80'], 'phone' => ['nullable', 'string', 'max:30'], 'party_size' => ['required', 'integer', 'min:1', 'max:100'],
            'quoted_minutes' => ['nullable', 'integer', 'min:0', 'max:600'], 'notes' => ['nullable', 'string', 'max:250']]));

        return response()->json($this->host->board(), 201);
    }

    public function seatWalkIn(Request $r, WaitlistEntry $entry): JsonResponse
    {
        $in = $r->validate(['table_ids' => ['required', 'array', 'min:1', 'max:12'], 'table_ids.*' => ['integer']]);
        $w = $this->host->seatWalkIn($r->user(), $entry, $in['table_ids']);

        return response()->json($this->host->board() + ['order_id' => $w->order_id]);
    }

    public function dropWalkIn(Request $r, WaitlistEntry $entry): JsonResponse
    {
        $in = $r->validate(['reason' => ['nullable', 'string', 'max:120']]);
        $this->host->dropWalkIn($r->user(), $entry, $in['reason'] ?? null);

        return response()->json($this->host->board());
    }

    /** A seated party moves to another table (they changed their mind). */
    public function move(Request $r, \App\Models\Order $order): JsonResponse
    {
        $in = $r->validate(['table_ids' => ['required', 'array', 'min:1', 'max:12'], 'table_ids.*' => ['integer']]);
        $this->host->moveSeated($r->user(), $order, $in['table_ids']);

        return response()->json($this->host->board());
    }
}
