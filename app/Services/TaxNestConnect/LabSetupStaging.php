<?php

namespace App\Services\TaxNestConnect;

/** A single operator-provisioned QA origin and reviewed branch. Never consult a provided URL. */
final class LabSetupStaging
{
    private static function privateIpv4(string $host): bool
    {
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            && preg_match('/\A(?:10\.|192\.168\.|172\.(?:1[6-9]|2[0-9]|3[01])\.)/', $host) === 1;
    }

    private static function allowedHost(string $host, string $ip): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return $host === $ip;
        foreach (['taxnest.pk', 'taxnest.com.pk'] as $live) {
            if ($host === $live || str_ends_with($host, '.'.$live)) return false;
        }

        return strlen($host) <= 253 && preg_match('/\.[a-z][a-z0-9-]*[a-z0-9]\z/', $host) === 1
            && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    public static function scope(): ?array
    {
        if (!app()->environment('staging') || config('app.env') !== 'staging'
            || config('taxnest-connect.lab_staging_setup') !== true || config('app.debug') !== false) {
            return null;
        }
        $origin = config('taxnest-connect.lab_staging_origin');
        $scope = config('taxnest-connect.lab_staging_scope');
        $ip = config('taxnest-connect.lab_staging_ipv4');
        if (!is_string($origin) || strlen($origin) > 270 || $origin !== config('app.url')
            || !preg_match('~\Ahttps://([a-z0-9.-]+)(?::([1-9][0-9]{0,4}))?\z~D', $origin, $m)
            || (isset($m[2]) && ((int) $m[2] > 65535 || $m[2] === '443'))
            || !is_string($ip) || !self::privateIpv4($ip)
            || !self::allowedHost($m[1], $ip)
            || !is_array($scope)) {
            return null;
        }
        foreach (['company_id', 'branch_id', 'proof_id'] as $id) {
            if (!is_int($scope[$id] ?? null) || $scope[$id] < 1) return null;
        }
        $request = request();
        $remote = (string) $request->server->get('REMOTE_ADDR', '');
        if (!in_array($request->server->get('HTTPS'), ['on', '1', true], true)
            || $request->server->get('SERVER_ADDR') !== $ip
            || (string) $request->server->get('SERVER_PORT') !== ($m[2] ?? '443')
            || $request->headers->all('host') !== [substr($origin, 8)]
            || (!self::privateIpv4($remote) && !in_array($remote, ['127.0.0.1', '::1'], true))) {
            return null;
        }
        foreach (array_keys($request->headers->all()) as $name) {
            if ($name === 'forwarded' || str_starts_with($name, 'x-forwarded-')) return null;
        }

        return ['origin' => $origin, 'ip' => $ip, 'company_id' => $scope['company_id'], 'branch_id' => $scope['branch_id'], 'proof_id' => $scope['proof_id']];
    }

    public static function proofHash(string $secret): string
    {
        if (app()->environment('staging')) {
            $scope = self::scope();
            abort_unless($scope, 404);

            return hash('sha256', 'connect-lab-staging-v1|'.implode('|', $scope).'|'.$secret);
        }

        return hash('sha256', $secret);
    }
}
