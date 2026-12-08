<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\PrintJob;
use App\Services\AuditLogger;
use App\Services\Devices\DeviceService;
use App\Services\Devices\PrintRenderer;
use App\Services\Devices\PrintService;
use App\Support\AuditEvents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

/** Reprint a receipt, print a tax receipt or a delivery ticket, or e-mail the receipt, for an order the person may see. */
class OrderDocumentController extends Controller
{
    private function may(Request $request, Order $order): void
    {
        $u = $request->user();
        if ((int) $order->waiter_id !== (int) $u->id && ! $u->hasPermission('F_AOT') && ! $u->isManager()) {
            throw new ApiException("That is another server's order.", 'FORBIDDEN', 403);
        }
    }

    public function print(Request $request, Order $order, string $kind, PrintService $printing, DeviceService $devices): JsonResponse
    {
        $this->may($request, $order);
        if (! in_array($kind, ['receipt', 'tax_receipt', 'delivery', 'return_receipt'], true)) {
            throw new ApiException('Unknown document.', 'NOT_FOUND', 404);
        }
        if ($kind === 'delivery' && $order->fulfilment !== 'delivery') {
            throw new ApiException('That is not a delivery order.', 'NOT_DELIVERY', 422);
        }
        $hasPrinter = (bool) $devices->forRole('receipt_printer');       // without a printer the document is still made, and shown on screen
        $in = $request->validate(['customer_name' => ['nullable', 'string', 'max:60'], 'customer_pin' => ['nullable', 'string', 'max:20']]);
        $again = \App\Models\PrintJob::where('order_id', $order->id)->where('kind', $kind)->exists();
        if ($again && in_array($kind, ['receipt', 'tax_receipt', 'return_receipt'], true)) {   // a second copy of a bill or receipt is a controlled act
            (new \App\Services\Orders\Authorization)->require($request->user(), ['BILL_REPRINT'], $request->input('authorizer_pin'), 'reprint a bill or receipt');
        }
        $job = $printing->queueDocument($order, $kind, $request->user()->id, array_filter(['customer_name' => $in['customer_name'] ?? null, 'customer_pin' => $in['customer_pin'] ?? null]));
        $job->refresh();
        $again && in_array($kind, ['receipt', 'tax_receipt', 'return_receipt'], true) && AuditLogger::log('document_reprinted', $order->id, ['kind' => $kind, 'job_id' => $job->id], null, $request->user()->id, ['entity_type' => 'order', 'entity_id' => $order->id]);

        return response()->json(['ok' => true, 'printed' => $job->status === 'printed', 'job_id' => $job->id, 'message' => $job->status === 'printed' ? 'Printed.' : ($hasPrinter ? ($job->last_error ?: 'Queued; it will keep retrying.') : 'No receipt printer is assigned, so it is shown on screen. Add a printer (or a virtual printer) in Tools to print.')], 201);
    }

    private const LABELS = ['kitchen' => 'Kitchen order (KOT)', 'kitchen_cancel' => 'Kitchen cancellation', 'guest_bill' => 'Bill', 'receipt' => 'Receipt', 'tax_receipt' => 'Tax receipt', 'delivery' => 'Delivery ticket', 'return_receipt' => 'Return receipt'];

    private function width(): int
    {
        return (int) config('pos.devices.paper_chars', 42);
    }

    /** Whether a bill or a receipt also opens on screen after it is printed (set on the Templates screen). Kitchen orders never do. */
    public function previewSettings(): JsonResponse
    {
        return response()->json(['ok' => true, 'bill' => (bool) (\App\Services\Devices\PrintTemplates::get('guest_bill')['preview'] ?? false), 'receipt' => (bool) (\App\Services\Devices\PrintTemplates::get('receipt')['preview'] ?? false)]);
    }

