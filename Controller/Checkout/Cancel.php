<?php

declare(strict_types=1);

namespace Ucp\Agent\Controller\Checkout;

use Magento\Framework\App\Action\HttpPostActionInterface;
use Ucp\Agent\Controller\UcpAction;

class Cancel extends UcpAction implements HttpPostActionInterface
{
    protected const OP = 'cancel_checkout';
    protected const ID_PARAM = 'id';
}
