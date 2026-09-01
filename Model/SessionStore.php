<?php

declare(strict_types=1);

namespace Ucp\Agent\Model;

use Magento\Framework\App\ResourceConnection;

/**
 * Persists UCP-shaped checkout session documents (JSON), keyed by session id.
 */
class SessionStore
{
    private const TABLE = 'ucp_agent_session';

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
     * Load a session document by id, or null when absent.
     *
     * @param string $id
     * @return array|null
     */
    public function get(string $id): ?array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName(self::TABLE), 'doc')
            ->where('id = ?', $id);
        $doc = $connection->fetchOne($select);

        return $doc ? json_decode((string) $doc, true) : null;
    }

    /**
     * Insert or update a session document.
     *
     * @param string $id
     * @param array $doc
     * @return void
     */
    public function save(string $id, array $doc): void
    {
        $this->resource->getConnection()->insertOnDuplicate(
            $this->resource->getTableName(self::TABLE),
            [
                'id' => $id,
                'doc' => json_encode($doc),
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ],
            ['doc', 'updated_at'],
        );
    }
}
