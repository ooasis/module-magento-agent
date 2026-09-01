<?php

declare(strict_types=1);

namespace Ucp\Agent\Lib;

class SignatureException extends \RuntimeException
{
    // Reasons mirror the spec's error registry: signature_missing, signature_invalid,
    // key_not_found, digest_mismatch, algorithm_unsupported, coverage_insufficient.
    /**
     * Build the exception message from reason and optional detail.
     *
     * @param string $reason
     * @param string $detail
     */
    public function __construct(public readonly string $reason, string $detail = '')
    {
        parent::__construct($detail === '' ? $reason : "$reason: $detail");
    }
}
