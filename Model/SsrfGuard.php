<?php

declare(strict_types=1);

namespace Ucp\Agent\Model;

/**
 * Guards outbound requests to attacker-influenced URLs (platform profile
 * fetches, order webhooks) against SSRF into private/internal networks.
 */
final class SsrfGuard
{
    public static function isPublicUrl(string $url): bool
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = $parts['host'] ?? '';
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ip = $host;
        } else {
            $ip = gethostbyname($host);
            if ($ip === $host) {
                return false; // unresolvable (also rejects bracketed IPv6 literals)
            }
        }
        // ponytail: resolve-then-fetch leaves a DNS-rebinding window; pin the
        // resolved IP into the HTTP client when hardening further.
        return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }
}
