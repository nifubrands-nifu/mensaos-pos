<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Catalog\Item;
use App\Models\Catalog\OutOfStock;
use App\Services\AuditLogger;
use App\Support\AuditEvents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * One list, read by the Order Screen and edited here. Any clocked-in
 * employee may maintain it (kitchen and floor both need to). Every change is audited.
 */
class OutOfStockController extends Controller
{
    public function index(): JsonResponse
    {
        $rows = OutOfStock::with(['item:id,name', 'setBy:id,name'])->orderBy('updated_at')->orderBy('id')->get();

        return response()->json(['ok' => true, 'entries' => $rows->map(fn (OutOfStock $r) => $this->entry($r))->values()]);
    }

    /** Add or update. balance null = fully out of stock. */
    public function put(Request $request, Item $item): JsonResponse
    {
        abort_unless($item->is_active, 404);
        $data = $request->validate(['balance' => ['nullable', 'numeric', 'min:0', 'max:9999999']]);

        $row = DB::transaction(function () use ($item, $data, $request) {
            $existing = OutOfStock::where('item_id', $item->id)->lockForUpdate()->first();
            $before = $existing ? ['balance' => $existing->balance] : null;

            $row = OutOfStock::updateOrCreate(['item_id' => $item->id], [
                'balance' => $data['balance'] ?? null,
                'set_by_staff_id' => $request->user()->id,
            ]);
            $row->touch();

            AuditLogger::log(AuditEvents::OOS_SET, null, ['item' => $item->name], null, null, [
                'entity_type' => 'item', 'entity_id' => $item->id,
                'before' => $before, 'after' => ['balance' => $data['balance'] ?? null],
            ]);

            return $row;
        });

        return response()->json(['ok' => true, 'entry' => $this->entry($row->load(['item:id,name', 'setBy:id,name']))]);
    }

    public function destroy(Item $item): JsonResponse
    {
        DB::transaction(function () use ($item) {
            $row = OutOfStock::where('item_id', $item->id)->first();
            if (! $row) {
                return;
            }
            $before = ['balance' => $row->balance];
            $row->delete();
            AuditLogger::log(AuditEvents::OOS_CLEARED, null, ['item' => $item->name], null, null, [
                'entity_type' => 'item', 'entity_id' => $item->id, 'before' => $before,
            ]);
        });

        return response()->json(['ok' => true]);
    }

    public function clear(): JsonResponse
    {
        DB::transaction(function () {
            $names = OutOfStock::with('item:id,name')->get()->map(fn ($r) => $r->item?->name)->filter()->values()->all();
            if (! $names) {
                return;
            }
            OutOfStock::query()->delete();
            AuditLogger::log(AuditEvents::OOS_CLEARED, null, ['items' => $names], null, null, [
                'entity_type' => 'out_of_stock', 'reason' => 'cleared whole list',
            ]);
        });

        return response()->json(['ok' => true]);
    }

    private function entry(OutOfStock $r): array
    {
        return [
            'item_id' => $r->item_id,
            'name' => $r->item?->name,
            'balance' => $r->balance,
            'set_by' => $r->setBy?->name,
            'updated_at' => $r->updated_at?->toIso8601String(),
        ];
    }
}
