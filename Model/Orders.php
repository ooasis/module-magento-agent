<?php

declare(strict_types=1);

namespace Ucp\Agent\Model;

use Laminas\Uri\UriFactory;
use Magento\Framework\DataObject\IdentityGeneratorInterface;
use Magento\Framework\FlagManager;
use Magento\Framework\HTTP\ClientFactory;
use Ucp\Agent\Lib\Rfc9421;

/**
 * UCP order entities: build from a completed checkout, store, replace (PUT),
 * shipping simulation for the conformance suite, and signed push webhooks.
 */
class Orders
{
    private const FLAG_ORDER_PREFIX = 'ucp_agent_order_';
    private const FLAG_ORDER_MAP = 'ucp_agent_order_map';

    /**
     * Wire order storage, config, profile, and webhook delivery dependencies.
     *
     * @param FlagManager $flagManager
     * @param Config $config
     * @param Profile $profile
     * @param IdentityGeneratorInterface $identity
     * @param ClientFactory $httpClientFactory
     * @param SessionStore $sessions
     * @param SsrfGuard $ssrfGuard
     */
    public function __construct(
        private readonly FlagManager $flagManager,
        private readonly Config $config,
        private readonly Profile $profile,
        private readonly IdentityGeneratorInterface $identity,
        private readonly ClientFactory $httpClientFactory,
        private readonly SessionStore $sessions,
        private readonly SsrfGuard $ssrfGuard,
    ) {
    }

    // -- entity ----------------------------------------------------------------

    /**
     * Build the UCP order entity from a completed checkout doc.
     *
     * @param array $doc
     * @param string $orderUuid
     * @return array
     */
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
                $items = array_values(array_filter(
                    $doc['line_items'],
                    fn($li) => in_array($li['id'], $group['line_item_ids'] ?? [], true)
                ));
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
                    'dev.ucp.shopping.checkout' => [
                        ['name' => 'dev.ucp.shopping.checkout', 'version' => Profile::VERSION],
                    ],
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
    /**
     * Persist the order entity and its Magento increment-id mapping.
     *
     * @param string $orderUuid
     * @param array $entity
     * @param string $magentoIncrementId
     * @return void
     */
    public function store(string $orderUuid, array $entity, string $magentoIncrementId = ''): void
    {
        $map = $this->flagManager->getFlagData(self::FLAG_ORDER_MAP) ?: [];
        if ($magentoIncrementId || !isset($map[$orderUuid])) {
            $map[$orderUuid] = $magentoIncrementId ?: ($map[$orderUuid] ?? '');
            $this->flagManager->saveFlag(self::FLAG_ORDER_MAP, $map);
        }
        $this->flagManager->saveFlag(self::FLAG_ORDER_PREFIX . $orderUuid, $entity);
    }

    /**
     * Load a stored order entity, throwing a 404 UcpError when unknown.
     *
     * @param string $orderUuid
     * @return array
     */
    public function load(string $orderUuid): array
    {
        $entity = $this->flagManager->getFlagData(self::FLAG_ORDER_PREFIX . $orderUuid);
        if (!is_array($entity)) {
            throw new UcpError(404, 'RESOURCE_NOT_FOUND', 'Order not found');
        }
        return $entity;
    }

    /**
     * Replace (PUT) a stored order entity after shape validation.
     *
     * @param string $orderUuid
     * @param array $body
     * @return array
     */
    public function replace(string $orderUuid, array $body): array
    {
        $this->load($orderUuid); // 404 when unknown
        $this->validateEntity($body);
        $this->store($orderUuid, $body);
        return $body;
    }

    /**
     * Minimal shape validation for PUT — bad enums/containers must 422.
     *
     * @param array $e
     * @return void
     */
    private function validateEntity(array $e): void
    {
        $requiredFields = [
            'ucp', 'id', 'checkout_id', 'permalink_url', 'line_items', 'fulfillment', 'currency', 'totals',
        ];
        foreach ($requiredFields as $k) {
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

    /**
     * Mark every line item shipped and push the order_shipped webhook.
     *
     * @param string $orderUuid
     * @return array{0: int, 1: array} [http status, body]
     */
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
     *
     * Retries up to 3 times on transport error / 5xx with the same
     * Webhook-Id, Webhook-Timestamp, and body.
     *
     * @param array $entity
     * @param string|null $url
     * @param string $eventType
     * @return void
     */
    public function sendWebhook(array $entity, ?string $url, string $eventType): void
    {
        if (!$url) {
            return;
        }
        // Platform-supplied URL: refuse private/internal targets (SSRF)
        // outside test mode.
        if (!$this->config->simulationSecret() && !$this->ssrfGuard->isPublicUrl($url)) {
            return;
        }
        $body = json_encode($entity);
        $webhookId = $this->identity->generateId();
        $timestamp = (string) time();
        try {
            $uri = UriFactory::factory($url);
            $port = $uri->getPort();
            // Laminas reports the scheme default (80/443) even when absent from
            // the URL; @authority must omit it (RFC 3986 normalization).
            $isDefaultPort = ($uri->getScheme() === 'https' && $port === 443)
                || ($uri->getScheme() === 'http' && $port === 80);
            $authority = (string) $uri->getHost() . ($port !== null && !$isDefaultPort ? ':' . $port : '');
            $path = (string) $uri->getPath() ?: '/';
        } catch (\Throwable) {
            $authority = '';
            $path = '/';
        }
        $ucpAgent = 'profile="' . $this->profile->baseUrl() . '/.well-known/ucp"';
        $digest = Rfc9421::contentDigest($body);

        $key = $this->profile->privateKey();
        $kid = $this->profile->publicJwk()['kid'];
        $components = ['@method', '@authority', '@path', 'content-digest', 'content-type',
                       'ucp-agent', 'webhook-id', 'webhook-timestamp', 'x-event-type'];
        $params = ';keyid="' . $kid . '"';
        $base = Rfc9421::signatureBase(
            $components,
            ['method' => 'POST', 'authority' => $authority, 'path' => $path],
            [
                'content-digest'    => $digest,
                'content-type'      => 'application/json',
                'ucp-agent'         => $ucpAgent,
                'webhook-id'        => $webhookId,
                'webhook-timestamp' => $timestamp,
                'x-event-type'      => $eventType,
            ],
            $params
        );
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
            'Signature'         => 'sig1=:' . base64_encode(Rfc9421::signBase($base, $key)) . ':',
        ];

        for ($attempt = 0, $delay = 500000; $attempt < 3; $attempt++, $delay *= 2) {
            $client = $this->httpClientFactory->create();
            $client->setTimeout(10);
            foreach ($headers as $name => $value) {
                $client->addHeader($name, $value);
            }
            $delivered = false;
            try {
                $client->post($url, $body);
                // Delivered (2xx) or permanent failure (4xx) — no retry.
                $delivered = (int) $client->getStatus() < 500;
            } catch (\Throwable) {
                $delivered = false; // transport error: retry after backoff
            }
            if ($delivered) {
                return;
            }
            usleep($delay);
        }
        // ponytail: in-request retry loop blocks the caller up to ~1.5s+timeouts;
        // move to a queued cron delivery when real traffic arrives.
    }
}
