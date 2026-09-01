<?php

declare(strict_types=1);

namespace Ucp\Agent\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\FlagManager;
use Magento\Store\Model\ScopeInterface;

/**
 * Admin settings (system config, store-scoped) + runtime state (flags).
 * The signing key PEM is encrypted at rest.
 */
class Config
{
    private const FLAG_SIGNING_KEY = 'ucp_agent_signing_key';
    private const FLAG_RETIRED_KEYS = 'ucp_agent_retired_keys';

    /**
     * Wire store config, flag storage, and encryptor dependencies.
     *
     * @param ScopeConfigInterface $scopeConfig
     * @param FlagManager $flagManager
     * @param EncryptorInterface $encryptor
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly FlagManager $flagManager,
        private readonly EncryptorInterface $encryptor,
    ) {
    }

    /**
     * Whether the UCP agent endpoints are enabled in admin config.
     *
     * @return bool
     */
    public function isEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag('ucp_agent/general/enabled', ScopeInterface::SCOPE_STORE);
    }

    /**
     * Shared secret accepted for simulated (test) payment credentials.
     *
     * @return string
     */
    public function simulationSecret(): string
    {
        return $this->decryptedValue('ucp_agent/general/simulation_secret');
    }

    /**
     * Encrypted-backend fields store ciphertext; fall back to raw for plaintext-saved values.
     *
     * @param string $path
     * @return string
     */
    private function decryptedValue(string $path): string
    {
        $raw = (string) $this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE);
        if ($raw === '') {
            return '';
        }
        $decrypted = $this->encryptor->decrypt($raw);
        return $decrypted !== '' ? $decrypted : $raw;
    }

    /**
     * Whether requests with missing or invalid signatures are rejected.
     *
     * @return bool
     */
    public function strictSignatures(): bool
    {
        return $this->scopeConfig->isSetFlag('ucp_agent/general/strict_signatures', ScopeInterface::SCOPE_STORE);
    }

    /**
     * Stripe secret API key, decrypted.
     *
     * @return string
     */
    public function stripeSecretKey(): string
    {
        return $this->decryptedValue('ucp_agent/stripe/secret_key');
    }

    /**
     * Stripe publishable key.
     *
     * @return string
     */
    public function stripePublishableKey(): string
    {
        return (string) $this->scopeConfig->getValue('ucp_agent/stripe/publishable_key', ScopeInterface::SCOPE_STORE);
    }

    /**
     * Dev/test override (e.g. stripe-mock); set via bin/magento config:set, no UI field.
     *
     * @return string
     */
    public function stripeApiBase(): string
    {
        return rtrim((string) ($this->scopeConfig->getValue('ucp_agent/stripe/api_base', ScopeInterface::SCOPE_STORE)
            ?: 'https://api.stripe.com'), '/');
    }

    /**
     * Current signing key with the PEM decrypted, or null if none has been generated.
     *
     * @return array{pem: string, jwk: array}|null
     */
    public function signingKey(): ?array
    {
        $stored = $this->flagManager->getFlagData(self::FLAG_SIGNING_KEY);
        if (!is_array($stored)) {
            return null;
        }
        return ['pem' => $this->encryptor->decrypt($stored['pem']), 'jwk' => $stored['jwk']];
    }

    /**
     * Persist the signing key, encrypting the PEM at rest.
     *
     * @param string $pem
     * @param array $jwk
     * @return void
     */
    public function saveSigningKey(string $pem, array $jwk): void
    {
        $this->flagManager->saveFlag(self::FLAG_SIGNING_KEY, [
            'pem' => $this->encryptor->encrypt($pem),
            'jwk' => $jwk,
        ]);
    }

    /**
     * Remove the stored signing key.
     *
     * @return void
     */
    public function deleteSigningKey(): void
    {
        $this->flagManager->deleteFlag(self::FLAG_SIGNING_KEY);
    }

    /**
     * Retired public JWKs kept so previously signed responses stay verifiable.
     *
     * @return array
     */
    public function retiredKeys(): array
    {
        return $this->flagManager->getFlagData(self::FLAG_RETIRED_KEYS) ?: [];
    }

    /**
     * Persist the retired JWK list.
     *
     * @param array $jwks
     * @return void
     */
    public function saveRetiredKeys(array $jwks): void
    {
        $this->flagManager->saveFlag(self::FLAG_RETIRED_KEYS, $jwks);
    }
}
