<?php

declare(strict_types=1);

namespace Ucp\Agent\Controller\Profile;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Ucp\Agent\Model\Config;
use Ucp\Agent\Model\Profile;

/**
 * GET /.well-known/ucp — merchant UCP business profile.
 */
class Index implements HttpGetActionInterface
{
    /**
     * Inject profile endpoint dependencies.
     *
     * @param JsonFactory $jsonFactory
     * @param Config $config
     * @param Profile $profile
     */
    public function __construct(
        private readonly JsonFactory $jsonFactory,
        private readonly Config $config,
        private readonly Profile $profile,
    ) {
    }

    /**
     * Return the merchant business profile, or 404 when the module is disabled.
     *
     * @return Json
     */
    public function execute(): Json
    {
        $result = $this->jsonFactory->create();
        if (!$this->config->isEnabled()) {
            return $result->setHttpResponseCode(404)->setData(['error' => 'not_found']);
        }
        return $result->setData($this->profile->businessProfile());
    }
}
