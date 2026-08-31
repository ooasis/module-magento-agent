<?php

declare(strict_types=1);

namespace Ucp\Agent\Controller\Checkout;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Ucp\Agent\Controller\UcpAction;

class View extends UcpAction implements HttpGetActionInterface
{
    protected const OP = 'get_checkout';
    protected const ID_PARAM = 'id';
}
