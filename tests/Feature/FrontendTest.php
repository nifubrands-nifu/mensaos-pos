<?php

namespace Tests\Feature;

use Tests\TestCase;

class FrontendTest extends TestCase
{
    public function test_root_serves_the_pin_sign_in_page(): void
    {
        $this->get('/')->assertOk()->assertSee('MensaOS POS', false);
    }

    public function test_health_endpoint_is_up(): void
    {
        $this->get('/up')->assertOk();
    }

    public function test_pages_are_served_at_clean_addresses_and_the_html_ones_redirect(): void
    {
        $this->get('/menu')->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8');
        $this->get('/till')->assertOk();
        $this->get('/menu.html')->assertStatus(301)->assertRedirect('/menu');
        $this->get('/order-screen.html?order=7')->assertStatus(301)->assertRedirect('/order-screen?order=7');
        $this->get('/index.html')->assertStatus(301)->assertRedirect('/');
        $this->get('/index')->assertStatus(301)->assertRedirect('/');
    }

    public function test_page_files_are_not_in_public_and_no_link_still_uses_html(): void
    {
        $this->assertSame([], glob(public_path('*.html')) ?: []);
        foreach (glob(resource_path('pages/*.html')) as $f) {
            $this->assertDoesNotMatchRegularExpression('/(href|location\.href\s*=|data-href=)\s*[\'"][a-z-]+\.html/', file_get_contents($f), basename($f));
        }
        foreach (glob(public_path('assets/js/*.js')) as $f) {
            $this->assertDoesNotMatchRegularExpression('/[\'"`][a-z-]+\.html[\'"`?]/', file_get_contents($f), basename($f));
        }
    }

    public function test_no_screen_uses_the_browsers_confirm_or_prompt_and_every_page_loads_the_pos_modals(): void
    {
        foreach (glob(public_path('assets/js/*.js')) as $f) {
            $this->assertDoesNotMatchRegularExpression('/(?<![.\w])(window\.)?(confirm|prompt)\(/', file_get_contents($f), basename($f).' still uses a browser pop-up');
        }
        foreach (glob(resource_path('pages/*.html')) as $f) {
            $this->assertStringContainsString('core/pos-modal.js', file_get_contents($f), basename($f));
        }
    }

    public function test_the_order_screen_uses_the_touch_payment_screen_and_the_menu_has_per_button_colours(): void
    {
        $page = file_get_contents(resource_path('pages/order-screen.html'));
        $this->assertLessThan(strpos($page, 'order-screen.js'), strpos($page, 'core/pay-screen.js'), 'pay-screen.js must load first');
        $js = file_get_contents(public_path('assets/js/order-screen.js'));
        $this->assertStringContainsString('PayScreen.open(', $js);
        $this->assertStringNotContainsString("dialog('Take payment'", $js);

        $menu = file_get_contents(resource_path('pages/menu.html'));
        foreach (['cash.close_till', 'cash.deposit', 'cash.withdraw', 'cash.product_return', 'service.kitchen'] as $id) {
            $this->assertStringContainsString('[data-action="'.$id.'"]{--hue:', $menu, $id);
        }
        foreach (['team', 'guests', 'service', 'cash', 'employees'] as $tile) {
            $this->assertStringContainsString('.tile--'.$tile.'{--hue:', $menu, $tile);
        }
    }
}
