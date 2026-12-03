<?php

namespace App\Plugins;

use App\Plugins\Contracts\LoyaltyProvider;

abstract class AbstractLoyaltyProvider implements LoyaltyProvider
{
    use PluginHelpers;

    /** @param array<string, mixed> $config */
    public function __construct(protected array $config, protected string $pluginId) {}

    public function giftCard(string $number, ?string $pin): array
    {
        throw new \App\Exceptions\ApiException('This loyalty plugin cannot look up gift cards.', 'LOYALTY_NO_GIFTCARD', 422);
    }

    public function action(string $id, array $input = []): array
    {
        return ['ok' => false, 'message' => 'This plugin has no action called '.$id.'.'];
    }
}
