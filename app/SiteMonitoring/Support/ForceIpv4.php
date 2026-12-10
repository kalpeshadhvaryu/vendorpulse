<?php

namespace App\SiteMonitoring\Support;

/**
 * Prefer IPv4 for probes when the host has AAAA records but the server
 * cannot reach IPv6 (common Contabo/VPS case → 1–2ms instant failures).
 */
final class ForceIpv4
{
    public static function enabled(): bool
    {
        return (bool) config('site-monitoring.force_ipv4', true);
    }

    /**
     * Guzzle / Laravel HTTP client options fragment.
     *
     * @return array<string, mixed>
     */
    public static function httpOptions(): array
    {
        if (! self::enabled()) {
            return [];
        }

        return ['force_ip_resolve' => 'v4'];
    }

    /**
     * Resolve hostname to an IPv4 address for stream_socket_client.
     * Returns the original host when force is off or no A record exists.
     */
    public static function connectHost(string $host): string
    {
        $host = trim($host);
        if ($host === '' || ! self::enabled()) {
            return $host;
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $host;
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return $host;
        }

        $ipv4 = gethostbyname($host);
        if (is_string($ipv4) && $ipv4 !== $host && filter_var($ipv4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $ipv4;
        }

        return $host;
    }
}
