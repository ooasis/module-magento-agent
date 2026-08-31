<?php

declare(strict_types=1);

namespace Ucp\Agent\Controller\Checkout;

use Magento\Framework\App\Action\HttpPutActionInterface;
use Ucp\Agent\Controller\UcpAction;

class Update extends UcpAction implements HttpPutActionInterface
{
    protected const OP = 'update_checkout';
    protected const ID_PARAM = 'id';
}
