<?php

declare(strict_types=1);

namespace Ucp\Agent\Model;

use Magento\Framework\App\Request\Http as HttpRequest;
use Ucp\Agent\Lib\Rfc9421;
use Ucp\Agent\Lib\SignatureException;

/**
 * Request pipeline for every UCP endpoint: version negotiation, RFC 9421
 * verification, idempotency replay/409, op execution, UCP error envelopes.
 * Port of the conformance-proven WooCommerce dispatch layer.
 */
class Dispatcher
{
    /**
     * Wire the dispatch pipeline dependencies.
     *
     * @param Config $config
     * @param Profile $profile
     * @param Idempotency $idempotency
     * @param Checkout $checkout
     * @param Orders $orders
     */
    public function __construct(
        private readonly Config $config,
        private readonly Profile $profile,
        private readonly Idempotency $idempotency,
        private readonly Checkout $checkout,
        private readonly Orders $orders,
    ) {
    }

    /**
     * Run a UCP operation, converting any failure into a UCP error envelope.
     *
     * @param string $op
     * @param HttpRequest $request
     * @param string|null $id
     * @return array{0: int, 1: array} [http status, body]
     */
    public function dispatch(string $op, HttpRequest $request, ?string $id): array
    {
        try {
            return $this->run($op, $request, $id);
        } catch (UcpError $e) {
            return $this->error($e);
        } catch (\Throwable $e) {
            return $this->error(new UcpError(500, 'INTERNAL_ERROR', $e->getMessage()));
        }
    }

    /**
     * The dispatch pipeline.
     *
     * Enablement, version negotiation, signature verification, idempotency
     * replay/conflict, then the operation itself.
     *
     * @param string $op
     * @param HttpRequest $request
     * @param string|null $id
     * @return array{0: int, 1: array} [http status, body]
     */
    private function run(string $op, HttpRequest $request, ?string $id): array
    {
        if (!$this->config->isEnabled()) {
            throw new UcpError(404, 'RESOURCE_NOT_FOUND', 'UCP is not enabled on this store');
        }
        $ucpAgent = (string) $request->getHeader('ucp-agent');
        $this->checkVersion($ucpAgent);
        $this->verifySignatureIfPresent($request);
        $mutating = !str_starts_with($op, 'get_');
        $successStatus = $op === 'create_checkout' ? 201 : 200;

        if ($mutating && $op !== 'update_order') {
            $idemKey = (string) $request->getHeader('idempotency-key');
            if (!$idemKey) {
                throw new UcpError(422, 'INVALID_REQUEST', 'Idempotency-Key header is required');
            }
            $hash = $this->idempotency->hash($op, $id, (string) $request->getContent());
            $stored = $this->idempotency->check($idemKey, $hash);
            if ($stored !== null) {
                if (isset($stored['conflict'])) {
                    throw new UcpError(
                        409,
                        'IDEMPOTENCY_CONFLICT',
                        'Idempotency key reused with different parameters'
                    );
                }
                return [$stored['status'], $stored['body']];
            }
            $body = $this->execute($op, $request, $id);
            $this->idempotency->store($idemKey, $hash, $successStatus, $body);
            return [$successStatus, $body];
        }
        return [$successStatus, $this->execute($op, $request, $id)];
    }

    /**
     * Route the operation to its checkout/order handler with the decoded JSON body.
     *
     * @param string $op
     * @param HttpRequest $request
     * @param string|null $id
     * @return array
     */
    private function execute(string $op, HttpRequest $request, ?string $id): array
    {
        $json = json_decode((string) $request->getContent(), true);
        if (!is_array($json)) {
            $json = [];
        }
        $agent = (string) $request->getHeader('ucp-agent');
        return match ($op) {
            'create_checkout'   => $this->checkout->create($this->requireItems($json), $agent),
            'get_checkout'      => $this->checkout->load($id),
            'update_checkout'   => $this->checkout->update($id, $json, $agent),
            'complete_checkout' => $this->checkout->complete($id, $this->requirePayment($json)),
            'cancel_checkout'   => $this->checkout->cancel($id),
            'get_order'         => $this->orders->load($id),
            'update_order'      => $this->orders->replace($id, $json),
        };
    }

