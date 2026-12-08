<?php

namespace App\Services\Devices;

use App\Models\Order;
use App\Models\Payment;
use App\Models\PrintJob;
use App\Services\Orders\TotalsService;

/** Turns a print job into ESC/POS bytes. Pure: it reads the job (and the order for receipts) and sends nothing. */
class PrintRenderer
{
    public function __construct(private readonly TotalsService $totals) {}

    public function render(PrintJob $job, int $width, string $profile = 'default'): string
    {
        return $this->build($job, $width, $profile)->bytes();
    }

    /** The same document as plain text: for the virtual printer folder, e-mailed receipts and the template preview. */
    public function text(PrintJob $job, int $width): string
    {
        return $this->build($job, $width, 'simple')->plain();
    }

    private function build(PrintJob $job, int $width, string $profile): EscPos
    {
        return match ($job->kind) {
            'kitchen' => $this->kitchen($this->payload($job), $job, $width, $profile, false, PrintTemplates::get('kitchen')),
            'kitchen_cancel' => $this->kitchen($this->payload($job), $job, $width, $profile, true, PrintTemplates::get('kitchen_cancel')),
            'receipt' => $this->receipt($this->receiptData($job), $width, $profile, PrintTemplates::get('receipt'), false),
            'tax_receipt' => $this->receipt($this->receiptData($job), $width, $profile, PrintTemplates::get('tax_receipt'), true),
            'delivery' => $this->delivery($this->deliveryData($job), $width, $profile, PrintTemplates::get('delivery')),
            'return_receipt' => $this->returnReceipt($this->returnData($job), $width, $profile, PrintTemplates::get('return_receipt')),
            'guest_bill' => $this->guestBill($job, $width, $profile, PrintTemplates::get('guest_bill')),
            'test' => $this->test($job, $width, $profile),
            default => throw new DeviceException("Do not know how to print a '{$job->kind}' job."),
        };
    }

    private function payload(PrintJob $job): array
    {
        return (array) $job->payload;
    }

    /** What a template looks like with made-up data and the settings as they are on screen right now (nothing is saved or printed). */
    public function preview(string $kind, array $settings, int $width = 42): string
    {
        $tpl = PrintTemplates::clean($kind, $settings);
        $e = match ($kind) {
            'receipt' => $this->receipt($this->sampleReceipt(), $width, 'simple', $tpl, false),
            'tax_receipt' => $this->receipt($this->sampleReceipt(), $width, 'simple', $tpl, true),
            'guest_bill' => $this->guestBill(new PrintJob(['kind' => 'guest_bill', 'order_id' => 1042, 'payload' => $this->sampleGuestBill()]), $width, 'simple', $tpl),
            'kitchen' => $this->kitchen($this->sampleKitchen(), new PrintJob(['order_id' => 1042, 'created_at' => now()]), $width, 'simple', false, $tpl),
            'kitchen_cancel' => $this->kitchen($this->sampleKitchen(), new PrintJob(['order_id' => 1042, 'created_at' => now()]), $width, 'simple', true, $tpl),
            'delivery' => $this->delivery($this->sampleDelivery(), $width, 'simple', $tpl),
            'return_receipt' => $this->returnReceipt($this->sampleReturn(), $width, 'simple', $tpl),
            default => throw new DeviceException('Unknown template.'),
        };

        return $e->plain();
    }

