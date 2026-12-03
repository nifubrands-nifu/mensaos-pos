<?php

namespace Database\Seeders;

use App\Models\RestaurantTable;
use App\Models\Section;
use Illuminate\Database\Seeder;

/** Sections + tables mirroring the Dine-in floor plan demo layout. */
class FloorPlanSeeder extends Seeder
{
    public function run(): void
    {
        if (Section::query()->exists()) {
            return;
        }

        $sq = fn ($label, $x, $y, $seats = 2) => ['label' => $label, 'shape' => 'square', 'pos_x' => $x, 'pos_y' => $y, 'seats' => $seats];
        $ci = fn ($label, $x, $y, $seats = 4) => ['label' => $label, 'shape' => 'circle', 'pos_x' => $x, 'pos_y' => $y, 'seats' => $seats];

        $layout = [
            'Bar' => [1, [
                $sq('1', 12, 16), $sq('2', 24, 16), $sq('3', 36, 16), $sq('4', 48, 16, 4), $sq('5', 60, 16),
                $sq('6', 54, 82), $sq('7', 72, 16, 4), $sq('8', 45, 82), $sq('9', 36, 82), $sq('10', 27, 82),
                $ci('11', 28, 52), $ci('12', 52, 52), $ci('13', 76, 50, 2), $sq('14', 84, 16),
            ]],
            'Terrace' => [2, [
                $sq('21', 20, 25), $sq('22', 40, 25), $sq('23', 60, 25), $sq('24', 80, 25),
                $ci('25', 30, 65), $ci('26', 60, 65),
            ]],
            'Main Restaurant' => [3, [
                $sq('31', 14, 20), $sq('32', 30, 20), $sq('33', 46, 20), $sq('34', 62, 20, 4), $sq('35', 78, 20),
                $ci('36', 22, 55, 6), $ci('37', 48, 55), $ci('38', 74, 55), $sq('39', 35, 85), $sq('40', 55, 85),
            ]],
        ];

        foreach ($layout as $name => [$sort, $tables]) {
            $section = Section::create(['name' => $name, 'sort_order' => $sort]);
            foreach ($tables as $table) {
                RestaurantTable::create($table + ['section_id' => $section->id]);
            }
        }
    }
}
