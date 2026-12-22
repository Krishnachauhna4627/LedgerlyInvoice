<?php

/**
 * The goal of this file is to allow developers a location
 * where they can overwrite core procedural functions and
 * replace them with their own. This file is loaded during
 * the bootstrap process and is called during the framework's
 * execution.
 *
 * This can be looked at as a `master helper` file that is
 * loaded early on, and may also contain additional functions
 * that you'd like to use throughout your entire application
 *
 * @see: https://codeigniter.com/user_guide/extending/common.html
 */

if (! function_exists('required_env')) {
    /**
     * Reads a setting from .env; a missing value stops the request with a clear message (see .env.example).
     */
    function required_env(string $name): string
    {
        $value = env($name);
        if ($value === null || $value === '' || $value === false) {
            throw new RuntimeException("Missing required environment variable {$name} (see .env.example)");
        }

        return (string) $value;
    }
}

// Shortest round-trip float output in JSON (e.g. 0.1, not 0.10000000000000001), like JavaScript.
// Some shared hosts ship a php.ini with serialize_precision = 17.
ini_set('serialize_precision', '-1');

if (! function_exists('iso_timestamp')) {
    /**
     * A TIMESTAMP column (read in UTC, see BaseController) as the ISO string the Node API returns,
     * e.g. '2026-10-28T11:50:00.000Z'.
     */
    function iso_timestamp(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z');
    }
}

if (! function_exists('is_iso_date')) {
    /**
     * A real calendar day as 'YYYY-MM-DD' (not 2026-02-30 or 2026-13-01). Checks request bodies (the iso_date rule)
     * and ?from / ?to filters: MySQL refuses an impossible date in a query (a 500) and, non-strict, would store it
     * as 0000-00-00.
     */
    function is_iso_date($value): bool
    {
        return is_string($value)
            && preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $value, $m) === 1
            && (int) $m[1] >= 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }
}

if (! function_exists('today')) {
    /**
     * Today's date in the app time zone (Config\App::$appTimezone), as 'YYYY-MM-DD'.
     */
    function today(): string
    {
        return date('Y-m-d');
    }
}

if (! function_exists('client_ip')) {
    /**
     * The visitor's IP address, for rate limits. Behind a reverse proxy (TRUSTED_PROXY in .env: IPs or CIDR ranges,
     * comma-separated) it is the rightmost address in TRUSTED_PROXY_HEADER (default X-Forwarded-For) that isn't one
     * of the proxies: each proxy appends the address it saw, so entries further left were written by the visitor
     * and can be anything.
     */
    function client_ip(): string
    {
        $remote  = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        $proxies = array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXY', ''))));
        $trusted = static function (string $ip) use ($proxies): bool {
            foreach ($proxies as $range) {
                if (ip_in_range($ip, $range)) {
                    return true;
                }
            }

            return false;
        };
        if ($proxies === [] || ! $trusted($remote)) {
            return $remote;
        }
        $header = 'HTTP_' . strtoupper(str_replace('-', '_', trim((string) env('TRUSTED_PROXY_HEADER', 'X-Forwarded-For'))));
        $chain  = array_map('trim', explode(',', (string) ($_SERVER[$header] ?? '')));
        for ($i = count($chain) - 1; $i >= 0; $i--) {
            if (filter_var($chain[$i], FILTER_VALIDATE_IP) === false) {
                break;
            }
            if (! $trusted($chain[$i])) {
                return $chain[$i];
            }
        }

        return $remote;
    }
}

if (! function_exists('ip_in_range')) {
    /**
     * Whether $ip is $range: one address, or a CIDR block like 10.0.0.0/8 or fd00::/8.
     */
    function ip_in_range(string $ip, string $range): bool
    {
        [$network, $bits] = array_pad(explode('/', $range, 2), 2, null);
        $ipBin  = @inet_pton($ip);
        $netBin = @inet_pton((string) $network);
        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }
        $bits  = $bits === null ? strlen($ipBin) * 8 : max(0, min(strlen($ipBin) * 8, (int) $bits));
        $bytes = intdiv($bits, 8);
        if (substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;

        return $rest === 0 || ((ord($ipBin[$bytes]) ^ ord($netBin[$bytes])) & (0xFF << (8 - $rest)) & 0xFF) === 0;
    }
}
