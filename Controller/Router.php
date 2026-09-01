<?php

declare(strict_types=1);

namespace Ucp\Agent\Controller;

use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\RouterInterface;

/**
 * Routes the UCP REST surface (paths the standard router can't express:
 * the dotted well-known path, dashed resource names, and path-segment ids).
 *
 *   GET  /.well-known/ucp                            → profile/index
 *   POST /ucp/checkout-sessions                      → checkout/create
 *   GET  /ucp/checkout-sessions/{id}                 → checkout/view
 *   PUT  /ucp/checkout-sessions/{id}                 → checkout/update
 *   POST /ucp/checkout-sessions/{id}/complete        → checkout/complete
 *   POST /ucp/checkout-sessions/{id}/cancel          → checkout/cancel
 *   GET  /ucp/orders/{id}                            → order/view
 *   PUT  /ucp/orders/{id}                            → order/update
 *   POST /ucp/testing/simulate-shipping/{order_id}   → testing/simulate
 */
class Router implements RouterInterface
{
    /**
     * Rewrites matching paths to the standard "ucp" front-name route and
     * returns null so the standard router dispatches them — returning a
     * Forward here would re-enter this router on every match iteration.
     *
     * @param RequestInterface $request
     * @return ActionInterface|null
     */
    public function match(RequestInterface $request): ?ActionInterface
    {
        $route = $this->resolve(trim($request->getPathInfo(), '/'), $request->getMethod(), $request);
        if ($route !== null) {
            [$controller, $action] = $route;
            $request->setPathInfo('/ucp/' . $controller . '/' . $action);
        }
        return null;
    }

    /**
     * Resolve a UCP path and HTTP method to a controller/action pair, capturing path ids.
     *
     * @param string $path
     * @param string $method
     * @param RequestInterface $request
     * @return array{0: string, 1: string}|null [controller, action]
     */
    private function resolve(string $path, string $method, RequestInterface $request): ?array
    {
        if ($path === '.well-known/ucp') {
            return $method === 'GET' ? ['profile', 'index'] : null;
        }
        // The conformance suite hits simulate-shipping at the site root.
        if (preg_match('#^testing/simulate-shipping/([A-Za-z0-9\-]+)$#', $path, $m)) {
            $request->setParams(['order_id' => $m[1]]);
            return $method === 'POST' ? ['testing', 'simulate'] : null;
        }
        if (!str_starts_with($path, 'ucp/')) {
            return null;
        }
        $parts = explode('/', substr($path, 4));

        if ($parts[0] === 'checkout-sessions') {
            if (count($parts) === 1) {
                return $method === 'POST' ? ['checkout', 'create'] : null;
            }
            $request->setParams(['id' => $parts[1]]);
            if (count($parts) === 2) {
                return match ($method) {
                    'GET' => ['checkout', 'view'],
                    'PUT' => ['checkout', 'update'],
                    default => null,
                };
            }
            if (count($parts) === 3 && $method === 'POST' && in_array($parts[2], ['complete', 'cancel'], true)) {
                return ['checkout', $parts[2]];
            }
            return null;
        }

        if ($parts[0] === 'orders' && count($parts) === 2) {
            $request->setParams(['id' => $parts[1]]);
            return match ($method) {
                'GET' => ['order', 'view'],
                'PUT' => ['order', 'update'],
                default => null,
            };
        }

        return null;
    }
}
