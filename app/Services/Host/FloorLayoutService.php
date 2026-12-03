<?php

namespace App\Services\Host;

use App\Exceptions\ApiException;
use App\Models\FloorLayout;
use App\Models\Reservation;
use App\Models\RestaurantTable;
use App\Models\Section;
use App\Models\Staff;
use App\Services\AuditLogger;
use App\Support\AuditEvents;
use Illuminate\Support\Facades\DB;

/**
 * Drag-and-drop floor editing and saved layout setups. Positions are percentages of the floor (0 to 100) so every screen size agrees.
 * Moving or reshaping a table never touches orders or bookings; deleting is refused once a table has ever been used.
 */
class FloorLayoutService
{
    /** @return array<string, mixed> */
    public function state(): array
    {
        $byS = RestaurantTable::orderBy('label')->get()->groupBy('section_id');
        $busy = DB::table('order_tables')->whereNotNull('active_key')->pluck('table_id')->map(fn ($i) => (int) $i)->all();

        return [
            'sections' => Section::orderBy('sort_order')->get()->map(fn (Section $s) => [
                'id' => $s->id, 'name' => $s->name, 'external' => $s->external_code !== null,
                'tables' => ($byS[$s->id] ?? collect())->map(fn (RestaurantTable $t) => ['id' => $t->id, 'label' => $t->label, 'shape' => $t->shape, 'x' => (float) $t->pos_x, 'y' => (float) $t->pos_y,
                    'seats' => (int) $t->seats, 'busy' => in_array($t->id, $busy, true)])->values(),
            ])->values(),
            'layouts' => FloorLayout::orderBy('name')->get(['id', 'name', 'is_current'])->map(fn ($l) => ['id' => $l->id, 'name' => $l->name, 'current' => (bool) $l->is_current, 'tables' => DB::table('floor_layout_tables')->where('layout_id', $l->id)->count()])->values(),
        ];
    }

    /**
     * Move, reshape or relabel tables in one go (what a drag session produces). All or nothing.
     *
     * @param  list<array<string, mixed>>  $changes  [{id, x?, y?, shape?, seats?, label?, section_id?}]
     * @return int tables changed
     */
    public function update(Staff $staff, array $changes): int
    {
        if (count($changes) > 300) {
            throw new ApiException('Too many tables in one save.', 'TOO_MANY', 422);
        }

        foreach ($changes as $c) {
            foreach (['label', 'seats', 'shape', 'section_id'] as $k) {
                if (array_key_exists($k, $c) && $c[$k] !== null) {
                    $cur = RestaurantTable::find((int) ($c['id'] ?? 0));
                    $same = $cur && (string) ($k === 'label' ? $cur->label : ($k === 'seats' ? $cur->seats : ($k === 'shape' ? $cur->shape : $cur->section_id))) === (string) $c[$k];
                    $same || throw new ApiException(self::BACK_OFFICE_ONLY, 'MANAGED_BY_BACK_OFFICE', 403);
                }
            }
        }

        return DB::transaction(function () use ($staff, $changes) {
            $n = 0;
            $audit = [];
            foreach ($changes as $c) {
                $t = RestaurantTable::lockForUpdate()->find((int) ($c['id'] ?? 0)) ?? throw new ApiException('A table in this save no longer exists. Reload the floor.', 'NOT_FOUND', 404);
                $patch = [];
                foreach (['x' => 'pos_x', 'y' => 'pos_y'] as $in => $col) {
                    if (array_key_exists($in, $c)) {
                        if (! is_numeric($c[$in]) || $c[$in] < 0 || $c[$in] > 100) {
                            throw new ApiException('A table must stay on the floor (0 to 100).', 'BAD_VALUE', 422);
                        }
                        $patch[$col] = round((float) $c[$in], 2);
                    }
                }
                if (isset($c['shape'])) {
                    in_array($c['shape'], ['square', 'circle'], true) || throw new ApiException('A table is square or round.', 'BAD_VALUE', 422);
                    $patch['shape'] = $c['shape'];
                }
                if (isset($c['seats'])) {
                    (is_numeric($c['seats']) && $c['seats'] >= 1 && $c['seats'] <= 50) || throw new ApiException('Seats must be 1 to 50.', 'BAD_VALUE', 422);
                    $patch['seats'] = (int) $c['seats'];
                }
                if (isset($c['label']) && $c['label'] !== $t->label) {
                    $label = trim((string) $c['label']);
                    ($label !== '' && mb_strlen($label) <= 20) || throw new ApiException('A table name is 1 to 20 characters.', 'BAD_VALUE', 422);
                    RestaurantTable::whereRaw('lower(label) = ?', [mb_strtolower($label)])->where('id', '!=', $t->id)->exists() && throw new ApiException("There is already a table called $label.", 'DUPLICATE', 409);
                    $patch['label'] = $label;
                }
                if (isset($c['section_id']) && (int) $c['section_id'] !== (int) $t->section_id) {
                    Section::whereKey((int) $c['section_id'])->exists() || throw new ApiException('That section does not exist.', 'BAD_VALUE', 422);
                    $patch['section_id'] = (int) $c['section_id'];
                }
                if ($patch) {
                    $audit[$t->id] = ['label' => $t->label, 'before' => $t->only(array_keys($patch)), 'after' => $patch];
                    $t->update($patch);
                    $n++;
                }
            }
            if ($n) {
                AuditLogger::log(AuditEvents::FLOOR_LAYOUT_CHANGED, null, ['change' => 'tables', 'count' => $n, 'tables' => array_slice($audit, 0, 50, true)], null, $staff->id, ['entity_type' => 'floor', 'entity_id' => 0]);
                FloorLayout::where('is_current', true)->update(['is_current' => false]);        // the floor no longer matches a saved setup
            }

            return $n;
        });
    }