    private function kitchen(array $p, PrintJob $job, int $w, string $profile, bool $cancel, array $tpl): EscPos
    {
        $show = $tpl['show'];
        $e = (new EscPos($w, $profile))->template($tpl);
        $title = PrintTemplates::fill($tpl['title'], ['order' => (string) ($job->order_id ?? '')]);
        $e->align('center')->bold(true)->size($tpl['big_title'] ? 2 : 1)->line($title)->size(1)->bold(false);
        foreach ($tpl['header'] as $h) {
            $e->line(PrintTemplates::fill($h, ['order' => (string) ($job->order_id ?? '')]));
        }
        if (! empty($p['top_priority']) && $show['priority']) {
            $e->bold(true)->line('*** TOP PRIORITY ***')->bold(false);
        }
        ! empty($p['place']) && $e->bold(true)->line(mb_strtoupper((string) $p['place']))->bold(false);   // which production place this ticket is for
        $e->align('left')->pair((string) ($p['label'] ?? ''), '#'.($job->order_id ?? ''));
        if (! empty($p['waiter']) && $show['waiter']) {
            $e->line('Waiter: '.$p['waiter']);
        }
        if ($show['time']) {
            $e->line(($job->created_at ?? now())->format('d/m/Y H:i'));
        }
        $e->rule();
        $course = null;
        foreach ((array) ($p['lines'] ?? []) as $l) {
            $c = $l['course_name'] ?? null;
            if ($c && $c !== $course && $show['course']) {
                $course = $c;
                $e->bold(true)->line('== '.$c.' ==')->bold(false);
            }
            if (! empty($l['is_comment'])) {
                $e->wrap('NOTE: '.($l['name'] ?? ''), '  ');

                continue;
            }
            $qty = rtrim(rtrim(number_format((float) ($l['qty'] ?? 1), 3, '.', ''), '0'), '.');
            $name = ($cancel ? 'CANCEL ' : '').$qty.' x '.($l['name'] ?? '').(! empty($l['size']) ? ' ('.$l['size'].')' : '');
            $e->bold(true)->wrap($name)->bold(false);
            if (! empty($l['guest']) && $show['guest']) {
                $e->line('  Guest '.$l['guest']);
            }
            if ($show['modifiers']) {
                foreach ((array) ($l['modifiers'] ?? []) as $m) {
                    $e->wrap('+ '.(is_array($m) ? ($m['name'] ?? '') : $m), '   ');
                }
            }
            if ($show['notes']) {
                foreach ((array) ($l['notes'] ?? []) as $n) {
                    $e->bold(true)->wrap('NOTE: '.$n, '   ')->bold(false);
                }
            }
        }
        $e->rule();
        foreach ($tpl['footer'] as $f) {
            $e->align('center')->line(PrintTemplates::fill($f, []));
        }

        return $e->cut();
    }

    /** @return array<string, mixed> */
    private function receiptData(PrintJob $job): array
    {
        $order = Order::with(['items', 'discounts', 'table:id,label'])->find($job->order_id) ?? throw new DeviceException('The order for this receipt no longer exists.');
        $t = $this->totals->forOrder($order);
        $items = [];
        foreach ($order->items as $i) {
            if ($i->is_modifier || $i->is_comment) {
                continue;
            }
            $items[] = ['qty' => rtrim(rtrim(number_format((float) $i->qty, 3, '.', ''), '0'), '.'), 'name' => $i->name, 'total' => $t['lines'][$i->id]['line_total'] ?? ''];
        }
        $pay = [];
        foreach (Payment::where('order_id', $order->id)->where('status', Payment::SUCCEEDED)->get() as $p) {
            $pay[] = ['label' => (string) ($p->tender_label ?: $p->method), 'amount' => number_format((float) $p->amount, 2, '.', ''), 'change' => (float) $p->change_given > 0 ? number_format((float) $p->change_given, 2, '.', '') : null];
        }
        $fiscal = \App\Models\FiscalReceipt::where('order_id', $order->id)->where('kind', 'sale')->where('status', 'submitted')->value('reference');
        $p = (array) $job->payload;

        return ['order' => (string) $order->id, 'date' => ($order->closed_at ?? now())->format('d/m/Y H:i'), 'place' => $order->table?->label ? 'Table '.$order->table->label : (string) ($order->tab_name ?: ''),
            'waiter' => (string) (\App\Models\Staff::where('id', $order->waiter_id)->value('name') ?? ''), 'customer' => (string) ($p['customer_name'] ?? $order->tab_name ?? ''), 'customer_pin' => (string) ($p['customer_pin'] ?? ''),
            'items' => $items, 't' => $t, 'payments' => $pay, 'fiscal' => $fiscal ? (string) $fiscal : ''];
    }

