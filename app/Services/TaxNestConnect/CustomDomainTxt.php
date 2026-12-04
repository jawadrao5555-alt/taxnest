<?php

namespace App\Services\TaxNestConnect;

use Illuminate\Support\Facades\DB;

class CustomDomainTxt
{
    /** Only TXT. Absolute query prevents local search-domain expansion. */
    public function records(string $absoluteName): array
    {
        abort_unless(app()->environment('staging') && config('taxnest-connect-domains.operator_dns_checks_enabled') === true, 503,
            'Staging DNS verification is not enabled.');
        abort_unless(DB::transactionLevel() === 0, 503, 'DNS checks require a committed challenge.');

        return @dns_get_record($absoluteName, DNS_TXT) ?: [];
    }

    /** Ignore other DNS owners and unrelated TXT. Require exactly one TaxNest challenge. */
    public function matches(string $host, string $expectedHash): bool
    {
        $owner = CustomDomainHost::PREFIX.$host;
        $proofs = [];
        foreach ($this->records($owner.'.') as $record) {
            if (! is_array($record) || ! is_string($record['host'] ?? null)
                || preg_replace('/\.\z/', '', strtolower($record['host'])) !== $owner || ($record['class'] ?? null) !== 'IN') {
                continue;
            }
            if (($record['type'] ?? null) === 'CNAME') {
                return false;
            }
            if (($record['type'] ?? null) !== 'TXT') {
                continue;
            }
            $txt = $record['txt'] ?? null;
            if (array_key_exists('entries', $record)) {
                if (! is_array($record['entries']) || ! array_is_list($record['entries'])
                    || count(array_filter($record['entries'], 'is_string')) !== count($record['entries'])) {
                    return false;
                }
                $joined = implode('', $record['entries']);
                if ($txt !== null && $txt !== $joined) {
                    return false;
                }
                $txt = $joined;
            }
            if (is_string($txt) && str_starts_with($txt, 'taxnest-connect=')) {
                $proofs[] = $txt;
            }
        }

        return count($proofs) === 1 && hash_equals($expectedHash, hash('sha256', $proofs[0]));
    }
}
