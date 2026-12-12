<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use App\Services\DiBrandingService;
use App\Services\ScopedProductEntitlementService;
use App\Support\QrImage;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use JsonException;

final class NativePraSandboxReceipt
{
    private const NEUTRAL = ['name' => 'TaxNest Connect', 'accent' => '#1d4ed8'];

    /** Never promote preview settings, host headers, quote text or client invoice fields to branding. */
    public static function brand(Company $company, int $branchId): array
    {
        $profiles = config('taxnest-connect.pra_sandbox_profiles', []);
        $brand = self::clean($profiles[$company->id.':'.$branchId]['receipt_brand'] ?? null);
        if ($brand === null || ! Schema::hasTable('scoped_product_entitlements')
            || ! app(ScopedProductEntitlementService::class)->allows($company, 'taxnest_connect', 'white_label')) {
            return self::NEUTRAL;
        }

        return $brand;
    }

    private static function clean(mixed $brand): ?array
    {
        if (! is_array($brand) || ! is_string($brand['name'] ?? null)
            || ! preg_match('/\A[^<>\p{C}]{1,80}\z/u', $brand['name']) || trim($brand['name']) === ''
            || ! is_string($brand['accent'] ?? null) || ! ($accent = DiBrandingService::sanitizeAccent($brand['accent']))) {
            return null;
        }

        return ['name' => trim($brand['name']), 'accent' => $accent];
    }

    /** Runs only after active grant/branch validation and original inbox digest verification. */
    public static function render(object $inbox, object $attempt): string
    {
        $result = NativePraSandboxOutcome::read($inbox, $attempt);
        abort_unless(($result['status'] ?? null) === 'pra_accepted'
            && is_string($result['request_digest'] ?? null) && is_string($attempt->request_encrypted), 409);
        try {
            $request = Crypt::decryptString($attempt->request_encrypted);
            abort_unless(hash_equals($result['request_digest'], hash('sha256', $request)), 409);
            $payload = json_decode($request, true, 32, JSON_THROW_ON_ERROR);
        } catch (DecryptException | JsonException) {
            abort(409, 'Original PRA receipt evidence is unavailable.');
        }
        abort_unless(($payload['USIN'] ?? null) === $attempt->merchant_reference
            && ($payload['POSID'] ?? null) === (int) $attempt->pra_pos_id, 409);
        $brand = isset($inbox->receipt_brand_snapshot)
            ? (ReceiptBrand::frozen($inbox) ?? self::NEUTRAL)
            : (self::clean($result['brand'] ?? null) ?? self::NEUTRAL);
        $number = $result['number'];
        $qr = QrImage::dataUri($number);
        abort_unless(str_starts_with($qr, 'data:image/png;base64,'), 503, 'Receipt QR rendering is unavailable.');

        return view('connect-developer.pra-sandbox-receipt', compact('brand', 'number', 'qr', 'payload'))->render();
    }
}
