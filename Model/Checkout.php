<?php

declare(strict_types=1);

namespace Ucp\Agent\Model;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Directory\Model\RegionFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DataObject\IdentityGeneratorInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\SalesRule\Api\RuleRepositoryInterface;
use Magento\SalesRule\Model\CouponFactory;
use Magento\SalesRule\Model\ResourceModel\Coupon as CouponResource;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * UCP checkout sessions. The session document is protocol-native (port of the
 * conformance-proven WooCommerce implementation); a real Magento order is
 * materialized through a guest quote at completion.
 */
class Checkout
{
    /**
     * Wire session storage, protocol services, and Magento commerce dependencies.
     *
     * @param SessionStore $sessions
     * @param Profile $profile
     * @param Payments $payments
     * @param Orders $orders
     * @param ProductRepositoryInterface $productRepository
     * @param StockRegistryInterface $stockRegistry
     * @param CustomerRepositoryInterface $customerRepository
     * @param ScopeConfigInterface $scopeConfig
     * @param StoreManagerInterface $storeManager
     * @param IdentityGeneratorInterface $identity
     * @param CouponFactory $couponFactory
     * @param CouponResource $couponResource
     * @param RuleRepositoryInterface $ruleRepository
     * @param CartManagementInterface $cartManagement
     * @param \Magento\Quote\Model\QuoteManagement $quoteManagement
     * @param CartRepositoryInterface $cartRepository
     * @param OrderRepositoryInterface $orderRepository
     * @param RegionFactory $regionFactory
     */
    public function __construct(
        private readonly SessionStore $sessions,
        private readonly Profile $profile,
        private readonly Payments $payments,
        private readonly Orders $orders,
        private readonly ProductRepositoryInterface $productRepository,
        private readonly StockRegistryInterface $stockRegistry,
        private readonly CustomerRepositoryInterface $customerRepository,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $storeManager,
        private readonly IdentityGeneratorInterface $identity,
        private readonly CouponFactory $couponFactory,
        private readonly CouponResource $couponResource,
        private readonly RuleRepositoryInterface $ruleRepository,
        private readonly CartManagementInterface $cartManagement,
        private readonly \Magento\Quote\Model\QuoteManagement $quoteManagement,
        private readonly CartRepositoryInterface $cartRepository,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly RegionFactory $regionFactory,
    ) {
    }

    // -- storage ------------------------------------------------------------

    /**
     * Load a checkout session document or fail with 404.
     *
     * @param string $id
     * @return array
     */
    public function load(string $id): array
    {
        $doc = $this->sessions->get($id);
        if (!$doc) {
            throw new UcpError(404, 'RESOURCE_NOT_FOUND', 'Checkout session not found');
        }
        return $doc;
    }

    /**
     * Persist a session document under its id.
     *
     * @param array $doc
     * @return void
     */
    public function save(array $doc): void
    {
        $this->sessions->save($doc['id'], $doc);
    }

    // -- endpoints ------------------------------------------------------------

    /**
     * Create a new checkout session document from the request body.
     *
     * @param array $body
     * @param string $ucpAgent
     * @return array
     */
    public function create(array $body, string $ucpAgent): array
    {
        $doc = [
            'ucp'      => $this->profile->responseEnvelope(),
            'id'       => $this->identity->generateId(),
            'status'   => 'incomplete',
            'currency' => $this->storeManager->getStore()->getCurrentCurrencyCode(),
            'links'    => [],
            'payment'  => ['instruments' => $this->stripCredentials($body['payment']['instruments'] ?? [])],
        ];
        if (isset($body['buyer'])) {
            $doc['buyer'] = $body['buyer'];
        }
        $doc['line_items'] = array_map(
            fn($li) => [
                'id'       => $this->identity->generateId(),
                'item'     => ['id' => $li['item']['id'] ?? ''],
                'quantity' => (int) ($li['quantity'] ?? 1),
            ],
            array_values($body['line_items'] ?? [])
        );
        if (!empty($body['fulfillment']['methods'])) {
            $doc['fulfillment'] = [
                'methods' => array_map([$this, 'normalizeMethod'], array_values($body['fulfillment']['methods'])),
            ];
        }
        if (!empty($body['discounts']['codes'])) {
            $doc['discounts'] = ['codes' => array_values($body['discounts']['codes'])];
        }
        $this->attachWebhookUrl($doc, $ucpAgent);
        $this->injectKnownAddresses($doc);
        $this->recalculate($doc);
        $this->save($doc);
        return $doc;
    }

