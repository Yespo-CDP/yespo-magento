<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration\Observer;

use Yespo\Cdp\CustomerData\TrackingIdentity;
use Yespo\Cdp\Model\Queue\Consumer\EventConsumer;
use Yespo\Cdp\Test\Integration\AbstractYespoIntegrationTestCase;
use Yespo\Cdp\Test\Integration\Fixture\OrderPlacer;
use Magento\Checkout\Model\Cart;
use Magento\Customer\Model\AccountManagement;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Area;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\State;
use Magento\Framework\Event\ManagerInterface;
use Magento\Integration\Api\CustomerTokenServiceInterface;
use Magento\LoginAsCustomerApi\Api\AuthenticateCustomerBySecretInterface;
use Magento\LoginAsCustomerApi\Api\Data\AuthenticationDataInterface;
use Magento\LoginAsCustomerApi\Api\SaveAuthenticationDataInterface;
use Magento\Sales\Model\Order;

/**
 * Storefront actions produce the server-side tracking events.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 * @magentoAppArea frontend
 */
class TrackingEventsTest extends AbstractYespoIntegrationTestCase
{
    private const TOPIC = 'yespo.event.publish';

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            'yespo_cdp/integration/enabled'                  => '1',
            'yespo_cdp/integration/connected_website_id'     => '1',
            'yespo_cdp/integration/site_id'                  => 'SITE1',
            'yespo_cdp_options/integration/tracker_url'      => 'https://tracker.test/api/v2',
            'yespo_cdp_web/events/enabled'                   => '1',
            'yespo_cdp_web/events/status_cart_enabled'       => '1',
            'yespo_cdp_web/events/customer_data_enabled'     => '1',
            'yespo_cdp_web/events/purchased_items_enabled'   => '1',
            'yespo_cdp_web/events/customer_data_lead_ms'     => '0',
            'yespo_cdp_contacts/sync/data_sync_enabled'      => '0',
            'yespo_cdp_contacts/sync/sync_on_update'         => '0',
            'carriers/flatrate/active'                       => '1',
            'payment/checkmo/active'                         => '1',
        ] as $path => $value) {
            $this->setConfig($path, $value);
        }
        $this->setRawConfig('yespo_cdp/integration/enabled', '1');
        $this->connection()->delete($this->table('queue_message'), ['topic_name = ?' => self::TOPIC]);
        $_COOKIE['sc'] = 'browser-sc';
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        unset($_COOKIE['sc']);
        parent::tearDown();
    }

    /**
     * @return CustomerInterface
     */
    private function createCustomer(): CustomerInterface
    {
        /** @var CustomerInterface $customer */
        $customer = $this->objectManager->get(CustomerInterfaceFactory::class)->create();
        $customer->setWebsiteId(1)->setStoreId(1)->setGroupId(1)->setFirstname('Yespo')->setLastname('Tracking')
            ->setEmail('yespo.tracking.' . uniqid() . '@example.com');
        return $this->objectManager->get(CustomerRepositoryInterface::class)->save($customer);
    }

    /**
     * @return list<string>
     */
    private function queuedEventNames(): array
    {
        $names = [];
        foreach ($this->queuedPayloads(self::TOPIC) as $payload) {
            foreach (isset($payload['batch']) ? (array) $payload['batch'] : [$payload] as $event) {
                $names[] = (string) ($event['GeneralInfo']['eventName'] ?? '');
            }
        }
        return $names;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sendQueuedEvents(): array
    {
        $consumer = $this->objectManager->get(EventConsumer::class);
        while (($message = $this->takeQueued(self::TOPIC)) !== null) {
            $consumer->process($message);
        }
        return array_map(
            static fn (array $request): array => (array) json_decode($request['body'], true),
            $this->curl->requestsTo('POST', 'https://tracker.test/api/v2')
        );
    }

    /**
     * The test transaction never commits, so the event is raised by hand.
     *
     * @param Cart $cart
     * @return void
     */
    private function commitCart(Cart $cart): void
    {
        $this->objectManager->get(ManagerInterface::class)
            ->dispatch('sales_quote_save_commit_after', ['quote' => $cart->getQuote()]);
    }

    /**
     * @param Order $order
     * @return Order
     */
    private function commitOrder(Order $order): Order
    {
        $this->objectManager->get(ManagerInterface::class)
            ->dispatch('sales_order_save_commit_after', ['order' => $order, 'data_object' => $order]);

        return $order;
    }

    /**
     * @return void
     */
    public function testACartChangeSendsStatusCartOncePerChange(): void
    {
        $cart = $this->objectManager->get(Cart::class);
        $cart->addProduct(239, ['qty' => 2]);
        $cart->save();
        $this->commitCart($cart);
        $cart->save();
        $this->commitCart($cart);

        $this->assertSame(['StatusCart'], $this->queuedEventNames(), 'saving an unchanged cart again sends nothing');

        $cart->addProduct(240, ['qty' => 1]);
        $cart->save();
        $this->commitCart($cart);
        $this->assertSame(['StatusCart', 'StatusCart'], $this->queuedEventNames());

        $sent = $this->sendQueuedEvents();
        $this->assertCount(2, $sent);
        $this->assertSame('SITE1', $sent[0]['GeneralInfo']['siteId']);
        $this->assertSame('239', (string) $sent[0]['StatusCart']['Products'][0]['productKey']);
        $this->assertSame(2, $sent[0]['StatusCart']['Products'][0]['quantity']);
        $this->assertSame(['239', '240'], array_map(
            static fn (array $product): string => (string) $product['productKey'],
            $sent[1]['StatusCart']['Products']
        ), 'the second event carries the whole cart');
    }

    /**
     * @return void
     */
    public function testQueuedEventsAreDiscardedOnceTheIntegrationIsDisabled(): void
    {
        $cart = $this->objectManager->get(Cart::class);
        $cart->addProduct(239, ['qty' => 1]);
        $cart->save();
        $this->commitCart($cart);
        $this->assertSame(['StatusCart'], $this->queuedEventNames());

        $this->setRawConfig('yespo_cdp/integration/enabled', '0');
        $this->setRawConfig('yespo_cdp/integration/disabled_reason', 'invalid_key');

        $this->assertSame([], $this->sendQueuedEvents());
    }

    /**
     * @return void
     */
    public function testLoginSendsCustomerDataWithTheCustomersEmail(): void
    {
        $customer = $this->createCustomer();

        $this->objectManager->get(CustomerSession::class)->loginById((int) $customer->getId());

        $sent = $this->sendQueuedEvents();
        $this->assertCount(1, $sent);
        $this->assertSame('CustomerData', $sent[0]['GeneralInfo']['eventName']);
        $this->assertSame($customer->getEmail(), $sent[0]['GeneralInfo']['user_email']);
        $this->assertSame((string) $customer->getId(), (string) $sent[0]['GeneralInfo']['externalCustomerId']);
        $this->assertSame(['sc' => 'browser-sc'], $sent[0]['GeneralInfo']['cookies'], 'the customer\'s own browser is linked');
    }

    /**
     * @magentoAppArea webapi_rest
     * @return void
     */
    public function testTokenLoginByPasswordSendsCustomerData(): void
    {
        // method-level @magentoAppArea leaves State without a code
        $state = $this->objectManager->get(State::class);
        if ((string) $state->getAreaCode() === '') {
            $state->setAreaCode(Area::AREA_WEBAPI_REST);
        }
        $password = 'Yespo-Token-2026';
        /** @var CustomerInterface $customer */
        $customer = $this->objectManager->get(CustomerInterfaceFactory::class)->create();
        $customer->setWebsiteId(1)->setStoreId(1)->setGroupId(1)->setFirstname('Yespo')->setLastname('Token')
            ->setEmail('yespo.token.' . uniqid() . '@example.com');
        $customer = $this->objectManager->get(AccountManagement::class)->createAccount($customer, $password);
        $this->sendQueuedEvents();

        $this->objectManager->get(CustomerTokenServiceInterface::class)
            ->createCustomerAccessToken((string) $customer->getEmail(), $password);

        $sent = $this->sendQueuedEvents();
        $this->assertCount(1, $sent);
        $this->assertSame('CustomerData', $sent[0]['GeneralInfo']['eventName']);
        $this->assertSame((string) $customer->getId(), (string) $sent[0]['GeneralInfo']['externalCustomerId']);
        $this->assertSame($customer->getEmail(), $sent[0]['GeneralInfo']['user_email']);
    }

    /**
     * @return void
     */
    public function testAGuestOrderIntroducesTheGuestBeforeItsPurchase(): void
    {
        $email = 'yespo.guest.' . uniqid() . '@example.com';
        $order = $this->commitOrder(
            $this->objectManager->create(OrderPlacer::class)->asGuest($email)->add(239, ['qty' => 2])->place()
        );

        $sent = array_values(array_filter(
            $this->sendQueuedEvents(),
            static fn (array $event): bool => $event['GeneralInfo']['eventName'] !== 'StatusCart'
        ));

        $this->assertSame(['CustomerData', 'PurchasedItems'], array_map(
            static fn (array $event): string => $event['GeneralInfo']['eventName'],
            $sent
        ), 'CustomerData first, so Yespo can link the purchase to the contact');
        $this->assertSame($email, $sent[0]['GeneralInfo']['user_email']);
        $this->assertSame($email, $sent[1]['GeneralInfo']['user_email']);
        $this->assertStringContainsString((string) $order->getIncrementId(), (string) json_encode($sent[1]['PurchasedItems']));
    }

    /**
     * @return void
     */
    public function testACustomerOrderSendsOnlyThePurchase(): void
    {
        $customer = $this->createCustomer();
        $this->commitOrder($this->objectManager->create(OrderPlacer::class)
            ->asCustomer((int) $customer->getId(), (string) $customer->getEmail())->add(239)->place());

        $names = array_values(array_filter($this->queuedEventNames(), static fn (string $name): bool => $name !== 'StatusCart'));
        $this->assertSame(['PurchasedItems'], $names);
    }

    /**
     * @return void
     */
    public function testAnUncommittedOrderSendsNoPurchase(): void
    {
        $customer = $this->createCustomer();
        $this->objectManager->create(OrderPlacer::class)
            ->asCustomer((int) $customer->getId(), (string) $customer->getEmail())->add(239)->place();

        $names = array_values(array_filter($this->queuedEventNames(), static fn (string $name): bool => $name !== 'StatusCart'));
        $this->assertSame([], $names);
    }

    /**
     * @return void
     */
    public function testARepeatedCommitOfThePlacedOrderSendsThePurchaseOnce(): void
    {
        $customer = $this->createCustomer();
        $order    = $this->commitOrder($this->objectManager->create(OrderPlacer::class)
            ->asCustomer((int) $customer->getId(), (string) $customer->getEmail())->add(239)->place());
        $this->commitOrder($order);

        $names = array_values(array_filter($this->queuedEventNames(), static fn (string $name): bool => $name !== 'StatusCart'));
        $this->assertSame(['PurchasedItems'], $names);
    }

    /**
     * @return void
     */
    public function testAnAdminLoggedInAsTheCustomerIsNeverLinkedToTheCustomer(): void
    {
        $customer = $this->createCustomer();
        $this->setConfig('login_as_customer/general/enabled', '1');
        $secret = $this->objectManager->get(SaveAuthenticationDataInterface::class)->execute(
            $this->objectManager->create(AuthenticationDataInterface::class, [
                'customerId' => (int) $customer->getId(),
                'adminId'    => 1,
            ])
        );

        $request = $this->objectManager->get(RequestInterface::class);
        $request->setModuleName('loginascustomer');
        $this->objectManager->get(AuthenticateCustomerBySecretInterface::class)->execute($secret);
        $this->assertTrue($this->objectManager->get(CustomerSession::class)->isLoggedIn(), 'logged in as the customer');
        $this->assertSame([], $this->queuedEventNames(), 'no CustomerData for the admin\'s browser');

        $request->setModuleName('checkout');
        $cart = $this->objectManager->get(Cart::class);
        $cart->addProduct(239, ['qty' => 1]);
        $cart->save();
        $this->commitCart($cart);
        $this->assertSame([], $this->queuedEventNames(), 'no StatusCart');
        $this->assertSame([], $this->objectManager->get(TrackingIdentity::class)->getSectionData(), 'no identity for the storefront script');

        $this->commitOrder($this->objectManager->create(OrderPlacer::class)
            ->asCustomer((int) $customer->getId(), (string) $customer->getEmail())->add(239)->place());
        $sent = $this->sendQueuedEvents();
        $this->assertSame(['PurchasedItems'], array_map(static fn (array $event): string => $event['GeneralInfo']['eventName'], $sent));
        $this->assertArrayNotHasKey('cookies', $sent[0]['GeneralInfo'], 'the purchase is the customer\'s, the browser is not');
        $this->assertSame($customer->getEmail(), $sent[0]['GeneralInfo']['user_email']);
    }
}
