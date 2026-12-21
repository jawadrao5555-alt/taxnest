<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\InvoiceZipExport;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Rendered invoice PDFs, kept on disk between downloads.
 *
 * Rendering is what makes a bulk download slow. Measured on the live server,
 * one invoice costs roughly two seconds of CPU while several renderers are
 * running, so a distributor's 6,000 filed invoices is about an hour of work —
 * an hour the shop paid again every single time it asked for the same
 * documents, none of which can change once they are filed.
 *
 * So a PDF is rendered once and kept. A cached file counts as current only
 * while it is newer than the invoice it was made from, which means an edited
 * invoice re-renders by itself and a stale document can never be handed back.
 *
 * The whole cache is small: every filed invoice on the platform is a few
 * hundred megabytes together, against an unlimited account quota.
 */
class InvoicePdfCacheService
{
    /**
     * When the buyer-facing template last changed in a way the buyer can see.
     *
     * A cached PDF is only checked against the invoice it was made from, so a
     * redesign of the document would otherwise keep being served from disk for
     * every invoice nobody has edited since — two shops could hold the same
     * invoice number in two different layouts. Bump this to the moment of the
     * change (unix seconds) whenever the printed document itself changes, and
     * every cached file older than it re-renders on its next download.
     *
     * Do NOT wire this to the Blade file's mtime: a deploy rewrites file times,
     * which would silently re-render a distributor's whole archive on releases
     * that never touched the invoice.
     *
     * 2026-08-26: head-office name/address removed from a branch invoice;
     * later the same day, the printed invoice number became the short own
     * number (D0036) instead of the long registration-prefixed one.
     */
    public const TEMPLATE_CHANGED_AT = 1787735912;

    public static function dir(int $companyId): string
    {
        return 'invoice-pdfs/company_' . $companyId;
    }

    public static function path(int $companyId, int $invoiceId): string
    {
        return Storage::disk('local')->path(self::dir($companyId) . '/' . $invoiceId . '.pdf');
    }

    private static function supplyDatePath(int $companyId, int $invoiceId): string
    {
        return Storage::disk('local')->path(self::dir($companyId) . '/' . $invoiceId . '-supply-date-v1.pdf');
    }

    private static function renderPath(Invoice $invoice): string
    {
        // Use a separate versioned file for affected invoices. An old worker
        // can still render up to deployment time, so a clock cutoff is unsafe.
        $differentDate = $invoice->invoice_date && $invoice->created_at
            && \Illuminate\Support\Carbon::parse($invoice->invoice_date)->toDateString() !== $invoice->created_at->toDateString();

        return $differentDate
            ? self::supplyDatePath((int) $invoice->company_id, (int) $invoice->id)
            : self::path((int) $invoice->company_id, (int) $invoice->id);
    }

    /** The cached PDF for this invoice, or null when it is missing or stale. */
    public static function currentPath(Invoice $invoice): ?string
    {
        $path = self::renderPath($invoice);

        if (!@filesize($path)) {
            return null;
        }

        $changedAt = max(
            (int) ($invoice->updated_at?->getTimestamp() ?? 0),
            (int) ($invoice->created_at?->getTimestamp() ?? 0),
            self::TEMPLATE_CHANGED_AT
        );

        // Rendered before the invoice last changed: what is on disk shows the
        // old figures, and handing a shop a stale tax document is worse than
        // making it wait.
        return @filemtime($path) >= $changedAt ? $path : null;
    }

    /**
     * The cached PDF for this invoice, rendering it first if needed.
     *
     * The write is atomic: several workers fill this directory while a
     * download reads from it, and a half-written PDF must never be mistaken
     * for a finished one.
     *
     * @return array{path:string,size:int,rendered:bool}
     */
    public static function ensure(Invoice $invoice): array
    {
        $existing = self::currentPath($invoice);

        if ($existing !== null) {
            return ['path' => $existing, 'size' => (int) filesize($existing), 'rendered' => false];
        }

        Storage::disk('local')->makeDirectory(self::dir((int) $invoice->company_id));

        $path = self::renderPath($invoice);

        // Stamped with the moment the rendering began, not the moment it
        // finished. An invoice edited while its PDF was being drawn would
        // otherwise end up with a file newer than the edit — and that stale
        // rendering would be handed out as the shop's tax document forever.
        $readAt = time();

        // DomPDF copies every embedded image (our QR and the FBR mark both
        // arrive as data URIs) into a temp file, and only deletes them at the
        // very END of a successful render. A render that throws leaves them
        // behind for good, and nothing else ever cleans them up.
        //
        // That is how a broken render turned into a disk emergency once
        // already: the orphans were invisible inside the account's private
        // /tmp, and half a million of them reached 7.9 GB. Whatever happens
        // below, the images this render pulled in go with it.
        try {
            $bytes = InvoicePdfService::renderBw($invoice)->output();
        } finally {
            \Dompdf\Image\Cache::clear();
        }

        $tmp = $path . '.' . getmypid() . '.part';

        if (@file_put_contents($tmp, $bytes) === false || !@rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException('Could not write the rendered invoice PDF to disk.');
        }

        @touch($path, $readAt);

        // It rendered, so whatever was wrong before is over.
        @unlink(self::failMarkerPath((int) $invoice->company_id, (int) $invoice->id));

        return ['path' => $path, 'size' => strlen($bytes), 'rendered' => true];
    }

