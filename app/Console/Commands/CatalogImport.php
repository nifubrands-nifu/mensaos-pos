<?php

namespace App\Console\Commands;

use App\Services\Catalog\CatalogImporter;
use Illuminate\Console\Command;
use InvalidArgumentException;

class CatalogImport extends Command
{
    protected $signature = 'catalog:import
        {file=database/catalog/menu.json : JSON catalog file, relative to the project root}
        {--prune : Deactivate items and remove categories/quick menus the file no longer lists}
        {--check : Validate the file only, change nothing}';

    protected $description = 'Load categories, items, prices, modifiers and quick menus from a JSON file (stands in for Back Office sync).';

    public function handle(CatalogImporter $importer): int
    {
        $given = (string) $this->argument('file');
        $path = (is_file($given) || str_starts_with($given, '/') || preg_match('~^[A-Za-z]:[\\\\/]~', $given)) ? $given : base_path($given);
        if (! is_file($path)) {
            $this->error("File not found: $path");

            return self::FAILURE;
        }

        $data = json_decode((string) file_get_contents($path), true);
        if (! is_array($data)) {
            $this->error('The file is not valid JSON: '.json_last_error_msg());

            return self::FAILURE;
        }

        try {
            if ($this->option('check')) {
                $errors = $importer->validate($data);
                if ($errors) {
                    $this->error("Catalog file is not valid:\n - ".implode("\n - ", $errors));

                    return self::FAILURE;
                }
                $this->info('Catalog file is valid.');

                return self::SUCCESS;
            }

            $counts = $importer->import($data, (bool) $this->option('prune'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Catalog imported: '.collect($counts)->map(fn ($n, $k) => "$n $k")->implode(', '));

        return self::SUCCESS;
    }
}
