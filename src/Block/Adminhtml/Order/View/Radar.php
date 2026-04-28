<?php

declare(strict_types=1);

namespace Guzco\Radar\Block\Adminhtml\Order\View;

use Guzco\Radar\Helper\Config;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Registry;
use Magento\Sales\Api\Data\OrderInterface;

class Radar extends Template
{
    private Config $config;
    private Registry $coreRegistry;

    public function __construct(
        Context $context,
        Config $config,
        Registry $coreRegistry,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->config = $config;
        $this->coreRegistry = $coreRegistry;
    }

    public function isEnabled(): bool
    {
        return $this->config->isEnabled();
    }

    /**
     * Read the order from core registry. The Sales module's order view
     * controller registers it as 'current_order', so no DB query is needed.
     */
    public function getOrder(): ?OrderInterface
    {
        $order = $this->coreRegistry->registry('current_order');
        return $order instanceof OrderInterface ? $order : null;
    }

    public function getEmbedUrl(): ?string
    {
        $order = $this->getOrder();
        if (!$order) {
            return null;
        }

        $webhookUrl = $this->config->getWebhookUrl();
        $secret = $this->config->getWebhookSecret();

        if (!$webhookUrl || !$secret) {
            return null;
        }

        $parts = parse_url($webhookUrl);
        if (!$parts || !isset($parts['scheme'], $parts['host'], $parts['path'])) {
            return null;
        }

        $baseUrl = $parts['scheme'] . '://' . $parts['host'];
        if (isset($parts['port'])) {
            $baseUrl .= ':' . $parts['port'];
        }

        $pathSegments = explode('/', trim($parts['path'], '/'));
        $token = end($pathSegments);

        $orderId = (string) $order->getEntityId();
        $exp = (string) (time() + 3600);

        $sig = hash_hmac('sha256', "{$token}:{$orderId}:{$exp}", $secret);

        return $baseUrl . '/radar/embed/' . $token
            . '?order_id=' . urlencode($orderId)
            . '&exp=' . urlencode($exp)
            . '&sig=' . urlencode($sig);
    }
}