    /**
     * Apply partial updates to a session and recalculate it.
     *
     * @param string $id
     * @param array $body
     * @param string $ucpAgent
     * @return array
     */
    public function update(string $id, array $body, string $ucpAgent): array
    {
        $doc = $this->load($id);
        $this->assertModifiable($doc);
        if (isset($body['line_items'])) {
            $doc['line_items'] = array_map(
                fn($li) => [
                    'id'       => $li['id'] ?? $this->identity->generateId(),
                    'item'     => ['id' => $li['item']['id'] ?? ''],
                    'quantity' => (int) ($li['quantity'] ?? 1),
                ],
                array_values($body['line_items'])
            );
        }
        if (isset($body['buyer'])) {
            $doc['buyer'] = $body['buyer'];
        }
        if (isset($body['payment'])) {
            $doc['payment'] = ['instruments' => $this->stripCredentials($body['payment']['instruments'] ?? [])];
        }
        if (isset($body['fulfillment'])) {
            $doc['fulfillment'] = $this->mergeFulfillment(
                $doc['fulfillment'] ?? ['methods' => []],
                $body['fulfillment']
            );
        }
        if (isset($body['discounts'])) {
            $doc['discounts'] = ['codes' => array_values($body['discounts']['codes'] ?? [])];
        }
        $this->attachWebhookUrl($doc, $ucpAgent);
        $this->injectKnownAddresses($doc);
        $this->recalculate($doc);
        $this->save($doc);
        return $doc;
    }

    /**
     * Mark a session as canceled.
     *
     * @param string $id
     * @return array
     */
    public function cancel(string $id): array
    {
        $doc = $this->load($id);
        $this->assertModifiable($doc);
        $doc['status'] = 'canceled';
        $this->save($doc);
        return $doc;
    }

    /**
     * Charge the payment, place the Magento order, and mark the session completed.
     *
     * @param string $id
     * @param array $body
     * @return array
     */
    public function complete(string $id, array $body): array
    {
        $doc = $this->load($id);
        $this->assertModifiable($doc);
        if (!$this->isCompletable($doc)) {
            throw new UcpError(
                400,
                'INVALID_REQUEST',
                'Fulfillment address and option must be selected before completion',
                'requires_buyer_input'
            );
        }
        $instrument = $body['payment']['instruments'][0] ?? null;
        if (!$instrument || empty($instrument['handler_id']) || empty($instrument['credential'])) {
            throw new UcpError(
                400,
                'INVALID_REQUEST',
                'A payment instrument with handler_id and credential is required'
            );
        }
        // Re-check stock before charging so payment isn't taken for unfillable items.
        foreach ($doc['line_items'] as $li) {
            $product = $this->product($li['item']['id']);
            $stock = $this->stockRegistry->getStockItem((int) $product->getId());
            if ($stock->getManageStock() && (float) $stock->getQty() < $li['quantity']) {
                throw new UcpError(409, 'OUT_OF_STOCK', 'Item ' . $li['item']['id'] . ' is out of stock');
            }
        }
        $total = $this->totalOf($doc['totals']);
        $transactionId = $this->payments->charge($instrument, $total, $doc['currency']);

        $orderUuid = $this->identity->generateId();
        $magentoOrderId = $this->createMagentoOrder($doc, $instrument, $orderUuid, $transactionId);
        $orderEntity = $this->orders->buildEntity($doc, $orderUuid);
        $this->orders->store($orderUuid, $orderEntity, $magentoOrderId);

        $doc['status'] = 'completed';
        $doc['order'] = ['id' => $orderUuid, 'permalink_url' => $this->profile->endpoint() . '/orders/' . $orderUuid];
        $this->save($doc);
        $this->orders->sendWebhook($orderEntity, $doc['platform']['webhook_url'] ?? null, 'order_placed');
        return $doc;
    }

