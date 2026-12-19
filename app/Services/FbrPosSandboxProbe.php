<?php

namespace App\Services;

use App\Models\{Company, PosImsProfile};
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\{DB, Http};
use Illuminate\Support\Str;

final class FbrPosSandboxProbe
{
    private const TABLE = 'fbr_pos_sandbox_probes';
    private const BODY_LIMIT = 16384;

    public function evidence(int $companyId): ?object
    {
        return DB::table(self::TABLE)->where('company_id', $companyId)->first();
    }

    public function profile(int $companyId): ?PosImsProfile
    {
        return PosImsProfile::where('company_id', $companyId)
            ->first(['company_id', 'sandbox_pos_id', 'sandbox_token', 'sandbox_url']);
    }

    public function ready(?PosImsProfile $profile): bool
    {
        $pos = (string) $profile?->sandbox_pos_id;
        return preg_match('/^[1-9][0-9]{0,8}$/D', $pos) === 1
            && filled($profile->getRawOriginal('sandbox_token'));
    }

    public function send(Company $company, int $actor, string $confirmedPos): void
    {
        if ($this->evidence($company->id)) {
            return;
        }
        abort_unless(PosFederalAddonAccess::allows($company, 'federal_ims'), 403);
        $profile = $this->profile($company->id);
        abort_unless($this->ready($profile) && $confirmedPos === (string) $profile->sandbox_pos_id,
            409, 'The sandbox POS details are missing or changed. Open this page again.');
        try {
            $token = trim((string) $profile->sandbox_token);
        } catch (DecryptException) {
            abort(409, 'TaxNest could not read the saved sandbox credential.');
        }
        abort_if($token === '' || preg_match('/[\x00-\x20\x7f]/', $token), 409, 'The sandbox credential is unusable.');

        $url = PosTaxIntegrationEndpoints::checked('ims', 'sandbox', $profile->sandbox_url);
        $usin = 'TN-SB-'.Str::ulid();
        $payload = $this->payload((int) $confirmedPos, $usin);
        try {
            DB::table(self::TABLE)->insert([
                'company_id' => $company->id, 'admin_id' => $actor, 'pos_id' => $confirmedPos,
                'usin' => $usin, 'outcome' => 'reserved', 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return; // Another worker already owns the one attempt.
        }

        $result = ['outcome' => 'no_response'];
        try {
            $response = Http::asJson()->acceptJson()->withToken($token)->connectTimeout(8)->timeout(25)
                ->withoutRedirecting()->post($url, $payload);
            $result['http_status'] = $response->status();
            $stream = $response->toPsrResponse()->getBody();
            if ($stream->isSeekable()) {
                $stream->rewind();
            }
            $body = \GuzzleHttp\Psr7\Utils::copyToString($stream, self::BODY_LIMIT + 1);
            $truncated = strlen($body) > self::BODY_LIMIT || !$stream->eof();
            $result = $this->interpret($response->status(), $body, $truncated, $token, $usin)
                + ['http_status' => $response->status()];
        } catch (ConnectionException) {
            // The server may have received the invoice. Never retry or persist exception/request details.
        }

        DB::table(self::TABLE)->where('company_id', $company->id)->where('usin', $usin)
            ->update($result + ['updated_at' => now()]);
    }

    private function interpret(int $status, string $body, bool $truncated, #[\SensitiveParameter] string $token, string $usin): array
    {
        // An incomplete or non-text reply may split a credential. Never store a fragment.
        $visible = !$truncated && mb_check_encoding($body, 'UTF-8') && !str_contains($body, "\0");
        $json = $visible ? json_decode($body, true) : null;
        $json = is_array($json) ? $json : null;
        $canonical = $json === null ? '' : json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $reflected = str_contains($body, $token) || str_contains((string) $canonical, $token)
            || preg_match('/\bBearer\s+[^\s"]+/i', $body);
        $code = $reflected ? null : FbrPosFiscalResult::code($json);
        $code = is_string($code) && preg_match('/^[0-9]{1,12}$/D', $code) ? $code : null;
        $number = $reflected ? null : FbrPosFiscalResult::fromResponse($json);
        $accepted = $status >= 200 && $status < 300 && $code === '100' && $number !== null
            && preg_match('/[1-9]/', $number) && $number !== $usin;
        return [
            'outcome' => $accepted ? 'fiscalized' : 'unconfirmed',
            'fbr_code' => $code, 'fiscal_number' => $accepted ? $number : null,
            'response_body' => !$visible ? '[Reply withheld: incomplete or non-text.]'
                : ($reflected ? '[Reply withheld: credential in response.]' : $body),
            'body_truncated' => $truncated,
        ];
    }

    private function payload(int $pos, string $usin): array
    {
        return [
            'InvoiceNumber' => '', 'POSID' => $pos, 'USIN' => $usin,
            'DateTime' => now('Asia/Karachi')->format('Y-m-d H:i:s'),
            'BuyerNTN' => '', 'BuyerCNIC' => '', 'BuyerName' => '', 'BuyerPhoneNumber' => '',
            'TotalSaleValue' => 0.85, 'TotalTaxCharged' => 0.15, 'TotalQuantity' => 1,
            'Discount' => 0, 'FurtherTax' => 0, 'TotalBillAmount' => 1.00, 'PaymentMode' => 1,
            'RefUSIN' => null, 'InvoiceType' => 1, 'Items' => [[
                'ItemCode' => 'SB-WATER', 'ItemName' => 'Synthetic sandbox mineral water',
                'Quantity' => 1, 'PCTCode' => '22011000', 'TaxRate' => 18, 'SaleValue' => 0.85,
                'TotalAmount' => 1.00, 'TaxCharged' => 0.15, 'Discount' => 0, 'FurtherTax' => 0,
                'InvoiceType' => 1, 'RefUSIN' => null,
            ]],
        ];
    }
}
