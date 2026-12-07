<?php

namespace App\Http\Controllers\Health;

use App\Models\FbrPosTransaction;
use App\Services\LabIms\VendorFiscal;
use App\Services\LabImsOnboarding;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class LabImsReceiptController extends HealthPanelController
{
    public function index(Request $request, VendorFiscal $fiscal)
    {
        $invoices = $this->invoices();
        $validated = $request->validate(['bill' => ['nullable', 'string', 'regex:/\A[A-Za-z0-9_.-]{1,64}\z/']]);
        $bill = $validated['bill'] ?? '';
        $matches = $bill === '' ? collect() : $invoices->where('external_id_hash', hash('sha256', $bill))
            ->orderBy('branch_id')->orderBy('environment')->get([
                'company_id', 'branch_id', 'environment', 'reference', 'dispatch_link_id', 'frozen_digest',
                'mirror_transaction_id', 'mirror_invoice_number',
            ])
            ->map(fn ($record) => [
                'reference' => $record->reference,
                'branchId' => $record->branch_id,
                'environment' => $record->environment,
                'status' => $fiscal->statusForRecord($record)['status'],
            ]);

        return response()->view('health.lab.ims-receipts', compact('bill', 'matches'))
            ->header('Cache-Control', 'private, no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function show(string $reference, VendorFiscal $fiscal)
    {
        $record = $this->invoices()->where('reference', $reference)->first();
        abort_unless($record, 404);

        $result = $fiscal->statusForRecord($record);
        abort_unless($result['status'] === 'ims_local_accepted'
            && filled($result['fiscal_number']) && filled($result['qr_payload']), 409, __('lab_ims_receipt.unavailable'));

        $company = $this->company();
        $transaction = FbrPosTransaction::withoutGlobalScopes()->with(['items', 'creator'])
            ->where('company_id', $company->id)->where('branch_id', $record->branch_id)
            ->where('invoice_number', $record->mirror_invoice_number)
            ->where('fbr_requested_environment_snapshot', $record->environment)
            ->where('fbr_status', 'submitted')->where('fbr_invoice_number', $result['fiscal_number'])
            ->findOrFail($record->mirror_transaction_id);
        try {
            $payload = Crypt::decryptString($record->payload_encrypted);
        } catch (DecryptException) {
            abort(409, __('lab_ims_receipt.unavailable'));
        }
        $billId = json_decode($payload, true)['external_invoice_id'] ?? null;
        abort_unless(is_string($billId)
            && hash_equals($record->payload_hash, hash('sha256', $payload))
            && hash_equals($record->external_id_hash, hash('sha256', $billId)), 409, __('lab_ims_receipt.unavailable'));

        return response()->view('fbr-pos.receipt', [
            'company' => $company,
            'transaction' => $transaction,
            'khataSnapshot' => null,
            'pharmacyPrintBatch' => false,
            'receiptReturnUrl' => route('health.lab.ims-receipts'),
            'labImsBillId' => $billId,
            'labImsSandbox' => $record->environment === 'sandbox',
        ])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    private function invoices(): Builder
    {
        $company = $this->company();
        abort_unless($company && LabImsOnboarding::eligible($company)
            && Schema::hasTable('lab_ims_fiscal_vendor_invoices') && Schema::hasTable('lab_ims_dispatch_links'), 404);
        $branchIds = $this->branchBoundary();

        return DB::table('lab_ims_fiscal_vendor_invoices')->where('company_id', $company->id)
            ->whereIn('branch_id', DB::table('branches')->where('company_id', $company->id)
                ->when($branchIds !== null, fn ($query) => $query->whereIn('id', $branchIds))->select('id'));
    }
}