    /** @return array<string, mixed> */
    private function returnData(PrintJob $job): array
    {
        $order = Order::with(['items', 'discounts', 'table:id,label'])->find($job->order_id) ?? throw new DeviceException('The order for this return receipt no longer exists.');
        $p = (array) $job->payload;
        $ids = array_values(array_filter(array_map('intval', (array) ($p['refund_ids'] ?? []))));
        $refunds = \App\Models\Refund::where('order_id', $order->id)->where('status', 'succeeded')->when($ids, fn ($q) => $q->whereIn('id', $ids))->orderBy('id')->get();
        $t = $this->totals->forOrder($order);
        $items = [];
        foreach ($order->items as $i) {
            if ($i->is_modifier || $i->is_comment) {
                continue;
            }
            $items[] = ['qty' => rtrim(rtrim(number_format((float) $i->qty, 3, '.', ''), '0'), '.'), 'name' => $i->name, 'total' => $t['lines'][$i->id]['line_total'] ?? ''];
        }
        $paid = [];
        $sum = 0;
        foreach ($refunds as $r) {
            $payment = Payment::find($r->payment_id);
            $paid[] = ['label' => (string) ($payment?->tender_label ?: $r->method).($r->manual ? ' (paid back outside the POS)' : ''), 'amount' => number_format((float) $r->amount, 2, '.', '')];
            $sum += TotalsService::cents($r->amount);
        }
        $first = $refunds->first();
        $reason = trim((string) ($p['reason'] ?? ''));
        $comment = trim((string) ($p['comment'] ?? ''));
        if ($reason === '' && $first) {
            $reason = (string) $first->reason;
        }
        $authId = $p['authorized_by_id'] ?? $first?->authorized_by_id ?? $first?->staff_id;
        $credit = app(\App\Services\Fiscal\FiscalService::class)->creditNoteReferences($order->id, $ids ?: null);

        return ['order' => (string) $order->id, 'date' => ($first?->created_at ?? now())->format('d/m/Y H:i'), 'place' => $order->table?->label ? 'Table '.$order->table->label : (string) ($order->tab_name ?: ''),
            'waiter' => (string) (\App\Models\Staff::where('id', $order->waiter_id)->value('name') ?? ''), 'items' => $items, 'payments' => $paid, 'total' => number_format($sum / 100, 2, '.', ','),
            'mode' => (string) ($p['mode'] ?? ''), 'reason' => $reason, 'comment' => $comment, 'authorized' => (string) ($authId ? \App\Models\Staff::where('id', $authId)->value('name') : ''),
            'fiscal' => implode(', ', $credit)];
    }

    private function sampleReturn(): array
    {
        return ['order' => '1042', 'date' => now()->format('d/m/Y H:i'), 'place' => 'Table 7', 'waiter' => 'James', 'mode' => 'delete', 'reason' => 'Guest returned it', 'comment' => 'Wrong dish served',
            'authorized' => 'Kerry', 'items' => [['qty' => '2', 'name' => 'Grilled tilapia', 'total' => '1,800.00'], ['qty' => '1', 'name' => 'Ugali', 'total' => '150.00']],
            'payments' => [['label' => 'Cash', 'amount' => '1,950.00']], 'total' => '1,950.00', 'fiscal' => 'CN-0001-5521'];
    }

