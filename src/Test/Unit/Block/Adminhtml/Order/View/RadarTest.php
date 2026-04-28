<?php

declare(strict_types=1);

namespace Guzco\Radar\Test\Unit\Block\Adminhtml\Order\View;

use Guzco\Radar\Block\Adminhtml\Order\View\Radar;
use Guzco\Radar\Helper\Config;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;
use Magento\Sales\Api\Data\OrderInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class RadarTest extends TestCase
{
    private Radar $block;
    private Config&MockObject $config;
    private Registry&MockObject $coreRegistry;

    protected function setUp(): void
    {
        $objectManager = $this->createMock(ObjectManagerInterface::class);
        ObjectManager::setInstance($objectManager);

        $this->config = $this->createMock(Config::class);
        $this->coreRegistry = $this->createMock(Registry::class);

        $context = $this->createMock(Context::class);

        $this->block = new Radar($context, $this->config, $this->coreRegistry);
    }

    private function setRegistryOrder(?OrderInterface $order): void
    {
        $this->coreRegistry->method('registry')
            ->with('current_order')
            ->willReturn($order);
    }

    public function testIsEnabledReturnsTrueWhenConfigEnabled(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->assertTrue($this->block->isEnabled());
    }

    public function testIsEnabledReturnsFalseWhenConfigDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(false);
        $this->assertFalse($this->block->isEnabled());
    }

    public function testGetOrderReturnsNullWhenRegistryEmpty(): void
    {
        $this->setRegistryOrder(null);

        $this->assertNull($this->block->getOrder());
    }

    public function testGetOrderReturnsOrderFromRegistry(): void
    {
        $order = $this->createMock(OrderInterface::class);
        $this->setRegistryOrder($order);

        $this->assertSame($order, $this->block->getOrder());
    }

    public function testGetEmbedUrlReturnsNullWhenNoOrder(): void
    {
        $this->setRegistryOrder(null);

        $this->assertNull($this->block->getEmbedUrl());
    }

    public function testGetEmbedUrlReturnsNullWhenNoWebhookUrl(): void
    {
        $order = $this->createMock(OrderInterface::class);
        $this->setRegistryOrder($order);

        $this->config->method('getWebhookUrl')->willReturn(null);
        $this->config->method('getWebhookSecret')->willReturn('secret');

        $this->assertNull($this->block->getEmbedUrl());
    }

    public function testGetEmbedUrlReturnsNullWhenNoSecret(): void
    {
        $order = $this->createMock(OrderInterface::class);
        $this->setRegistryOrder($order);

        $this->config->method('getWebhookUrl')->willReturn('https://platform.guzco.ai/webhooks/magento/v2.4.7/token');
        $this->config->method('getWebhookSecret')->willReturn(null);

        $this->assertNull($this->block->getEmbedUrl());
    }

    public function testGetEmbedUrlContainsRequiredParams(): void
    {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getEntityId')->willReturn(42);
        $this->setRegistryOrder($order);

        $this->config->method('getWebhookUrl')
            ->willReturn('https://platform.guzco.ai/webhooks/magento/v2.4.7/my-token');
        $this->config->method('getWebhookSecret')->willReturn('my-secret');

        $url = $this->block->getEmbedUrl();

        $this->assertNotNull($url);
        $this->assertStringContainsString('/radar/embed/my-token', $url);
        $this->assertStringContainsString('order_id=42', $url);
        $this->assertStringContainsString('exp=', $url);
        $this->assertStringContainsString('sig=', $url);
    }

    public function testGetEmbedUrlExpiryIsOneHour(): void
    {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getEntityId')->willReturn(1);
        $this->setRegistryOrder($order);

        $this->config->method('getWebhookUrl')
            ->willReturn('https://platform.guzco.ai/webhooks/magento/v2.4.7/token');
        $this->config->method('getWebhookSecret')->willReturn('secret');

        $url = $this->block->getEmbedUrl();
        parse_str(parse_url($url, PHP_URL_QUERY), $params);

        $exp = (int) $params['exp'];
        $now = time();

        $this->assertGreaterThan($now + 3595, $exp);
        $this->assertLessThan($now + 3605, $exp);
    }

    public function testGetEmbedUrlSignatureIsValidHmac(): void
    {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getEntityId')->willReturn(42);
        $this->setRegistryOrder($order);

        $secret = 'test-secret-123';
        $this->config->method('getWebhookUrl')
            ->willReturn('https://platform.guzco.ai/webhooks/magento/v2.4.7/my-token');
        $this->config->method('getWebhookSecret')->willReturn($secret);

        $url = $this->block->getEmbedUrl();
        parse_str(parse_url($url, PHP_URL_QUERY), $params);

        $expectedSig = hash_hmac('sha256', "my-token:42:{$params['exp']}", $secret);
        $this->assertEquals($expectedSig, $params['sig']);
    }
}
