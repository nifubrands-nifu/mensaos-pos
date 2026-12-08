<?php

namespace App\Services\Devices;

use App\Exceptions\ApiException;
use App\Models\PrintTemplate;

/**
 * The programmed print layouts and what can be changed in them. Every kind has defaults; a saved row only holds the
 * changes. Logos are NOT part of a template: they are stored in the printer itself and the printer prints them.
 *
 *   receipt      the guest's receipt          kitchen   the kitchen / bar ticket
 *   tax_receipt  the tax invoice              delivery  the delivery (Delco) ticket
 *
 * Header and footer lines may use {business} {address} {phone} {email} {tax_pin} {order} {date}.
 */
final class PrintTemplates
{
    public const KINDS = ['receipt' => 'Receipt', 'guest_bill' => 'Guest bill', 'kitchen' => 'Kitchen ticket', 'kitchen_cancel' => 'Kitchen cancel ticket', 'delivery' => 'Delivery ticket', 'tax_receipt' => 'Tax receipt', 'return_receipt' => 'Return receipt'];

    /** Kinds that can carry QR codes (a Google-review link, a menu, anything the restaurant wants). */
    public const QR_KINDS = ['guest_bill', 'receipt', 'tax_receipt'];

    public const TOKENS = ['business', 'address', 'phone', 'email', 'tax_pin', 'order', 'date'];

    /**
     * Commands: a header or footer line that is only one of these prints a picture instead of text.
     *   {logo}              the business logo (see "logo" below)
     *   {qr}                the first QR code set on this template        {qr:https://example.com}  or  {qr:https://example.com|Scan to review}
     */
    public const COMMANDS = ['logo', 'qr'];

    /** Fonts offered on the Templates screen. MS Gothic is the default: it is what receipts are drawn in on screen, in PDFs and by Windows printer drivers. */
    public const FONTS = ['MS Gothic', 'MS PGothic', 'Consolas', 'Courier New', 'Lucida Console', 'Noto Sans Mono'];

    public const DEFAULT_FONT = ['family' => 'MS Gothic', 'size' => 12, 'printer_font' => 'A'];

    /** Where {logo} gets its picture: the printer's own stored logo, or the Back Office logo sent as a picture. */
    public const LOGO_MODES = ['stored' => 'The logo stored in the printer', 'image' => 'The business logo as a picture (needs the logo set in Back Office)', 'off' => 'Do not print a logo'];

    /** What each switch is called on the Templates screen, per kind. */
    public const SWITCHES = [
        'receipt' => ['order_no' => 'Receipt number', 'date' => 'Date and time', 'table' => 'Table or tab', 'waiter' => 'Served by', 'customer' => 'Customer name', 'tax' => 'Tax line', 'payments' => 'How it was paid', 'change' => 'Change given'],
        'tax_receipt' => ['order_no' => 'Invoice number', 'date' => 'Date and time', 'table' => 'Table or tab', 'waiter' => 'Served by', 'customer' => 'Customer name and PIN', 'tax_breakdown' => 'Tax breakdown', 'payments' => 'How it was paid', 'change' => 'Change given', 'fiscal' => 'Fiscal (eTIMS) number'],
        'return_receipt' => ['order_no' => 'Order number', 'date' => 'Date and time', 'table' => 'Table or tab', 'waiter' => 'Served by', 'items' => 'Items returned', 'reason' => 'Reason and comment', 'authorized' => 'Authorised by', 'payments' => 'How it was paid back', 'fiscal' => 'Credit note (eTIMS) number', 'sign' => 'Guest signature line'],
        'guest_bill' => ['order_no' => 'Order number', 'table' => 'Table or tab', 'waiter' => 'Served by', 'items' => 'Items', 'tax' => 'Tax line', 'sign' => 'Guest name and signature lines'],
        'kitchen' => ['waiter' => 'Waiter', 'time' => 'Date and time', 'guest' => 'Guest number', 'course' => 'Course headings', 'modifiers' => 'Modifiers', 'notes' => 'Item notes', 'priority' => 'Top priority banner'],
        'kitchen_cancel' => ['waiter' => 'Waiter', 'time' => 'Date and time', 'guest' => 'Guest number', 'course' => 'Course headings', 'modifiers' => 'Modifiers', 'notes' => 'Item notes', 'priority' => 'Top priority banner'],
        'delivery' => ['customer' => 'Customer name', 'phone' => 'Phone', 'address' => 'Address', 'promised' => 'Promised time', 'items' => 'Items', 'total' => 'Total and balance', 'waiter' => 'Taken by'],
    ];