    private function returnReceipt(array $d, int $w, string $profile, array $tpl): EscPos
    {
        $show = $tpl['show'];
        $sym = (string) config('pos.currency_symbol', '');
        $vars = ['order' => $d['order'], 'date' => $d['date']];
        $e = (new EscPos($w, $profile))->template($tpl);
        $e->brand()->align('center')->bold(true)->size($tpl['big_title'] ? 2 : 1)->line(PrintTemplates::fill($tpl['title'], $vars))->size(1)->bold(false);
        foreach ($tpl['header'] as $h) {
            ($l = PrintTemplates::fill($h, $vars)) !== '' && $e->line($l);
        }
        ($show['order_no'] ?? false) && $e->line('Order #'.$d['order']);
        ($show['date'] ?? false) && $e->line($d['date']);
        $e->align('left');
        ($show['table'] ?? false) && $d['place'] !== '' && $e->line($d['place']);
        ($show['waiter'] ?? false) && $d['waiter'] !== '' && $e->line('Served by '.$d['waiter']);
        if ($show['items'] ?? false) {
            $e->rule();
            foreach ($d['items'] as $i) {
                $e->pair($i['qty'].' x '.$i['name'], $i['total']);
            }
        }
        $e->rule()->bold(true)->pair('REFUNDED', $sym.$d['total'])->bold(false);
        if ($show['payments'] ?? false) {
            foreach ($d['payments'] as $p) {
                $e->pair($p['label'], $p['amount']);
            }
        }
        if (($show['reason'] ?? false) && ($d['reason'] !== '' || $d['comment'] !== '')) {
            $e->rule();
            $d['reason'] !== '' && $e->wrap('Reason: '.$d['reason']);
            $d['comment'] !== '' && $e->wrap('Comment: '.$d['comment']);
        }
        ($show['authorized'] ?? false) && $d['authorized'] !== '' && $e->line('Authorised by '.$d['authorized']);
        if (($show['fiscal'] ?? false) && $d['fiscal'] !== '') {
            $e->rule()->wrap('Credit note no. '.$d['fiscal']);
        }
        if ($show['sign'] ?? false) {
            $e->feed()->line('Guest signature:')->feed()->line(str_repeat('_', $w));
        }
        $e->align('center')->feed();
        foreach ($tpl['footer'] as $f) {
            ($l = PrintTemplates::fill($f, $vars)) !== '' && $e->wrap($l);
        }

        return $e->cut();
    }

    /** "VAT 16% (incl.)", "Tourism levy 2%". */
    private function taxLabel(array $x): string
    {
        return trim((string) ($x['name'] ?? 'Tax').' '.rtrim(rtrim(number_format((float) ($x['rate'] ?? 0), 2), '0'), '.').'%').(! empty($x['inclusive']) ? ' (incl.)' : '');
    }

    private function sampleReceipt(): array
    {
        return ['order' => '1042', 'date' => now()->format('d/m/Y H:i'), 'place' => 'Table 7', 'waiter' => 'James', 'customer' => 'Wanjiru Kamau', 'customer_pin' => 'A001234567Z',
            'items' => [['qty' => '2', 'name' => 'Grilled tilapia', 'total' => '1,800.00'], ['qty' => '1', 'name' => 'Ugali', 'total' => '150.00'], ['qty' => '3', 'name' => 'Soda', 'total' => '450.00']],
            't' => ['subtotal' => '2,400.00', 'discount' => '0.00', 'surcharge' => '0.00', 'rounding' => '0.00', 'tax' => '362.07', 'tax_inclusive' => true, 'total' => '2,400.00',
                'taxes' => [['name' => 'VAT', 'rate' => 16, 'inclusive' => true, 'taxable_cents' => 240000, 'amount_cents' => 33103, 'amount' => '331.03'], ['name' => 'Tourism levy', 'rate' => 2, 'inclusive' => true, 'taxable_cents' => 150000, 'amount_cents' => 2941, 'amount' => '29.41']]],
            'payments' => [['label' => 'Cash', 'amount' => '2,500.00', 'change' => '100.00']], 'fiscal' => 'SDC-0001-5521'];
    }

    private function sampleKitchen(): array
    {
        return ['label' => 'Table 7', 'waiter' => 'James', 'top_priority' => true, 'lines' => [
            ['qty' => 2, 'name' => 'Grilled tilapia', 'course_name' => 'Mains', 'guest' => 1, 'modifiers' => ['No chilli'], 'notes' => ['Well done']],
            ['qty' => 1, 'name' => 'Ugali', 'course_name' => 'Mains', 'guest' => 2]]];
    }

