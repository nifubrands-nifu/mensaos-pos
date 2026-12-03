<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Staff;
use App\Services\Attendance\AttendanceService;
use App\Services\Kds\Batches;
use App\Services\Kds\KdsCodes;
use App\Services\Kds\KdsSettings;
use App\Services\Kds\KdsTickets;
use App\Services\Kds\Load;
use App\Services\Kds\Standards;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * KDS transactions without a sign-in: the screen is open to watch, every change carries the person's own code.
 * Anyone holding a KDS code (a manager gave it to them) can start the kitchen shift, take a ticket, mark it ready and produce a batch; a person with
 * only a POS PIN still needs KITCHEN_COOK. The head chef also uses and writes off batches, logs temperatures and sees the reports.
 * Everything else needs a named right: KDS_INVENTORY (use or write off a batch, temperatures), KDS_MANAGE (standards, settings, prep items, codes).
 * Taking, ready and producing also need the kitchen shift to be started (see Shifts).
 */
class KdsController extends Controller
{
    public function __construct(private readonly KdsCodes $codes, private readonly AttendanceService $attendance, private readonly \App\Services\Kds\Shifts $shifts) {}

    /** @param bool $pinOk a person with the right may prove themselves with their POS PIN instead of a KDS code (a manager's first assignments) */
    private function who(Request $r, string $perm, bool $pinOk = false): Staff
    {
        if (! config('pos.kitchen.open_station', true)) {
            throw new ApiException('The open kitchen screen is switched off.', 'STATION_CLOSED', 403);
        }
        $screen = $r->ip().'|'.(string) $r->header('X-Screen', '');
        try {
            $staff = $this->codes->identify((string) $r->input('code', ''), $r->filled('staff_id') ? (int) $r->input('staff_id') : null, $screen);
        } catch (ApiException $e) {
            $staff = $pinOk && $e->errorCode === 'CODE_INVALID' ? app(\App\Services\PinIdentifier::class)->identify(trim((string) $r->input('code', ''))) : null;
            if (! $staff || ! $staff->hasPermission($perm)) {
                throw $e;
            }
        }
        if (! $staff->attendance_exempt && ! $this->attendance->activeSession($staff->id)) {
            throw new ApiException('Clock in first, then use the kitchen screen.', 'ATTENDANCE_REQUIRED', 403);
        }
        $role = $this->codes->role($staff->id);
        $allowed = match ($perm) {
            'KITCHEN_COOK' => $role !== null || $staff->hasPermission($perm),                       // a KDS code is the authority to cook
            'KDS_INVENTORY' => $role === 'head' || $staff->hasPermission($perm),
            'SHELF_COOK' => $role !== null || $staff->hasPermission($perm),                          // a KDS code may register what was cooked, like producing a batch
            'SHELF_WRITEOFF' => $role === 'head' || $staff->hasPermission($perm),
            default => $staff->hasPermission($perm),
        };
        if (! $allowed) {
            throw new ApiException('You do not have the right for this ('.$perm.').', 'NOT_ALLOWED', 403);
        }

        return $staff;
    }

    private function ok(array $data = [], ?Staff $by = null): JsonResponse
    {
        return response()->json(['ok' => true] + $data + ($by ? ['by' => $by->name] : []));
    }

    public function state(): JsonResponse
    {
        return $this->ok(['settings' => KdsSettings::get(), 'load' => app(Load::class)->tick(), 'server_time' => now()->toIso8601String()]);
    }

    /** Checks a code for a named right without changing anything (the standalone KDS opens its reports and settings with this). */
    public function verify(Request $r): JsonResponse
    {
        $by = $this->who($r, (string) $r->input('perm', 'KITCHEN_COOK'));

        return $this->ok(['staff_id' => $by->id, 'perm' => (string) $r->input('perm', 'KITCHEN_COOK')], $by);
    }

    public function prepare(Request $r, int $job, KdsTickets $t): JsonResponse
    {
        $by = $this->who($r, 'KITCHEN_COOK');
        $this->shifts->requireOpen();

        return $this->ok($t->prepare($by, $job), $by);
    }

    public function ready(Request $r, int $job, KdsTickets $t): JsonResponse
    {
        $by = $this->who($r, 'KITCHEN_COOK');
        $this->shifts->requireOpen();

        return $this->ok($t->ready($by, $job, $r->filled('reason_code') ? (string) $r->input('reason_code') : null), $by);
    }

    public function produceBatch(Request $r, Batches $b): JsonResponse
    {
        $by = $this->who($r, 'KITCHEN_COOK');
        $this->shifts->requireOpen();
        $v = $r->validate(['prep_item_id' => ['required', 'integer'], 'qty' => ['required', 'numeric'], 'note' => ['nullable', 'string', 'max:200']]);

        return $this->ok($b->produce($by, (int) $v['prep_item_id'], (float) $v['qty'], $v['note'] ?? null), $by);
    }

