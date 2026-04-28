<?php

declare(strict_types=1);

namespace Guzco\Radar\Plugin;

use Guzco\Radar\Helper\Config;
use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Psr\Log\LoggerInterface;

class AfterPlaceOrder
{
    private Config $config;
    private PublisherInterface $publisher;
    private LoggerInterface $logger;

    public function __construct(
        Config $config,
        PublisherInterface $publisher,
        LoggerInterface $logger
    ) {
        $this->config = $config;
        $this->publisher = $publisher;
        $this->logger = $logger;
    }

    /**
     * Publish order ID to message queue after order placement.
     *
     * Catches all exceptions to ensure order placement is never disrupted.
     */
    public function afterPlace(
        OrderManagementInterface $subject,
        OrderInterface $result
    ): OrderInterface {
        if (!$this->config->isEnabled()) {
            return $result;
        }

        try {
            $this->publisher->publish(
                'guzco.radar.order.webhook',
                (string) $result->getEntityId()
            );
        } catch (\Exception $e) {
            // Broad catch is intentional — must never break order placement
            $this->logger->error('Guzco Radar: failed to queue webhook: ' . $e->getMessage());
        }

        return $result;
    }
}