    private function sampleDelivery(): array
    {
        return ['order' => '1043', 'customer' => 'Wanjiru Kamau', 'phone' => '0712 345 678', 'address' => 'Riverside Drive 12, Nairobi', 'promised' => now()->addMinutes(40)->format('H:i'), 'waiter' => 'James',
            'items' => [['qty' => '2', 'name' => 'Grilled tilapia', 'total' => '1,800.00'], ['qty' => '1', 'name' => 'Ugali', 'total' => '150.00']], 'total' => '1,950.00', 'balance' => '1,950.00'];
    }

    private function receipt(array $d, int $w, string $profile, array $tpl, bool $tax): EscPos
    {
        $show = $tpl['show'];
        $sym = (string) config('pos.currency_symbol', '');
        $vars = ['order' => $d['order'], 'date' => $d['date']];
        $t = $d['t'];
        $e = (new EscPos($w, $profile))->template($tpl);
        $e->brand()->align('center')->bold(true)->size($tpl['big_title'] ? 2 : 1)->line(PrintTemplates::fill($tpl['title'], $vars))->size(1)->bold(false);
        foreach ($tpl['header'] as $h) {
            ($l = PrintTemplates::fill($h, $vars)) !== '' && $e->line($l);
        }
        ($show['order_no'] ?? false) && $e->line(($tax ? 'Invoice #' : 'Receipt #').$d['order']);
        ($show['date'] ?? false) && $e->line($d['date']);
        $e->align('left');
        ($show['table'] ?? false) && $d['place'] !== '' && $e->line($d['place']);
        ($show['waiter'] ?? false) && $d['waiter'] !== '' && $e->line('Served by '.$d['waiter']);
        if (($show['customer'] ?? false) && $d['customer'] !== '') {
            $e->line('Customer: '.$d['customer']);
            $tax && $d['customer_pin'] !== '' && $e->line('Customer PIN: '.$d['customer_pin']);
        }
        $e->rule();
        foreach ($d['items'] as $i) {
            $e->pair($i['qty'].' x '.$i['name'], $i['total']);
        }
        $e->rule()->pair('Subtotal', $t['subtotal']);
        if ((float) str_replace(',', '', $t['discount']) > 0) {
            $e->pair('Discount', '-'.$t['discount']);
        }
        if ((float) str_replace(',', '', $t['surcharge']) > 0) {
            $e->pair('Service', $t['surcharge']);
        }
        if ((float) str_replace(',', '', $t['rounding']) > 0) {
            $e->pair('Rounding', '-'.$t['rounding']);
        }
        if ($tax ? ($show['tax_breakdown'] ?? false) : ($show['tax'] ?? false)) {
            $lines = collect((array) ($t['taxes'] ?? []))->filter(fn ($x) => (int) ($x['taxable_cents'] ?? 0) > 0 || (int) ($x['amount_cents'] ?? 0) > 0)->values();
            if ($lines->isNotEmpty()) {
                // Every tax and levy on its own line, as it was worked out for the lines that are not exempt from it.
                foreach ($lines as $x) {
                    $e->pair($this->taxLabel($x), (string) $x['amount']);
                }
            } else {
                $rate = (float) config('pos.tax_rate', 0);
                $e->pair('Tax'.($rate > 0 ? ' '.rtrim(rtrim(number_format($rate, 2), '0'), '.').'%' : '').($t['tax_inclusive'] ? ' (incl.)' : ''), $t['tax']);
            }
            if ($tax) {
                $net = number_format((float) str_replace(',', '', $t['total']) - (float) str_replace(',', '', $t['tax']), 2);
                $e->pair('Net of tax', $net);
            }
        }
        $e->bold(true)->pair('TOTAL', $sym.$t['total'])->bold(false)->rule();
        if ($show['payments'] ?? false) {
            foreach ($d['payments'] as $p) {
                $e->pair($p['label'], $p['amount']);
                if ($p['change'] !== null && ($show['change'] ?? false)) {
                    $e->pair('  Change', $p['change']);
                }
            }
        }
        if ($tax && ($show['fiscal'] ?? false) && $d['fiscal'] !== '') {
            $e->rule()->wrap('Fiscal no. '.$d['fiscal']);
        }
        $e->align('center')->feed();
        foreach ($tpl['footer'] as $f) {
            ($l = PrintTemplates::fill($f, $vars)) !== '' && $e->line($l);
        }
        $this->qrCodes($e, $tpl);

        return $e->cut();
    }

