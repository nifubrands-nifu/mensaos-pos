<?php

namespace App\Services\Fiscal;

use App\Models\FiscalReceipt;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plugin;
use App\Models\Refund;
use App\Plugins\PluginManager;
use App\Services\AuditLogger;
use App\Services\Orders\TotalsService;
use App\Support\AuditEvents;
use Illuminate\Support\Facades\DB;

/**
 * Reports completed sales to a tax authority through whichever fiscal plugin is enabled (eTIMS, for Kenya).
 *
 * Every closed sale gets one ledger row when a fiscal plugin is enabled. Submission happens after the sale is
 * committed, so a slow or broken authority can never hold up the till. Failures retry with a growing delay; a
 * rejection (the authority said no) stops retrying and waits for a person. "submitted" is only ever set when the
 * plugin returned ok, so the ledger can be trusted at audit time.
 */
class FiscalService
{
    public function __construct(private readonly PluginManager $plugins, private readonly TotalsService $totals) {}

    public function activePlugin(): ?Plugin
    {
        return Plugin::where('type', 'fiscal')->where('enabled', true)->orderBy('id')->first();
    }

    /** Creates the ledger row for a closed order (once) and tries it after the commit. */
    public function enqueue(Order $order): ?FiscalReceipt
    {
        $plugin = $this->activePlugin();
        if (! $plugin || ($order->online_ref !== null && ! $order->online_etims)) {   // a website order is reported only when its website switched eTIMS on
            return null;
        }
        $row = FiscalReceipt::firstOrCreate(['order_id' => $order->id, 'kind' => 'sale'], ['plugin_id' => $plugin->id, 'status' => 'pending', 'payload' => $this->receipt($order)]);
        DB::afterCommit(fn () => $this->attempt($row->id));

        return $row;
    }

    /**
     * Every refund that went through is reported as a credit note against the original sale (once per refund).
     * A partial refund is reported for the amount refunded; a refund of everything carries the sale's lines.
     */
    public function enqueueCreditNote(Refund $refund): ?FiscalReceipt
    {
        $plugin = $this->activePlugin();
        if (! $plugin || $refund->status !== 'succeeded') {
            return null;
        }
        $order = Order::find($refund->order_id);
        if (! $order) {
            return null;
        }
        $sale = FiscalReceipt::where('order_id', $order->id)->where('kind', 'sale')->first();
        $row = FiscalReceipt::firstOrCreate(['refund_id' => $refund->id], [
            'order_id' => $order->id, 'kind' => 'credit_note', 'plugin_id' => $plugin->id, 'status' => 'pending',
            'original_reference' => $sale?->status === 'submitted' ? $sale->reference : null, 'payload' => $this->creditNote($order, $refund, $sale),
        ]);
        DB::afterCommit(fn () => $this->attempt($row->id));

        return $row;
    }

    /** @return array<string, mixed> */
    public function creditNote(Order $order, Refund $refund, ?FiscalReceipt $sale = null): array
    {
        $sale ??= FiscalReceipt::where('order_id', $order->id)->where('kind', 'sale')->first();
        $base = $this->receipt($order);
        $cents = TotalsService::cents($refund->amount);
        $refunded = (int) round(Refund::where('order_id', $order->id)->where('status', 'succeeded')->sum('amount') * 100);
        $full = $refunded >= TotalsService::cents($base['total']);
        $rate = TotalsService::cents($base['total']) > 0 ? $cents / TotalsService::cents($base['total']) : 0;
        $tax = number_format((float) $base['tax_total'] * ($full && $refunded === $cents ? 1 : $rate), 2, '.', '');

        return [
            'type' => 'credit_note', 'reference' => 'refund-'.$refund->id, 'refund_id' => $refund->id, 'order_id' => $order->id,
            'original_reference' => $sale?->status === 'submitted' ? $sale->reference : null, 'original_order_reference' => 'order-'.$order->id,
            'issued_at' => ($refund->created_at ?? now())->toIso8601String(), 'currency' => $base['currency'], 'total' => number_format($cents / 100, 2, '.', ''),
            'tax_total' => $tax, 'tax_inclusive' => $base['tax_inclusive'], 'reason' => (string) $refund->reason, 'full_refund' => $full,
            'lines' => $full ? $base['lines'] : [['name' => 'Refund', 'qty' => 1.0, 'unit_price' => number_format($cents / 100, 2, '.', ''), 'line_total' => number_format($cents / 100, 2, '.', '')]],
            'payments' => [['method' => $refund->method, 'amount' => number_format($cents / 100, 2, '.', '')]],
        ];
    }

    /** The credit note's authority number, when it has gone through. */
    public function creditNoteReferences(int $orderId, ?array $refundIds = null): array
    {
        return FiscalReceipt::where('order_id', $orderId)->where('kind', 'credit_note')->where('status', 'submitted')
            ->when($refundIds, fn ($q) => $q->whereIn('refund_id', $refundIds))->pluck('reference')->filter()->values()->all();
    }