    /** With a logo set in the Back Office the till prints that picture; without one it falls back to the logo stored in the printer. */
    public static function defaultLogoMode(): string
    {
        return \App\Services\Sync\SyncConfig::logo() ? 'image' : 'stored';
    }

    public static function defaults(string $kind): array
    {
        $on = fn (string ...$keys) => array_fill_keys($keys, true);
        $sw = array_fill_keys(array_keys(self::SWITCHES[$kind] ?? []), true);
        $sw['sign'] = false;   // optional: the guest name and signature lines are off until the restaurant wants them
        if (! isset(self::SWITCHES[$kind]['sign'])) {
            unset($sw['sign']);
        }
        $qr = in_array($kind, self::QR_KINDS, true) ? ['qr' => []] : [];

        // Only the bill and the receipt can also be read on screen after printing; it is off until the restaurant turns it on. A kitchen order never opens on screen.
        $pv = in_array($kind, ['guest_bill', 'receipt'], true) ? ['preview' => false] : [];

        $look = ['font' => self::DEFAULT_FONT, 'logo' => ['mode' => self::defaultLogoMode()]];

        return $look + $qr + $pv + match ($kind) {
            'return_receipt' => ['title' => 'RETURN RECEIPT', 'big_title' => true, 'header' => ['{business}', '{address}', 'PIN {tax_pin}'], 'footer' => ['We are sorry it was not right.'], 'show' => $sw],
            'guest_bill' => ['title' => 'GUEST BILL', 'big_title' => true, 'header' => ['{business}'], 'footer' => ['Thank you for dining with us!'], 'show' => $sw],
            'receipt' => ['title' => '{business}', 'big_title' => true, 'header' => ['{address}', 'Tel {phone}'], 'footer' => ['Thank you!'], 'show' => $sw],
            'tax_receipt' => ['title' => 'TAX INVOICE', 'big_title' => true, 'header' => ['{business}', '{address}', 'PIN {tax_pin}'], 'footer' => ['Thank you!'], 'show' => $sw],
            'kitchen' => ['title' => 'KITCHEN', 'big_title' => true, 'header' => [], 'footer' => [], 'show' => $sw],
            'kitchen_cancel' => ['title' => 'CANCEL', 'big_title' => true, 'header' => [], 'footer' => [], 'show' => $sw],
            'delivery' => ['title' => 'DELIVERY', 'big_title' => true, 'header' => ['{business}'], 'footer' => ['Please check the order before the rider leaves.'], 'show' => $sw],
            default => throw new ApiException('Unknown template.', 'NOT_FOUND', 404),
        };
    }

    public static function get(string $kind): array
    {
        $d = self::defaults($kind);
        $row = PrintTemplate::find($kind);

        return $row ? self::merge($kind, $d, (array) $row->settings) : $d;
    }

