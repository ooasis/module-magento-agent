<?php

declare(strict_types=1);

namespace Ucp\Agent\Controller\Testing;

use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Ucp\Agent\Model\Config;
use Ucp\Agent\Model\Orders;

/**
 * POST /testing/simulate-shipping/{order_id} — conformance test hook,
 * gated by the Simulation-Secret header.
 */
class Simulate implements HttpPostActionInterface, CsrfAwareActionInterface
{
    /**
     * Inject simulation endpoint dependencies.
     *
     * @param JsonFactory $jsonFactory
     * @param HttpRequest $request
     * @param Config $config
     * @param Orders $orders
     */
    public function __construct(
        private readonly JsonFactory $jsonFactory,
        private readonly HttpRequest $request,
        private readonly Config $config,
        private readonly Orders $orders,
    ) {
    }

    /**
     * Simulate shipping for an order when the Simulation-Secret header matches.
     *
     * @return Json
     */
    public function execute(): Json
    {
        $result = $this->jsonFactory->create();
        $secret = $this->config->simulationSecret();
        if (!$secret || !$this->config->isEnabled()) {
            return $result->setHttpResponseCode(500)->setData(['error' => 'simulation secret not configured']);
        }
        if (!hash_equals($secret, (string) $this->request->getHeader('simulation-secret'))) {
            return $result->setHttpResponseCode(403)->setData(['error' => 'forbidden']);
        }
        [$status, $body] = $this->orders->simulateShipping((string) $this->request->getParam('order_id'));
        return $result->setHttpResponseCode($status)->setData($body);
    }

    /**
     * Never raise a CSRF validation exception — this hook is secret-gated, not session-based.
     *
     * @param RequestInterface $request
     * @return InvalidRequestException|null
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    /**
     * Always pass CSRF validation — this hook is secret-gated, not session-based.
     *
     * @param RequestInterface $request
     * @return bool|null
     */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }
}
