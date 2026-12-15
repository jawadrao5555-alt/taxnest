<?php

namespace App\Services\TaxNestConnect;

use App\Services\FbrPosFiscalResult;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use JsonException;

final class NativePraSandboxOutcome
{
    /** PRA's POS Component and eIMS manual illustrates both JSON strings and long integer identifiers. */
    public static function fromBody(string $body, array $payload, string $environment = 'sandbox'): ?array
    {
        if (strlen($body) > 65536) {
            return null;
        }
        // Preserve every digit of an unquoted identifier. Never cast a floating point or exponent.
        $response = json_decode($body, true, 32, JSON_BIGINT_AS_STRING);
        if (is_array($response) && is_int($response['InvoiceNumber'] ?? null) && $response['InvoiceNumber'] > 0) {
            $response['InvoiceNumber'] = (string) $response['InvoiceNumber'];
        }

        return self::interpret($response, $payload, $environment);
    }

    /** Only the direct, synchronous HTTPS PostData response can establish this result. */
    public static function interpret(mixed $response, array $payload, string $environment = 'sandbox'): ?array
    {
        if (! is_array($response) || ! array_key_exists('Code', $response)
            || (array_key_exists('Environment', $response) && $response['Environment'] !== $environment)
            || (array_key_exists('USIN', $response) && $response['USIN'] !== $payload['USIN'])
            || (array_key_exists('POSID', $response) && ((! is_string($response['POSID']) && ! is_int($response['POSID']))
                || (string) $response['POSID'] !== (string) $payload['POSID']))) {
            return null;
        }
        $code = FbrPosFiscalResult::code($response);
        $number = FbrPosFiscalResult::fromResponse($response);
        if ($code === '100' && empty($response['Errors']) && empty($response['error']) && $number !== null && ($response['InvoiceNumber'] ?? null) === $number
            && strlen($number) <= 30 && $number !== $payload['USIN'] && ! preg_match('/(?:PENDING|FAILED|ERROR|INVALID|UNKNOWN|NOT-?AVAILABLE)/i', $number)) {
            return ['status' => 'pra_accepted', 'number' => $number, 'code' => $code];
        }
        // Known native model-validation / retired-cloud-registration errors.
        // No generic HTTP failure or unrecognized code authorizes a rejection.
        if (in_array($code, ['102', '112'], true)
            && ! FbrPosFiscalResult::hasInvoiceEvidence($response)) {
            return ['status' => 'provider_rejected', 'number' => null, 'code' => $code];
        }

        return null;
    }

    public static function binding(object $inbox, object $attempt): array
    {
        return ['reference' => $inbox->reference, 'payload_hash' => $inbox->payload_hash,
            'merchant_reference' => $attempt->merchant_reference, 'pos_id' => (int) $attempt->pra_pos_id,
            'identity_hash' => $inbox->identity_hash, 'environment' => 'sandbox', 'service' => 'pra_eims'];
    }

    public static function read(object $inbox, object $attempt): ?array
    {
        if (! is_string($attempt->outcome_encrypted ?? null)) {
            return null;
        }
        try {
            $result = json_decode(Crypt::decryptString($attempt->outcome_encrypted), true, 12, JSON_THROW_ON_ERROR);
        } catch (DecryptException | JsonException) {
            return null;
        }
        if (! is_array($result) || ($result['binding'] ?? null) !== self::binding($inbox, $attempt)) {
            return null;
        }
        if (! is_string($result['request_digest'] ?? null)
            || ! is_string($attempt->request_encrypted ?? null)) {
            return null;
        }
        try {
            $request = Crypt::decryptString($attempt->request_encrypted);
            $payload = json_decode($request, true, 32, JSON_THROW_ON_ERROR);
        } catch (DecryptException | JsonException) {
            return null;
        }
        if (! hash_equals($result['request_digest'], hash('sha256', $request))
            || ! is_array($payload) || ($payload['USIN'] ?? null) !== $attempt->merchant_reference
            || ($payload['POSID'] ?? null) !== (int) $attempt->pra_pos_id) {
            return null;
        }
        if (($result['status'] ?? null) === 'pra_accepted' && ($result['code'] ?? null) === '100'
            && ($number = FbrPosFiscalResult::number($result['number'] ?? null)) !== null
            && ($attempt->fiscal_key ?? null) === hash('sha256', strtoupper($number))) {
            return ['status' => 'pra_accepted', 'number' => $number,
                'request_digest' => $result['request_digest'] ?? null, 'brand' => $result['brand'] ?? null];
        }

        return ($result['status'] ?? null) === 'provider_rejected' && in_array($result['code'] ?? null, ['102', '112'], true)
            ? ['status' => 'provider_rejected', 'number' => null] : null;
    }
}
