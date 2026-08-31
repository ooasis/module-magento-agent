<?php

declare(strict_types=1);

namespace Ucp\Agent\Model;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\HTTP\ClientFactory;
use Magento\Store\Model\StoreManagerInterface;
use function Ucp\Agent\Rfc9421\b64url_encode;
use function Ucp\Agent\Rfc9421\ec_pem_to_jwk;

/**
 * Merchant UCP profile: signing keys, capability declarations, and the
 * platform-profile fetch used for webhook discovery and signature keys.
 */
class Profile
{
    public const VERSION = '2026-04-08';

    public const CAPABILITIES = [
        'dev.ucp.shopping.checkout'      => [],
        'dev.ucp.shopping.order'         => [],
        'dev.ucp.shopping.discount'      => ['extends' => ['dev.ucp.shopping.checkout']],
        'dev.ucp.shopping.fulfillment'   => ['extends' => 'dev.ucp.shopping.checkout'],
        'dev.ucp.shopping.buyer_consent' => ['extends' => 'dev.ucp.shopping.checkout'],
    ];

    public function __construct(
        private readonly Config $config,
        private readonly Payments $payments,
        private readonly StoreManagerInterface $storeManager,
        private readonly CacheInterface $cache,
        private readonly ClientFactory $httpClientFactory,
    ) {
    }

    /** Generate + persist an ES256 signing key pair (JWK) on first use. */
    public function ensureSigningKey(): void
    {
        if ($this->config->signingKey()) {
            return;
        }
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        openssl_pkey_export($key, $pem);
        $jwk = ec_pem_to_jwk($key, '');
        // kid = RFC 7638 thumbprint (lexicographic members crv,kty,x,y)
        $thumb = ['crv' => $jwk['crv'], 'kty' => $jwk['kty'], 'x' => $jwk['x'], 'y' => $jwk['y']];
        $jwk['kid'] = b64url_encode(hash('sha256', json_encode($thumb, JSON_UNESCAPED_SLASHES), true));
        $this->config->saveSigningKey($pem, $jwk);
    }

    public function publicJwk(): array
    {
        $this->ensureSigningKey();
        return $this->config->signingKey()['jwk'];
    }

    /** Active key first, then retired keys still inside their rotation grace period. */
    public function publishedKeys(): array
    {
        return array_merge([$this->publicJwk()], $this->config->retiredKeys());
    }

    /** Spec rotation: publish a fresh key, keep the old one verifying during grace. */
    public function rotateSigningKey(): void
    {
        $retired = $this->config->retiredKeys();
        array_unshift($retired, $this->publicJwk());
        $this->config->saveRetiredKeys(array_slice($retired, 0, 3));
        $this->config->deleteSigningKey();
        $this->ensureSigningKey();
    }

    public function privateKey(): array
    {
        $this->ensureSigningKey();
        $pem = $this->config->signingKey()['pem'];
        return ['kty' => 'EC', 'crv' => 'P-256', 'openssl_key' => openssl_pkey_get_private($pem)];
    }

    public function baseUrl(): string
    {
        return rtrim($this->storeManager->getStore()->getBaseUrl(), '/');
    }

    public function endpoint(): string
    {
        return $this->baseUrl() . '/ucp';
    }

    public function capabilityEntries(): array
    {
        $caps = [];
        foreach (self::CAPABILITIES as $name => $extra) {
            $short = str_replace('dev.ucp.shopping.', '', $name);
            $caps[$name] = [array_merge([
                'version' => self::VERSION,
                'spec'    => 'https://ucp.dev/' . self::VERSION . '/specification/' . str_replace('_', '-', $short),
                'schema'  => 'https://ucp.dev/' . self::VERSION . '/schemas/shopping/' . $short . '.json',
            ], $extra)];
        }
        return $caps;
    }

    public function businessProfile(): array
    {
        $keys = $this->publishedKeys();
        return [
            'ucp' => [
                'version'  => self::VERSION,
                'services' => [
                    'dev.ucp.shopping' => [[
                        'version'   => self::VERSION,
                        'spec'      => 'https://ucp.dev/' . self::VERSION . '/specification/overview',
                        'transport' => 'rest',
                        'endpoint'  => $this->endpoint(),
                        'schema'    => 'https://ucp.dev/' . self::VERSION . '/services/shopping/openapi.json',
                    ]],
                ],
                'capabilities'     => $this->capabilityEntries(),
                'payment_handlers' => $this->payments->ucpHandlers(),
                'keys'             => $keys,
            ],
            'signing_keys' => $keys,
        ];
    }

    /** The `ucp` envelope embedded in checkout responses. */
    public function responseEnvelope(): array
    {
        $caps = [];
        foreach (array_keys(self::CAPABILITIES) as $name) {
            $caps[$name] = [['name' => $name, 'version' => self::VERSION]];
        }
        return ['version' => self::VERSION, 'capabilities' => $caps, 'payment_handlers' => $this->payments->ucpHandlers()];
    }

    /** Fetch + cache the platform profile named in the UCP-Agent header. Failure is non-fatal. */
    public function fetchPlatformProfile(string $ucpAgent): ?array
    {
        if (!preg_match('/profile="([^"]+)"/', $ucpAgent, $m)) {
            return null;
        }
        $url = $m[1];
        // Agent-supplied URL: refuse private/internal targets (SSRF) outside
        // test mode — the conformance suite's mock servers are on private IPs.
        if (!$this->config->simulationSecret() && !SsrfGuard::isPublicUrl($url)) {
            return null;
        }
        $cacheKey = 'ucp_agent_profile_' . hash('sha256', $url);
        $cached = $this->cache->load($cacheKey);
        if ($cached) {
            return json_decode($cached, true);
        }
        $client = $this->httpClientFactory->create();
        $client->setTimeout(5);
        try {
            $client->get($url);
        } catch (\Throwable) {
            return null;
        }
        if ((int) $client->getStatus() !== 200) {
            return null;
        }
        $profile = json_decode((string) $client->getBody(), true);
        if (is_array($profile)) {
            $this->cache->save(json_encode($profile), $cacheKey, [], 300);
            return $profile;
        }
        return null;
    }

    /** Extract the order webhook URL from a platform profile (first capability config that has one). */
    public function webhookUrlFromProfile(?array $profile): ?string
    {
        $caps = $profile['ucp']['capabilities'] ?? [];
        foreach ($caps as $entries) {
            foreach ((array) $entries as $entry) {
                if (!empty($entry['config']['webhook_url'])) {
                    return $entry['config']['webhook_url'];
                }
            }
        }
        return null;
    }
}
