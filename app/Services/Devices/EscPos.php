<?php

namespace App\Services\Devices;

use Mike42\Escpos\CapabilityProfile;
use Mike42\Escpos\PrintConnectors\DummyPrintConnector;
use Mike42\Escpos\PrintConnectors\MemoryPrintConnector;
use Mike42\Escpos\Printer;

/**
 * A fluent receipt builder on top of mike42/escpos-php. The library does the printer commands (alignment, emphasis,
 * sizes, code pages, cut, drawer pulse); it writes into memory, and the bytes are then sent by Transport so that
 * connection timeouts, retries and tests stay under our control instead of inside a print connector.
 *
 * Profile: "default" suits Epson-compatible printers. Use "simple" (ASCII only) for unknown brands whose code pages
 * print garbage, or a profile name from the library's list (for example "SP2000" for Star).
 */
class EscPos
{
    private object $connector;

    private Printer $printer;

    public function __construct(private readonly int $width = 42, string $profile = 'default')
    {
        $this->connector = class_exists(MemoryPrintConnector::class) ? new MemoryPrintConnector : new DummyPrintConnector;
        $this->printer = new Printer($this->connector, self::profile($profile));
        $this->ascii = $profile === 'simple';
    }

    private bool $ascii = false;

    /** A plain-text copy of what is printed (the virtual printer folder, e-mailed receipts and template previews use it). @var list<string> */
    private array $plain = [];

    private string $just = 'left';

    private function add(string $text, bool $padded = true): void
    {
        $text = rtrim($text, "\n");
        if ($padded && $this->just !== 'left' && mb_strlen($text) < $this->width) {
            $text = str_repeat(' ', (int) (($this->width - mb_strlen($text)) / ($this->just === 'center' ? 2 : 1))).$text;
        }
        $this->plain[] = $text;
    }

    private ?string $data = null;

    /** Read the bytes and close the library's printer, so its connector does not raise a "not finalized" notice (Laravel turns that into an exception when the builder is dropped). */
    private function finish(): void
    {
        if ($this->data === null) {
            $this->data = (string) $this->connector->getData();
            try {
                $this->printer->close();
            } catch (\Throwable) {
                // nothing left to release
            }
        }
    }

    public function __destruct()
    {
        $this->finish();
    }

    public function plain(): string
    {
        $this->finish();

        return implode("\n", $this->plain)."\n";
    }

    public static function profile(string $name): CapabilityProfile
    {
        try {
            return CapabilityProfile::load($name);
        } catch (\Throwable) {
            return CapabilityProfile::load('default');
        }
    }

    public function width(): int
    {
        return $this->width;
    }

    public function align(string $a): static
    {
        $this->just = in_array($a, ['center', 'right'], true) ? $a : 'left';
        $this->printer->setJustification(['center' => Printer::JUSTIFY_CENTER, 'right' => Printer::JUSTIFY_RIGHT][$a] ?? Printer::JUSTIFY_LEFT);

        return $this;
    }

    public function bold(bool $on): static
    {
        $this->printer->setEmphasis($on);

        return $this;
    }

    /** 1 = normal, 2 = double width and height. */
    public function size(int $n): static
    {
        $this->printer->setTextSize($n >= 2 ? 2 : 1, $n >= 2 ? 2 : 1);

        return $this;
    }

    /** Template settings the commands need: the logo mode and the first QR code (for a bare {qr}). */
    private array $tpl = [];

    public function template(array $tpl): static
    {
        $this->tpl = $tpl;
        if (($tpl['font']['printer_font'] ?? 'A') === 'B') {
            $this->printer->setFont(Printer::FONT_B);   // the printer's smaller built-in font
        }

        return $this;
    }

    /** "\x01logo" and "\x01qr:url|caption" are the template commands PrintTemplates::fill() leaves for the builder to draw. */
    private function command(string $text): bool
    {
        if (! str_starts_with($text, "\x01")) {
            return false;
        }
        $cmd = substr($text, 1);
        if ($cmd === 'logo') {
            $this->brand();   // a {logo} line in the header never prints a second logo
        } elseif (str_starts_with($cmd, 'qr:')) {
            [$url, $label] = array_pad(explode('|', substr($cmd, 3), 2), 2, '');
            if ($url === '') {
                $first = (array) (($this->tpl['qr'] ?? [])[0] ?? []);
                [$url, $label] = [(string) ($first['url'] ?? ''), (string) ($first['label'] ?? '')];
            }
            $url !== '' && $this->qr($url, trim($label));
        }

        return true;
    }

    private bool $logoDone = false;

    /** Prints the business logo as the very first thing on a customer-facing slip, whatever the header lines say. Does nothing twice. */
    public function brand(): static
    {
        if (! $this->logoDone) {
            $this->logoDone = true;
            $this->logo();
        }

        return $this;
    }

