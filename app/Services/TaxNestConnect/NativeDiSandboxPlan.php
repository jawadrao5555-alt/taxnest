<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use App\Services\DiInvoiceMath;
use App\Services\ScheduleEngine;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JsonException;

/**
 * Internal adapter for an already-authorized Connect inbox identity. Builds
 * only the native DI lines and their exact monetary projection; does not
 * reserve quota or a native invoice number, write inventory, or send to FBR.
 */
final class NativeDiSandboxPlan
{
    public function forOriginal(InvoiceIdentity $identity): array
    {
        if (config('taxnest-connect.enabled') !== true
            || $identity->service !== 'fbr_di' || $identity->environment !== 'sandbox'
            || ! Schema::hasTable('connect_di_links') || ! Schema::hasTable('connect_invoice_inbox')) {
            throw new DomainException('A Connect DI sandbox source is required.');
        }

        return DB::transaction(function () use ($identity): array {
            $company = Company::query()->whereKey($identity->companyId)->lockForUpdate()->first();
            $branch = DB::table('branches')->where('company_id', $identity->companyId)
                ->where('id', $identity->branchId)->where('is_active', true)->lockForUpdate()->first();
            if (! $company || ! $branch || $company->product_type !== 'di' || ! $company->isActive()
                || $company->status !== 'approved' || $company->fbr_environment !== 'sandbox') {
                throw new DomainException('The approved DI sandbox company and branch must match the original invoice.');
            }

            $inbox = DB::table('connect_invoice_inbox')->where('identity_hash', $identity->key())
                ->where('company_id', $company->id)->where('branch_id', $branch->id)
                ->where('environment', 'sandbox')->where('service', 'fbr_di')->lockForUpdate()->first();
            if (! $inbox || $inbox->status !== 'received' || $inbox->dispatch_intended
                || DB::table('connect_di_links')->where('inbox_id', $inbox->id)->lockForUpdate()->first()) {
                throw new DomainException('Only an unbound, unsent original invoice can be planned.');
            }

            try {
                $payload = json_decode(Crypt::decryptString($inbox->payload_encrypted), true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($payload) || ($payload['external_invoice_id'] ?? null) !== $identity->sourceInvoiceId
                    || ! hash_equals($inbox->payload_hash, InvoiceIdentity::digest($payload))) {
                    throw new DomainException('The original Connect invoice no longer matches.');
                }
            } catch (DecryptException | JsonException | \InvalidArgumentException $e) {
                throw new DomainException('The original Connect invoice cannot be verified.', previous: $e);
            }

            $payload = ($payload['schema_version'] ?? null) === DiSandboxInvoice::VERSION
                ? DiSandboxInvoice::normalize($payload) : UniversalInvoice::normalize($payload);
            $maps = config('taxnest-connect.di_sandbox_item_maps');
            $map = is_array($maps) ? ($maps[$company->id][$branch->id] ?? null) : null;
            if (! is_array($map) || $map === []) {
                throw new DomainException('A reviewed branch-specific DI item map is required.');
            }

            return $this->lines($company, $identity, $inbox, $payload, $map);
        }, 3);
    }

    private function lines(Company $company, InvoiceIdentity $identity, object $inbox, array $payload, array $map): array
    {
        $date = CarbonImmutable::parse($payload['issued_at'])->setTimezone('Asia/Karachi');
        if ($date->toDateString() > now('Asia/Karachi')->toDateString() || $payload['discount_amount'] !== '0.00') {
            throw new DomainException('Future dates and discounts require separate DI mapping.');
        }

        $standardRate = $company->getStandardTaxRateValue();
        $rate = number_format($standardRate, 2, '.', '');
        $lines = [];
        foreach ($payload['lines'] as $line) {
            $approved = $map[$line['item_code']] ?? null;
            if ($line['item_type'] !== 'goods' || ! is_array($approved)
                || ($approved['schedule_type'] ?? null) !== 'standard'
                || ($approved['tax_rate'] ?? null) !== $rate
                || ! preg_match('/\A(?!0000\.0000)[0-9]{4}\.[0-9]{4}\z/', is_string($approved['hs_code'] ?? null) ? $approved['hs_code'] : '')
                || ScheduleEngine::thirdScheduleRecommendation($approved['hs_code']) !== null
                || ! is_string($approved['description'] ?? null) || trim($approved['description']) === '' || mb_strlen($approved['description']) > 255
                || ! is_string($approved['default_uom'] ?? null) || trim($approved['default_uom']) === '' || mb_strlen($approved['default_uom']) > 100) {
                throw new DomainException('This DI preview requires an approved standard-rate goods mapping.');
            }
            $item = [
                'hs_code' => $approved['hs_code'],
                'description' => $approved['description'],
                'default_uom' => $approved['default_uom'],
                'schedule_type' => 'standard',
                'sale_type' => ScheduleEngine::mapSaleType('standard'),
                'tax_rate' => $rate,
                'quantity' => $line['quantity'],
                'price' => $line['unit_price'],
                'tax' => $line['tax_amount'],
            ];
            $computed = DiInvoiceMath::line($item);
            if (number_format($computed['salesTaxApplicable'], 2, '.', '') !== $line['tax_amount']
                || number_format($computed['totalValues'], 2, '.', '') !== $line['line_total']) {
                throw new DomainException('Native DI tax or total disagrees with the original invoice.');
            }
            $lines[] = $item;
        }
        if (ScheduleEngine::validateItems($lines, $standardRate) !== []) {
            throw new DomainException('The original invoice does not pass native DI schedule validation.');
        }
        $native = DiInvoiceMath::totals($lines);
        $totals = array_map(static fn (float $value): string => number_format($value, 2, '.', ''), $native);
        if ($totals !== ['value' => $payload['subtotal'], 'tax' => $payload['tax_amount'], 'amount' => $payload['invoice_total']]) {
            throw new DomainException('Native DI totals disagree with the original invoice.');
        }

        $plan = [
            'status' => 'plan_only',
            'environment' => 'sandbox',
            'service' => 'fbr_di',
            'reference' => $inbox->reference,
            'original_digest' => $inbox->payload_hash,
            'client_reference' => NativeDiSandboxBinding::nativeReference($identity),
            'invoice_date' => $date->toDateString(),
            'document_type' => 'Sale Invoice',
            'items' => $lines,
            'totals' => $totals,
        ];

        return $plan + ['plan_digest' => InvoiceIdentity::digest($plan)];
    }
}
