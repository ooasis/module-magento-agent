<?php

declare(strict_types=1);

namespace Ucp\Agent\Model;

use Magento\Framework\App\ResourceConnection;

/**
 * Idempotency-key replay/conflict storage.
 * Same semantics as the conformance-proven WooCommerce implementation:
 * replay identical requests, 409 on same key with a different request hash.
 */
class Idempotency
{
    private const TABLE = 'ucp_agent_idempotency';

    /**
     * Wire the database connection dependency.
     *
     * @param ResourceConnection $resource
     */
    public function __construct(
        private readonly ResourceConnection $resource,
    ) {
    }

    /**
     * Look up a previously seen idempotency key.
     *
     * Returns ['status' => int, 'body' => array] to replay, ['conflict' => true]
     * on hash mismatch, or null when the key is new.
     *
     * @param string $key
     * @param string $hash
     * @return array|null
     */
    public function check(string $key, string $hash): ?array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName(self::TABLE))
            ->where('idem_key = ?', $key);
        $row = $connection->fetchRow($select);
        if (!$row) {
            return null;
        }
        if ($row['request_hash'] !== $hash) {
            return ['conflict' => true];
        }
        return ['status' => (int) $row['response_status'], 'body' => json_decode($row['response_body'], true)];
    }

    /**
     * Persist the response to replay for an idempotency key.
     *
     * @param string $key
     * @param string $hash
     * @param int $status
     * @param array $body
     * @return void
     */
    public function store(string $key, string $hash, int $status, array $body): void
    {
        $this->resource->getConnection()->insertOnDuplicate(
            $this->resource->getTableName(self::TABLE),
            [
                'idem_key' => $key,
                'request_hash' => $hash,
                'response_status' => $status,
                'response_body' => json_encode($body),
                'created_at' => gmdate('Y-m-d H:i:s'),
            ],
            ['request_hash', 'response_status', 'response_body', 'created_at'],
        );
        // ponytail: no purge job — add a cron deleting rows older than 48h when the table grows.
    }

    /**
     * Request hash over operation, resource id, and raw body for conflict detection.
     *
     * @param string $operation
     * @param string|null $resourceId
     * @param string $rawBody
     * @return string
     */
    public function hash(string $operation, ?string $resourceId, string $rawBody): string
    {
        return hash('sha256', $operation . '|' . ($resourceId ?? '') . '|' . hash('sha256', $rawBody));
    }
}