    public function takeBatch(Request $r, int $batch, Batches $b): JsonResponse
    {
        $by = $this->who($r, 'KDS_INVENTORY');
        $this->shifts->requireOpen();
        $v = $r->validate(['qty' => ['required', 'numeric'], 'type' => ['required', 'in:used,wasted'], 'reason' => ['nullable', 'string', 'max:60']]);
        $b->take($by, $batch, (float) $v['qty'], $v['type'], $v['reason'] ?? null);

        return $this->ok([], $by);
    }

    public function temperature(Request $r, int $storage, Batches $b): JsonResponse
    {
        $by = $this->who($r, 'KDS_INVENTORY');
        $v = $r->validate(['temp_c' => ['required', 'numeric', 'between:-60,120']]);

        return $this->ok($b->logTemperature($by, $storage, (float) $v['temp_c']), $by);
    }

    public function settings(Request $r): JsonResponse
    {
        $by = $this->who($r, 'KDS_MANAGE', true);
        $new = KdsSettings::put((array) $r->input('settings', []));
        DB::table('kds_events')->insert(['type' => 'settings.changed', 'staff_id' => $by->id, 'payload' => json_encode(array_keys((array) $r->input('settings', []))), 'created_at' => now()]);

        return $this->ok(['settings' => $new], $by);
    }

    public function standard(Request $r, Standards $s): JsonResponse
    {
        $by = $this->who($r, 'KDS_MANAGE', true);
        $v = $r->validate(['entity' => ['required', 'in:kitchen,group,item'], 'entity_id' => ['nullable', 'integer'], 'value_sec' => ['nullable', 'integer', 'between:30,14400']]);
        $s->set($v['entity'], (int) ($v['entity_id'] ?? 0), isset($v['value_sec']) ? (int) $v['value_sec'] : null, $by->id);

        return $this->ok([], $by);
    }