    /** The business logo. "stored": the printer prints the logo kept in its own memory (FS p). "image": the logo picture sent by the Back Office, drawn as a bitmap. */
    public function logo(): static
    {
        $mode = (string) ($this->tpl['logo']['mode'] ?? 'stored');
        if ($mode === 'off') {
            return $this;
        }
        $drawn = false;
        if ($mode === 'image' && ($uri = \App\Services\Sync\SyncConfig::logo()) && preg_match('#^data:image/(png|jpeg|webp);base64,(.+)$#', $uri, $m) && function_exists('imagecreatefromstring')) {
            $tmp = tempnam(sys_get_temp_dir(), 'logo');
            try {
                file_put_contents($tmp, base64_decode($m[2]));
                $this->printer->setJustification(Printer::JUSTIFY_CENTER);
                $this->printer->bitImage(\Mike42\Escpos\EscposImage::load($tmp, false, []));
                $drawn = true;
            } catch (\Throwable) {
                $drawn = false;   // no image library, or a picture the printer cannot take: nothing is printed rather than a broken line
            } finally {
                @unlink($tmp);
            }
        } elseif ($mode === 'stored') {
            $this->printer->setJustification(Printer::JUSTIFY_CENTER);
            $this->connector->write("\x1c\x70\x01\x00");   // print the NV bit image stored as number 1
            $drawn = true;
        }
        $this->printer->setJustification(['center' => Printer::JUSTIFY_CENTER, 'right' => Printer::JUSTIFY_RIGHT][$this->just] ?? Printer::JUSTIFY_LEFT);
        $drawn && $this->add('[ LOGO ]');

        return $this;
    }

    public function line(string $text = ''): static
    {
        if ($this->command($text)) {
            return $this;
        }
        $this->printer->text($this->clean($text)."\n");
        $this->add($this->clean($text));

        return $this;
    }

    /** Wraps long text to the paper width. */
    public function wrap(string $text, string $indent = ''): static
    {
        if ($this->command($text)) {
            return $this;
        }
        $room = max(8, $this->width - mb_strlen($indent));
        foreach (explode("\n", wordwrap($this->clean($text), $room, "\n", true)) as $l) {
            $this->printer->text($indent.$l."\n");
            $this->add($indent.$l, false);
        }

        return $this;
    }

    /** "left ........ right" on one line. At double size each character takes two columns, so pass a width-aware caller. */
    public function pair(string $left, string $right): static
    {
        $left = $this->clean($left);
        $right = $this->clean($right);
        $room = $this->width - mb_strlen($right) - 1;
        if (mb_strlen($left) > $room) {
            $left = mb_substr($left, 0, max(1, $room));
        }
        $this->printer->text($left.str_repeat(' ', max(0, $room - mb_strlen($left))).' '.$right."\n");
        $this->add($left.str_repeat(' ', max(0, $room - mb_strlen($left))).' '.$right, false);

        return $this;
    }

    public function rule(string $c = '-'): static
    {
        $this->printer->text(str_repeat($c, $this->width)."\n");
        $this->add(str_repeat($c, $this->width), false);

        return $this;
    }

    /** A QR code (the printer draws it) with its caption; the plain copy shows the caption and the address. */
    public function qr(string $data, string $label = '', int $size = 6): static
    {
        $data = mb_substr($data, 0, 300);
        try {
            $this->printer->qrCode($data, Printer::QR_ECLEVEL_M, max(3, min(10, $size)));
        } catch (\Throwable) {
            $this->printer->text($data."\n");   // a printer without QR support still gets the address
        }
        $this->plain[] = '';
        $this->add('[ QR code ]');
        $this->plain[] = $data;
        if ($label !== '') {
            $this->printer->text($this->clean($label)."\n");
            $this->add($this->clean($label));
        }

        return $this;
    }

    public function feed(int $n = 1): static
    {
        $this->printer->feed($n);
        for ($i = 0; $i < $n; $i++) {
            $this->plain[] = '';
        }

        return $this;
    }

    public function cut(): static
    {
        $this->printer->cut(Printer::CUT_PARTIAL, 3);

        return $this;
    }

    /**
     * The cash drawer kick. "escp" is the usual ESC p command (works on Epson, Star in Epson mode, most clones); "dle" is the real-time
     * DLE DC4 command that some printers answer instead. $pin 0 or 1 is the drawer connector, $onMs how long the pulse lasts.
     */
    public static function drawerKick(int $pin = 0, string $command = 'escp', int $onMs = 120): string
    {
        $pin = $pin === 1 ? 1 : 0;
        $onMs = max(20, min(500, $onMs));
        if ($command === 'dle') {
            return "\x10\x14\x01".chr($pin)."\x01";                       // DLE DC4 fn=1: pulse on pin, 1 x 100 ms
        }
        if ($command === 'escp_both') {
            return "\x1b\x70\x00".chr((int) ceil($onMs / 2))."\xf0\x1b\x70\x01".chr((int) ceil($onMs / 2))."\xf0";   // try both connectors
        }

        return "\x1b\x70".chr($pin).chr((int) ceil($onMs / 2)).chr((int) min(255, max(1, ceil($onMs * 2 / 2))));
    }

    /** The bytes to send. Read once, before the printer object is dropped. */
    public function bytes(): string
    {
        $this->finish();

        return $this->data;
    }

    /** Typographic punctuation is mapped to plain characters; with the "simple" profile everything is reduced to ASCII. */
    private function clean(string $s): string
    {
        $s = strtr($s, ['–' => '-', '—' => '-', '‘' => "'", '’' => "'", '“' => '"', '”' => '"', '…' => '...', '×' => 'x']);
        if ($this->ascii) {
            $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
            $s = preg_replace('/[^\x20-\x7E]/', '?', $t === false ? $s : $t);
        }

        return $s;
    }
}
