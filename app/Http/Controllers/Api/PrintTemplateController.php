<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\Devices\PrintRenderer;
use App\Services\Devices\PrintTemplates;
use App\Support\AuditEvents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The Templates screen: edit, preview before saving, save, back to the programmed default. Needs TEMPLATE_MANAGE (route group). */
class PrintTemplateController extends Controller
{
    public function index(): JsonResponse
    {
        $out = [];
        foreach (PrintTemplates::KINDS as $kind => $label) {
            $out[] = ['kind' => $kind, 'label' => $label, 'settings' => PrintTemplates::get($kind), 'defaults' => PrintTemplates::defaults($kind), 'switches' => PrintTemplates::SWITCHES[$kind],
                'supports_qr' => in_array($kind, PrintTemplates::QR_KINDS, true), 'customised' => \App\Models\PrintTemplate::where('kind', $kind)->exists()];
        }

        return response()->json(['ok' => true, 'templates' => $out, 'tokens' => PrintTemplates::TOKENS,
            'commands' => PrintTemplates::COMMANDS, 'fonts' => PrintTemplates::FONTS, 'logo_modes' => PrintTemplates::LOGO_MODES,
            'note' => 'Put {logo} or {qr:https://…} alone on a line in the heading lines or the bottom lines to print a logo or a QR code exactly there. Fonts apply on screen and in PDFs; a thermal printer uses its own built-in font A or B.']);
    }

    /** What the template would print with the settings as they are on screen; nothing is saved. */
    public function preview(Request $request, string $kind, PrintRenderer $renderer): JsonResponse
    {
        $in = $request->validate(['settings' => ['required', 'array'], 'width' => ['nullable', 'integer', 'min:24', 'max:80']]);

        return response()->json(['ok' => true, 'text' => $renderer->preview($kind, $in['settings'], (int) ($in['width'] ?? config('pos.devices.paper_chars', 42))), 'font' => PrintTemplates::clean($kind, $in['settings'])['font']]);
    }

    public function save(Request $request, string $kind): JsonResponse
    {
        $in = $request->validate(['settings' => ['required', 'array']]);
        $s = PrintTemplates::save($kind, $in['settings'], $request->user()->id);
        AuditLogger::log(AuditEvents::PRINT_TEMPLATE_SAVED, null, ['kind' => $kind], null, $request->user()->id);

        return response()->json(['ok' => true, 'settings' => $s]);
    }

    public function reset(Request $request, string $kind): JsonResponse
    {
        PrintTemplates::reset($kind);
        AuditLogger::log(AuditEvents::PRINT_TEMPLATE_SAVED, null, ['kind' => $kind, 'reset' => true], null, $request->user()->id);

        return response()->json(['ok' => true, 'settings' => PrintTemplates::defaults($kind)]);
    }
}