    /**
     * Reject modification of completed or canceled sessions.
     *
     * @param array $doc
     * @return void
     */
    private function assertModifiable(array $doc): void
    {
        if (in_array($doc['status'], ['completed', 'canceled'], true)) {
            throw new UcpError(
                409,
                'CHECKOUT_NOT_MODIFIABLE',
                'Checkout is ' . $doc['status'] . ' and cannot be modified'
            );
        }
    }

    /**
     * Spec: payment credentials must never be echoed back or persisted.
     *
     * @param array $instruments
     * @return array
     */
    private function stripCredentials(array $instruments): array
    {
        return array_map(function ($i) {
            unset($i['credential']);
            return $i;
        }, array_values($instruments));
    }

    // -- recalculation pipeline ----------------------------------------------

    /**
     * Load a product by SKU or fail with INVALID_REQUEST.
     *
     * @param string $itemId
     * @return ProductInterface
     */
    public function product(string $itemId): ProductInterface
    {
        try {
            return $this->productRepository->get($itemId);
        } catch (NoSuchEntityException) {
            throw new UcpError(400, 'INVALID_REQUEST', 'Product ' . $itemId . ' not found');
        }
    }

    /**
     * Recompute line items, fulfillment options, discounts, and totals in place.
     *
     * @param array $doc
     * @return void
     */
    public function recalculate(array &$doc): void
    {
        $subtotal = 0;
        foreach ($doc['line_items'] as &$li) {
            $product = $this->product($li['item']['id']);
            $stock = $this->stockRegistry->getStockItem((int) $product->getId());
            if ($stock->getManageStock() && (float) $stock->getQty() < $li['quantity']) {
                throw new UcpError(400, 'OUT_OF_STOCK', 'Insufficient stock for item ' . $li['item']['id']);
            }
            $price = (int) round(((float) $product->getPrice()) * 100);
            $li['item'] = ['id' => $li['item']['id'], 'title' => $product->getName(), 'price' => $price];
            $lineTotal = $price * $li['quantity'];
            $li['totals'] = [
                ['type' => 'subtotal', 'amount' => $lineTotal],
                ['type' => 'total', 'amount' => $lineTotal],
            ];
            $subtotal += $lineTotal;
        }
        unset($li);

        $totals = [['type' => 'subtotal', 'amount' => $subtotal]];
        $fulfillmentTotal = 0;
        if (!empty($doc['fulfillment']['methods'])) {
            foreach ($doc['fulfillment']['methods'] as &$method) {
                $this->recomputeOptions($method, $subtotal);
                foreach ($method['groups'] ?? [] as $group) {
                    if (empty($group['selected_option_id'])) {
                        continue;
                    }
                    foreach ($group['options'] ?? [] as $opt) {
                        if ($opt['id'] === $group['selected_option_id']) {
                            $amount = $this->totalOf($opt['totals']);
                            $totals[] = ['type' => 'fulfillment', 'amount' => $amount];
                            $fulfillmentTotal += $amount;
                        }
                    }
                }
            }
            unset($method);
        }

        // Discounts: sequential on the shrinking (subtotal + fulfillment) base.
        $running = $subtotal + $fulfillmentTotal;
        $applied = [];
        foreach ($doc['discounts']['codes'] ?? [] as $code) {
            $rule = $this->ruleForCoupon($code);
            if ($rule === null) {
                continue; // unknown codes are silently ignored
            }
            [$canonicalCode, $title, $isPercent, $ruleAmount] = $rule;
            $amount = $isPercent
                ? (int) ($running * $ruleAmount / 100)
                : min($running, (int) round($ruleAmount * 100));
            if ($amount <= 0) {
                continue;
            }
            $running -= $amount;
            $applied[] = [
                'code'        => $canonicalCode,
                'title'       => $title,
                'amount'      => $amount,
                'allocations' => [['path' => "$.totals[?(@.type=='subtotal')]", 'amount' => $amount]],
            ];
            $totals[] = ['type' => 'discount', 'amount' => -$amount];
        }
        if (isset($doc['discounts'])) {
            $doc['discounts']['applied'] = $applied;
        }

        $totals[] = ['type' => 'total', 'amount' => array_sum(array_map(
            fn($t) => $t['type'] === 'total' ? 0 : $t['amount'],
            $totals
        ))];
        $doc['totals'] = $totals;
        $doc['status'] = $this->isCompletable($doc) ? 'ready_for_complete' : 'incomplete';
    }