    /** A floor (and so every layout setup saved from it) holds at most this many tables. */
    public const MAX_TABLES = 200;

    public const BACK_OFFICE_ONLY = 'Sections and tables are set up in the Back Office. Change them there and this till will pick them up on the next sync.';

    public function addTable(Staff $staff, int $sectionId, string $label, int $seats, string $shape, float $x, float $y): RestaurantTable
    {
        throw new ApiException(self::BACK_OFFICE_ONLY, 'MANAGED_BY_BACK_OFFICE', 403);
        Section::whereKey($sectionId)->exists() || throw new ApiException('That section does not exist.', 'BAD_VALUE', 422);
        RestaurantTable::count() >= self::MAX_TABLES && throw new ApiException('A layout holds at most '.self::MAX_TABLES.' tables. Delete one you no longer use first.', 'LIMIT_REACHED', 422);
        $label = trim($label);
        ($label !== '' && mb_strlen($label) <= 20) || throw new ApiException('A table name is 1 to 20 characters.', 'BAD_VALUE', 422);
        RestaurantTable::whereRaw('lower(label) = ?', [mb_strtolower($label)])->exists() && throw new ApiException("There is already a table called $label.", 'DUPLICATE', 409);
        ($seats >= 1 && $seats <= 50) || throw new ApiException('Seats must be 1 to 50.', 'BAD_VALUE', 422);
        in_array($shape, ['square', 'circle'], true) || throw new ApiException('A table is square or round.', 'BAD_VALUE', 422);
        $t = RestaurantTable::create(['section_id' => $sectionId, 'label' => $label, 'shape' => $shape, 'seats' => $seats, 'pos_x' => max(0, min(100, round($x, 2))), 'pos_y' => max(0, min(100, round($y, 2)))]);
        AuditLogger::log(AuditEvents::FLOOR_LAYOUT_CHANGED, null, ['change' => 'table_added', 'table' => $label], null, $staff->id, ['entity_type' => 'floor', 'entity_id' => $t->id]);
        FloorLayout::where('is_current', true)->update(['is_current' => false]);

        return $t;
    }

    public function deleteTable(Staff $staff, RestaurantTable $t): void
    {
        throw new ApiException(self::BACK_OFFICE_ONLY, 'MANAGED_BY_BACK_OFFICE', 403);
        $used = DB::table('order_tables')->where('table_id', $t->id)->exists() || DB::table('orders')->where('table_id', $t->id)->exists();
        $booked = Reservation::whereIn('status', ['booked', 'requested', 'seated'])->get(['table_ids'])->contains(fn ($r) => in_array($t->id, array_map('intval', $r->table_ids ?? []), true));
        if ($used) {
            throw new ApiException("Table {$t->label} has been used for orders, so it cannot be deleted (its history stays). Move it out of the way or rename it instead.", 'TABLE_HAS_HISTORY', 409);
        }
        if ($booked) {
            throw new ApiException("Table {$t->label} is set aside for a booking. Change the booking first.", 'TABLE_BOOKED', 409);
        }
        $label = $t->label;
        $t->delete();
        AuditLogger::log(AuditEvents::FLOOR_LAYOUT_CHANGED, null, ['change' => 'table_deleted', 'table' => $label], null, $staff->id, ['entity_type' => 'floor', 'entity_id' => 0]);
    }

