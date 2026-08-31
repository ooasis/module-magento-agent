<?php

declare(strict_types=1);

namespace Ucp\Agent\Model;

use Magento\Framework\DataObject\IdentityGeneratorInterface;
use Magento\Framework\FlagManager;
use Magento\Framework\HTTP\ClientFactory;
use function Ucp\Agent\Rfc9421\content_digest;
use function Ucp\Agent\Rfc9421\sign_base;
use function Ucp\Agent\Rfc9421\signature_base;

/**
 * UCP order entities: build from a completed checkout, store, replace (PUT),
 * shipping simulation for the conformance suite, and signed push webhooks.
 */
class Orders
{
    private const FLAG_ORDER_PREFIX = 'ucp_agent_order_';
    private const FLAG_ORDER_MAP = 'ucp_agent_order_map';

    public function __construct(
        private readonly FlagManager $flagManager,
        private readonly Config $config,
        private readonly Profile $profile,
        private readonly IdentityGeneratorInterface $identity,
        private readonly ClientFactory $httpClientFactory,
        private readonly SessionStore $sessions,
    ) {
    }

    // -- entity ----------------------------------------------------------------

    /** Build the UCP order entity from a completed checkout doc. */
    public function buildEntity(array $doc, string $orderUuid): array
    {
        $lineItems = array_map(fn($li) => [
            'id'       => $li['id'],
            'item'     => $li['item'],
            'quantity' => ['total' => $li['quantity'], 'fulfilled' => 0],
            'totals'   => $li['totals'],
            'status'   => 'processing',
        ], $doc['line_items']);

        $expectations = [];
        foreach ($doc['fulfillment']['methods'] ?? [] as $method) {
            $dest = null;
            foreach ($method['destinations'] ?? [] as $d) {
                if ($d['id'] === ($method['selected_destination_id'] ?? null)) {
                    $dest = $d;
                }
            }
            foreach ($method['groups'] ?? [] as $group) {
                if (empty($group['selected_option_id'])) {
                    continue;
                }
                $title = null;
                foreach ($group['options'] ?? [] as $opt) {
                    if ($opt['id'] === $group['selected_option_id']) {
                        $title = $opt['title'];
                    }
                }
                // Expectation line items: checkout items matching the group ids,
                // falling back to all items (group ids may reference client-side ids).
                $items = array_values(array_filter($doc['line_items'],
                    fn($li) => in_array($li['id'], $group['line_item_ids'] ?? [], true)));
                if (!$items) {
                    $items = $doc['line_items'];
                }
                $exp = [
                    'id'          => 'exp_' . $this->identity->generateId(),
                    'line_items'  => array_map(fn($li) => ['id' => $li['id'], 'quantity' => $li['quantity']], $items),
                    'method_type' => $method['type'] ?? 'shipping',
                    'description' => $title,
                ];
                if ($dest) {
                    $exp['destination'] = array_diff_key($dest, ['id' => 1, 'type' => 1]);
                }
                $expectations[] = $exp;
            }
        }

        return [
            'ucp' => [
                'version'      => Profile::VERSION,
                'capabilities' => [
                    'dev.ucp.shopping.checkout' => [['name' => 'dev.ucp.shopping.checkout', 'version' => Profile::VERSION]],
                ],
            ],
            'id'            => $orderUuid,
            'checkout_id'   => $doc['id'],
            'permalink_url' => $this->profile->endpoint() . '/orders/' . $orderUuid,
            'currency'      => $doc['currency'],
            'totals'        => $doc['totals'],
            'line_items'    => $lineItems,
            'fulfillment'   => ['expectations' => $expectations, 'events' => []],
        ];
    }

    // -- storage (entity in flags, mapped to the Magento order) -----------------

    // ponytail: one flag row per order — move entities to a dedicated table when
    // real order volume arrives.
    public function store(string $orderUuid, array $entity, string $magentoIncrementId = ''): void
    {
        $map = $this->flagManager->getFlagData(self::FLAG_ORDER_MAP) ?: [];
        if ($magentoIncrementId || !isset($map[$orderUuid])) {
            $map[$orderUuid] = $magentoIncrementId ?: ($map[$orderUuid] ?? '');
            $this->flagManager->saveFlag(self::FLAG_ORDER_MAP, $map);
        }
        $this->flagManager->saveFlag(self::FLAG_ORDER_PREFIX . $orderUuid, $entity);
    }

    public function load(string $orderUuid): array
    {
        $entity = $this->flagManager->getFlagData(self::FLAG_ORDER_PREFIX . $orderUuid);
        if (!is_array($entity)) {
            throw new UcpError(404, 'RESOURCE_NOT_FOUND', 'Order not found');
        }
        return $entity;
    }

    public function replace(string $orderUuid, array $body): array
    {
        $this->load($orderUuid); // 404 when unknown
        $this->validateEntity($body);
        $this->store($orderUuid, $body);
        return $body;
    }

