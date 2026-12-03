<?php

namespace Database\Seeders;

use App\Services\Catalog\CatalogImporter;
use Illuminate\Database\Seeder;

class CatalogSeeder extends Seeder
{
    public function run(CatalogImporter $importer): void
    {
        $data = json_decode((string) file_get_contents(database_path('catalog/menu.json')), true);
        $importer->import($data);
    }
}