    public function addSection(Staff $staff, string $name): Section
    {
        throw new ApiException(self::BACK_OFFICE_ONLY, 'MANAGED_BY_BACK_OFFICE', 403);
        $name = trim($name);
        ($name !== '' && mb_strlen($name) <= 100) || throw new ApiException('A section needs a name (up to 100 characters).', 'BAD_VALUE', 422);
        Section::whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists() && throw new ApiException("There is already a section called $name.", 'DUPLICATE', 409);
        $s = Section::create(['name' => $name, 'sort_order' => (int) Section::max('sort_order') + 1]);
        AuditLogger::log(AuditEvents::FLOOR_LAYOUT_CHANGED, null, ['change' => 'section_added', 'section' => $name], null, $staff->id, ['entity_type' => 'floor', 'entity_id' => $s->id]);

        return $s;
    }

    // ------------------------------------------------------------------ layout setups

    /** Remembers where every table is now under a name (an existing name is replaced). */
    public function saveSetup(Staff $staff, string $name): FloorLayout
    {
        $name = trim($name);
        ($name !== '' && mb_strlen($name) <= 60) || throw new ApiException('A layout setup needs a name (up to 60 characters).', 'BAD_VALUE', 422);

        RestaurantTable::count() > self::MAX_TABLES && throw new ApiException('A layout setup holds at most '.self::MAX_TABLES.' tables, and this floor has more. Delete some tables first.', 'LIMIT_REACHED', 422);

        return DB::transaction(function () use ($staff, $name) {
            $l = FloorLayout::firstOrCreate(['name' => $name], ['created_by_staff_id' => $staff->id]);
            DB::table('floor_layout_tables')->where('layout_id', $l->id)->delete();
            foreach (RestaurantTable::all() as $t) {
                DB::table('floor_layout_tables')->insert(['layout_id' => $l->id, 'table_id' => $t->id, 'pos_x' => $t->pos_x, 'pos_y' => $t->pos_y, 'shape' => $t->shape]);
            }
            FloorLayout::where('id', '!=', $l->id)->update(['is_current' => false]);
            $l->update(['is_current' => true]);
            AuditLogger::log(AuditEvents::FLOOR_LAYOUT_CHANGED, null, ['change' => 'setup_saved', 'name' => $name], null, $staff->id, ['entity_type' => 'floor_layout', 'entity_id' => $l->id]);

            return $l;
        });
    }

    /** Puts the tables where the setup says. Tables created after it was saved stay where they are. @return int tables moved */
    public function applySetup(Staff $staff, FloorLayout $l): int
    {
        return DB::transaction(function () use ($staff, $l) {
            $n = 0;
            foreach (DB::table('floor_layout_tables')->where('layout_id', $l->id)->get() as $row) {
                $moved = RestaurantTable::whereKey($row->table_id)->update(['pos_x' => $row->pos_x, 'pos_y' => $row->pos_y, 'shape' => $row->shape]);
                $n += $moved;
            }
            FloorLayout::where('id', '!=', $l->id)->update(['is_current' => false]);
            $l->update(['is_current' => true]);
            AuditLogger::log(AuditEvents::FLOOR_LAYOUT_CHANGED, null, ['change' => 'setup_applied', 'name' => $l->name, 'tables' => $n], null, $staff->id, ['entity_type' => 'floor_layout', 'entity_id' => $l->id]);

            return $n;
        });
    }

    public function deleteSetup(Staff $staff, FloorLayout $l): void
    {
        $name = $l->name;
        $l->delete();
        AuditLogger::log(AuditEvents::FLOOR_LAYOUT_CHANGED, null, ['change' => 'setup_deleted', 'name' => $name], null, $staff->id, ['entity_type' => 'floor_layout', 'entity_id' => 0]);
    }
}