    /** @return array<string, mixed> */
    private function deliveryData(PrintJob $job): array
    {
        $order = Order::with(['items'])->find($job->order_id) ?? throw new DeviceException('The order for this ticket no longer exists.');
        $t = $this->totals->forOrder($order);
        $items = [];
        foreach ($order->items as $i) {
            if ($i->is_modifier || $i->is_comment) {
                continue;
            }
            $items[] = ['qty' => rtrim(rtrim(number_format((float) $i->qty, 3, '.', ''), '0'), '.'), 'name' => $i->name, 'total' => $t['lines'][$i->id]['line_total'] ?? ''];
        }
        $paid = (float) Payment::where('order_id', $order->id)->where('status', Payment::SUCCEEDED)->sum('amount');
        $total = (float) str_replace(',', '', $t['total']);

        return ['order' => (string) $order->id, 'customer' => (string) ($order->tab_name ?? ''), 'phone' => (string) ($order->customer_phone ?? ''), 'address' => (string) ($order->delivery_address ?? ''),
            'promised' => $order->promised_at ? $order->promised_at->format('H:i') : '', 'waiter' => (string) (\App\Models\Staff::where('id', $order->waiter_id)->value('name') ?? ''),
            'items' => $items, 'total' => $t['total'], 'balance' => number_format(max(0, $total - $paid), 2)];
    }

    private function delivery(array $d, int $w, string $profile, array $tpl): EscPos
    {
        $show = $tpl['show'];
        $vars = ['order' => $d['order'], 'date' => now()->format('d/m/Y H:i')];
        $e = (new EscPos($w, $profile))->template($tpl);
        $e->brand()->align('center')->bold(true)->size($tpl['big_title'] ? 2 : 1)->line(PrintTemplates::fill($tpl['title'], $vars))->size(1)->bold(false);
        foreach ($tpl['header'] as $h) {
            ($l = PrintTemplates::fill($h, $vars)) !== '' && $e->line($l);
        }
        $e->line('Order #'.$d['order'])->align('left')->rule();
        ($show['customer'] ?? false) && $d['customer'] !== '' && $e->bold(true)->wrap($d['customer'])->bold(false);
        ($show['phone'] ?? false) && $d['phone'] !== '' && $e->line('Phone: '.$d['phone']);
        ($show['address'] ?? false) && $d['address'] !== '' && $e->wrap('Address: '.$d['address']);
        ($show['promised'] ?? false) && $d['promised'] !== '' && $e->line('Promised for: '.$d['promised']);
        ($show['waiter'] ?? false) && $d['waiter'] !== '' && $e->line('Taken by '.$d['waiter']);
        if ($show['items'] ?? false) {
            $e->rule();
            foreach ($d['items'] as $i) {
                $e->pair($i['qty'].' x '.$i['name'], $i['total']);
            }
        }
        if ($show['total'] ?? false) {
            $e->rule()->bold(true)->pair('TOTAL', (string) config('pos.currency_symbol', '').$d['total'])->bold(false);
            $e->pair('To collect', $d['balance']);
        }
        $e->rule()->align('center');
        foreach ($tpl['footer'] as $f) {
            ($l = PrintTemplates::fill($f, $vars)) !== '' && $e->wrap($l);
        }

        return $e->cut();
    }

