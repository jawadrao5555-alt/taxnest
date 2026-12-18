<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use App\Models\SystemSetting;
use App\Services\PraIntegrationService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use JsonException;

final class ProductionPraDispatch
{
    public function __construct(private PaidInvoiceUsage $usage) {}

    public static function profileReady(Company $company, int $branch): bool
    {
        $profiles = config('taxnest-connect.pra_production_profiles', []);
        $profile = is_array($profiles) ? ($profiles[$company->id.':'.$branch] ?? null) : null;

        return SystemSetting::get('demo_mode', 'false') !== 'true'
            && $company->pra_environment === 'production'
            && ($company->pra_connection_mode ?? 'cloud') === 'cloud'
            && ! $company->agentHandlesPra() && ! $company->pra_proxy_url && $company->praReportingActive()
            && preg_match('/\A[!-~]{8,512}\z/', (new PraIntegrationService($company))->getToken())
            && is_int($profile['pos_id'] ?? null) && $profile['pos_id'] > 0
            && (string) $profile['pos_id'] === (string) $company->pra_pos_id
            && is_array($profile['services'] ?? null) && $profile['services'] !== [];
    }

    public function submit(?string $token, array $input, bool $diagnostics = false): array
    {
        // No outer transaction may roll back the sole durable claim after HTTP.
        abort_unless(DB::transactionLevel() === 0, 503);
        $send = ProductionGrant::run($token, 'pra_eims', function ($grant, Company $company) use ($input, $diagnostics) {
            $invoice = DeveloperInvoiceDiagnostic::validatePayload(fn () => UniversalImsPlan::normalize($input), $diagnostics);
            $identity = self::identity($grant, $invoice['external_invoice_id']);
            $existing = DB::table('connect_invoice_inbox')->where('identity_hash', $identity->key())->lockForUpdate()->first();
            if ($existing) {
                InvoiceIdentity::assertReplay($existing->payload_hash, InvoiceIdentity::digest($invoice));
                return null;
            }

            abort_unless(app()->environment('production') && config('taxnest-connect.pra_cloud_production') === true, 404);
            abort_unless(ProductionPurchaseAdmission::usageEnabled($identity->companyId), 409);
            abort_unless(ProductionGrant::reviewed($grant) && self::profileReady($company, $identity->branchId), 409);
            $native = new PraIntegrationService($company);
            $url = $native->getApiUrl();
            abort_unless(PraIntegrationService::trustedCloudApiUrl($url)
                && parse_url($url, PHP_URL_PATH) === '/ims/production/api/Live/PostData', 409);

            $inbox = $this->usage->admit($identity, $invoice, (int) $grant->id, (int) $grant->generation);
            $payload = NativePraSandboxPayload::production($company, $identity->branchId, $inbox->reference, $invoice);
            $request = json_encode($payload, JSON_THROW_ON_ERROR);
            $attemptId = DB::table('connect_pra_attempts')->insertGetId([
                'inbox_id' => $inbox->id,
                'pra_pos_id' => $payload['POSID'],
                'merchant_reference' => $payload['USIN'],
                'merchant_reference_key' => hash('sha256', strtoupper($payload['USIN'])),
                'request_encrypted' => Crypt::encryptString($request),
                'created_at' => now(),
            ]);

            return [$identity, $inbox, $attemptId, $url, $native->getToken(), $request, $payload];
        });

        if ($send !== null) {
            [$identity, $inbox, $attemptId, $url, $bearer, $request, $payload] = $send;
            try {
                $response = Http::withToken($bearer)->acceptJson()->connectTimeout(3)->timeout(8)
                    ->withoutRedirecting()->withBody($request, 'application/json')->post($url);
                if ($response->successful()) {
                    $this->saveOriginal($identity, $inbox, $attemptId, $request, $payload, $response->body());
                }
            } catch (ConnectionException) {
                // No second POST. Only a saved original can resolve an ambiguous result.
            }
        }

        return $this->recover($token, $input['external_invoice_id']);
    }

    private static function identity(object $grant, string $external): InvoiceIdentity
    {
        return new InvoiceIdentity((int) $grant->company_id, (int) $grant->branch_id, 'production', 'pra_eims', $external);
    }