    /** @return array<string, mixed> */
    public function receipt(Order $order): array
    {
        $order->loadMissing(['items', 'discounts']);
        $t = $this->totals->forOrder($order);
        $lines = [];
        foreach ($order->items as $i) {
            if ($i->is_modifier || $i->is_comment) {
                continue;
            }
            $lines[] = ['name' => $i->name, 'qty' => (float) $i->qty, 'unit_price' => $t['lines'][$i->id]['unit_price'] ?? number_format((float) $i->unit_price, 2, '.', ''), 'line_total' => $t['lines'][$i->id]['line_total'] ?? '0.00'];
        }

        return [
            'reference' => 'order-'.$order->id, 'order_id' => $order->id, 'closed_at' => ($order->closed_at ?? now())->toIso8601String(),
            'currency' => (string) config('pos.currency', 'KES'), 'total' => $t['total'], 'tax_total' => $t['tax'], 'tax_inclusive' => $t['tax_inclusive'],
            'lines' => $lines,
            'payments' => Payment::where('order_id', $order->id)->where('status', Payment::SUCCEEDED)->get()->map(fn ($p) => ['method' => $p->method, 'amount' => number_format((float) $p->amount, 2, '.', '')])->all(),
        ];
    }

    /** Tries one ledger row. Never throws. Returns whether it is now submitted. */
    public function attempt(int $id): bool
    {
        try {
            return $this->run($id);
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    private function run(int $id): bool
    {
        $claimed = FiscalReceipt::where('id', $id)->whereIn('status', ['pending', 'failed'])
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->update(['next_attempt_at' => now()->addSeconds(60)]);
        if ($claimed !== 1) {
            return false;
        }
        $row = FiscalReceipt::find($id);
        $plugin = $this->activePlugin();
        if (! $plugin) {
            $row->update(['next_attempt_at' => null, 'last_error' => 'No fiscal plugin is enabled.']);   // waits; not an attempt

            return false;
        }
        $payload = (array) $row->payload;
        if ($row->kind === 'credit_note' && empty($payload['original_reference'])) {   // the sale may have been accepted since the credit note was queued
            $ref = FiscalReceipt::where('order_id', $row->order_id)->where('kind', 'sale')->where('status', 'submitted')->value('reference');
            $ref && ($payload['original_reference'] = $ref) && $row->update(['original_reference' => $ref, 'payload' => $payload]);
        }
        $r = $this->plugins->guard($plugin->id, fn ($p) => $p->submit($payload), fn (string $m) => ['ok' => false, 'message' => $m, 'retry' => true]);
        $attempts = $row->attempts + 1;

        if (! empty($r['ok'])) {
            $row->update(['status' => 'submitted', 'plugin_id' => $plugin->id, 'attempts' => $attempts, 'reference' => $r['reference'] ?? null, 'submitted_at' => now(), 'last_error' => null, 'next_attempt_at' => null]);
            AuditLogger::log(AuditEvents::FISCAL_SUBMITTED, $row->order_id, ['plugin' => $plugin->id, 'reference' => $row->reference], null, null, ['entity_type' => 'fiscal_receipt', 'entity_id' => $row->id]);

            return true;
        }

        $retry = (bool) ($r['retry'] ?? true);
        $max = (int) config('pos.fiscal.max_attempts', 8);
        $delays = (array) config('pos.fiscal.backoff_seconds', [60]);
        $stop = ! $retry || $attempts >= $max;
        $row->update([
            'plugin_id' => $plugin->id, 'attempts' => $attempts, 'last_error' => mb_substr((string) ($r['message'] ?? 'Not submitted.'), 0, 250),
            'status' => $stop ? 'rejected' : 'failed', 'next_attempt_at' => $stop ? null : now()->addSeconds($delays[min($attempts - 1, count($delays) - 1)]),
        ]);
        $stop && AuditLogger::log(AuditEvents::FISCAL_FAILED, $row->order_id, ['plugin' => $plugin->id, 'attempts' => $attempts, 'error' => $row->last_error], null, null, ['entity_type' => 'fiscal_receipt', 'entity_id' => $row->id]);

        return false;
    }

    /** Scheduler entry. @return array{tried: int, submitted: int} */
    public function work(int $limit = 50): array
    {
        $ids = FiscalReceipt::whereIn('status', ['pending', 'failed'])->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->orderBy('id')->limit($limit)->pluck('id');
        $ok = 0;
        foreach ($ids as $id) {
            $this->attempt($id) && $ok++;
        }

        return ['tried' => $ids->count(), 'submitted' => $ok];
    }

    /** A person asks for another go (after fixing settings, or for a rejected receipt). @return array{ok: bool, message: string} */
    public function retry(FiscalReceipt $row, ?int $actor = null): array
    {
        if ($row->status === 'submitted') {
            return ['ok' => false, 'message' => 'Already submitted.'];
        }
        $row->update(['status' => 'pending', 'attempts' => 0, 'next_attempt_at' => null, 'last_error' => null]);
        $ok = $this->attempt($row->id);
        $row->refresh();

        return ['ok' => $ok, 'message' => $ok ? 'Submitted.' : ($row->last_error ?: 'Not submitted yet.')];
    }

    /** @return array<string, int> counts by status, for the Tools screen */
    public function summary(): array
    {
        return FiscalReceipt::select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();
    }
}
