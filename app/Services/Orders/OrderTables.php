<?php

namespace App\Services\Orders;

use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\RestaurantTable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Which tables an order occupies. order_tables.active_key is unique, so a table can
 * belong to only one live order whether it is the order's only table or one of a group.
 */
class OrderTables
{
    /** @return list<int> primary table first */
    public static function ids(Order $order): array
    {
        return DB::table('order_tables')->where('order_id', $order->id)->orderByDesc('is_primary')->orderBy('table_id')->pluck('table_id')->map(fn ($i) => (int) $i)->all();
    }

    public static function isFree(int $tableId, ?int $exceptOrderId = null): bool
    {
        return ! DB::table('order_tables')->where('table_id', $tableId)->whereNotNull('active_key')
            ->when($exceptOrderId, fn ($q) => $q->where('order_id', '!=', $exceptOrderId))->exists();
    }

    /**
     * Replaces the order's tables with $tableIds (first is primary). Throws TABLE_TAKEN if any is occupied by another live order.
     *
     * @param  list<int>  $tableIds
     */
    public static function assign(Order $order, array $tableIds): void
    {
        $tableIds = array_values(array_unique(array_map('intval', $tableIds)));
        if (! $tableIds) {
            throw new ApiException('Choose at least one table.', 'BAD_REQUEST', 422);
        }
        if (RestaurantTable::whereIn('id', $tableIds)->count() !== count($tableIds)) {
            throw new ApiException('Table not found.', 'NOT_FOUND', 404);
        }
        foreach ($tableIds as $t) {
            if (! self::isFree($t, $order->id)) {
                throw new ApiException('That table already has an open order.', 'TABLE_TAKEN', 409);
            }
        }

        try {
            DB::table('order_tables')->where('order_id', $order->id)->delete();
            foreach ($tableIds as $i => $t) {
                DB::table('order_tables')->insert(['order_id' => $order->id, 'table_id' => $t, 'is_primary' => $i === 0, 'active_key' => $order->isLive() ? $t : null]);
            }
        } catch (QueryException $e) {
            throw new ApiException('That table already has an open order.', 'TABLE_TAKEN', 409);
        }
        $order->update(['table_id' => $tableIds[0], 'active_table_id' => $order->isLive() ? $tableIds[0] : null]);
    }

    /** Frees every table the order holds (it closed, was merged away, or became a tab). */
    public static function release(Order $order): void
    {
        DB::table('order_tables')->where('order_id', $order->id)->update(['active_key' => null]);
        $order->update(['active_table_id' => null]);
    }
}
