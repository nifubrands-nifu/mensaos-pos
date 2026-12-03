<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BanquetMenu;
use App\Models\Reservation;
use App\Models\ReservationPayment;
use App\Services\Service\DepositService;
use App\Models\Company;
use App\Models\RestaurantTable;
use App\Services\Service\ReservationService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReservationController extends Controller
{
    public function __construct(private readonly ReservationService $svc, private readonly DepositService $deposits) {}

    /** GET api/reservations?date=YYYY-MM-DD (default today) &all=1 includes canceled and completed */
    public function index(Request $request): JsonResponse
    {
        $day = Carbon::parse($request->query('date', 'today'));
        $days = max(1, min(31, (int) $request->query('days', 1)));
        $q = Reservation::whereBetween('starts_at', [$day->copy()->startOfDay(), $day->copy()->addDays($days - 1)->endOfDay()])->orderBy('starts_at');
        if (! $request->boolean('all')) {
            $q->whereNotIn('status', ['canceled', 'completed']);
        }

        return response()->json([
            'ok' => true, 'date' => $day->toDateString(), 'days' => $days,
            'reservations' => $q->get()->map(fn ($r) => $this->svc->present($r))->values(),
            'tables' => RestaurantTable::orderBy('label')->get(['id', 'label'])->map(fn ($t) => ['id' => $t->id, 'label' => $t->label]),
            'companies' => Company::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'methods' => DepositService::METHODS,
        ]);
    }

    /** GET api/reservations/{id}: the booking with its deposit ledger, banquet menu and credit account. */
    public function show(Reservation $reservation): JsonResponse
    {
        return response()->json(['ok' => true, 'reservation' => $this->svc->present($reservation, null, true)]);
    }

    /** GET api/reservations/floor?starts_at=&duration_minutes=&ignore=: the floor plan for the table picker. */
    public function floor(Request $request): JsonResponse
    {
        $in = $request->validate(['starts_at' => ['required', 'date'], 'duration_minutes' => ['nullable', 'integer', 'min:15', 'max:1440'], 'ignore' => ['nullable', 'integer']]);

        return response()->json(['ok' => true] + $this->svc->floor($in['starts_at'], (int) ($in['duration_minutes'] ?? 120), $in['ignore'] ?? null));
    }

    public function deposit(Request $request, Reservation $reservation): JsonResponse
    {
        $in = $request->validate(['amount' => ['required', 'numeric', 'min:0.01'], 'method' => ['required', 'string', 'max:20'], 'reference' => ['nullable', 'string', 'max:100']]);
        $this->deposits->take($request->user(), $reservation, (string) $in['amount'], $in['method'], $in['reference'] ?? null, $request->header('Idempotency-Key'));

        return response()->json(['ok' => true, 'reservation' => $this->svc->present($reservation->refresh(), null, true)], 201);
    }

    public function refundDeposit(Request $request, Reservation $reservation): JsonResponse
    {
        $in = $request->validate(['amount' => ['required', 'numeric', 'min:0.01'], 'method' => ['required', 'in:cash,manual'], 'reason' => ['required', 'string', 'max:250'], 'authorizer_pin' => ['nullable', 'string', 'max:12']]);
        $this->deposits->refund($request->user(), $reservation, (string) $in['amount'], $in['method'], $in['reason'], $in['authorizer_pin'] ?? null, $request->header('Idempotency-Key'));

        return response()->json(['ok' => true, 'reservation' => $this->svc->present($reservation->refresh(), null, true)], 201);
    }

    public function items(Request $request, Reservation $reservation): JsonResponse
    {
        $in = $request->validate(['lines' => ['present', 'array', 'max:200'], 'lines.*.item_id' => ['required', 'integer'], 'lines.*.qty' => ['nullable', 'integer', 'min:1', 'max:5000'],
            'lines.*.note' => ['nullable', 'string', 'max:200'], 'menu_id' => ['nullable', 'integer']]);
        $this->svc->setItems($request->user(), $reservation, $in['lines'], $in['menu_id'] ?? null);

        return response()->json(['ok' => true, 'reservation' => $this->svc->present($reservation->refresh(), null, true)]);
    }

    // ------------------------------------------------------------------ prepared (special) banquet menus

    public function menus(): JsonResponse
    {
        $items = \App\Models\Catalog\Item::whereIn('id', \Illuminate\Support\Facades\DB::table('banquet_menu_items')->pluck('item_id'))->pluck('name', 'id');
        $lines = \Illuminate\Support\Facades\DB::table('banquet_menu_items')->get()->groupBy('menu_id');

        return response()->json(['ok' => true, 'menus' => BanquetMenu::where('is_active', true)->orderBy('name')->get()->map(fn ($m) => [
            'id' => $m->id, 'name' => $m->name, 'notes' => $m->notes,
            'lines' => ($lines[$m->id] ?? collect())->map(fn ($l) => ['item_id' => $l->item_id, 'name' => $items[$l->item_id] ?? '', 'qty' => (int) $l->qty, 'per_guest' => (bool) $l->per_guest])->values(),
        ])->values()]);
    }

    public function saveMenu(Request $request, ?BanquetMenu $menu = null): JsonResponse
    {
        $in = $request->validate(['name' => ['required', 'string', 'max:100'], 'notes' => ['nullable', 'string', 'max:300'], 'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.item_id' => ['required', 'integer', 'exists:items,id'], 'lines.*.qty' => ['nullable', 'integer', 'min:1', 'max:500'], 'lines.*.per_guest' => ['nullable', 'boolean']]);
        $dupe = BanquetMenu::where('name', trim($in['name']))->when($menu, fn ($q) => $q->where('id', '!=', $menu->id))->exists();
        if ($dupe) {
            throw new \App\Exceptions\ApiException('A special menu with that name already exists.', 'NAME_TAKEN', 422);
        }
        \Illuminate\Support\Facades\DB::transaction(function () use (&$menu, $in) {
            $menu = $menu ? tap($menu)->update(['name' => trim($in['name']), 'notes' => $in['notes'] ?? null]) : BanquetMenu::create(['name' => trim($in['name']), 'notes' => $in['notes'] ?? null]);
            \Illuminate\Support\Facades\DB::table('banquet_menu_items')->where('menu_id', $menu->id)->delete();
            foreach ($in['lines'] as $l) {
                \Illuminate\Support\Facades\DB::table('banquet_menu_items')->insert(['menu_id' => $menu->id, 'item_id' => $l['item_id'], 'qty' => $l['qty'] ?? 1, 'per_guest' => (bool) ($l['per_guest'] ?? true)]);
            }
        });

        return response()->json(['ok' => true, 'id' => $menu->id], 201);
    }

    public function deleteMenu(BanquetMenu $menu): JsonResponse
    {
        $menu->update(['is_active' => false]);

        return response()->json(['ok' => true]);
    }

    public function store(Request $request): JsonResponse
    {
        $r = $this->svc->create($request->user(), $this->rules($request));

        return response()->json(['ok' => true, 'reservation' => $this->svc->present($r)], 201);
    }

    public function update(Request $request, Reservation $reservation): JsonResponse
    {
        $r = $this->svc->update($request->user(), $reservation, $this->rules($request, true));

        return response()->json(['ok' => true, 'reservation' => $this->svc->present($r)]);
    }

    public function cancel(Request $request, Reservation $reservation): JsonResponse
    {
        $in = $request->validate(['reason' => ['nullable', 'string', 'max:250']]);
        $r = $this->svc->cancel($request->user(), $reservation, $in['reason'] ?? null);

        return response()->json(['ok' => true, 'reservation' => $this->svc->present($r)]);
    }

    public function restore(Request $request, Reservation $reservation): JsonResponse
    {
        return response()->json(['ok' => true, 'reservation' => $this->svc->present($this->svc->restore($request->user(), $reservation))]);
    }

    public function banquetStart(Request $request, Reservation $reservation): JsonResponse
    {
        return response()->json(['ok' => true, 'reservation' => $this->svc->present($this->svc->banquetStart($request->user(), $reservation, $request->boolean('started', true)))]);
    }

    public function seat(Request $request, Reservation $reservation): JsonResponse
    {
        $r = $this->svc->seat($request->user(), $reservation);

        return response()->json(['ok' => true, 'reservation' => $this->svc->present($r), 'order_id' => $r->order_id]);
    }

    /** @return array<string, mixed> */
    private function rules(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'kind' => ['sometimes', 'in:reservation,banquet'], 'starts_at' => [$req, 'date'], 'duration_minutes' => ['nullable', 'integer', 'min:15', 'max:1440'],
            'table_ids' => ['nullable', 'array', 'max:20'], 'table_ids.*' => ['integer'], 'guests' => ['nullable', 'integer', 'min:1', 'max:500'],
            'customer_name' => [$req, 'string', 'max:120'], 'phone' => ['nullable', 'string', 'max:30'], 'comments' => ['nullable', 'string', 'max:500'],
            'company_id' => ['nullable', 'integer'],
        ]);
    }
}
