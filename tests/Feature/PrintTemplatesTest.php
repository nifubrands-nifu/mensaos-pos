<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Device;
use App\Models\Order;
use App\Models\PrintJob;
use App\Services\Devices\PrintRenderer;
use Illuminate\Support\Facades\File;

/** Print templates (receipt, kitchen, delivery, tax receipt), the preview, the virtual printer folder and e-mailed receipts. */
class PrintTemplatesTest extends PosApiTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/vp-'.uniqid();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function h_post(string $url, array $body = [], string $as = 'Kerry')
    {
        return $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('k', true)])->postJson($url, $body);
    }

    private function virtualPrinter(): Device
    {
        $id = $this->h_post('/api/tools/devices', ['name' => 'Virtual', 'type' => 'printer', 'driver' => 'file', 'settings' => ['folder' => $this->dir]])->assertOk()->json('device.id');
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('k', true)])->putJson('/api/tools/roles/receipt_printer', ['device_id' => $id])->assertOk();
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('k', true)])->putJson('/api/tools/roles/kitchen_printer', ['device_id' => $id])->assertOk();

        return Device::findOrFail($id);
    }

    private function paid(): int
    {
        $o = $this->signIn('Kerry')->postJson('/api/tabs/create', ['tab_name' => 'Wanjiru', 'guest_count' => 1])->assertOk()->json('order_id');
        $id = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        $this->signIn('Kerry')->postJson("/api/orders/$o/items", ['item_id' => $id, 'revision' => Order::findOrFail($o)->revision])->assertOk();
        $this->signIn('Kerry')->postJson("/api/orders/$o/fire", ['revision' => Order::findOrFail($o)->revision])->assertOk();
        $this->h_post("/api/orders/$o/payments", ['plugin_id' => 'cash', 'fields' => ['tendered' => 10]])->assertStatus(201);

        return $o;
    }

    private function files(): array
    {
        return is_dir($this->dir) ? array_values(array_filter(scandir($this->dir), fn ($f) => str_ends_with($f, '.txt'))) : [];
    }

    public function test_only_template_managers_see_the_templates(): void
    {
        $this->signIn('James')->getJson('/api/print-templates')->assertStatus(403);
        $r = $this->signIn('Kerry')->getJson('/api/print-templates')->assertOk();
        $this->assertSame(['receipt', 'guest_bill', 'kitchen', 'kitchen_cancel', 'delivery', 'tax_receipt', 'return_receipt'], collect($r->json('templates'))->pluck('kind')->all());
        $this->assertStringContainsString('printer', $r->json('note'));
    }

    public function test_every_template_previews_with_its_own_defaults(): void
    {
        $api = $this->signIn('Kerry');
        foreach ($api->getJson('/api/print-templates')->json('templates') as $t) {
            $r = $this->postJson('/api/print-templates/'.$t['kind'].'/preview', ['settings' => $t['settings']])->assertOk();
            $this->assertNotSame('', trim($r->json('text')), $t['kind'].' preview is empty');
        }
        $s = collect($api->getJson('/api/print-templates')->json('templates'))->firstWhere('kind', 'kitchen_cancel')['settings'];
        $this->assertStringContainsString('CANCEL', $this->postJson('/api/print-templates/kitchen_cancel/preview', ['settings' => $s])->json('text'));
    }

    public function test_on_screen_preview_of_bills_is_optional_and_off_by_default(): void
    {
        $api = $this->signIn('Kerry');
        $this->getJson('/api/print-preview-settings')->assertOk()->assertJson(['bill' => false, 'receipt' => false]);
        $kinds = collect($api->getJson('/api/print-templates')->json('templates'))->keyBy('kind');
        $this->assertArrayNotHasKey('preview', $kinds['kitchen']['settings']);
        $this->assertArrayNotHasKey('preview', $kinds['kitchen_cancel']['settings']);
        $s = $kinds['guest_bill']['settings'];
        $s['preview'] = true;
        $this->putJson('/api/print-templates/guest_bill', ['settings' => $s])->assertOk();
        $this->getJson('/api/print-preview-settings')->assertJson(['bill' => true, 'receipt' => false]);
    }

    public function test_the_preview_uses_the_settings_on_screen_and_saves_nothing(): void
    {
        $s = $this->signIn('Kerry')->getJson('/api/print-templates')->json('templates.0.settings');
        $s['title'] = 'CAFE TEST';
        $s['footer'] = ['See you soon'];
        $s['show']['waiter'] = false;
        $t = $this->h_post('/api/print-templates/receipt/preview', ['settings' => $s])->assertOk()->json('text');
        $this->assertStringContainsString('CAFE TEST', $t);
        $this->assertStringContainsString('See you soon', $t);
        $this->assertStringNotContainsString('Served by', $t);
        $this->assertStringContainsString('Grilled tilapia', $t);
        $this->assertSame(0, \App\Models\PrintTemplate::count());
        $this->assertSame(1, substr_count($t, '[ LOGO ]'), 'the logo prints once');
        $this->assertLessThan(strpos($t, 'CAFE TEST'), strpos($t, '[ LOGO ]'), 'and it is the first thing on the slip, above the title');
    }

    public function test_every_kind_previews(): void
    {
        foreach (['receipt' => 'Receipt #', 'tax_receipt' => 'Invoice #', 'kitchen' => 'Grilled tilapia', 'delivery' => 'Address:', 'guest_bill' => 'Thank you for dining with us!'] as $kind => $needle) {
            $s = $this->signIn('Kerry')->getJson('/api/print-templates')->json('templates');
            $s = collect($s)->firstWhere('kind', $kind)['settings'];
            $this->assertStringContainsString($needle, $this->h_post("/api/print-templates/$kind/preview", ['settings' => $s])->assertOk()->json('text'), $kind);
        }
        $this->h_post('/api/print-templates/nope/preview', ['settings' => ['title' => 'x']])->assertStatus(404);
    }

    public function test_save_then_reset_and_unknown_fields_are_refused(): void
    {
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('k', true)])->putJson('/api/print-templates/receipt', ['settings' => ['header' => ['{nonsense}']]])->assertStatus(422);
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('k', true)])->putJson('/api/print-templates/receipt', ['settings' => ['title' => 'MY CAFE', 'footer' => ['Karibu tena']]])->assertOk();
        $t = collect($this->signIn('Kerry')->getJson('/api/print-templates')->json('templates'))->firstWhere('kind', 'receipt');
        $this->assertSame('MY CAFE', $t['settings']['title']);
        $this->assertTrue($t['customised']);
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('k', true)])->deleteJson('/api/print-templates/receipt')->assertOk();
        $this->assertSame('{business}', collect($this->signIn('Kerry')->getJson('/api/print-templates')->json('templates'))->firstWhere('kind', 'receipt')['settings']['title']);
    }

    public function test_a_closed_sale_lands_in_the_virtual_printer_folder_with_the_saved_template(): void
    {
        $this->virtualPrinter();
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('k', true)])->putJson('/api/print-templates/receipt', ['settings' => ['title' => 'MY CAFE', 'footer' => ['Karibu tena']]])->assertOk();
        $o = $this->paid();
        $f = array_values(array_filter($this->files(), fn ($n) => str_contains($n, '-receipt-')));
        $this->assertCount(1, $f);
        $text = file_get_contents($this->dir.'/'.$f[0]);
        $this->assertStringContainsString('MY CAFE', $text);
        $this->assertStringContainsString('Karibu tena', $text);
        $this->assertStringContainsString('#'.$o, $text);
        $this->assertSame('printed', PrintJob::where('kind', 'receipt')->where('order_id', $o)->value('status'));
    }

    public function test_tax_receipt_and_reprint_go_to_the_receipt_printer(): void
    {
        $this->virtualPrinter();
        $o = $this->paid();
        $before = count($this->files());
        $this->h_post("/api/orders/$o/print/tax_receipt", ['customer_name' => 'Acme Ltd', 'customer_pin' => 'P051234567Z'])->assertStatus(201)->assertJsonPath('printed', true);
        $new = array_values(array_filter($this->files(), fn ($n) => str_contains($n, '-tax_receipt-')));
        $this->assertCount(1, $new);
        $t = file_get_contents($this->dir.'/'.$new[0]);
        $this->assertStringContainsString('TAX INVOICE', $t);
        $this->assertStringContainsString('Acme Ltd', $t);
        $this->assertStringContainsString('P051234567Z', $t);
        $this->h_post("/api/orders/$o/print/receipt")->assertStatus(201);
        $this->assertGreaterThan($before, count($this->files()));
        $this->h_post("/api/orders/$o/print/delivery")->assertStatus(422);
        $this->h_post("/api/orders/$o/print/bogus")->assertStatus(404);
    }

    public function test_the_kitchen_ticket_also_follows_its_template(): void
    {
        $this->virtualPrinter();
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('k', true)])->putJson('/api/print-templates/kitchen', ['settings' => ['title' => 'BAR TICKET', 'big_title' => false]])->assertOk();
        $this->paid();
        $f = array_values(array_filter($this->files(), fn ($n) => str_contains($n, '-kitchen-')));
        $this->assertNotEmpty($f);
        $this->assertStringContainsString('BAR TICKET', file_get_contents($this->dir.'/'.$f[0]));
    }

    public function test_the_receipt_can_be_emailed(): void
    {
        config(['mail.default' => 'array']);
        $o = $this->paid();
        $this->h_post("/api/orders/$o/email-receipt", ['email' => 'wanjiru@example.com'])->assertOk();
        $sent = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('Receipt #'.$o, $sent[0]->getOriginalMessage()->getTextBody());
        $this->assertSame('wanjiru@example.com', $sent[0]->getEnvelope()->getRecipients()[0]->getAddress());
        $this->h_post("/api/orders/$o/email-receipt", ['email' => 'not-an-email'])->assertStatus(422);
    }

    public function test_an_unpaid_bill_has_no_emailed_receipt(): void
    {
        $o = $this->signIn('Kerry')->postJson('/api/tabs/create', ['tab_name' => 'x', 'guest_count' => 1])->assertOk()->json('order_id');
        $this->h_post("/api/orders/$o/email-receipt", ['email' => 'a@example.com'])->assertStatus(409);
    }

    public function test_the_guest_bill_has_a_thank_you_optional_qr_codes_and_an_optional_sign_block(): void
    {
        $plain = $this->h_post('/api/print-templates/guest_bill/preview', ['settings' => ['show' => ['sign' => false]]])->assertOk()->json('text');
        $this->assertStringContainsString('GUEST BILL', $plain);
        $this->assertStringContainsString('Thank you for dining with us!', $plain);
        $this->assertStringNotContainsString('QR code', $plain, 'no QR unless the restaurant sets one');
        $this->assertStringNotContainsString('Signature', $plain, 'the sign block is optional and off by default');

        $on = $this->h_post('/api/print-templates/guest_bill/preview', ['settings' => [
            'show' => ['sign' => true],
            'qr' => [['label' => 'Review us on Google', 'url' => 'https://g.page/r/abc/review'], ['label' => 'Menu', 'url' => 'https://example.com/menu'], ['label' => '', 'url' => '']],
        ]])->assertOk()->json('text');
        $this->assertStringContainsString('Guest name:', $on);
        $this->assertStringContainsString('Signature:', $on);
        $this->assertSame(2, substr_count($on, '[ QR code ]'), 'empty links print nothing');
        $this->assertStringContainsString('https://g.page/r/abc/review', $on);
        $this->assertStringContainsString('Review us on Google', $on);

        // saved, it applies to the real guest bill in the virtual printer folder
        $this->virtualPrinter();
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('k', true)])->putJson('/api/print-templates/guest_bill', ['settings' => ['footer' => ['Asante sana'], 'show' => ['sign' => true], 'qr' => [['label' => 'Google', 'url' => 'https://g.page/r/abc/review']]]])->assertOk();
        $o = $this->signIn('Kerry')->postJson('/api/tabs/create', ['tab_name' => 'Guests', 'guest_count' => 1])->assertOk()->json('order_id');
        $id = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        $this->signIn('Kerry')->postJson("/api/orders/$o/items", ['item_id' => $id, 'revision' => Order::findOrFail($o)->revision])->assertOk();
        $this->signIn('Kerry')->postJson("/api/orders/$o/fire", ['revision' => Order::findOrFail($o)->revision])->assertOk();
        $this->h_post("/api/orders/$o/guest-bill", ['revision' => Order::findOrFail($o)->revision])->assertOk();
        $f = array_values(array_filter($this->files(), fn ($n) => str_contains($n, '-guest_bill-')));
        $this->assertCount(1, $f);
        $t = file_get_contents($this->dir.'/'.$f[0]);
        $this->assertStringContainsString('Asante sana', $t);
        $this->assertStringContainsString('Signature:', $t);
        $this->assertStringContainsString('https://g.page/r/abc/review', $t);
    }

    public function test_qr_codes_are_limited_to_three_and_only_where_supported(): void
    {
        $qr = array_map(fn ($i) => ['label' => "L$i", 'url' => "https://x.test/$i"], range(1, 5));
        $s = $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('k', true)])->putJson('/api/print-templates/guest_bill', ['settings' => ['qr' => $qr]])->assertOk()->json('settings');
        $this->assertCount(3, $s['qr']);
        $k = $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('k', true)])->putJson('/api/print-templates/kitchen', ['settings' => ['qr' => $qr]])->assertOk()->json('settings');
        $this->assertArrayNotHasKey('qr', $k);
    }

    public function test_the_text_copy_matches_the_printed_layout_width(): void
    {
        $text = app(PrintRenderer::class)->preview('receipt', ['title' => 'X'], 32);
        foreach (explode("\n", $text) as $line) {
            $this->assertLessThanOrEqual(32, mb_strlen($line), $line);
        }
    }

    public function test_a_virtual_printer_folder_must_be_a_full_path(): void
    {
        $this->h_post('/api/tools/devices', ['name' => 'V', 'type' => 'printer', 'driver' => 'file', 'settings' => ['folder' => '../etc']])->assertStatus(422);
        $this->h_post('/api/tools/devices', ['name' => 'V', 'type' => 'printer', 'driver' => 'file', 'settings' => ['folder' => $this->dir]])->assertOk();
    }

    public function test_logo_and_qr_commands_print_where_they_are_written_and_the_font_defaults_to_ms_gothic(): void
    {
        $r = $this->h_post('/api/print-templates/guest_bill/preview', ['settings' => [
            'header' => ['{logo}', 'Nairobi'],
            'footer' => ['{qr:https://example.com/review|Scan to review}', 'Asante'],
        ]])->assertOk();
        $text = $r->json('text');
        $this->assertSame('MS Gothic', $r->json('font.family'));
        $this->assertLessThan(strpos($text, 'GUEST BILL'), strpos($text, '[ LOGO ]'), 'the logo is above everything, even the title');
        $this->assertSame(1, substr_count($text, '[ LOGO ]'), 'a {logo} line in the header does not print a second logo');
        $this->assertStringContainsString('https://example.com/review', $text);
        $this->assertStringContainsString('Scan to review', $text);
        $this->assertLessThan(strpos($text, 'Asante'), strpos($text, '[ QR code ]'));

        $off = $this->h_post('/api/print-templates/guest_bill/preview', ['settings' => ['header' => ['{logo}'], 'logo' => ['mode' => 'off']]])->assertOk()->json('text');
        $this->assertStringNotContainsString('[ LOGO ]', $off);

        $f = $this->h_post('/api/print-templates/receipt/preview', ['settings' => ['font' => ['family' => 'Papyrus', 'size' => 99]]])->assertOk();
        $this->assertSame('MS Gothic', $f->json('font.family'), 'an unknown font falls back to the default');
        $this->assertSame(24, $f->json('font.size'));
        $this->h_post('/api/print-templates/receipt/preview', ['settings' => ['header' => ['{nonsense}']]])->assertStatus(422);
    }

}
