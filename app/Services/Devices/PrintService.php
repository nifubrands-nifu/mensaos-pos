<?php

namespace App\Services\Devices;

use App\Models\Device;
use App\Models\Order;
use App\Models\PrintJob;
use App\Services\AuditLogger;
use App\Support\AuditEvents;
use Illuminate\Support\Facades\DB;

/**
 * Sends print jobs to real printers. A job is "printed" only after the bytes were written to the printer;
 * until then it stays pending (retrying with a growing delay) and finally "failed", visible on the Tools screen
 * with its last error. Nothing here ever throws into an order: a printer problem is a job problem.
 */
class PrintService
{
    public const ROLE_FOR_KIND = ['kitchen' => 'kitchen_printer', 'kitchen_cancel' => 'kitchen_printer', 'receipt' => 'receipt_printer', 'guest_bill' => 'receipt_printer', 'tax_receipt' => 'receipt_printer', 'delivery' => 'receipt_printer', 'return_receipt' => 'receipt_printer'];

    /** Kitchen tickets older than this are not printed late by the worker: the food would be cooked for nobody. */
    public const KITCHEN_STALE_MINUTES = 30;

    public function __construct(private readonly DeviceService $devices, private readonly PrintRenderer $renderer, private readonly PrinterRouting $routing) {}

