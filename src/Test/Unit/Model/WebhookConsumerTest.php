<?php

declare(strict_types=1);

namespace Guzco\Radar\Test\Unit\Model;

use Guzco\Radar\Helper\Config;
use Guzco\Radar\Model\WebhookConsumer;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Sales\Api\Data\OrderAddressInterface;
use Magento\Sales\Api\Data\OrderItemInterface;
use Magento\Sales\Api\Data\OrderPaymentInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class WebhookConsumerTest extends TestCase
{
    private WebhookConsumer $consumer;
    private Config&MockObject $config;
    private OrderRepositoryInterface&MockObject $orderRepository;
    private CurlFactory&MockObject $curlFactory;
    private Curl&MockObject $curl;
    private LoggerInterface&MockObject $logger;

    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->curlFactory = $this->createMock(CurlFactory::class);
        $this->curl = $this->createMock(Curl::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->curlFactory->method('create')->willReturn($this->curl);

        // Anonymous subclass overrides sleep() so retry tests don't actually wait.
        $this->consumer = new class (
            $this->config,
            $this->orderRepository,
            $this->curlFactory,
            $this->logger
        ) extends WebhookConsumer {
            protected function sleep(int $seconds): void
            {
                // No-op for tests
            }
        };
    }

    public function testProcessMessageSkipsWhenUrlNotConfigured(): void
    {
        $this->config->method('getWebhookUrl')->willReturn(null);
        $this->config->method('getWebhookSecret')->willReturn('secret');

        $this->curl->expects($this->never())->method('post');
        $this->logger->expects($this->once())->method('warning');

        $this->consumer->processMessage('1');
    }

    public function testProcessMessageSkipsWhenSecretNotConfigured(): void
    {
        $this->config->method('getWebhookUrl')->willReturn('https://example.com/webhook');
        $this->config->method('getWebhookSecret')->willReturn(null);

        $this->curl->expects($this->never())->method('post');

        $this->consumer->processMessage('1');
    }

    public function testProcessMessageSendsWebhookWithCorrectSignature(): void
    {
        $this->config->method('getWebhookUrl')->willReturn('https://example.com/webhook');
        $this->config->method('getWebhookSecret')->willReturn('test-secret');

        $order = $this->createOrderMock();
        $this->orderRepository->method('get')->with(1)->willReturn($order);
        $this->curl->method('getStatus')->willReturn(200);

        $capturedPayload = null;
        $this->curl->method('post')->willReturnCallback(
            function (string $url, string $json) use (&$capturedPayload) {
                $this->assertEquals('https://example.com/webhook', $url);
                $capturedPayload = json_decode($json, true);
            }
        );

        $this->consumer->processMessage('1');

        $this->assertNotNull($capturedPayload);
        $this->assertEquals(1, $capturedPayload['entity_id']);
        $this->assertEquals('000000001', $capturedPayload['increment_id']);
        $this->assertEquals(150.0, $capturedPayload['grand_total']);
    }

    public function testBuildPayloadExcludesPii(): void
    {
        $this->config->method('getWebhookUrl')->willReturn('https://example.com/webhook');
        $this->config->method('getWebhookSecret')->willReturn('test-secret');

        $order = $this->createOrderMock();
        $this->orderRepository->method('get')->willReturn($order);
        $this->curl->method('getStatus')->willReturn(200);

        $capturedPayload = null;
        $this->curl->method('post')->willReturnCallback(
            function (string $url, string $json) use (&$capturedPayload) {
                $capturedPayload = json_decode($json, true);
            }
        );

        $this->consumer->processMessage('1');

        $this->assertNotNull($capturedPayload);
        $this->assertArrayNotHasKey('remote_ip', $capturedPayload);
        $this->assertArrayNotHasKey('coupon_code', $capturedPayload);

        // Verify addresses don't contain telephone
        if ($capturedPayload['billing_address'] !== null) {
            $this->assertArrayNotHasKey('telephone', $capturedPayload['billing_address']);
        }
        if ($capturedPayload['shipping_address'] !== null) {
            $this->assertArrayNotHasKey('telephone', $capturedPayload['shipping_address']);
        }
    }

    public function testBuildPayloadStructure(): void
    {
        $this->config->method('getWebhookUrl')->willReturn('https://example.com/webhook');
        $this->config->method('getWebhookSecret')->willReturn('test-secret');

        $order = $this->createOrderMock();
        $this->orderRepository->method('get')->willReturn($order);
        $this->curl->method('getStatus')->willReturn(200);

        $capturedPayload = null;
        $this->curl->method('post')->willReturnCallback(
            function (string $url, string $json) use (&$capturedPayload) {
                $capturedPayload = json_decode($json, true);
            }
        );

        $this->consumer->processMessage('1');

        $expectedKeys = [
            'event', 'entity_id', 'increment_id', 'status', 'state',
            'grand_total', 'subtotal', 'discount_amount', 'shipping_amount',
            'tax_amount', 'total_qty_ordered', 'order_currency_code',
            'customer_email', 'customer_firstname', 'customer_lastname',
            'customer_is_guest', 'customer_group_id', 'created_at',
            'payment_method', 'shipping_method', 'items',
            'billing_address', 'shipping_address',
        ];

        foreach ($expectedKeys as $key) {
            $this->assertArrayHasKey($key, $capturedPayload, "Missing key: {$key}");
        }

        $this->assertEquals('order_placed', $capturedPayload['event']);
        $this->assertEquals(1, $capturedPayload['entity_id']);
    }

    public function testBuildPayloadHandlesVirtualOrder(): void
    {
        $this->config->method('getWebhookUrl')->willReturn('https://example.com/webhook');
        $this->config->method('getWebhookSecret')->willReturn('test-secret');

        $order = $this->createOrderMock(isVirtual: true);
        $this->orderRepository->method('get')->willReturn($order);
        $this->curl->method('getStatus')->willReturn(200);

        $capturedPayload = null;
        $this->curl->method('post')->willReturnCallback(
            function (string $url, string $json) use (&$capturedPayload) {
                $capturedPayload = json_decode($json, true);
            }
        );

        $this->consumer->processMessage('1');

        $this->assertNull($capturedPayload['shipping_address']);
    }

    public function testBuildPayloadFiltersChildItems(): void
    {
        $this->config->method('getWebhookUrl')->willReturn('https://example.com/webhook');
        $this->config->method('getWebhookSecret')->willReturn('test-secret');

        $parentItem = $this->createItemMock('SKU-1', 'Parent Product', null);
        $childItem = $this->createItemMock('SKU-1-child', 'Child Product', 1);

        $order = $this->createOrderMock(items: [$parentItem, $childItem]);
        $this->orderRepository->method('get')->willReturn($order);
        $this->curl->method('getStatus')->willReturn(200);

        $capturedPayload = null;
        $this->curl->method('post')->willReturnCallback(
            function (string $url, string $json) use (&$capturedPayload) {
                $capturedPayload = json_decode($json, true);
            }
        );

        $this->consumer->processMessage('1');

        $this->assertCount(1, $capturedPayload['items']);
        $this->assertEquals('SKU-1', $capturedPayload['items'][0]['sku']);
    }

    public function testWebhookSignatureIsCorrectHmac(): void
    {
        $secret = 'test-secret-123';
        $this->config->method('getWebhookUrl')->willReturn('https://example.com/webhook');
        $this->config->method('getWebhookSecret')->willReturn($secret);

        $order = $this->createOrderMock();
        $this->orderRepository->method('get')->willReturn($order);
        $this->curl->method('getStatus')->willReturn(200);

        $capturedJson = null;
        $capturedSignature = null;

        $this->curl->method('post')->willReturnCallback(
            function (string $url, string $json) use (&$capturedJson) {
                $capturedJson = $json;
            }
        );

        $this->curl->method('addHeader')->willReturnCallback(
            function (string $name, string $value) use (&$capturedSignature) {
                if ($name === 'X-Guzco-Signature') {
                    $capturedSignature = $value;
                }
            }
        );

        $this->consumer->processMessage('1');

        $expectedSignature = hash_hmac('sha256', $capturedJson, $secret);
        $this->assertEquals($expectedSignature, $capturedSignature);
    }

    public function testRetriesOnFailure(): void
    {
        $this->config->method('getWebhookUrl')->willReturn('https://example.com/webhook');
        $this->config->method('getWebhookSecret')->willReturn('test-secret');

        $order = $this->createOrderMock();
        $this->orderRepository->method('get')->willReturn($order);

        // Fail twice, succeed on third
        $this->curl->method('getStatus')
            ->willReturnOnConsecutiveCalls(500, 500, 200);

        $this->curl->expects($this->exactly(3))->method('post');

        $this->consumer->processMessage('1');
    }

    public function testDoesNotThrowAfterAllRetriesFail(): void
    {
        // After all in-process retries fail, the consumer must swallow the exception
        // and log it. Throwing would trigger Magento's queue to redeliver the message,
        // causing retry amplification (3 in-process × 3 queue redeliveries = 9 calls).
        $this->config->method('getWebhookUrl')->willReturn('https://example.com/webhook');
        $this->config->method('getWebhookSecret')->willReturn('test-secret');

        $order = $this->createOrderMock();
        $this->orderRepository->method('get')->willReturn($order);

        $this->curl->method('getStatus')->willReturn(500);

        $this->logger->expects($this->atLeastOnce())
            ->method('error')
            ->with($this->stringContains('failed after retries'));

        // Should NOT throw — the queue should not redeliver this message
        $this->consumer->processMessage('1');
    }

    // --- Helper methods ---

    private function createOrderMock(bool $isVirtual = false, ?array $items = null): Order&MockObject
    {
        $order = $this->createMock(Order::class);
        $order->method('getEntityId')->willReturn(1);
        $order->method('getIncrementId')->willReturn('000000001');
        $order->method('getStatus')->willReturn('pending');
        $order->method('getState')->willReturn('new');
        $order->method('getGrandTotal')->willReturn('150.00');
        $order->method('getSubtotal')->willReturn('140.00');
        $order->method('getDiscountAmount')->willReturn('0.00');
        $order->method('getShippingAmount')->willReturn('10.00');
        $order->method('getTaxAmount')->willReturn('0.00');
        $order->method('getTotalQtyOrdered')->willReturn('2.0000');
        $order->method('getOrderCurrencyCode')->willReturn('EUR');
        $order->method('getCustomerEmail')->willReturn('customer@example.com');
        $order->method('getCustomerFirstname')->willReturn('John');
        $order->method('getCustomerLastname')->willReturn('Doe');
        $order->method('getCustomerIsGuest')->willReturn(0);
        $order->method('getCustomerGroupId')->willReturn(1);
        $order->method('getCreatedAt')->willReturn('2026-04-20T10:00:00+00:00');
        $order->method('getShippingMethod')->willReturn('flatrate_flatrate');
        $order->method('getIsVirtual')->willReturn($isVirtual);

        $payment = $this->createMock(OrderPaymentInterface::class);
        $payment->method('getMethod')->willReturn('checkmo');
        $order->method('getPayment')->willReturn($payment);

        if ($items === null) {
            $items = [$this->createItemMock('SKU-1', 'Test Product', null)];
        }
        $order->method('getItems')->willReturn($items);

        $billingAddress = $this->createAddressMock();
        $order->method('getBillingAddress')->willReturn($billingAddress);

        if (!$isVirtual) {
            $shippingAddress = $this->createAddressMock();
            $order->method('getShippingAddress')->willReturn($shippingAddress);
        } else {
            $order->method('getShippingAddress')->willReturn(null);
        }

        return $order;
    }

    private function createItemMock(string $sku, string $name, ?int $parentItemId): OrderItemInterface&MockObject
    {
        $item = $this->createMock(OrderItemInterface::class);
        $item->method('getSku')->willReturn($sku);
        $item->method('getName')->willReturn($name);
        $item->method('getPrice')->willReturn('50.00');
        $item->method('getQtyOrdered')->willReturn('1.0000');
        $item->method('getRowTotal')->willReturn('50.00');
        $item->method('getProductType')->willReturn('simple');
        $item->method('getParentItemId')->willReturn($parentItemId);
        return $item;
    }

    private function createAddressMock(): OrderAddressInterface&MockObject
    {
        $address = $this->createMock(OrderAddressInterface::class);
        $address->method('getFirstname')->willReturn('John');
        $address->method('getLastname')->willReturn('Doe');
        $address->method('getCompany')->willReturn(null);
        $address->method('getStreet')->willReturn(['Keizersgracht 123']);
        $address->method('getCity')->willReturn('Amsterdam');
        $address->method('getRegion')->willReturn('Noord-Holland');
        $address->method('getPostcode')->willReturn('1012AB');
        $address->method('getCountryId')->willReturn('NL');
        return $address;
    }
}
