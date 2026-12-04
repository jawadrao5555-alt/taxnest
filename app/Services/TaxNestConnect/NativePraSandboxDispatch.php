<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use App\Services\PraIntegrationService;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

final class NativePraSandboxDispatch
{
    public function __construct(private NativePraSandboxAttempt $attempts, private InvoiceInbox $inbox) {}

    public function submit(?string $token, array $input): array
    {
        abort_unless(SandboxRuntime::permitsNewWork() && config('taxnest-connect.enabled') === true && config('taxnest-connect.pra_cloud_sandbox') === true, 404);
        // A surrounding rollback could erase the only hold after bytes have left the process.
        abort_unless(DB::transactionLevel() === 0, 503, 'PRA dispatch needs an independent commit.');
        abort_unless(Schema::hasColumns('connect_pra_attempts', ['request_encrypted', 'outcome_encrypted', 'fiscal_key']), 503);

        $send = $this->attempts->withGrant($token, function (Company $company, object $grant) use ($token, $input) {
            $invoice = UniversalImsPlan::normalize($input);
            $identity = new InvoiceIdentity($company->id, (int) $grant->branch_id, 'sandbox', 'pra_eims', $invoice['external_invoice_id']);
            // The company lock serializes this check with other admissions. A
            // surviving inbox is never permission to recreate a missing hold.
            $prior = DB::table('connect_invoice_inbox')->where('identity_hash', $identity->key())
                ->lockForUpdate()->first(['id']);
            try {
                $record = $this->inbox->receive($identity, $invoice, true);
            } catch (DomainException $e) {
                abort(409, $e->getMessage());
            }

            if ($prior !== null) {
                // GET re-authenticates and reads only original evidence, even after a profile edit.
                return null;
            }
            $payload = NativePraSandboxPayload::build($company, $identity->branchId, $record->reference, $invoice);
            $native = new PraIntegrationService($company);
            $url = $native->getApiUrl();
            abort_unless(PraIntegrationService::trustedCloudApiUrl($url) && parse_url($url, PHP_URL_PATH) === '/ims/sandbox/api/Live/PostData', 409);
            abort_unless($this->attempts->reserve($token, $identity->sourceInvoiceId, $payload['POSID'], $payload['USIN']), 409);
            $row = DB::table('connect_pra_attempts')->where('inbox_id', $record->id)->lockForUpdate()->first();
            $original = json_encode($payload, JSON_THROW_ON_ERROR);
            DB::table('connect_pra_attempts')->where('id', $row->id)->update([
                'request_encrypted' => Crypt::encryptString($original),
            ]);

            return [$url, $native->getToken(), $payload, $row->id, NativePraSandboxOutcome::binding($record, $row),
                $original, NativePraSandboxReceipt::brand($company, $identity->branchId)];
        });

        if ($send !== null) {
            [$url, $bearer, $payload, $id, $binding, $original, $brand] = $send;
            try {
                $response = Http::withToken($bearer)->acceptJson()->connectTimeout(3)->timeout(8)
                    ->withoutRedirecting()->withBody($original, 'application/json')->post($url);
                $outcome = $response->successful() ? NativePraSandboxOutcome::fromBody($response->body(), $payload) : null;
            } catch (ConnectionException) {
                $outcome = null;
            }
            if ($outcome !== null) {
                try {
                    DB::table('connect_pra_attempts')->where('id', $id)->whereNull('outcome_encrypted')->update([
                        'outcome_encrypted' => Crypt::encryptString(json_encode($outcome + ['binding' => $binding,
                            'request_digest' => hash('sha256', $original), 'brand' => $brand], JSON_THROW_ON_ERROR)),
                        'fiscal_key' => $outcome['number'] === null ? null : hash('sha256', strtoupper($outcome['number'])),
                    ]);
                } catch (UniqueConstraintViolationException) {
                    // A reused fiscal number cannot prove acceptance for the second original.
                }
            }
        }

        return $this->attempts->recover($token, $input['external_invoice_id']);
    }
}
