<?php

namespace App\Plugins;

use App\Models\Payment;
use App\Plugins\Contracts\PaymentProvider;
use App\Plugins\Payments\PaymentRequest;
use App\Plugins\Payments\PaymentResult;
use App\Plugins\Payments\WebhookEvent;
use Illuminate\Http\Request;

/** Convenience base for plugins: holds the saved settings and gives sensible defaults. */
abstract class AbstractPaymentProvider implements PaymentProvider
{
    use PluginHelpers;

    /** @param array<string, mixed> $config the plugin's saved settings (secrets already decrypted) */
    public function __construct(protected array $config, protected string $pluginId) {}

    public function webhook(Request $request): ?WebhookEvent
    {
        return null;
    }

    public function action(string $id, array $input = []): array
    {
        return ['ok' => false, 'message' => 'This plugin has no action called '.$id.'.'];
    }

    abstract public function tender(): array;

    abstract public function charge(PaymentRequest $request): PaymentResult;

    abstract public function status(Payment $payment): PaymentResult;

    abstract public function test(): array;
}