    private static function merge(string $kind, array $d, array $in): array
    {
        $out = $d;
        if (isset($in['title']) && is_string($in['title'])) {
            $out['title'] = mb_substr(trim($in['title']), 0, 60);
        }
        if (array_key_exists('big_title', $in)) {
            $out['big_title'] = (bool) $in['big_title'];
        }
        foreach (['header', 'footer'] as $k) {
            if (isset($in[$k]) && is_array($in[$k])) {
                $out[$k] = array_slice(array_map(fn ($l) => mb_substr(trim((string) $l), 0, str_starts_with(trim((string) $l), '{qr:') ? 240 : 80), array_values(array_filter($in[$k], fn ($l) => is_string($l) && trim($l) !== ''))), 0, 8);
            }
        }
        $f = (array) ($in['font'] ?? []);
        $out['font'] = [
            'family' => in_array($f['family'] ?? '', self::FONTS, true) ? $f['family'] : self::DEFAULT_FONT['family'],
            'size' => max(8, min(24, (int) ($f['size'] ?? self::DEFAULT_FONT['size']))),
            'printer_font' => ($f['printer_font'] ?? 'A') === 'B' ? 'B' : 'A',   // the printer's own Font A (normal) or Font B (smaller, more characters per line)
        ];
        $mode = (string) (((array) ($in['logo'] ?? []))['mode'] ?? self::defaultLogoMode());
        $out['logo'] = ['mode' => isset(self::LOGO_MODES[$mode]) ? $mode : 'stored'];
        if (array_key_exists('preview', $d)) {
            $out['preview'] = (bool) ($in['preview'] ?? $d['preview']);
        }
        if (array_key_exists('qr', $d)) {
            $out['qr'] = [];
            foreach (array_slice(array_values((array) ($in['qr'] ?? $d['qr'])), 0, 3) as $q) {
                $url = trim((string) ($q['url'] ?? ''));
                if ($url !== '') {
                    $out['qr'][] = ['label' => mb_substr(trim((string) ($q['label'] ?? '')), 0, 40), 'url' => mb_substr($url, 0, 200)];
                }
            }
        }
        foreach ((array) ($in['show'] ?? []) as $k => $v) {
            if (array_key_exists($k, $d['show'])) {
                $out['show'][$k] = (bool) $v;
            }
        }

        return $out;
    }

    /** Checks and normalises what the Templates screen sends (also used by the preview, so what you see is what is saved). */
    public static function clean(string $kind, array $in): array
    {
        if (! isset(self::KINDS[$kind])) {
            throw new ApiException('Unknown template.', 'NOT_FOUND', 404);
        }
        foreach (['header', 'footer'] as $k) {
            foreach ((array) ($in[$k] ?? []) as $line) {
                if (preg_match_all('/\{([a-z_]+)\}/', (string) $line, $m)) {
                    foreach ($m[1] as $tok) {
                        if (! in_array($tok, self::TOKENS, true) && ! in_array($tok, self::COMMANDS, true)) {
                            throw new ApiException('"{'.$tok.'}" is not a known field. Use: {'.implode('} {', array_merge(self::TOKENS, self::COMMANDS)).'}.', 'VALIDATION_FAILED', 422);
                        }
                    }
                }
            }
        }

        return self::merge($kind, self::defaults($kind), $in);
    }

    public static function save(string $kind, array $in, ?int $staffId): array
    {
        $s = self::clean($kind, $in);
        PrintTemplate::updateOrCreate(['kind' => $kind], ['settings' => $s, 'updated_by_staff_id' => $staffId]);

        return $s;
    }

    public static function reset(string $kind): void
    {
        isset(self::KINDS[$kind]) || throw new ApiException('Unknown template.', 'NOT_FOUND', 404);
        PrintTemplate::where('kind', $kind)->delete();
    }

    /** Fills {business}… in a header or footer line. */
    public static function fill(string $line, array $vars): string
    {
        // A line that is only a command becomes a control marker; EscPos draws the picture (and the plain copy shows a placeholder).
        if (preg_match('/^\s*\{logo\}\s*$/', $line)) {
            return "\x01logo";
        }
        if (preg_match('/^\s*\{qr(?::([^}]*))?\}\s*$/', $line, $m)) {
            return "\x01qr:".trim((string) ($m[1] ?? ''));
        }

        $v = $vars + ['business' => (string) config('pos.business_name', config('app.name')), 'address' => (string) config('pos.business.address', ''), 'phone' => (string) config('pos.business.phone', ''),
            'email' => (string) config('pos.business.email', ''), 'tax_pin' => (string) config('pos.business.tax_pin', ''), 'order' => '', 'date' => ''];

        // A line made of tokens that are all empty ("Tel {phone}" with no phone set) is left out rather than printed half empty.
        $any = false;
        $filled = false;
        $out = preg_replace_callback('/\{([a-z_]+)\}/', function ($m) use ($v, &$any, &$filled) {
            $any = true;
            $val = (string) ($v[$m[1]] ?? '');
            $filled = $filled || $val !== '';

            return $val;
        }, $line);

        return $any && ! $filled ? '' : trim($out);
    }
}