    /** Tries to print one job now (used right after an order is sent, and by the worker). Returns whether it printed. */
    public function attempt(int $jobId): bool
    {
        try {
            return $this->run($jobId);
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    private function run(int $jobId): bool
    {
        // Claim the job: only one caller wins, so a worker and an inline attempt can never both print it.
        $claimed = PrintJob::where('id', $jobId)->where('status', 'pending')
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->update(['next_attempt_at' => now()->addSeconds(60)]);
        if ($claimed !== 1) {
            return false;
        }
        $job = PrintJob::find($jobId);
        $role = self::ROLE_FOR_KIND[$job->kind] ?? null;
        if (! $role) {
            $job->update(['next_attempt_at' => null]);

            return false;   // not a printable kind (barcode labels etc.)
        }
        $route = $this->routing->forJob($job, $role);
        $device = $route['main'] ?? $route['backup'];   // a backup alone still prints when no main printer is set
        if (! $device) {
            // Not an attempt: nothing was tried. The job waits until a printer is assigned.
            $job->update(['last_error' => 'No '.strtolower(config("pos.devices.roles.$role.label", $role)).' is assigned.', 'next_attempt_at' => null]);

            return false;
        }
        if (in_array($job->kind, ['kitchen', 'kitchen_cancel'], true) && $job->created_at && $job->created_at->lt(now()->subMinutes(self::KITCHEN_STALE_MINUTES))) {
            $job->update(['status' => 'failed', 'next_attempt_at' => null, 'last_error' => 'Too old to print automatically. Use Retry if the kitchen still needs it.']);
            AuditLogger::log(AuditEvents::PRINT_FAILED, $job->order_id, ['print_job_id' => $job->id, 'reason' => 'stale'], null, null, ['entity_type' => 'print_job', 'entity_id' => $job->id]);

            return false;
        }

        $note = null;
        try {
            $this->deliver($device, $job);
        } catch (DeviceException $e) {
            // The main printer failed: the backup (when one is set) prints in its place, so nothing is lost.
            $backup = $route['backup'];
            if (! $backup || $backup->id === $device->id) {
                $this->failed($job, $device, $e->getMessage());

                return false;
            }
            try {
                $this->deliver($backup, $job);
            } catch (DeviceException $e2) {
                $this->failed($job, $device, $e->getMessage().' Backup '.$backup->name.' also failed: '.$e2->getMessage());

                return false;
            }
            $note = $device->name.' failed ('.mb_substr($e->getMessage(), 0, 120).'); printed on backup '.$backup->name.'.';
            AuditLogger::log(AuditEvents::PRINT_BACKUP_USED, $job->order_id, ['print_job_id' => $job->id, 'main' => $device->id, 'backup' => $backup->id, 'error' => $e->getMessage()], null, null, ['entity_type' => 'print_job', 'entity_id' => $job->id]);
            $device = $backup;
        }
        // Duplicate printers print a copy once. A copy that fails does not repeat the main print, so it is only noted.
        $missed = [];
        foreach ($route['duplicates'] as $dup) {
            if ($dup->id === $device->id) {
                continue;
            }
            try {
                $this->deliver($dup, $job);
            } catch (DeviceException $e) {
                $missed[] = $dup->name.': '.mb_substr($e->getMessage(), 0, 80);
            }
        }
        $note = trim(($note ?? '').($missed ? ' Copy not printed on '.implode('; ', $missed).'.' : ''));
        $job->update(['status' => 'printed', 'printed_at' => now(), 'device_id' => $device->id, 'last_error' => $note !== '' ? mb_substr($note, 0, 250) : null, 'next_attempt_at' => null, 'attempts' => $job->attempts + 1]);

        return true;
    }

    /** Writes the job to one printer. @throws DeviceException */
    private function deliver(Device $device, PrintJob $job): void
    {
        $chars = (int) $device->setting('paper_chars', config('pos.devices.paper_chars', 42));
        if ($device->driver === 'file') {
            $this->devices->writeText($device, $this->renderer->text($job, $chars), $job->kind, $job->order_id);

            return;
        }
        $this->devices->send($device, $this->renderer->render($job, $chars, (string) $device->setting('profile', 'default')));
    }

    private function failed(PrintJob $job, Device $device, string $message): void
    {
        $attempts = $job->attempts + 1;
        $max = (int) config('pos.devices.print_max_attempts', 6);
        $delays = (array) config('pos.devices.print_backoff_seconds', [5, 15, 60]);
        $gaveUp = $attempts >= $max;
        $job->update([
            'attempts' => $attempts, 'last_error' => mb_substr($message, 0, 250), 'device_id' => $device->id,
            'status' => $gaveUp ? 'failed' : 'pending',
            'next_attempt_at' => $gaveUp ? null : now()->addSeconds($delays[min($attempts - 1, count($delays) - 1)]),
        ]);
        $gaveUp && AuditLogger::log(AuditEvents::PRINT_FAILED, $job->order_id, ['print_job_id' => $job->id, 'attempts' => $attempts, 'error' => $job->last_error], null, null, ['entity_type' => 'print_job', 'entity_id' => $job->id]);
    }

    /** Called by the scheduler every minute. @return array{tried: int, printed: int} */
    public function work(int $limit = 50): array
    {
        $ids = PrintJob::where('status', 'pending')->whereIn('kind', array_keys(self::ROLE_FOR_KIND))
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->orderBy('id')->limit($limit)->pluck('id');
        $printed = 0;
        foreach ($ids as $id) {
            $this->attempt($id) && $printed++;
        }

        return ['tried' => $ids->count(), 'printed' => $printed];
    }

    /** Puts a failed or waiting job back in the queue and tries it now. @return array{ok: bool, message: string} */
    public function retry(PrintJob $job, ?int $actor = null): array
    {
        if ($job->status === 'printed') {
            return ['ok' => false, 'message' => 'That job already printed.'];
        }
        $job->update(['status' => 'pending', 'attempts' => 0, 'next_attempt_at' => null, 'last_error' => null]);
        AuditLogger::log(AuditEvents::PRINT_RETRIED, $job->order_id, ['print_job_id' => $job->id], null, $actor, ['entity_type' => 'print_job', 'entity_id' => $job->id]);
        $ok = $this->attempt($job->id);
        $job->refresh();

        return ['ok' => $ok, 'message' => $ok ? 'Printed.' : ($job->last_error ?: 'Not printed yet; it will keep retrying.')];
    }

    /** Queues a receipt for a closed order. $force makes a reprint even if one printed before. */
    public function queueReceipt(Order $order, ?int $actor = null): PrintJob
    {
        $job = PrintJob::create(['order_id' => $order->id, 'kind' => 'receipt', 'status' => 'pending', 'created_by_staff_id' => $actor, 'payload' => ['order_id' => $order->id]]);
        DB::afterCommit(fn () => $this->attempt($job->id));

        return $job;
    }

    /** Queues a tax receipt, a delivery ticket or another receipt-printer document for an order. @param array<string, mixed> $payload */
    public function queueDocument(Order $order, string $kind, ?int $actor = null, array $payload = []): PrintJob
    {
        if (! in_array($kind, ['receipt', 'tax_receipt', 'delivery', 'return_receipt'], true)) {
            throw new \InvalidArgumentException('Unknown document.');
        }
        $job = PrintJob::create(['order_id' => $order->id, 'kind' => $kind, 'status' => 'pending', 'created_by_staff_id' => $actor, 'payload' => $payload + ['order_id' => $order->id]]);
        DB::afterCommit(fn () => $this->attempt($job->id));

        return $job;
    }

    /** Queues the return receipt for money paid back on a closed order. @param list<int> $refundIds @param array<string, mixed> $extra */
    public function queueReturnReceipt(Order $order, array $refundIds, ?int $actor = null, array $extra = []): PrintJob
    {
        return $this->queueDocument($order, 'return_receipt', $actor, $extra + ['refund_ids' => array_values($refundIds)]);
    }

    /** Right after commit, try a job once without ever disturbing the caller. */
    public function attemptAfterCommit(int $jobId): void
    {
        DB::afterCommit(fn () => $this->attempt($jobId));
    }
}
