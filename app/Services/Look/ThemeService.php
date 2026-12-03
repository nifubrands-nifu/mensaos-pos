<?php

namespace App\Services\Look;

use App\Services\Sync\SyncConfig;

/**
 * The POS look and feel from the Back Office `theme` entity: a ready-made style plus optional colours, button shape, text size, tile size
 * and lettering. Nothing here is stored by the POS: it is worked out from the last verified package on every request, so a theme
 * with a start date switches on by itself, offline.
 */
final class ThemeService
{
    /** Colour tokens each style sets. Anything not listed keeps the stylesheet default. */
    public const PRESETS = [
        'classic' => [],
        'dark' => [
            '--cream-050' => '#12152b', '--cream-100' => '#1b1f3d', '--ink-900' => '#f1efe6', '--ink-600' => '#b8bccc', '--ink-400' => '#8b90a6',
            '--surface' => '#1d2142', '--line' => 'rgba(246,245,240,0.12)', '--navy-950' => '#05060f', '--navy-900' => '#0a0c1d', '--navy-800' => '#10132b', '--navy-700' => '#1a1f40',
        ],
        'contrast' => [
            '--cream-050' => '#ffffff', '--cream-100' => '#f0f0f0', '--ink-900' => '#000000', '--ink-600' => '#222222', '--ink-400' => '#444444', '--surface' => '#ffffff', '--line' => 'rgba(0,0,0,0.45)',
            '--navy-950' => '#000000', '--navy-900' => '#000000', '--navy-800' => '#111111', '--navy-700' => '#2a2a2a', '--sage-500' => '#ffd400', '--sage-600' => '#e6bf00', '--sage-700' => '#c9a600', '--gold-500' => '#ffd400',
        ],
        'warm' => [
            '--cream-050' => '#fbf4ea', '--cream-100' => '#f3e7d6', '--ink-900' => '#2b1d14', '--ink-600' => '#6b5442', '--ink-400' => '#9a8470',
            '--navy-950' => '#2a1810', '--navy-900' => '#3a2217', '--navy-800' => '#4a2d1f', '--navy-700' => '#5d3a28', '--sage-500' => '#e3b26b', '--sage-600' => '#cf9a4c', '--sage-700' => '#b5823a', '--gold-500' => '#f0c36b',
        ],
        'forest' => [
            '--cream-050' => '#f1f5ee', '--cream-100' => '#e3ebdd', '--ink-900' => '#14231a', '--ink-600' => '#4a5f50', '--ink-400' => '#7c9082',
            '--navy-950' => '#0c1f15', '--navy-900' => '#12301f', '--navy-800' => '#193e29', '--navy-700' => '#245238', '--sage-500' => '#a9c79a', '--sage-600' => '#8bb27a', '--sage-700' => '#6e9a5c', '--gold-500' => '#d9c56a',
        ],
    ];

    private const RADIUS = ['square' => ['4px', '6px', '10px'], 'rounded' => ['8px', '14px', '22px'], 'soft' => ['16px', '24px', '32px']];

    private const TEXT = ['small' => 0.9, 'normal' => 1.0, 'large' => 1.15, 'xlarge' => 1.3];

    private const TILE = ['compact' => 96, 'normal' => 112, 'large' => 144];

    private const FONT = [
        'system' => 'system-ui, -apple-system, "Segoe UI", Roboto, sans-serif',
        'serif' => 'Georgia, "Times New Roman", serif',
        'rounded' => 'ui-rounded, "SF Pro Rounded", "Nunito", "Trebuchet MS", system-ui, sans-serif',
    ];

    /** The theme row for this site: one made for the site beats one for every site. @return array<string, mixed>|null */
    public static function row(): ?array
    {
        $rows = SyncConfig::active('theme');
        usort($rows, fn ($a, $b) => (empty($a['site_ids']) ? 1 : 0) <=> (empty($b['site_ids']) ? 1 : 0));

        return $rows[0] ?? null;
    }

    /** @return array{css: array<string, string>, item_style: string, preset: string, code: ?string} */
    public static function current(): array
    {
        $row = self::row();
        $d = $row['data'] ?? [];
        $preset = isset(self::PRESETS[$d['preset'] ?? '']) ? $d['preset'] : 'classic';
        $css = self::PRESETS[$preset];
        foreach (['primary' => ['--sage-500'], 'accent' => ['--gold-500'], 'background' => ['--cream-050'], 'surface' => ['--surface'], 'text' => ['--ink-900']] as $k => $vars) {
            if (! empty($d[$k]) && preg_match('/^#[0-9a-f]{6}$/', (string) $d[$k])) {
                foreach ($vars as $v) {
                    $css[$v] = $d[$k];
                }
            }
        }
        if (! empty($d['primary']) && preg_match('/^#[0-9a-f]{6}$/', (string) $d['primary'])) {
            $css['--sage-600'] = self::shade($d['primary'], -0.12);
            $css['--sage-700'] = self::shade($d['primary'], -0.25);
            $css['--on-primary'] = self::isLight($d['primary']) ? '#0B0E24' : '#ffffff';
        }
        if (! empty($d['background']) && empty($d['surface']) && ! isset($css['--surface'])) {
            $css['--surface'] = '#ffffff';
        }
        [$sm, $md, $lg] = self::RADIUS[$d['button_shape'] ?? 'rounded'] ?? self::RADIUS['rounded'];
        $css += ['--radius-sm' => $sm, '--radius-md' => $md, '--radius-lg' => $lg];
        $css['--text-scale'] = (string) (self::TEXT[$d['text_size'] ?? 'normal'] ?? 1.0);
        $css['--tile-min'] = (self::TILE[$d['tile_size'] ?? 'normal'] ?? 112).'px';
        if (isset(self::FONT[$d['font'] ?? ''])) {
            $css['--font-body'] = self::FONT[$d['font']];
        }

        return ['css' => $css, 'item_style' => ($d['item_style'] ?? 'picture') === 'plain' ? 'plain' : 'picture', 'preset' => $preset, 'code' => $row['code'] ?? null,
            'version' => substr(sha1(json_encode([$css, $d['item_style'] ?? null])), 0, 12)];
    }

    public static function isLight(string $hex): bool
    {
        [$r, $g, $b] = array_map(fn ($x) => hexdec($x) / 255, str_split(ltrim($hex, '#'), 2));
        $l = fn ($v) => $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;

        return (0.2126 * $l($r) + 0.7152 * $l($g) + 0.0722 * $l($b)) > 0.4;
    }

    private static function shade(string $hex, float $by): string
    {
        $c = array_map(fn ($x) => max(0, min(255, (int) round(hexdec($x) * (1 + $by)))), str_split(ltrim($hex, '#'), 2));

        return sprintf('#%02x%02x%02x', ...$c);
    }
}