    /**
     * Where a failed render leaves its note.
     *
     * The background warmer walks every invoice on the platform every few
     * minutes. Without a memory of failure it re-attempts an invoice that
     * cannot render, forever — which is not merely wasted CPU: each attempt
     * costs a leaked temp file and a line in the log. One unrenderable
     * invoice filled a 105 MB log file with the same sentence.
     */
    public static function failMarkerPath(int $companyId, int $invoiceId): string
    {
        return self::path($companyId, $invoiceId) . '.fail';
    }

    /** Note that this invoice would not render, so the warmer can leave it alone for a while. */
    public static function markFailed(Invoice $invoice): void
    {
        Storage::disk('local')->makeDirectory(self::dir((int) $invoice->company_id));
        @file_put_contents(self::failMarkerPath((int) $invoice->company_id, (int) $invoice->id), (string) time());
    }

    /**
     * Has this invoice failed to render recently enough that retrying now is
     * just going to fail again?
     *
     * A real fix (a missing extension restored, a bad character removed) is a
     * deploy or a support call away, not seconds away — so the cooldown is
     * measured in hours. Anyone who actually asks for the document still gets
     * a fresh attempt; this only holds back the background pass.
     */
    public static function recentlyFailed(int $companyId, int $invoiceId, int $cooldownSeconds = 21600): bool
    {
        $at = @filemtime(self::failMarkerPath($companyId, $invoiceId));

        return $at !== false && $at > (time() - $cooldownSeconds);
    }

    public static function forget(int $companyId, int $invoiceId): void
    {
        @unlink(self::path($companyId, $invoiceId));
        @unlink(self::supplyDatePath($companyId, $invoiceId));
    }

    /** @return array{files:int,bytes:int} */
    public static function usage(int $companyId): array
    {
        $files = 0;
        $bytes = 0;

        foreach (glob(Storage::disk('local')->path(self::dir($companyId)) . '/*.pdf') ?: [] as $file) {
            $files++;
            $bytes += (int) @filesize($file);
        }

        return ['files' => $files, 'bytes' => $bytes];
    }

    /**
     * Drop cached PDFs nobody has wanted for a long time.
     *
     * Nothing is lost by pruning — a pruned invoice simply renders again the
     * next time somebody asks for it.
     */
    public static function prune(int $days = 180): int
    {
        $cutoff = time() - ($days * 86400);
        $removed = 0;

        // A company with a prepared download may be streaming from these files
        // right now; deleting one mid-download breaks the archive in the
        // shop's hands. Their PDFs are left alone until the export expires.
        $busy = InvoiceZipExport::whereIn('status', ['queued', 'processing', 'ready'])
            ->pluck('company_id')
            ->unique()
            ->map(fn ($id) => 'company_' . $id)
            ->all();

        foreach (glob(Storage::disk('local')->path('invoice-pdfs') . '/company_*/*.pdf') ?: [] as $file) {
            if (in_array(basename(dirname($file)), $busy, true)) {
                continue;
            }

            if ((int) @filemtime($file) < $cutoff && @unlink($file)) {
                $removed++;
            }
        }

        // Failure notes are tiny, but they must not outlive their usefulness:
        // a stale one would keep an invoice out of the warmer long after
        // whatever broke it was fixed.
        foreach (glob(Storage::disk('local')->path('invoice-pdfs') . '/company_*/*.fail') ?: [] as $file) {
            if ((int) @filemtime($file) < (time() - 86400)) {
                @unlink($file);
            }
        }

        if ($removed > 0) {
            Log::info('Invoice PDF cache pruned', ['files' => $removed, 'older_than_days' => $days]);
        }

        return $removed;
    }
}
