<?php

namespace Tests\Feature;

use App\Models\Catalog\Category;
use App\Models\Catalog\Item;
use App\Models\Catalog\QuickMenu;
use App\Services\Look\ThemeService;
use App\Services\Sync\ConfigApplier;
use App\Services\Sync\SyncConfig;
use App\Services\Sync\SyncState;
use Illuminate\Support\Facades\Storage;

/** Pictures, button colours, quick menus and the theme that the Back Office sends. */
class MenuLookTest extends PosApiTestCase
{
    private function row(string $code, string $name, array $d, array $over = []): array
    {
        return $over + ['code' => $code, 'name' => $name, 'data' => $d, 'site_ids' => [], 'is_active' => true, 'effective_from' => null, 'effective_to' => null];
    }

    /** @return array{0: string, 1: string} sha1 and data URI of a small real jpeg */
    private function jpeg(int $shade = 120): array
    {
        $im = imagecreatetruecolor(40, 30);
        imagefill($im, 0, 0, imagecolorallocate($im, $shade, 80, 40));
        ob_start();
        imagejpeg($im);
        $bytes = (string) ob_get_clean();

        return [sha1($bytes), 'data:image/jpeg;base64,'.base64_encode($bytes)];
    }

    private function package(array $entities): array
    {
        return ['entities' => $entities];
    }

    public function test_pictures_colours_and_quick_menus_reach_the_menu(): void
    {
        Storage::fake('local');
        [$sha, $uri] = $this->jpeg();
        $cake = Item::where('sku', 'lemon-cake')->firstOrFail();
        $warnings = (new ConfigApplier)->apply($this->package([
            'menu_image' => [$this->row($sha, 'Menu picture', ['image' => $uri])],
            'category' => [$this->row('CAT-9', 'Sweet things', ['color' => '#f1c40f', 'image' => $sha])],
            'item' => [$this->row('LEMON-CAKE', $cake->name, ['categories' => ['CAT-9'], 'color' => '#1a237e', 'image' => $sha])],
            'quick_menu' => [$this->row('QM-1', 'Favourites', ['position' => 0, 'items' => ['LEMON-CAKE']])],
        ]));
        $this->assertSame([], array_values(array_filter($warnings, fn ($w) => str_contains($w, 'picture') || str_contains($w, 'Quick menu'))));

        $this->assertSame($sha, Category::where('external_code', 'CAT-9')->value('image_sha'));
        $this->assertSame($sha, $cake->refresh()->image_sha);
        $this->assertSame('#1a237e', $cake->color);

        $menu = $this->signIn('Kerry')->getJson('/api/catalog/menu')->assertOk();
        $cat = collect($menu->json('tree'))->firstWhere('name', 'Sweet things');
        $this->assertSame("/media/menu/$sha", $cat['image']);
        $this->assertTrue($cat['light'], 'dark text on a light yellow button');
        $item = collect($cat['children'])->firstWhere('name', $cake->name);
        $this->assertFalse($item['light'], 'white text on a dark blue button');
        $this->assertSame("/media/menu/$sha", $item['image']);
        $this->assertSame(['Favourites'], collect($menu->json('quick_menus'))->pluck('name')->all(), 'only the back office tabs remain');
        $this->assertSame([$cake->id], collect($menu->json('quick_menus.0.items'))->pluck('id')->all());
    }

    public function test_the_picture_is_served_by_the_pos_itself_and_only_by_hash(): void
    {
        Storage::fake('local');
        [$sha, $uri] = $this->jpeg();
        (new ConfigApplier)->apply($this->package(['menu_image' => [$this->row($sha, 'p', ['image' => $uri])], 'category' => [$this->row('C1', 'Cat', ['image' => $sha])]]));

        $r = $this->get("/media/menu/$sha")->assertOk();
        $this->assertSame('image/jpeg', $r->headers->get('Content-Type'));
        $this->assertStringContainsString('immutable', $r->headers->get('Cache-Control'));
        $this->get('/media/menu/'.str_repeat('a', 40))->assertStatus(404);
        $this->get('/media/menu/../../.env')->assertStatus(404);
    }

    public function test_a_picture_that_does_not_match_its_hash_or_is_not_an_image_is_refused(): void
    {
        Storage::fake('local');
        [$sha] = $this->jpeg();
        [, $other] = $this->jpeg(200);
        $html = 'data:image/png;base64,'.base64_encode('<html>not an image</html>');
        $w = (new ConfigApplier)->apply($this->package([
            'menu_image' => [$this->row($sha, 'p', ['image' => $other]), $this->row(sha1('x'), 'p', ['image' => $html])],
            'category' => [$this->row('C1', 'Cat', ['image' => $sha])],
        ]));
        $this->assertNotEmpty($w);
        $this->assertNull(Category::where('external_code', 'C1')->value('image_sha'));
        $this->get("/media/menu/$sha")->assertStatus(404);
    }

