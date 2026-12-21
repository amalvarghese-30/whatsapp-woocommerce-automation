<?php

declare(strict_types=1);

namespace App\Support;

final class CurlResolver
{
    public static function isThreadFailure(\Throwable|string $error): bool
    {
        $message = $error instanceof \Throwable ? $error->getMessage() : $error;

        return str_contains(strtolower($message), 'getaddrinfo() thread failed to start');
    }

    public static function isTransientNetworkFailure(\Throwable|string $error): bool
    {
        $message = strtolower($error instanceof \Throwable ? $error->getMessage() : $error);
        foreach ([
            'getaddrinfo() thread failed to start',
            'could not resolve host',
            'temporary failure in name resolution',
            'name or service not known',
            'connection timed out',
            'operation timed out',
            'timed out',
            'connection reset',
            'connection refused',
            'network is unreachable',
        ] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve a URL host synchronously and pin it for libcurl so the request
     * can bypass libcurl's threaded resolver.
     *
     * @param callable(string): (array<int, string>|string|null) | null $lookup
     * @return array<string, array<int, string>>
     */
    public static function options(string $url, ?callable $lookup = null): array
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return [];
        }

        $host = strtolower(trim((string) ($parts['host'] ?? '')));
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [];
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $port = (int) ($parts['port'] ?? ($scheme === 'http' ? 80 : 443));
        if ($port <= 0) {
            return [];
        }

        $resolved = $lookup !== null ? $lookup($host) : gethostbynamel($host);
        $ips = is_array($resolved) ? $resolved : ($resolved !== null ? [$resolved] : []);
        $entries = [];
        foreach ($ips as $ip) {
            if (!is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
                continue;
            }
            $entries[] = $host . ':' . $port . ':' . $ip;
        }

        $entries = array_values(array_unique($entries));

        return $entries === [] ? [] : ['curl' => [CURLOPT_RESOLVE => $entries]];
    }
}
