<?php

namespace App\Support;

final class TaxNestDownloads
{
    private const ORIGIN = 'https://taxnest.pk';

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
