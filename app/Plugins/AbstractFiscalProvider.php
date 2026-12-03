<?php

namespace App\Plugins;

use App\Plugins\Contracts\FiscalProvider;

abstract class AbstractFiscalProvider implements FiscalProvider
{
    use PluginHelpers;

    /** @param array<string, mixed> $config */
    public function __construct(protected array $config, protected string $pluginId) {}

    public function action(string $id, array $input = []): array
    {
        return ['ok' => false, 'message' => 'This plugin has no action called '.$id.'.'];
    }
}