    private function saveOriginal(InvoiceIdentity $identity, object $inbox, int $attemptId, string $request, array $payload, string $body): void
    {
        // Bound the encrypted evidence to the existing MariaDB TEXT column.
        $outcome = strlen($body) <= 16384 ? NativePraSandboxOutcome::fromBody($body, $payload, 'production') : null;
        if (! $outcome) {
            return;
        }
        $proof = [
            'identity' => $inbox->identity_hash, 'payload' => $inbox->payload_hash, 'reference' => $inbox->reference,
            'request_digest' => hash('sha256', $request), 'response' => base64_encode($body),
        ];
        try {
            DB::transaction(function () use ($identity, $inbox, $attemptId, $proof, $outcome) {
                Company::withoutGlobalScopes()->whereKey($identity->companyId)->lockForUpdate()->firstOrFail();
                $saved = DB::table('connect_pra_attempts')->where('id', $attemptId)->where('inbox_id', $inbox->id)
                    ->whereNull('outcome_encrypted')->update([
                        'outcome_encrypted' => Crypt::encryptString(json_encode($proof, JSON_THROW_ON_ERROR)),
                        'fiscal_key' => self::fiscalKey($outcome['number']),
                    ]);
                if ($saved === 1 && $outcome['number'] !== null) {
                    DB::table('connect_invoice_inbox')->where('id', $inbox->id)->update(['updated_at' => now()]);
                    $this->usage->recordAcceptedPos($identity);
                }
            }, 3);
        } catch (UniqueConstraintViolationException) {
            // A repeated production fiscal number cannot prove a second sale.
        }
    }

    private static function fiscalKey(?string $number): ?string
    {
        return $number === null ? null : hash('sha256', 'production:'.strtoupper($number));
    }

    public function recover(?string $token, string $external): array
    {
        return ProductionGrant::run($token, 'pra_eims', function ($grant) use ($external) {
            $identity = self::identity($grant, $external);
            $inbox = DB::table('connect_invoice_inbox')->where('identity_hash', $identity->key())->lockForUpdate()->first();
            abort_unless($inbox && FrozenInvoiceSource::read($inbox, $identity) !== null, 404);
            $outcome = self::original($inbox);
            $number = $outcome['number'] ?? null;

            return [
                'reference' => $inbox->reference, 'environment' => 'production', 'service' => 'pra_eims',
                'status' => $outcome['status'] ?? 'verification_pending',
                'fiscal_number' => $number, 'qr_payload' => $number,
            ];
        });
    }

    public static function verifiedNumber(object $inbox): ?string
    {
        return self::original($inbox)['number'] ?? null;
    }

    private static function original(object $inbox): ?array
    {
        if ($inbox->environment !== 'production' || $inbox->service !== 'pra_eims'
            || ! $inbox->dispatch_intended || FrozenInvoiceSource::read($inbox) === null) {
            return null;
        }
        $row = DB::table('connect_pra_attempts')->where('inbox_id', $inbox->id)->lockForUpdate()->first();
        if (! is_string($row->outcome_encrypted ?? null) || ! is_string($row->request_encrypted ?? null)) {
            return null;
        }
        try {
            $proof = json_decode(Crypt::decryptString($row->outcome_encrypted), true, 8, JSON_THROW_ON_ERROR);
            $request = Crypt::decryptString($row->request_encrypted);
            $payload = json_decode($request, true, 32, JSON_THROW_ON_ERROR);
        } catch (DecryptException | JsonException) {
            return null;
        }
        if (($proof['identity'] ?? null) !== $inbox->identity_hash || ($proof['payload'] ?? null) !== $inbox->payload_hash
            || ($proof['reference'] ?? null) !== $inbox->reference || ($proof['request_digest'] ?? null) !== hash('sha256', $request)
            || ($payload['USIN'] ?? null) !== 'TC-'.$inbox->reference || $payload['USIN'] !== $row->merchant_reference
            || ($payload['POSID'] ?? null) !== (int) $row->pra_pos_id || ! is_string($proof['response'] ?? null)) {
            return null;
        }
        $outcome = NativePraSandboxOutcome::fromBody(base64_decode($proof['response'], true) ?: '', $payload, 'production');

        return $outcome && self::fiscalKey($outcome['number']) === $row->fiscal_key ? $outcome : null;
    }
}
