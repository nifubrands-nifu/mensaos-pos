<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\BarcodeJob;
use App\Models\Catalog\Item;
use App\Services\AuditLogger;
use App\Support\AuditEvents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Item barcodes: set, look up, and request label printing. A label job stays "pending" until a person confirms the labels
 * actually came out (or marks them failed); the POS never claims a print it cannot see. The label itself is drawn by the
 * page (Code 128) so any browser printer works.
 */
class BarcodeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $items = Item::query()->where('is_active', true)->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('name', 'like', "%$q%")->orWhere('sku', 'like', "%$q%")->orWhere('barcode', 'like', "%$q%")))
            ->orderBy('name')->limit(100)->get(['id', 'sku', 'name', 'barcode']);

        return response()->json(['ok' => true, 'items' => $items, 'jobs' => BarcodeJob::orderByDesc('id')->limit(15)->get()
            ->map(fn ($j) => $j->only(['id', 'label_name', 'barcode', 'qty', 'status']) + ['at' => $j->created_at?->toIso8601String()])->values()]);
    }

    /** Scanner lookup: a scanned code returns the item to add. */
    public function lookup(string $code): JsonResponse
    {
        $item = Item::where('is_active', true)->where(fn ($q) => $q->where('barcode', $code)->orWhere('sku', $code))->first(['id', 'sku', 'name']) ?? throw new ApiException('No item has that barcode or code.', 'NOT_FOUND', 404);

        return response()->json(['ok' => true, 'item' => $item]);
    }

    public function set(Request $request, Item $item): JsonResponse
    {
        $in = $request->validate(['barcode' => ['nullable', 'string', 'max:40']]);
        $code = trim((string) ($in['barcode'] ?? ''));
        if ($code !== '') {
            if (! preg_match('/^[A-Za-z0-9\-. ]{4,40}$/', $code)) {
                throw new ApiException('A barcode is 4 to 40 letters, digits, dashes, dots or spaces.', 'BAD_VALUE', 422);
            }
            if (preg_match('/^\d{13}$/', $code) && ! self::ean13Valid($code)) {
                throw new ApiException('That looks like an EAN-13 but its check digit is wrong. Re-scan or retype it.', 'BAD_CHECKSUM', 422);
            }
            if (Item::where('barcode', $code)->where('id', '!=', $item->id)->exists()) {
                throw new ApiException('Another item already uses that barcode.', 'BARCODE_TAKEN', 409);
            }
        }
        $before = $item->barcode;
        $item->forceFill(['barcode' => $code === '' ? null : $code])->save();
        AuditLogger::log(AuditEvents::BARCODE_SET, null, ['item' => $item->name], null, $request->user()->id, ['entity_type' => 'item', 'entity_id' => $item->id, 'before' => ['barcode' => $before], 'after' => ['barcode' => $item->barcode]]);

        return response()->json(['ok' => true, 'item' => $item->only(['id', 'sku', 'name', 'barcode'])]);
    }

    /** The cashier must type the quantity twice (qty and confirm_qty) so a slip cannot print hundreds of labels. */
    public function print(Request $request): JsonResponse
    {
        $in = $request->validate(['item_id' => ['required', 'integer'], 'qty' => ['required', 'integer', 'min:1', 'max:500'], 'confirm_qty' => ['required', 'integer']]);
        if ((int) $in['qty'] !== (int) $in['confirm_qty']) {
            throw new ApiException('The two quantities do not match. Nothing was queued.', 'QTY_NOT_CONFIRMED', 422);
        }
        $item = Item::findOrFail($in['item_id']);
        if (! $item->barcode) {
            throw new ApiException('Set a barcode on this item first.', 'NO_BARCODE', 422);
        }
        $job = BarcodeJob::create(['item_id' => $item->id, 'barcode' => $item->barcode, 'label_name' => mb_substr($item->name, 0, 120), 'qty' => (int) $in['qty'], 'status' => 'pending', 'staff_id' => $request->user()->id]);
        AuditLogger::log(AuditEvents::BARCODE_LABELS, null, ['item' => $item->name, 'qty' => $job->qty, 'job_id' => $job->id], null, $request->user()->id);

        return response()->json(['ok' => true, 'job' => $job->only(['id', 'label_name', 'barcode', 'qty', 'status'])], 201);
    }

    public function confirm(Request $request, BarcodeJob $job): JsonResponse
    {
        $in = $request->validate(['outcome' => ['required', 'in:confirmed,failed']]);
        if ($job->status !== 'pending') {
            throw new ApiException('That job is already '.$job->status.'.', 'BAD_STATE', 409);
        }
        $job->update(['status' => $in['outcome'], 'confirmed_at' => now()]);

        return response()->json(['ok' => true, 'status' => $job->status]);
    }

    public static function ean13Valid(string $c): bool
    {
        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $sum += (int) $c[$i] * ($i % 2 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10 === (int) $c[12];
    }
}
