<?php

namespace App\Services\TaxNestConnect;

final class CustomDomainHost
{
    public const PREFIX = '_taxnest-connect.';

    /** A registrable DNS name, never a URL, an IP literal, a wildcard, or a platform domain. */
    public static function canonical(string $input): ?string
    {
        $raw = preg_replace('/\.\z/', '', $input);
        if (strlen($raw) > 1024 || ! preg_match('/\A[\p{L}\p{M}\p{N}.\-]+\z/u', $raw)) {
            return null;
        }
        $ascii = idn_to_ascii($raw, IDNA_USE_STD3_RULES | IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
        if (! is_string($ascii) || strlen(self::PREFIX.$ascii) > 253 || filter_var($ascii, FILTER_VALIDATE_IP)
            || ! preg_match('/\A(?:(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z/D', $ascii)) {
            return null;
        }
        $protected = [...config('taxnest-connect-domains.reserved_domains', []), parse_url((string) config('app.url'), PHP_URL_HOST),
            'localhost', 'local', 'test', 'invalid', 'example', 'example.com', 'example.org', 'example.net',
            'arpa', 'onion', 'internal'];
        foreach ($protected as $blocked) {
            if (is_string($blocked) && ($suffix = strtolower(trim($blocked, '.'))) !== ''
                && ($ascii === $suffix || str_ends_with($ascii, '.'.$suffix))) {
                return null;
            }
        }

        // Match the offline ICANN and PRIVATE rules in their native Unicode spelling.
        $unicode = idn_to_utf8($ascii, IDNA_NONTRANSITIONAL_TO_UNICODE, INTL_IDNA_VARIANT_UTS46);
        if (! is_string($unicode)) {
            return null;
        }
        static $rules;
        if ($rules === null) {
            $path = resource_path('data/taxnest-connect/public_suffix_list.dat');
            // Update this pin together with the complete upstream ICANN + PRIVATE snapshot.
            if (! is_file($path) || hash_file('sha256', $path) !== '009b981ceba12318ba10b6f71278577ef1f22d6401b5a76793559ad4cf707983') {
                return null;
            }
            $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (! is_array($lines) || ! in_array('// ===END PRIVATE DOMAINS===', $lines, true)) {
                return null;
            }
            $rules = [];
            foreach ($lines as $rule) {
                if (! str_starts_with($rule, '//')) {
                    $rules[$rule] = true;
                }
            }
        }
        $labels = explode('.', $unicode);
        $tld = end($labels);
        if (! isset($rules[$tld]) && ! isset($rules['*.'.$tld])) {
            return null;
        }
        $suffixLength = 1;
        for ($i = 0, $n = count($labels); $i < $n; $i++) {
            $suffix = implode('.', array_slice($labels, $i));
            if (isset($rules['!'.$suffix])) {
                $suffixLength = $n - $i - 1;
                break;
            }
            if (isset($rules[$suffix])) {
                $suffixLength = max($suffixLength, $n - $i);
            }
            if ($i > 0 && isset($rules['*.'.$suffix])) {
                $suffixLength = max($suffixLength, $n - $i + 1);
            }
        }

        return count($labels) > $suffixLength ? $ascii : null;
    }
}
