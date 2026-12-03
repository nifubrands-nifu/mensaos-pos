<?php

namespace Database\Seeders;

use App\Models\Catalog\ItemPrice;
use App\Models\Catalog\PriceList;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\DiscountPreset;
use App\Models\PriceCategory;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;

/**
 * Demo discounts for local development: manual presets, a coupon, a student price category and three guests.
 * The real ones are master data and will be authored in the Back Office (a later phase). Idempotent.
 */
class DiscountSeeder extends Seeder
{
    public function run(): void
    {
        if (! Schema::hasTable('discount_presets')) {
            return;
        }

        foreach ([
            ['code' => 'birthday', 'name' => 'Birthday 10%', 'type' => 'percent', 'value' => 10, 'sign' => -1, 'stackable' => false, 'discretionary' => false, 'position' => 1],
            ['code' => 'staff_meal', 'name' => 'Staff meal 30%', 'type' => 'percent', 'value' => 30, 'sign' => -1, 'stackable' => false, 'discretionary' => false, 'position' => 2],
            ['code' => 'discretion', 'name' => "Waiter's discretion %", 'type' => 'percent', 'value' => null, 'sign' => -1, 'stackable' => false, 'discretionary' => true, 'position' => 3],
            ['code' => 'cash_off', 'name' => 'Cash discount', 'type' => 'fixed_amount', 'value' => null, 'sign' => -1, 'stackable' => true, 'discretionary' => true, 'position' => 4],
            ['code' => 'complexity', 'name' => 'Complexity surcharge', 'type' => 'fixed_amount', 'value' => null, 'sign' => 1, 'stackable' => true, 'discretionary' => false, 'position' => 5],
        ] as $p) {
            DiscountPreset::updateOrCreate(['code' => $p['code']], $p);
        }

        Coupon::updateOrCreate(['number' => '100200'], ['name' => 'Welcome coupon 10%', 'mode' => 'percent', 'value' => 10, 'stackable' => false, 'is_active' => true]);

        // The student price list is inactive on purpose: the schedule must never pick it, only the price category does.
        $default = PriceList::where('is_default', true)->first();
        if ($default) {
            $student = PriceList::updateOrCreate(['code' => 'student'], ['name' => 'Student prices', 'is_default' => false, 'priority' => 0, 'is_active' => false]);
            foreach (ItemPrice::where('price_list_id', $default->id)->get() as $row) {
                ItemPrice::updateOrCreate(
                    ['price_list_id' => $student->id, 'item_id' => $row->item_id, 'size_id' => $row->size_id],
                    ['price' => round((float) $row->price * 0.9, 2)]
                );
            }
            $cat = PriceCategory::updateOrCreate(['code' => 'student'], ['name' => 'Student', 'price_list_id' => $student->id, 'is_active' => true]);
        }

        foreach ([
            ['card_number' => '1000000001', 'name' => 'Rita Regular', 'phone' => '0700000001', 'discount_percent' => 10, 'stackable' => true],
            ['card_number' => '2000000002', 'name' => 'Sam Student', 'phone' => '0700000002', 'price_category_id' => isset($cat) ? $cat->id : null],
            ['card_number' => '3000000003', 'name' => 'Carl Cardonly', 'phone' => '0700000003', 'discount_percent' => 5, 'allow_manual_entry' => false],
        ] as $c) {
            Customer::updateOrCreate(['card_number' => $c['card_number']], $c);
        }
    }
}
