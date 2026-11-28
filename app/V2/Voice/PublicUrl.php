<?php

namespace App\V2\Voice;

/**
 * The calling service can only reach this app on a public web address. On a
 * local machine we leave callbacks out (it rejects them) and poll instead.
 */
class PublicUrl
{
    public static function base(): ?string
    {
        $url = rtrim((string) config('app.url'), '/');
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));

        if ($host === '') {
            return null;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) ? $url : null;
        }

        if (! str_contains($host, '.') || preg_match('/\.(localhost|local|test|internal|invalid)$/', $host)) {
            return null;
        }

        return $url;
    }

    public static function reachable(): bool
    {
        return self::base() !== null;
    }
}
