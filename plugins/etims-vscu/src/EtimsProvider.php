<?php

namespace Plugins\EtimsVscu;

use App\Plugins\AbstractFiscalProvider;

/**
 * Skeleton for KRA eTIMS. The framework (ledger, retries, health, screens) is real; this class is deliberately a
 * stop-gap: the eTIMS request format (item registration, sales transaction with tax classes, receipt signing) must be
 * built from KRA's published specification and tested against their sandbox before it may claim a success.
 * Until then submit() refuses and reports why, so the ledger shows "needs attention" instead of a false "submitted".
 */
class EtimsProvider extends AbstractFiscalProvider
{
    public function submit(array $receipt): array
    {
        if (($receipt['type'] ?? 'sale') === 'credit_note') {
            return ['ok' => false, 'retry' => false, 'message' => 'eTIMS credit notes are not implemented in this plugin yet, so this refund was not reported to KRA. It is queued and needs attention.'];
        }

        return ['ok' => false, 'retry' => false, 'message' => 'eTIMS reporting is not implemented in this plugin yet, so this sale was not reported to KRA.'];
    }

    public function test(): array
    {
        $url = (string) $this->cfg('base_url', '');
        if ($url === '') {
            return ['ok' => false, 'message' => 'Set the eTIMS service address first.'];
        }
        try {
            $this->http()->timeout(8)->get($url);
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => 'The eTIMS service did not answer at that address.'];
        }

        return ['ok' => false, 'message' => 'The address answers, but this plugin cannot yet send receipts to KRA (not implemented).'];
    }
}
