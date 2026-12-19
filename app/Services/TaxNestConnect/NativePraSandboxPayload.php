<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use App\Models\PosTransaction;
use App\Models\PosTransactionItem;
use App\Services\PraIntegrationService;
use Carbon\CarbonImmutable;

/** No native POS row is persisted or made visible to the legacy PRA retry worker. */
final class NativePraSandboxPayload
{
    public static function build(Company $company, int $branchId, string $reference, array $invoice): array
    {
        abort_unless($company->pra_environment === 'sandbox', 409);

        return self::project($company, $branchId, $reference, $invoice, config('taxnest-connect.pra_sandbox_profiles', []));
    }

    public static function production(Company $company, int $branchId, string $reference, array $invoice): array
    {
        abort_unless($company->pra_environment === 'production', 409);

        return self::project($company, $branchId, $reference, $invoice, config('taxnest-connect.pra_production_profiles', []));
    }

    private static function project(Company $company, int $branchId, string $reference, array $invoice, mixed $profiles): array
    {
        $profile = is_array($profiles) ? ($profiles[$company->id.':'.$branchId] ?? null) : null;
        abort_unless(is_array($profile) && is_int($profile['pos_id'] ?? null)
            && $profile['pos_id'] > 0 && (string) $profile['pos_id'] === (string) $company->pra_pos_id, 409,
            'No matching PRA branch profile.');
        abort_unless(($company->pra_connection_mode ?? 'cloud') === 'cloud'
            && ! $company->agentHandlesPra() && ! $company->pra_proxy_url && $company->praReportingActive(), 409,
            'Direct PRA reporting is unavailable.');
        abort_unless(in_array($invoice['payment_method'], ['card', 'cash'], true), 422,
            'This PRA adapter supports cash or card settlement.');

        $plan = UniversalImsPlan::fromInvoice($invoice);
        $sale = (new PosTransaction)->forceFill($plan['transaction'] + [
            'company_id' => $company->id,
            'branch_id' => $branchId,
            'invoice_number' => 'TC-'.$reference,
            'created_at' => CarbonImmutable::parse($invoice['issued_at'])->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'),
        ]);
        $items = [];
        $maps = $profile['services'] ?? null;
        foreach ($invoice['lines'] as $i => $line) {
            $map = is_array($maps) ? ($maps[$line['item_code']] ?? null) : null;
            abort_unless($line['item_type'] === 'service' && strlen($line['item_code']) <= 50 && is_array($map) && ($map['rate'] ?? null) === $line['tax_rate']
                && is_string($map['name'] ?? null) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9 ]{0,149}\z/', $map['name'])
                && is_string($map['pct'] ?? null) && preg_match('/\A[0-9]{8}\z/', $map['pct'])
                && ($line['pct_code'] === null || $line['pct_code'] === $map['pct']), 422,
                'PRA line classification does not match the approved branch service.');
            $item = $plan['items'][$i];
            $items[] = (new PosTransactionItem)->forceFill([
                'item_name' => $map['name'], 'quantity' => $item['quantity'], 'unit_price' => $item['unit_price'],
                'subtotal' => $item['subtotal'], 'allocated_discount' => $item['item_discount'],
                // Supply native frozen bases so rounding an allocated discount per unit cannot change a submitted line.
                'taxable_base' => $item['is_tax_exempt'] ? '0.00' : $item['subtotal'],
                'exempt_base' => $item['is_tax_exempt'] ? $item['subtotal'] : '0.00',
                'tax_amount' => $item['tax_amount'], 'tax_rate' => $item['tax_rate'], 'is_tax_exempt' => $item['is_tax_exempt'],
            ]);
        }
        $sale->setRelation('items', collect($items));
        $payload = (new PraIntegrationService($company))->generateProjectedSalePayload($sale);
        abort_unless(count($payload['Items']) === count($invoice['lines']), 422);
        foreach ($payload['Items'] as $i => &$item) {
            $line = $invoice['lines'][$i];
            $item['ItemCode'] = $line['item_code'];
            $item['PCTCode'] = $maps[$line['item_code']]['pct'];
            abort_unless(number_format($item['TotalAmount'], 2, '.', '') === $line['line_total']
                && number_format($item['TaxCharged'], 2, '.', '') === $line['tax_amount'], 422,
                'Native PRA rounding changed this finalized invoice.');
        }
        unset($item);

        return $payload;
    }
}