    /** Minimal shape validation for PUT — bad enums/containers must 422. */
    private function validateEntity(array $e): void
    {
        foreach (['ucp', 'id', 'checkout_id', 'permalink_url', 'line_items', 'fulfillment', 'currency', 'totals'] as $k) {
            if (!isset($e[$k])) {
                throw new UcpError(422, 'INVALID_REQUEST', "Order field $k is required");
            }
        }
        if (isset($e['adjustments'])) {
            if (!is_array($e['adjustments']) || ($e['adjustments'] !== [] && !array_is_list($e['adjustments']))) {
                throw new UcpError(422, 'INVALID_REQUEST', 'adjustments must be a list');
            }
            foreach ($e['adjustments'] as $adj) {
                if (isset($adj['status']) && !in_array($adj['status'], ['pending', 'completed', 'failed'], true)) {
                    throw new UcpError(422, 'INVALID_REQUEST', 'Invalid adjustment status');
                }
            }
        }
        if (isset($e['fulfillment']['events']) && !is_array($e['fulfillment']['events'])) {
            throw new UcpError(422, 'INVALID_REQUEST', 'fulfillment.events must be a list');
        }
    }

    // -- shipping simulation (conformance test hook) -----------------------------

    /** @return array{0: int, 1: array} [http status, body] */
    public function simulateShipping(string $orderUuid): array
    {
        try {
            $entity = $this->load($orderUuid);
        } catch (UcpError) {
            return [404, ['error' => 'order not found']];
        }
        $entity['fulfillment']['events'][] = [
            'id'          => 'evt_' . $this->identity->generateId(),
            'type'        => 'shipped',
            'occurred_at' => gmdate('c'),
            'line_items'  => array_map(
                fn($li) => ['id' => $li['id'], 'quantity' => $li['quantity']['total']],
                $entity['line_items']
            ),
        ];
        $this->store($orderUuid, $entity);

        // Webhook target: the checkout that produced this order knows the platform URL.
        $doc = $this->sessions->get($entity['checkout_id']);
        $this->sendWebhook($entity, $doc['platform']['webhook_url'] ?? null, 'order_shipped');
        return [200, ['status' => 'shipped']];
    }

    // -- webhooks -----------------------------------------------------------------

    /**
     * POST the full order entity to the platform, signed per RFC 9421.
     * Retries up to 3 times on transport error / 5xx with the same
     * Webhook-Id, Webhook-Timestamp, and body.
     */
    public function sendWebhook(array $entity, ?string $url, string $eventType): void
    {
        if (!$url) {
            return;
        }
        // Platform-supplied URL: refuse private/internal targets (SSRF)
        // outside test mode.
        if (!$this->config->simulationSecret() && !SsrfGuard::isPublicUrl($url)) {
            return;
        }
        $body = json_encode($entity);
        $webhookId = $this->identity->generateId();
        $timestamp = (string) time();
        $parts = parse_url($url) ?: [];
        $authority = ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $path = $parts['path'] ?? '/';
        $ucpAgent = 'profile="' . $this->profile->baseUrl() . '/.well-known/ucp"';
        $digest = content_digest($body);

        $key = $this->profile->privateKey();
        $kid = $this->profile->publicJwk()['kid'];
        $components = ['@method', '@authority', '@path', 'content-digest', 'content-type',
                       'ucp-agent', 'webhook-id', 'webhook-timestamp', 'x-event-type'];
        $params = ';keyid="' . $kid . '"';
        $base = signature_base($components,
            ['method' => 'POST', 'authority' => $authority, 'path' => $path],
            [
                'content-digest'    => $digest,
                'content-type'      => 'application/json',
                'ucp-agent'         => $ucpAgent,
                'webhook-id'        => $webhookId,
                'webhook-timestamp' => $timestamp,
                'x-event-type'      => $eventType,
            ], $params);
        $list = implode(' ', array_map(fn($c) => "\"$c\"", $components));

        $headers = [
            'Content-Type'      => 'application/json',
            'X-Event-Type'      => $eventType,
            'Webhook-Id'        => $webhookId,
            'Webhook-Timestamp' => $timestamp,
            'Idempotency-Key'   => $webhookId,
            'UCP-Agent'         => $ucpAgent,
            'Content-Digest'    => $digest,
            'Signature-Input'   => "sig1=($list)$params",
            'Signature'         => 'sig1=:' . base64_encode(sign_base($base, $key)) . ':',
        ];

        for ($attempt = 0, $delay = 500000; $attempt < 3; $attempt++, $delay *= 2) {
            $client = $this->httpClientFactory->create();
            $client->setTimeout(10);
            foreach ($headers as $name => $value) {
                $client->addHeader($name, $value);
            }
            try {
                $client->post($url, $body);
                if ((int) $client->getStatus() < 500) {
                    return; // delivered (2xx) or permanent failure (4xx) — no retry
                }
            } catch (\Throwable) {
                // transport error: retry
            }
            usleep($delay);
        }
        // ponytail: in-request retry loop blocks the caller up to ~1.5s+timeouts;
        // move to a queued cron delivery when real traffic arrives.
    }
}