    public function group(Request $r): JsonResponse
    {
        $by = $this->who($r, 'KDS_MANAGE');
        $v = $r->validate(['id' => ['nullable', 'integer'], 'name' => ['required', 'string', 'max:80'], 'sdpt_sec' => ['nullable', 'integer', 'between:30,14400'], 'item_ids' => ['nullable', 'array']]);
        $id = ! empty($v['id']) ? (int) $v['id'] : DB::table('kds_dish_groups')->insertGetId(['name' => $v['name'], 'sdpt_sec' => $v['sdpt_sec'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
        ! empty($v['id']) && DB::table('kds_dish_groups')->where('id', $id)->update(['name' => $v['name'], 'sdpt_sec' => $v['sdpt_sec'] ?? null, 'updated_at' => now()]);
        if (isset($v['item_ids'])) {
            DB::table('items')->whereIn('id', array_map('intval', $v['item_ids']))->update(['kds_group_id' => $id]);
        }

        return $this->ok(['id' => $id], $by);
    }

    public function prepItem(Request $r): JsonResponse
    {
        $by = $this->who($r, 'KDS_MANAGE');
        $v = $r->validate(['id' => ['nullable', 'integer'], 'name' => ['required', 'string', 'max:100'], 'unit' => ['nullable', 'string', 'max:12'], 'batch_qty' => ['nullable', 'numeric', 'min:0.001'],
            'shelf_life_min' => ['required', 'integer', 'between:5,525600'], 'storage_id' => ['nullable', 'integer'], 'inputs' => ['nullable', 'array'], 'steps' => ['nullable', 'array'], 'is_active' => ['nullable', 'boolean']]);
        $row = ['name' => $v['name'], 'unit' => $v['unit'] ?? 'kg', 'batch_qty' => $v['batch_qty'] ?? 1, 'shelf_life_sec' => $v['shelf_life_min'] * 60, 'storage_id' => $v['storage_id'] ?? null,
            'inputs' => json_encode($v['inputs'] ?? []), 'steps' => json_encode($v['steps'] ?? []), 'is_active' => $v['is_active'] ?? true, 'updated_at' => now()];
        if (! empty($v['id'])) {
            DB::table('kds_prep_items')->where('id', $v['id'])->update($row);
            $id = (int) $v['id'];
        } else {
            $id = DB::table('kds_prep_items')->insertGetId($row + ['created_at' => now()]);
        }

        return $this->ok(['id' => $id], $by);
    }

    /** A person sets their own KDS code, proving who they are with their POS PIN. */
    public function setOwnCode(Request $r, \App\Services\PinIdentifier $pins): JsonResponse
    {
        $v = $r->validate(['pin' => ['required', 'string'], 'new_code' => ['required', 'string']]);
        $who = $pins->identify(trim($v['pin'])) ?? throw new ApiException('That PIN is not right.', 'CODE_INVALID', 401);
        if (! $this->codes->isKitchen($who) && ! $who->hasPermission('KDS_MANAGE')) {
            throw new ApiException('KDS codes are for the kitchen team. Ask a manager to put you in the Kitchen department in the Back Office.', 'NOT_KITCHEN', 403);
        }
        $this->codes->set($who, $v['new_code']);

        return $this->ok([], $who);
    }

    /** A manager picks someone from the kitchen team the Back Office sent, gives them a code and says whether they are the head chef. */
    public function assignCode(Request $r): JsonResponse
    {
        $by = $this->who($r, 'KDS_MANAGE', true);
        $v = $r->validate(['target_id' => ['required', 'integer'], 'new_code' => ['required', 'string'], 'role' => ['nullable', 'in:chef,head']]);
        $target = Staff::where('is_active', true)->find((int) $v['target_id']) ?? throw new ApiException('That person was not found.', 'NOT_FOUND', 404);
        $this->codes->assign($target, trim($v['new_code']), $v['role'] ?? 'chef', $by->id);
        DB::table('kds_events')->insert(['type' => 'code.assigned', 'staff_id' => $by->id, 'payload' => json_encode(['target' => $target->id, 'role' => $v['role'] ?? 'chef']), 'created_at' => now()]);

        return $this->ok(['target' => $target->name], $by);
    }

    /** Head chef or chef: changes the role of someone who already has a code. */
    public function setRole(Request $r, int $staff): JsonResponse
    {
        $by = $this->who($r, 'KDS_MANAGE', true);
        $v = $r->validate(['role' => ['required', 'in:chef,head']]);
        // Head chef and chef are rights the Back Office gives (Head Chef / Chef role templates): the right wins, so changing it here would change nothing.
        $target = \App\Models\Staff::find($staff);
        if ($target && \App\Services\Kds\KdsCodes::roleFromRights($target) !== null && \App\Services\Kds\KdsCodes::roleFromRights($target) !== $v['role']) {
            throw new ApiException('This person is '.(\App\Services\Kds\KdsCodes::roleFromRights($target) === 'head' ? 'a head chef' : 'a chef').' by their Back Office rights. Change their POS role template in the Back Office.', 'ROLE_FROM_BACK_OFFICE', 422);
        }
        DB::table('kds_codes')->where('staff_id', $staff)->update(['role' => $v['role'], 'assigned_by' => $by->id, 'updated_at' => now()]) ?: throw new ApiException('That person has no KDS code yet.', 'NOT_FOUND', 404);
        DB::table('kds_events')->insert(['type' => 'code.role', 'staff_id' => $by->id, 'payload' => json_encode(['target' => $staff, 'role' => $v['role']]), 'created_at' => now()]);

        return $this->ok([], $by);
    }

    public function shiftStart(Request $r): JsonResponse
    {
        $by = $this->who($r, 'KITCHEN_COOK');
        $this->shifts->start($by, (string) $r->header('X-Screen', '') ?: null);

        return $this->ok(['shift' => $this->shifts->summary()], $by);
    }

    public function shiftEnd(Request $r): JsonResponse
    {
        $by = $this->who($r, 'KITCHEN_COOK');
        $this->shifts->end($by, $by->hasPermission('KDS_MANAGE'));

        return $this->ok(['shift' => $this->shifts->summary()], $by);
    }

    public function resetCode(Request $r, int $staff): JsonResponse
    {
        $by = $this->who($r, 'KDS_MANAGE', true);
        $this->codes->reset($staff);
        DB::table('kds_events')->insert(['type' => 'code.reset', 'staff_id' => $by->id, 'payload' => json_encode(['target' => $staff]), 'created_at' => now()]);

        return $this->ok([], $by);
    }

    // ---- storage (shelf-life) control: the screen is in the KDS, the dishes and rules come from the Back Office ----

    public function shelfCook(Request $r, \App\Services\Shelf\ShelfLife $sl): JsonResponse
    {
        $by = $this->who($r, 'SHELF_COOK', true);
        $v = $r->validate(['item_id' => ['required', 'integer'], 'qty' => ['required', 'numeric']]);

        return $this->ok($sl->cook($by, (int) $v['item_id'], (float) $v['qty']), $by);
    }

    public function shelfWriteoff(Request $r, \App\Services\Shelf\ShelfLife $sl): JsonResponse
    {
        $by = $this->who($r, 'SHELF_WRITEOFF', true);
        if ($r->boolean('all')) {
            return $this->ok(['dishes' => $sl->writeOffAll($by, $r->input('reason'))], $by);
        }
        $v = $r->validate(['item_id' => ['required', 'integer'], 'qty' => ['required', 'numeric'], 'reason' => ['nullable', 'string', 'max:80']]);

        return $this->ok($sl->writeOff($by, (int) $v['item_id'], (float) $v['qty'], $v['reason'] ?? null), $by);
    }

    public function shelfEdit(Request $r, \App\Services\Shelf\ShelfLife $sl): JsonResponse
    {
        $v = $r->validate(['event_id' => ['required', 'integer'], 'qty' => ['required', 'numeric']]);
        $type = DB::table('shelf_events')->where('id', (int) $v['event_id'])->value('type');
        $by = $this->who($r, $type === 'cook' ? 'SHELF_COOK' : 'SHELF_WRITEOFF', true);
        $sl->edit($by, (int) $v['event_id'], (float) $v['qty']);

        return $this->ok([], $by);
    }

    public function shelfReport(Request $r, \App\Services\Shelf\ShelfLife $sl): JsonResponse
    {
        $by = $this->who($r, 'SHELF_REPORT', true);

        return response()->json($sl->report($by, (string) $r->input('from', now()->toDateString()), (string) $r->input('to', now()->toDateString())));
    }
}