    /** Every bill, receipt, KOT and ticket made for this order, newest first, so it can be read on screen whether or not a printer is attached. */
    public function documents(Request $request, Order $order): JsonResponse
    {
        $this->may($request, $order);
        $jobs = PrintJob::where('order_id', $order->id)->whereIn('kind', array_keys(self::LABELS))->orderByDesc('id')->limit(40)->get();

        return response()->json(['ok' => true, 'order_id' => $order->id, 'documents' => $jobs->map(fn ($j) => ['id' => $j->id, 'kind' => $j->kind, 'label' => self::LABELS[$j->kind], 'status' => $j->status, 'at' => optional($j->created_at)->toIso8601String()])->values()]);
    }

    /** One document as the plain text that goes on the paper. */
    public function view(Request $request, PrintJob $job, PrintRenderer $renderer): JsonResponse
    {
        $order = Order::findOrFail($job->order_id);
        $this->may($request, $order);
        if (! isset(self::LABELS[$job->kind])) {
            throw new ApiException('That document cannot be shown.', 'NOT_FOUND', 404);
        }
        try {
            $text = $renderer->text($job, $this->width());
        } catch (\Throwable $e) {
            report($e);
            throw new ApiException('That document could not be drawn.', 'RENDER_FAILED', 422);
        }

        return response()->json(['ok' => true, 'id' => $job->id, 'kind' => $job->kind, 'label' => self::LABELS[$job->kind], 'status' => $job->status, 'order_id' => $job->order_id, 'text' => $text, 'font' => \App\Services\Devices\PrintTemplates::get($job->kind === 'test' ? 'receipt' : $job->kind)['font'] ?? null]);
    }

    /** A receipt, tax receipt or delivery ticket drawn straight from the order, without queueing anything. */
    public function preview(Request $request, Order $order, string $kind, PrintRenderer $renderer): JsonResponse
    {
        $this->may($request, $order);
        if (! in_array($kind, ['receipt', 'tax_receipt', 'delivery', 'return_receipt'], true)) {
            throw new ApiException('Unknown document.', 'NOT_FOUND', 404);
        }
        $text = $renderer->text(new PrintJob(['order_id' => $order->id, 'kind' => $kind, 'payload' => ['order_id' => $order->id]]), $this->width());

        return response()->json(['ok' => true, 'kind' => $kind, 'label' => self::LABELS[$kind], 'order_id' => $order->id, 'text' => $text, 'font' => \App\Services\Devices\PrintTemplates::get($kind)['font'] ?? null]);
    }

    public function email(Request $request, Order $order, PrintRenderer $renderer): JsonResponse
    {
        $this->may($request, $order);
        $in = $request->validate(['email' => ['required', 'email:rfc', 'max:120'], 'kind' => ['nullable', 'in:receipt,tax_receipt'], 'customer_name' => ['nullable', 'string', 'max:60'], 'customer_pin' => ['nullable', 'string', 'max:20']]);
        if (! in_array($order->status, ['closed', 'paid'], true) && $order->closed_at === null) {
            throw new ApiException('The receipt is available once the bill is paid.', 'ORDER_NOT_CLOSED', 409);
        }
        $kind = $in['kind'] ?? 'receipt';
        $text = $renderer->text(new PrintJob(['order_id' => $order->id, 'kind' => $kind, 'payload' => array_filter(['customer_name' => $in['customer_name'] ?? null, 'customer_pin' => $in['customer_pin'] ?? null])]), 42);
        $business = (string) config('pos.business_name', config('app.name'));
        try {
            Mail::raw($text, fn ($m) => $m->to($in['email'])->subject(($kind === 'tax_receipt' ? 'Tax receipt' : 'Your receipt').' #'.$order->id.' from '.$business));
        } catch (\Throwable $e) {
            report($e);
            throw new ApiException('The email could not be sent. Check the mail settings of this POS.', 'MAIL_FAILED', 502);
        }
        AuditLogger::log(AuditEvents::RECEIPT_EMAILED, $order->id, ['kind' => $kind, 'to_domain' => substr(strrchr($in['email'], '@') ?: '@', 1)], null, $request->user()->id);

        return response()->json(['ok' => true, 'message' => 'Receipt sent to '.$in['email'].'.']);
    }
}
