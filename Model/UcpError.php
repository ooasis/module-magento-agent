<?php

declare(strict_types=1);

namespace Ucp\Agent\Model;

/** Thrown to short-circuit a request into a UCP error envelope. */
class UcpError extends \Exception
{
    /**
     * Build a UCP error from HTTP status, UCP code, message content, and severity.
     *
     * @param int $http
     * @param string $ucpCode
     * @param string $content
     * @param string $severity
     */
    public function __construct(
        public readonly int $http,
        public readonly string $ucpCode,
        public readonly string $content,
        public readonly string $severity = 'unrecoverable',
    ) {
        parent::__construct($content);
    }
}
