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

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly FlagManager $flagManager,
        private readonly EncryptorInterface $encryptor,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag('ucp_agent/general/enabled', ScopeInterface::SCOPE_STORE);
    }

    public function simulationSecret(): string
    {
        return $this->decryptedValue('ucp_agent/general/simulation_secret');
    }

    /** Encrypted-backend fields store ciphertext; fall back to raw for plaintext-saved values. */
    private function decryptedValue(string $path): string
    {
        $raw = (string) $this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE);
        if ($raw === '') {
            return '';
        }
        $decrypted = $this->encryptor->decrypt($raw);
        return $decrypted !== '' ? $decrypted : $raw;
    }

    public function strictSignatures(): bool
    {
        return $this->scopeConfig->isSetFlag('ucp_agent/general/strict_signatures', ScopeInterface::SCOPE_STORE);
    }

    public function stripeSecretKey(): string
    {
        return $this->decryptedValue('ucp_agent/stripe/secret_key');
    }

    public function stripePublishableKey(): string
    {
        return (string) $this->scopeConfig->getValue('ucp_agent/stripe/publishable_key', ScopeInterface::SCOPE_STORE);
    }

    /** Dev/test override (e.g. stripe-mock); set via bin/magento config:set, no UI field. */
    public function stripeApiBase(): string
    {
        return rtrim((string) ($this->scopeConfig->getValue('ucp_agent/stripe/api_base', ScopeInterface::SCOPE_STORE)
            ?: 'https://api.stripe.com'), '/');
    }

    /** @return array{pem: string, jwk: array}|null */
    public function signingKey(): ?array
    {
        $stored = $this->flagManager->getFlagData(self::FLAG_SIGNING_KEY);
        if (!is_array($stored)) {
            return null;
        }
        return ['pem' => $this->encryptor->decrypt($stored['pem']), 'jwk' => $stored['jwk']];
    }

    public function saveSigningKey(string $pem, array $jwk): void
    {
        $this->flagManager->saveFlag(self::FLAG_SIGNING_KEY, [
            'pem' => $this->encryptor->encrypt($pem),
            'jwk' => $jwk,
        ]);
    }

    public function deleteSigningKey(): void
    {
        $this->flagManager->deleteFlag(self::FLAG_SIGNING_KEY);
    }

    public function retiredKeys(): array
    {
        return $this->flagManager->getFlagData(self::FLAG_RETIRED_KEYS) ?: [];
    }

    public function saveRetiredKeys(array $jwks): void
    {
        $this->flagManager->saveFlag(self::FLAG_RETIRED_KEYS, $jwks);
    }
}