    /**
     * Resolve a coupon code to its sales rule data, or null if unknown.
     *
     * @param string $code
     * @return array{0: string, 1: string, 2: bool, 3: float}|null [code, title, isPercent, amount]
     */
    private function ruleForCoupon(string $code): ?array
    {
        $coupon = $this->couponFactory->create();
        $this->couponResource->load($coupon, $code, 'code');
        if (!$coupon->getId()) {
            return null;
        }
        try {
            $rule = $this->ruleRepository->getById((int) $coupon->getRuleId());
        } catch (NoSuchEntityException) {
            return null;
        }
        return [
            (string) $coupon->getCode(),
            $rule->getName() ?: (string) $coupon->getCode(),
            $rule->getSimpleAction() === 'by_percent',
            (float) $rule->getDiscountAmount(),
        ];
    }

    /**
     * Whether a fulfillment destination and option have been selected for completion.
     *
     * @param array $doc
     * @return bool
     */
    public function isCompletable(array $doc): bool
    {
        if (empty($doc['line_items'])) {
            return false;
        }
        foreach ($doc['fulfillment']['methods'] ?? [] as $method) {
            if (($method['type'] ?? 'shipping') === 'shipping' && empty($method['selected_destination_id'])) {
                continue;
            }
            foreach ($method['groups'] ?? [] as $group) {
                if (!empty($group['selected_option_id'])) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Extract the 'total' amount from a totals list.
     *
     * @param array $totals
     * @return int
     */
    private function totalOf(array $totals): int
    {
        foreach ($totals as $t) {
            if ($t['type'] === 'total') {
                return $t['amount'];
            }
        }
        return 0;
    }

    // -- fulfillment ----------------------------------------------------------

    /**
     * Normalize an incoming fulfillment method to the response shape.
     *
     * @param array $m
     * @return array
     */
    private function normalizeMethod(array $m): array
    {
        $method = [
            'id'            => $m['id'] ?? ('method_' . $this->identity->generateId()),
            'type'          => $m['type'] ?? 'shipping',
            'line_item_ids' => array_values($m['line_item_ids'] ?? []),
        ];
        if (isset($m['destinations'])) {
            $method['destinations'] = array_map([$this, 'normalizeDestination'], array_values($m['destinations']));
        }
        $method['selected_destination_id'] = $m['selected_destination_id'] ?? null;
        if (isset($m['groups'])) {
            $method['groups'] = array_map(fn($g) => [
                'id'                 => $g['id'] ?? ('group_' . $this->identity->generateId()),
                'line_item_ids'      => array_values($g['line_item_ids'] ?? []),
                'selected_option_id' => $g['selected_option_id'] ?? null,
            ], array_values($m['groups']));
        }
        return $method;
    }

    /**
     * Accept SDK aliases (locality/region) and emit the response shape.
     *
     * @param array $d
     * @return array
     */
    private function normalizeDestination(array $d): array
    {
        $out = [
            'id'               => $d['id'] ?? ('dest_' . $this->identity->generateId()),
            'type'             => 'shipping_address',
            'street_address'   => $d['street_address'] ?? '',
            'address_locality' => $d['address_locality'] ?? $d['locality'] ?? '',
            'address_region'   => $d['address_region'] ?? $d['region'] ?? '',
            'postal_code'      => $d['postal_code'] ?? '',
            'address_country'  => $d['address_country'] ?? '',
        ];
        foreach (['full_name', 'first_name', 'last_name', 'phone_number', 'extended_address'] as $extra) {
            if (isset($d[$extra])) {
                $out[$extra] = $d[$extra];
            }
        }
        return $out;
    }

    /**
     * Hierarchical merge per the spec: match methods by id, replace-if-sent per field.
     *
     * @param array $existing
     * @param array $incoming
     * @return array
     */
    private function mergeFulfillment(array $existing, array $incoming): array
    {
        $result = ['methods' => []];
        $existingMethods = $existing['methods'] ?? [];
        foreach (array_values($incoming['methods'] ?? []) as $in) {
            $match = null;
            foreach ($existingMethods as $ex) {
                if (isset($in['id']) && $ex['id'] === $in['id']) {
                    $match = $ex;
                }
            }
            if ($match === null && !isset($in['id']) && count($existingMethods) === 1) {
                $match = $existingMethods[0];
            }
            $normalized = $this->normalizeMethod($in);
            if ($match) {
                $normalized['id'] = $match['id'];
                if (!isset($in['destinations'])) {
                    $normalized['destinations'] = $match['destinations'] ?? [];
                }
                if (!isset($in['groups']) && isset($match['groups'])) {
                    $normalized['groups'] = $match['groups'];
                }
                if (empty($normalized['line_item_ids'])) {
                    $normalized['line_item_ids'] = $match['line_item_ids'];
                }
            }
            $result['methods'][] = $normalized;
        }
        return $result;
    }

    /**
     * Compute shipping options for a method's selected destination from the
     * store's carrier configuration (flatrate, freeshipping).
     * ponytail: config-read carriers only (flat per-order rate + free-shipping
     * threshold) — swap to quote-backed collectShippingRates() when real
     * carriers (UPS, table rates) are needed.
     *
     * @param array $method
     * @param int $subtotal
     * @return void
     */
    private function recomputeOptions(array &$method, int $subtotal): void
    {
        if (($method['type'] ?? 'shipping') !== 'shipping' || empty($method['selected_destination_id'])) {
            return;
        }
        $hasDest = false;
        foreach ($method['destinations'] ?? [] as $d) {
            if ($d['id'] === $method['selected_destination_id']) {
                $hasDest = true;
            }
        }
        if (!$hasDest) {
            return;
        }
        $options = [];
        if ($this->carrierFlag('carriers/flatrate/active')) {
            $amount = (int) round(((float) $this->carrierValue('carriers/flatrate/price')) * 100);
            $options[] = [
                'id'     => 'flatrate',
                'title'  => (string) ($this->carrierValue('carriers/flatrate/title') ?: 'Flat Rate'),
                'totals' => [['type' => 'subtotal', 'amount' => $amount], ['type' => 'total', 'amount' => $amount]],
            ];
        }
        if ($this->carrierFlag('carriers/freeshipping/active')) {
            $min = (int) round(((float) $this->carrierValue('carriers/freeshipping/free_shipping_subtotal')) * 100);
            if ($subtotal >= $min) {
                $options[] = [
                    'id'     => 'freeshipping',
                    'title'  => (string) ($this->carrierValue('carriers/freeshipping/title') ?: 'Free Shipping'),
                    'totals' => [['type' => 'subtotal', 'amount' => 0], ['type' => 'total', 'amount' => 0]],
                ];
            }
        }
        usort($options, fn($a, $b) => $this->totalOf($a['totals']) <=> $this->totalOf($b['totals']));

        if (empty($method['groups'])) {
            $method['groups'] = [[
                'id'                 => 'group_' . $this->identity->generateId(),
                'line_item_ids'      => $method['line_item_ids'],
                'selected_option_id' => null,
            ]];
        }
        foreach ($method['groups'] as &$group) {
            $group['options'] = $options;
        }
        unset($group);
    }

    /**
     * Read a boolean carrier config flag.
     *
     * @param string $path
     * @return bool
     */
    private function carrierFlag(string $path): bool
    {
        return $this->scopeConfig->isSetFlag($path, ScopeInterface::SCOPE_STORE);
    }

    /**
     * Read a raw carrier config value.
     *
     * @param string $path
     * @return mixed
     */
    private function carrierValue(string $path): mixed
    {
        return $this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE);
    }

    /**
     * Known-customer address injection: Magento customer matched by buyer email.
     *
     * @param array $doc
     * @return void
     */
    private function injectKnownAddresses(array &$doc): void
    {
        $email = $doc['buyer']['email'] ?? null;
        if (!$email || empty($doc['fulfillment']['methods'])) {
            return;
        }
        try {
            $customer = $this->customerRepository->get($email);
        } catch (\Throwable) {
            return;
        }
        $stored = [];
        foreach ($customer->getAddresses() ?? [] as $address) {
            $street = $address->getStreet()[0] ?? '';
            if (!$street) {
                continue;
            }
            $stored[] = [
                'id'               => 'addr_' . $address->getId(),
                'type'             => 'shipping_address',
                'street_address'   => $street,
                'address_locality' => (string) $address->getCity(),
                'address_region'   => (string) ($address->getRegion() ? $address->getRegion()->getRegionCode() : ''),
                'postal_code'      => (string) $address->getPostcode(),
                'address_country'  => (string) $address->getCountryId(),
            ];
        }
        foreach ($doc['fulfillment']['methods'] as &$method) {
            if (($method['type'] ?? 'shipping') !== 'shipping') {
                continue;
            }
            if (empty($method['destinations'])) {
                if ($stored) {
                    $method['destinations'] = array_values($stored);
                }
            } else {
                $this->adoptStoredAddressIds($method, $stored);
            }
        }
        unset($method);
    }

    /**
     * Content-duplicate destinations adopt the stored customer address id.
     *
     * @param array $method
     * @param array $stored
     * @return void
     */
    private function adoptStoredAddressIds(array &$method, array $stored): void
    {
        foreach ($method['destinations'] as &$d) {
            foreach ($stored as $s) {
                if ($s['street_address'] === $d['street_address'] && $s['postal_code'] === $d['postal_code']) {
                    if (($method['selected_destination_id'] ?? null) === $d['id']) {
                        $method['selected_destination_id'] = $s['id'];
                    }
                    $d['id'] = $s['id'];
                }
            }
        }
        unset($d);
    }

    /**
     * Attach the webhook URL discovered from the agent's UCP platform profile.
     *
     * @param array $doc
     * @param string $ucpAgent
     * @return void
     */
    private function attachWebhookUrl(array &$doc, string $ucpAgent): void
    {
        $url = $this->profile->webhookUrlFromProfile($this->profile->fetchPlatformProfile($ucpAgent));
        if ($url) {
            $doc['platform'] = ['webhook_url' => $url];
        }
    }

    /**
     * Returns [selected destination array|null, selected option id|null, option title|null, amount].
     *
     * @param array $doc
     * @return array
     */
    public function selectedFulfillment(array $doc): array
    {
        foreach ($doc['fulfillment']['methods'] ?? [] as $method) {
            $dest = null;
            foreach ($method['destinations'] ?? [] as $d) {
                if ($d['id'] === ($method['selected_destination_id'] ?? null)) {
                    $dest = $d;
                }
            }
            foreach ($method['groups'] ?? [] as $group) {
                foreach ($group['options'] ?? [] as $opt) {
                    if ($opt['id'] === ($group['selected_option_id'] ?? null)) {
                        return [$dest, $opt['id'], $opt['title'], $this->totalOf($opt['totals'])];
                    }
                }
            }
            if ($dest) {
                return [$dest, null, null, 0];
            }
        }
        return [null, null, null, 0];
    }

    // -- Magento order creation --------------------------------------------

    /**
     * Place a real Magento order through the quote pipeline.
     *
     * @param array $doc
     * @param array $instrument
     * @param string $orderUuid
     * @param string|null $transactionId
     * @return string the Magento order increment id
     */
    private function createMagentoOrder(
        array $doc,
        array $instrument,
        string $orderUuid,
        ?string $transactionId
    ): string {
        $cartId = (int) $this->cartManagement->createEmptyCart();
        $quote = $this->cartRepository->get($cartId);
        $quote->setStoreId((int) $this->storeManager->getStore()->getId());
        $quote->setCustomerIsGuest(true);
        $quote->setCustomerEmail($doc['buyer']['email'] ?? 'agent-order@example.com');
        $quote->setCustomerFirstname($doc['buyer']['first_name'] ?? 'UCP');
        $quote->setCustomerLastname($doc['buyer']['last_name'] ?? 'Agent');

        foreach ($doc['line_items'] as $li) {
            $product = $this->productRepository->get($li['item']['id']);
            $result = $quote->addProduct($product, $li['quantity']);
            if (is_string($result)) {
                throw new UcpError(400, 'INVALID_REQUEST', 'Cannot add ' . $li['item']['id'] . ': ' . $result);
            }
        }

        [$dest, $optionId, , ] = $this->selectedFulfillment($doc);
        $addressData = $this->quoteAddressData($doc, $dest);
        // Agent addresses are validated at the protocol layer; skip Magento's
        // storefront form rules (UCP permits addresses without city/region).
        $quote->getBillingAddress()->addData($addressData)->setShouldIgnoreValidation(true);
        if ($dest && !$quote->isVirtual()) {
            $shippingAddress = $quote->getShippingAddress();
            $shippingAddress->addData($addressData)->setShouldIgnoreValidation(true);
            $shippingAddress->setCollectShippingRates(true)->collectShippingRates();
            $carrier = $optionId === 'freeshipping' ? 'freeshipping_freeshipping' : 'flatrate_flatrate';
            $shippingAddress->setShippingMethod($carrier);
        }
        foreach ($doc['discounts']['applied'] ?? [] as $appliedCoupon) {
            $quote->setCouponCode($appliedCoupon['code']);
            break; // Magento supports one coupon code per quote
        }
        $quote->getPayment()->importData(['method' => 'ucp_agent']);
        $quote->setCheckoutMethod(CartManagementInterface::METHOD_GUEST);
        $quote->collectTotals();
        $this->cartRepository->save($quote);

        // Submit the in-memory quote: reloading via placeOrder($cartId) would
        // drop the non-persistent should_ignore_validation flags set above.
        $order = $this->quoteManagement->submit($quote);
        $note = 'UCP agent checkout ' . $doc['id'] . ' completed (UCP order ' . $orderUuid . ').';
        if ($transactionId) {
            $note .= ' Charged via UCP payment handler, transaction ' . $transactionId . '.';
        }
        // ponytail: Magento's own totals may differ from the UCP-agreed totals
        // (discount base excludes fulfillment here) — the UCP entity is authoritative
        // for the agent; reconcile order totals when real merchant accounting needs it.
        $order->addCommentToStatusHistory($note);
        $this->orderRepository->save($order);
        return (string) $order->getIncrementId();
    }

    /**
     * Map the selected destination (or buyer fallbacks) to Magento quote address data.
     *
     * @param array $doc
     * @param array|null $dest
     * @return array
     */
    private function quoteAddressData(array $doc, ?array $dest): array
    {
        $src = $dest ?? [];
        $data = [
            'firstname'  => $src['first_name'] ?? ($doc['buyer']['first_name'] ?? 'UCP'),
            'lastname'   => $src['last_name'] ?? ($doc['buyer']['last_name'] ?? 'Agent'),
            'street'     => $src['street_address'] ?? '',
            'city'       => ($src['address_locality'] ?? '') !== '' ? $src['address_locality'] : '-',
            'postcode'   => $src['postal_code'] ?? '',
            'country_id' => $src['address_country'] ?? '',
            'telephone'  => $src['phone_number'] ?? '000-000-0000',
            'email'      => $doc['buyer']['email'] ?? 'agent-order@example.com',
        ];
        if (!empty($src['address_region']) && !empty($src['address_country'])) {
            $region = $this->regionFactory->create()->loadByCode($src['address_region'], $src['address_country']);
            if ($region->getId()) {
                $data['region_id'] = (int) $region->getId();
            }
            $data['region'] = $src['address_region'];
        }
        return $data;
    }
}
