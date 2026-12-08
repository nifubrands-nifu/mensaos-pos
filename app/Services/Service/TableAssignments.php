<?php

namespace App\Services\Service;

use App\Exceptions\ApiException;
use App\Models\RestaurantTable;
use App\Models\Section;
use App\Models\Staff;
use App\Services\AuditLogger;
use App\Services\Orders\ServiceRules;
use Illuminate\Support\Facades\DB;

/**
 * Optional: a manager or supervisor gives each waiter some tables or whole sections. With the Back Office switch "Assign tables to waiters" on,
 * a waiter sees (and can open) only those; whoever holds TABLE_ASSIGN (managers, supervisors) sees every table.
 */
class TableAssignments
{
    public static function enabled(): bool
    {
        return ServiceRules::get()['assign_tables'];
    }

    /** Anyone who may assign, and managers, always see all tables. */
    public static function seesAll(Staff $s): bool
    {
        return $s->isManager() || $s->hasPermission('TABLE_ASSIGN');
    }

    /** @return list<int>|null table ids this person may use; null = no restriction */
    public static function allowedTableIds(Staff $s): ?array
    {
        if (! self::enabled() || self::seesAll($s)) {
            return null;
        }
        $rows = DB::table('table_assignments')->where('staff_id', $s->id)->get();
        $ids = $rows->pluck('table_id')->filter()->map(fn ($i) => (int) $i)->all();
        $sections = $rows->pluck('section_id')->filter()->all();
        if ($sections) {
            $ids = array_merge($ids, RestaurantTable::whereIn('section_id', $sections)->pluck('id')->map(fn ($i) => (int) $i)->all());
        }

        return array_values(array_unique($ids));
    }

    /** Throws when a waiter tries to open a table that is not theirs. */
    public static function assertMay(Staff $s, array $tableIds): void
    {
        $allowed = self::allowedTableIds($s);
        if ($allowed !== null && array_diff(array_map('intval', $tableIds), $allowed)) {
            throw new ApiException('That table is not one of yours. Ask a manager to assign it.', 'TABLE_NOT_ASSIGNED', 403);
        }
    }

    /** What the assignment screen shows. */
    public function board(): array
    {
        $rows = DB::table('table_assignments')->get()->groupBy('staff_id');
        $tablesBySection = RestaurantTable::orderBy('label')->get()->groupBy('section_id');
        $sections = Section::orderBy('sort_order')->get()->map(fn (Section $s) => ['id' => $s->id, 'name' => $s->name,
            'tables' => ($tablesBySection[$s->id] ?? collect())->map(fn ($t) => ['id' => $t->id, 'label' => $t->label])->values()])->values();
        $waiters = Staff::where('is_active', true)->where('role', '!=', 'manager')->orderBy('name')->get()->reject(fn (Staff $s) => $s->hasPermission('TABLE_ASSIGN'))->map(fn (Staff $s) => [
            'id' => $s->id, 'name' => $s->name,
            'section_ids' => ($rows[$s->id] ?? collect())->pluck('section_id')->filter()->map(fn ($i) => (int) $i)->values(),
            'table_ids' => ($rows[$s->id] ?? collect())->pluck('table_id')->filter()->map(fn ($i) => (int) $i)->values(),
        ])->values();

        return ['ok' => true, 'enabled' => self::enabled(), 'sections' => $sections, 'waiters' => $waiters];
    }

    /** Replaces one waiter's tables and sections. @param list<int> $sectionIds @param list<int> $tableIds */
    public function set(Staff $by, Staff $waiter, array $sectionIds, array $tableIds): void
    {
        $sectionIds = Section::whereIn('id', array_map('intval', $sectionIds))->pluck('id')->all();
        $tableIds = RestaurantTable::whereIn('id', array_map('intval', $tableIds))->whereNotIn('section_id', $sectionIds)->pluck('id')->all();   // a table inside a given section needs no row of its own
        DB::transaction(function () use ($by, $waiter, $sectionIds, $tableIds) {
            DB::table('table_assignments')->where('staff_id', $waiter->id)->delete();
            $now = now();
            foreach ($sectionIds as $id) {
                DB::table('table_assignments')->insert(['staff_id' => $waiter->id, 'section_id' => $id, 'assigned_by_staff_id' => $by->id, 'created_at' => $now, 'updated_at' => $now]);
            }
            foreach ($tableIds as $id) {
                DB::table('table_assignments')->insert(['staff_id' => $waiter->id, 'table_id' => $id, 'assigned_by_staff_id' => $by->id, 'created_at' => $now, 'updated_at' => $now]);
            }
            AuditLogger::log(\App\Support\AuditEvents::TABLE_ASSIGNMENT_CHANGED, null, ['waiter_id' => $waiter->id, 'sections' => $sectionIds, 'tables' => $tableIds], null, $by->id, ['entity_type' => 'staff', 'entity_id' => $waiter->id]);
        });
    }
}
