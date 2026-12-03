<?php

namespace App\Console\Commands;

use App\Models\Catalog\Category;
use App\Models\Catalog\CategoryItem;
use App\Models\Catalog\Item;
use App\Models\Catalog\PriceList;
use App\Models\Catalog\ModifierGroup;
use App\Models\Catalog\SizeScale;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Writes this POS's menu as one file the Back Office can import (Catalog > Import from POS). Read only: nothing here changes. */
class SyncExportCatalog extends Command
{
    protected $signature = 'sync:export-catalog {--file= : write to this file instead of the screen}';

    protected $description = 'Export size scales, modifier groups, price lists, categories, items and prices for import into the Back Office';

    public function handle(): int
    {
        $out = app(\App\Services\Catalog\CatalogExporter::class)->export();
        $items = $out['items'];
        $json = json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($file = $this->option('file')) {
            file_put_contents($file, $json);
            $this->info("Wrote $file: ".count($out['categories']).' categories, '.count($items).' items, '.count($out['price_lists']).' price lists, '.count($out['size_scales']).' size scales, '.count($out['modifier_groups']).' modifier groups.');
        } else {
            $this->line($json);
        }

        return self::SUCCESS;
    }
}