    /**
     * Require line_items or cart_id in a create_checkout body.
     *
     * @param array $json
     * @return array
     */
    private function requireItems(array $json): array
    {
        if (empty($json['line_items']) && empty($json['cart_id'])) {
            throw new UcpError(422, 'INVALID_REQUEST', 'line_items or cart_id is required');
        }
        return $json;
    }

    /**
     * Require the payment object in a complete_checkout body.
     *
     * @param array $json
     * @return array
     */
    private function requirePayment(array $json): array
    {
        if (!isset($json['payment'])) {
            throw new UcpError(422, 'INVALID_REQUEST', 'payment is required');
        }
        return $json;
    }

    /**
     * Date-based version negotiation from the UCP-Agent header.
     *
     * @param string $ucpAgent
     * @return void
     */
    private function checkVersion(string $ucpAgent): void
    {
        if (!$ucpAgent || !preg_match('/(?:^|;)\s*version=(?:"([^"]+)"|([^;]+))/i', $ucpAgent, $m)) {
            return; // no version param: compatible
        }
        $version = trim($m[1] !== '' ? $m[1] : $m[2]);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $version) || !strtotime($version)) {
            throw new UcpError(422, 'VERSION_INVALID_FORMAT', 'Invalid UCP version format: ' . $version);
        }
        if ($version > Profile::VERSION) {
            throw new UcpError(
                422,
                'VERSION_UNSUPPORTED',
                "Version $version is not supported. This merchant implements version " . Profile::VERSION . '.'
            );
        }
    }

    /**
     * RFC 9421 verification of inbound requests.
     *
     * Enforced only when the request carries signature headers (the spec permits
     * unsigned requests with alternative auth; strict mode is the admin toggle).
     *
     * @param HttpRequest $request
     * @return void
     */
    private function verifySignatureIfPresent(HttpRequest $request): void
    {
        $sigInput = (string) $request->getHeader('signature-input');
        if (!$sigInput || !$request->getHeader('signature')) {
            if ($this->config->strictSignatures()) {
                throw new UcpError(401, 'signature_missing', 'This merchant requires signed requests (RFC 9421)');
            }
            return;
        }
        $agent = (string) $request->getHeader('ucp-agent');
        $platformProfile = $this->profile->fetchPlatformProfile($agent);
        $keys = $platformProfile['ucp']['keys'] ?? $platformProfile['signing_keys'] ?? [];
        if (!$keys) {
            throw new UcpError(424, 'profile_unreachable', 'Unable to fetch signer profile keys');
        }
        $headers = [];
        foreach ($request->getHeaders() as $header) {
            $headers[strtolower($header->getFieldName())] = $header->getFieldValue();
        }
        $uri = $request->getUri();
        try {
            Rfc9421::verifyRestRequest([
                'method'    => $request->getMethod(),
                'authority' => $request->getHttpHost(),
                'path'      => (string) $uri->getPath() ?: '/',
                'query'     => (string) $uri->getQuery(),
                'body'      => (string) $request->getContent() ?: null,
                'headers'   => $headers,
            ], $keys);
        } catch (SignatureException $e) {
            $http = in_array($e->reason, ['digest_mismatch', 'algorithm_unsupported'], true) ? 400 : 401;
            throw new UcpError($http, $e->reason, $e->getMessage());
        }
    }

    /**
     * Convert a UcpError into [http status, UCP error envelope body].
     *
     * @param UcpError $e
     * @return array{0: int, 1: array}
     */
    private function error(UcpError $e): array
    {
        return [$e->http, [
            'ucp'      => ['version' => Profile::VERSION, 'status' => 'error'],
            'messages' => [[
                'type'     => 'error',
                'code'     => $e->ucpCode,
                'content'  => $e->content,
                'severity' => $e->severity,
            ]],
        ]];
    }
}