    private function sampleGuestBill(): array
    {
        return ['guests' => [1, 2], 'table' => 'Table 7', 'waiter' => 'James', 'tax_lines' => [['name' => 'VAT', 'rate' => 16, 'inclusive' => true, 'taxable' => '2,400.00', 'amount_cents' => 33103, 'amount' => '331.03'], ['name' => 'Tourism levy', 'rate' => 2, 'inclusive' => true, 'taxable' => '1,500.00', 'amount_cents' => 2941, 'amount' => '29.41']], 'amounts' => ['subtotal' => '2,400.00', 'tax' => '362.07', 'total' => '2,400.00'],
            'lines' => [['qty' => 2, 'name' => 'Grilled tilapia'], ['qty' => 1, 'name' => 'Ugali'], ['qty' => 3, 'name' => 'Soda']]];
    }

    /** QR codes and the guest sign block, shared by the guest bill and the receipts. */
    private function qrCodes(EscPos $e, array $tpl): void
    {
        foreach ((array) ($tpl['qr'] ?? []) as $q) {
            $e->align('center')->feed()->qr((string) $q['url'], (string) $q['label']);
        }
    }

    private function guestBill(PrintJob $job, int $w, string $profile, array $tpl): EscPos
    {
        $p = (array) $job->payload;
        $a = (array) ($p['amounts'] ?? []);
        $show = $tpl['show'];
        $vars = ['order' => (string) $job->order_id, 'date' => now()->format('d/m/Y H:i')];
        $e = (new EscPos($w, $profile))->template($tpl);
        $e->brand()->align('center')->bold(true)->size($tpl['big_title'] ? 2 : 1)->line(PrintTemplates::fill($tpl['title'], $vars))->size(1)->bold(false);
        foreach ($tpl['header'] as $h) {
            ($l = PrintTemplates::fill($h, $vars)) !== '' && $e->line($l);
        }
        $e->line(trim(($show['order_no'] ? 'Order #'.$job->order_id.' - ' : '').'guests '.implode(', ', (array) ($p['guests'] ?? []))));
        $e->align('left');
        ($show['table'] ?? false) && ! empty($p['table']) && $e->line((string) $p['table']);
        ($show['waiter'] ?? false) && ! empty($p['waiter']) && $e->line('Served by '.$p['waiter']);
        $e->rule();
        if ($show['items'] ?? true) {
            foreach ((array) ($p['lines'] ?? []) as $l) {
                $e->wrap(rtrim(rtrim(number_format((float) ($l['qty'] ?? 1), 3, '.', ''), '0'), '.').' x '.($l['name'] ?? ''));
            }
            $e->rule();
        }
        foreach (['subtotal' => 'Subtotal', 'tax' => 'Tax', 'total' => 'TOTAL'] as $k => $label) {
            if ($k === 'tax') {
                if (! ($show['tax'] ?? true)) {
                    continue;
                }
                $tl = collect((array) ($p['tax_lines'] ?? []))->filter(fn ($x) => (int) ($x['amount_cents'] ?? 0) > 0 || (float) str_replace(',', '', (string) ($x['taxable'] ?? 0)) > 0);
                if ($tl->isNotEmpty()) {
                    foreach ($tl as $x) {
                        $e->pair($this->taxLabel($x), (string) $x['amount']);
                    }

                    continue;
                }
            }
            isset($a[$k]) && $e->pair($label, (string) $a[$k]);
        }
        if ($show['sign'] ?? false) {
            $e->feed()->line('Guest name:')->feed()->line(str_repeat('_', $w))->feed()->line('Signature:')->feed()->line(str_repeat('_', $w));
        }
        $e->align('center')->feed();
        foreach ($tpl['footer'] as $f) {
            ($l = PrintTemplates::fill($f, $vars)) !== '' && $e->wrap($l);
        }
        $this->qrCodes($e, $tpl);

        return $e->cut();
    }

    private function test(PrintJob $job, int $w, string $profile): EscPos
    {
        $p = (array) $job->payload;
        $e = new EscPos($w, $profile);
        $e->align('center')->bold(true)->size(2)->line('TEST')->size(1)->bold(false)->line((string) ($p['device'] ?? ''))->line(now()->format('d/m/Y H:i:s'))
            ->line('If you can read this, the printer works.');

        return $e->cut();
    }
}
