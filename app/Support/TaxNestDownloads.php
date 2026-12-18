<?php

namespace App\Support;

final class TaxNestDownloads
{
    private const ORIGIN = 'https://taxnest.pk';

    public const ANDROID = [
        'pos' => ['pos_app_latest_version', 'taxnest-pos.apk', 'pk.taxnest.pos'],
        'fbrpos' => ['fbrpos_app_latest_version', 'taxnest-fbr-pos.apk', 'pk.taxnest.fbrpos'],
        'di' => ['di_app_latest_version', 'taxnest-di.apk', 'pk.taxnest.di'],
        'waiter' => ['waiter_app_latest_version', 'taxnest-waiter.apk', 'pk.taxnest.waiter'],
        'rider' => ['rider_app_latest_version', 'taxnest-rider.apk', 'pk.taxnest.rider'],
        'caller' => ['caller_app_latest_version', 'taxnest-caller.apk', 'pk.taxnest.callerid'],
        'caller_plus' => ['caller_app_plus_latest_version', 'taxnest-caller-plus.apk', 'pk.taxnest.callerid'],
    ];

    public static function isAlias(): bool
    {
        return in_array(request()->getHost(), [
            'taxnest.com.pk', 'www.taxnest.com.pk', 'www.taxnest.pk',
        ], true);
    }

    public static function apk(string $path): string
    {
        return self::isAlias() || request()->getHost() === 'taxnest.pk'
            ? self::ORIGIN.'/'.ltrim($path, '/')
            : url($path);
    }

    public static function pageTarget(bool $hasPosSession): ?string
    {
        // Keep signed-in shops on the origin where the Windows plan check runs.
        if ($hasPosSession || !self::isAlias()) {
            return null;
        }

        $query = request()->server('QUERY_STRING', '');

        return self::ORIGIN.'/download'.($query === '' ? '' : '?'.$query);
    }
}
