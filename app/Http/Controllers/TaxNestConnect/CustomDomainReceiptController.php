<?php

namespace App\Http\Controllers\TaxNestConnect;

use App\Models\Company;
use App\Services\TaxNestConnect\CustomDomainEnrollment;
use App\Services\TaxNestConnect\DiSandboxIntake;
use App\Services\TaxNestConnect\NativePraSandboxAttempt;
use App\Services\TaxNestConnect\SandboxIntake;
use App\Services\TaxNestConnect\SandboxServiceGrant;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use JsonException;

/** The reusable fiscal credential is only presented to the configured platform origin. */
final class CustomDomainReceiptController
{
    private const PURPOSE = 'taxnest-connect.custom-domain.receipt.v1';

    private const PREFIX = 'tn_receipt_';

    private const LIFETIME = 120;

    public function issue(Request $request, string $service, CustomDomainEnrollment $domains, SandboxServiceGrant $grants): JsonResponse
    {
        $this->machine($request, 'POST');
        $base = parse_url((string) config('app.url'));
        abort_unless(is_array($base) && ($base['scheme'] ?? null) === 'https' && ($base['port'] ?? 443) === 443
            && $this->host($request) === strtolower($base['host'] ?? ''), 404);
        $auth = $request->headers->all('authorization');
        abort_unless(count($auth) === 1 && preg_match('/\ABearer (tn_sandbox_[a-f0-9]{64})\z/D', $auth[0], $m), 401);
        $hosts = $request->headers->all('x-connect-receipt-host');
        $ids = $request->headers->all('x-connect-external-invoice-id');
        abort_unless(count($hosts) === 1 && count($ids) === 1 && preg_match('/\A[A-Za-z0-9_.:-]{1,128}\z/D', $ids[0]), 422);

        return $grants->runReceiptCredential($m[1], $service, function ($grant) use ($domains, $hosts, $ids, $service) {
            $domain = $domains->verified(Company::findOrFail($grant->company_id), (int) $grant->branch_id, $hosts[0]);
            abort_unless($domain, 404);
            // Only issue a capability for an original whose native renderer verifies accepted provider evidence.
            $this->render($grant, $ids[0]);
            $issued = now()->timestamp;
            $proof = self::PREFIX.Crypt::encryptString(json_encode([
                'purpose' => self::PURPOSE, 'issued' => $issued, 'service' => $service,
                'grant' => (int) $grant->id, 'company' => (int) $grant->company_id, 'branch' => (int) $grant->branch_id,
                'generation' => (int) $grant->generation, 'digest' => (string) $grant->token_hash,
                'host' => $domain->hostname, 'domain' => (int) $domain->id, 'revision' => (int) $domain->generation,
                'original' => $ids[0],
            ], JSON_THROW_ON_ERROR));

            return response()->json(['receipt_proof' => $proof, 'expires_in' => self::LIFETIME], 200,
                ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer']);
        });
    }

    public function read(Request $request, string $service, CustomDomainEnrollment $domains, SandboxServiceGrant $grants): Response
    {
        $this->machine($request, 'GET');
        $auth = $request->headers->all('authorization');
        abort_unless(count($auth) === 1 && strlen($auth[0]) <= 4096
            && preg_match('/\ABearer tn_receipt_([A-Za-z0-9+\/=]+)\z/D', $auth[0], $m), 401);
        abort_if($request->headers->has('x-connect-external-invoice-id') || $request->headers->has('x-connect-receipt-host'), 400);
        try {
            $claims = json_decode(Crypt::decryptString($m[1]), true, 3, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            abort(401);
        }
        abort_unless(is_array($claims) && ($claims['purpose'] ?? null) === self::PURPOSE
            && ($claims['service'] ?? null) === $service && is_int($claims['issued'] ?? null)
            && $claims['issued'] <= now()->timestamp && now()->timestamp < $claims['issued'] + self::LIFETIME, 401);
        $host = $this->host($request);
        abort_unless($host === $claims['host'], 404);

        return $grants->runReceiptReference($claims['grant'], $claims['company'], $claims['branch'], $claims['generation'],
            $claims['digest'], $service, function ($grant) use ($domains, $host, $claims) {
                $domain = $domains->verified(Company::findOrFail($grant->company_id), (int) $grant->branch_id, $host);
                abort_unless($domain && (int) $domain->id === $claims['domain'] && (int) $domain->generation === $claims['revision'], 404);
                $html = $this->render($grant, $claims['original']);

                return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8',
                    'Vary' => 'Host, Authorization', 'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer',
                    'X-Robots-Tag' => 'noindex, nofollow, noarchive', 'Cross-Origin-Resource-Policy' => 'same-origin',
                    'Content-Security-Policy' => "default-src 'none'; img-src data:; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'"]);
            });
    }

    private function render(object $grant, string $original): string
    {
        if ($grant->service === 'fbr_pos') {
            abort_unless(method_exists(SandboxIntake::class, 'receiptHtmlForGrant'), 503);

            return app(SandboxIntake::class)->receiptHtmlForGrant($grant, $original);
        }
        if ($grant->service === 'pra_eims') {
            return app(NativePraSandboxAttempt::class)->receiptHtmlForGrant($grant, $original);
        }
        abort_unless(method_exists(DiSandboxIntake::class, 'receiptHtml'), 503);

        return app(DiSandboxIntake::class)->receiptHtml($grant, $original);
    }

    private function machine(Request $request, string $method): void
    {
        // On a field staging deployment the persistent host restriction must survive any pause of receipt reads.
        abort_unless((! app()->environment('staging') || config('taxnest-connect-private-ingress.enabled') === true)
            && config('taxnest-connect-domains.receipts_enabled') === true && CustomDomainEnrollment::available()
            && in_array(strtolower((string) $request->server->get('HTTPS')), ['on', '1'], true)
            && $request->getRealMethod() === $method, 404);
        abort_if($request->headers->has('cookie') || $request->cookies->count() > 0
            || (string) $request->server->get('QUERY_STRING') !== '' || $request->getContent() !== '', 400);
    }

    /** Never consult forwarded Host, Port or Prefix. */
    private function host(Request $request): string
    {
        $hosts = $request->headers->all('host');
        abort_unless(count($hosts) === 1 && preg_match('/\A([a-z0-9.-]+)(?::443)?\z/iD', $hosts[0], $m), 404);

        return strtolower($m[1]);
    }
}
