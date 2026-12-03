<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Catalog\Item;
use App\Services\Catalog\CatalogPresenter;
use Illuminate\Http\JsonResponse;

/** Read-only catalog. Create and edit live in Back Office (and, until then, `php artisan catalog:import`). */
class CatalogController extends Controller
{
    public function __construct(private readonly CatalogPresenter $catalog) {}

    /** Everything the Order Screen needs in one round trip. */
    public function menu(): JsonResponse
    {
        return response()->json(['ok' => true] + $this->catalog->menu());
    }

    public function categories(): JsonResponse
    {
        return response()->json(['ok' => true, 'tree' => $this->catalog->tree()]);
    }

    public function quickMenus(): JsonResponse
    {
        return response()->json(['ok' => true, 'quick_menus' => $this->catalog->quickMenus()]);
    }

    public function item(Item $item): JsonResponse
    {
        abort_unless($item->is_active, 404);

        return response()->json(['ok' => true, 'item' => $this->catalog->item($item)]);
    }
}