    public function test_pictures_nothing_uses_any_more_are_removed(): void
    {
        Storage::fake('local');
        [$a, $ua] = $this->jpeg(100);
        [$b, $ub] = $this->jpeg(220);
        (new ConfigApplier)->apply($this->package(['menu_image' => [$this->row($a, 'p', ['image' => $ua])], 'category' => [$this->row('C1', 'Cat', ['image' => $a])]]));
        (new ConfigApplier)->apply($this->package(['menu_image' => [$this->row($b, 'p', ['image' => $ub])], 'category' => [$this->row('C1', 'Cat', ['image' => $b])]]));
        $this->get("/media/menu/$a")->assertStatus(404);
        $this->get("/media/menu/$b")->assertOk();
    }

    public function test_a_quick_menu_item_that_is_not_here_is_skipped_with_a_warning(): void
    {
        $w = (new ConfigApplier)->apply($this->package(['quick_menu' => [$this->row('QM-2', 'Specials', ['items' => ['NO-SUCH-ITEM']])]]));
        $this->assertNotEmpty($w);
        $this->assertSame(0, QuickMenu::where('name', 'Specials')->firstOrFail()->items()->count());
    }

    public function test_the_theme_is_public_defaults_to_classic_and_follows_the_package(): void
    {
        $this->getJson('/api/theme')->assertOk()->assertJsonPath('preset', 'classic')->assertJsonPath('item_style', 'picture');

        SyncState::put('package', ['version' => 1, 'checksum' => 'x', 'entities' => ['theme' => [
            $this->row('THM-1', 'House', ['preset' => 'dark', 'primary' => '#2e7d32', 'button_shape' => 'soft', 'text_size' => 'large', 'tile_size' => 'large', 'item_style' => 'plain', 'font' => 'serif']),
        ]]]);
        SyncConfig::forget();
        $t = $this->getJson('/api/theme')->assertOk()->json();
        $this->assertSame('dark', $t['preset']);
        $this->assertSame('plain', $t['item_style']);
        $this->assertSame('#2e7d32', $t['css']['--sage-500']);
        $this->assertSame('#f1efe6', $t['css']['--ink-900']);
        $this->assertSame('1.15', $t['css']['--text-scale']);
        $this->assertSame('144px', $t['css']['--tile-min']);
        $this->assertSame('16px', $t['css']['--radius-sm']);
        $this->assertStringContainsString('Georgia', $t['css']['--font-body']);
    }

    public function test_a_theme_for_this_site_beats_one_for_every_site_and_bad_colours_are_ignored(): void
    {
        SyncState::put('package', ['version' => 1, 'checksum' => 'x', 'entities' => ['theme' => [
            $this->row('THM-1', 'All', ['preset' => 'warm']),
            $this->row('THM-2', 'Mine', ['preset' => 'forest', 'primary' => 'red; background:url(x)', 'accent' => '#abc'], ['site_ids' => [3]]),
        ]]]);
        SyncConfig::forget();
        $t = ThemeService::current();
        $this->assertSame('forest', $t['preset']);
        $this->assertSame('#a9c79a', $t['css']['--sage-500'], 'a bad primary colour leaves the style colour alone');
        $this->assertSame('#d9c56a', $t['css']['--gold-500'], 'only full #rrggbb colours are accepted');
    }

    public function test_a_theme_that_is_switched_off_or_not_yet_effective_does_not_apply(): void
    {
        SyncState::put('package', ['version' => 1, 'checksum' => 'x', 'entities' => ['theme' => [
            $this->row('THM-1', 'Off', ['preset' => 'dark'], ['is_active' => false]),
            $this->row('THM-2', 'Later', ['preset' => 'warm'], ['effective_from' => now()->addDay()->toIso8601String()]),
        ]]]);
        SyncConfig::forget();
        $this->assertSame('classic', ThemeService::current()['preset']);
    }

    public function test_the_pages_load_the_theme_before_anything_else_paints(): void
    {
        foreach (glob(resource_path('pages/*.html')) as $f) {
            $this->assertStringContainsString('/assets/js/theme.js', file_get_contents($f), basename($f).' does not load the theme');
        }
    }
}
