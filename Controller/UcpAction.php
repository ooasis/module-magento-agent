<?php

declare(strict_types=1);

namespace Ucp\Agent\Controller;

use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Ucp\Agent\Model\Dispatcher;

/**
 * Base for UCP endpoint actions. CSRF is exempted because agent requests are
 * authenticated by RFC 9421 message signatures, not browser sessions.
 */
abstract class UcpAction implements CsrfAwareActionInterface
{
    /** Dispatcher operation name; set by each concrete action. */
    protected const OP = '';
    /** Request param carrying the resource id, or null for create ops. */
    protected const ID_PARAM = 'id';

    /**
     * Inject shared endpoint dependencies.
     *
     * @param JsonFactory $jsonFactory
     * @param HttpRequest $request
     * @param Dispatcher $dispatcher
     */
    public function __construct(
        protected readonly JsonFactory $jsonFactory,
        protected readonly HttpRequest $request,
        protected readonly Dispatcher $dispatcher,
    ) {
    }

    /**
     * Dispatch the operation named by static::OP and return its JSON result.
     *
     * @return Json
     */
    public function execute(): Json
    {
        $id = static::ID_PARAM ? ($this->request->getParam(static::ID_PARAM) ?: null) : null;
        [$status, $body] = $this->dispatcher->dispatch(static::OP, $this->request, $id);
        return $this->jsonFactory->create()->setHttpResponseCode($status)->setData($body);
    }

    /**
     * Never raise a CSRF validation exception for signed agent requests.
     *
     * @param RequestInterface $request
     * @return InvalidRequestException|null
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    /**
     * Always pass CSRF validation for signed agent requests.
     *
     * @param RequestInterface $request
     * @return bool|null
     */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }
}
