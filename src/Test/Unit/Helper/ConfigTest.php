<?php

declare(strict_types=1);

namespace Guzco\Radar\Test\Unit\Helper;

use Guzco\Radar\Helper\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ConfigTest extends TestCase
{
    private Config $config;
    private ScopeConfigInterface&MockObject $scopeConfig;
    private EncryptorInterface&MockObject $encryptor;

    protected function setUp(): void
    {
        $this->scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $this->encryptor = $this->createMock(EncryptorInterface::class);

        $this->config = new Config($this->scopeConfig, $this->encryptor);
    }

    public function testGetWebhookUrlReturnsNullForHttp(): void
    {
        $this->scopeConfig->method('getValue')
            ->willReturn('http://example.com/webhook/token');

        $this->assertNull($this->config->getWebhookUrl());
    }

    public function testGetWebhookUrlReturnsUrlForHttps(): void
    {
        $this->scopeConfig->method('getValue')
            ->willReturn('https://platform.guzco.ai/webhooks/magento/v2.4.7/token');

        $this->assertEquals(
            'https://platform.guzco.ai/webhooks/magento/v2.4.7/token',
            $this->config->getWebhookUrl()
        );
    }

    public function testGetWebhookUrlReturnsNullWhenEmpty(): void
    {
        $this->scopeConfig->method('getValue')
            ->willReturn(null);

        $this->assertNull($this->config->getWebhookUrl());
    }

    public function testIsEnabledReturnsFalseByDefault(): void
    {
        $this->scopeConfig->method('isSetFlag')
            ->willReturn(false);

        $this->assertFalse($this->config->isEnabled());
    }

    public function testIsEnabledReturnsTrueWhenSet(): void
    {
        $this->scopeConfig->method('isSetFlag')
            ->willReturn(true);

        $this->assertTrue($this->config->isEnabled());
    }

    public function testGetWebhookSecretDecryptsValue(): void
    {
        $this->scopeConfig->method('getValue')
            ->willReturn('encrypted-value');

        $this->encryptor->method('decrypt')
            ->with('encrypted-value')
            ->willReturn('my-secret');

        $this->assertEquals('my-secret', $this->config->getWebhookSecret());
    }

    public function testGetWebhookSecretReturnsNullWhenEmpty(): void
    {
        $this->scopeConfig->method('getValue')
            ->willReturn(null);

        $this->assertNull($this->config->getWebhookSecret());
    }
}
