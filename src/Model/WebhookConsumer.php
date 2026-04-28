<?php

declare(strict_types=1);

namespace Guzco\Radar\Model;

use Guzco\Radar\Helper\Config;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Sales\Api\Data\OrderAddressInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Psr\Log\LoggerInterface;

class WebhookConsumer
{
    private const MAX_RETRIES = 3;
    private const WEBHOOK_TIMEOUT = 10;
    private const RETRY_DELAYS = [2, 4, 8];

    private Config $config;
    private OrderRepositoryInterface $orderRepository;
    private CurlFactory $curlFactory;
    private LoggerInterface $logger;

    public function __construct(
        Config $config,
        OrderRepositoryInterface $orderRepository,
        CurlFactory $curlFactory,
        LoggerInterface $logger
    ) {
        $this->config = $config;
        $this->orderRepository = $orderRepository;
        $this->curlFactory = $curlFactory;
        $this->logger = $logger;
    }

    public function processMessage(string $orderId): void
    {
        $this->logger->info("[Guzco Radar] Processing order {$orderId}");

        $url = $this->config->getWebhookUrl();
        $secret = $this->config->getWebhookSecret();

        if (!$url || !$secret) {
            $this->logger->warning('[Guzco Radar] Webhook URL or secret not configured, skipping');
            return;
        }

        try {
            $order = $this->orderRepository->get((int) $orderId);
        } catch (NoSuchEntityException $e) {
            $this->logger->error("[Guzco Radar] Order {$orderId} not found, skipping");
            return;
        } catch (InputException $e) {
            $this->logger->error("[Guzco Radar] Invalid order ID {$orderId}, skipping");
            return;
        }

        $this->logger->info("[Guzco Radar] Loaded order {$order->getIncrementId()} (entity_id: {$orderId})");

        $payload = $this->buildPayload($order);

        try {
            $this->sendWebhookWithRetry($url, $payload, $secret, $orderId);
            $this->logger->info("[Guzco Radar] Order {$order->getIncrementId()} processed successfully");
        } catch (\RuntimeException $e) {
            // All in-process retries failed. Swallow the exception so the queue
            // does not redeliver — otherwise we get retry amplification
            // (3 in-process × 3 queue redeliveries = 9 webhook calls).
            $this->logger->error(
                "[Guzco Radar] Order {$order->getIncrementId()} failed after retries: {$e->getMessage()}"
            );
        }
    }

    /**
     * In-process retry for transient failures.
     *
     * Worst case this blocks the consumer for ~14s plus curl timeouts. We accept
     * that trade-off because most failures are short network blips that resolve
     * within seconds. For longer outages the throw at the end lets Magento's
     * queue framework redeliver according to queue_consumer.xml retry config.
     *
     * For high-volume deployments switch the queue connection to AMQP and
     * configure delayed retries via queue_consumer.xml maxNumberOfTrials instead.
     */
    private function sendWebhookWithRetry(string $url, array $payload, string $secret, string $orderId): void
    {
        $lastException = null;

        for ($attempt = 1; $attempt <= self::MAX_RETRIES; $attempt++) {
            try {
                $this->sendWebhook($url, $payload, $secret);

                if ($attempt > 1) {
                    $this->logger->info("[Guzco Radar] Webhook succeeded on attempt {$attempt} for order {$orderId}");
                }
                return;
            } catch (\RuntimeException $e) {
                $lastException = $e;
                $this->logger->warning(
                    "[Guzco Radar] Webhook attempt {$attempt}/" . self::MAX_RETRIES
                    . " failed for order {$orderId}: {$e->getMessage()}"
                );
            }

            if ($attempt < self::MAX_RETRIES) {
                $delay = self::RETRY_DELAYS[$attempt - 1] ?? 30;
                $this->logger->info("[Guzco Radar] Retrying in {$delay}s...");
                $this->sleep($delay);
            }
        }

        $this->logger->error("[Guzco Radar] All " . self::MAX_RETRIES . " webhook attempts failed for order {$orderId}");

        if ($lastException) {
            throw $lastException;
        }
    }

    /**
     * Sleep wrapper. Protected so tests can override to avoid real delays.
     */
    protected function sleep(int $seconds): void
    {
        sleep($seconds);
    }

    private function buildPayload(OrderInterface $order): array
    {
        $items = [];
        foreach ($order->getItems() as $item) {
            if ($item->getParentItemId()) {
                continue;
            }
            $items[] = [
                'sku' => $item->getSku(),
                'name' => $item->getName(),
                'price' => (float) $item->getPrice(),
                'qty_ordered' => (float) $item->getQtyOrdered(),
                'row_total' => (float) $item->getRowTotal(),
                'product_type' => $item->getProductType(),
            ];
        }

        return [
            'event' => 'order_placed',
            'entity_id' => (int) $order->getEntityId(),
            'increment_id' => $order->getIncrementId(),
            'status' => $order->getStatus(),
            'state' => $order->getState(),
            'grand_total' => (float) $order->getGrandTotal(),
            'subtotal' => (float) $order->getSubtotal(),
            'discount_amount' => (float) $order->getDiscountAmount(),
            'shipping_amount' => (float) $order->getShippingAmount(),
            'tax_amount' => (float) $order->getTaxAmount(),
            'total_qty_ordered' => (float) $order->getTotalQtyOrdered(),
            'order_currency_code' => $order->getOrderCurrencyCode(),
            'customer_email' => $order->getCustomerEmail(),
            'customer_firstname' => $order->getCustomerFirstname(),
            'customer_lastname' => $order->getCustomerLastname(),
            'customer_is_guest' => (bool) $order->getCustomerIsGuest(),
            'customer_group_id' => (int) $order->getCustomerGroupId(),
            'created_at' => $order->getCreatedAt(),
            'payment_method' => $order->getPayment() ? $order->getPayment()->getMethod() : null,
            'shipping_method' => $order->getShippingMethod(),
            'items' => $items,
            'billing_address' => $this->formatAddress($order->getBillingAddress()),
            'shipping_address' => $order->getIsVirtual() ? null : $this->formatAddress($order->getShippingAddress()),
        ];
    }

    private function formatAddress(?OrderAddressInterface $address): ?array
    {
        if (!$address) {
            return null;
        }

        return [
            'firstname' => $address->getFirstname(),
            'lastname' => $address->getLastname(),
            'company' => $address->getCompany(),
            'street' => $address->getStreet(),
            'city' => $address->getCity(),
            'region' => $address->getRegion(),
            'postcode' => $address->getPostcode(),
            'country_id' => $address->getCountryId(),
        ];
    }

    private function sendWebhook(string $url, array $payload, string $secret): void
    {
        $json = json_encode($payload);
        $signature = hash_hmac('sha256', $json, $secret);

        $curl = $this->curlFactory->create();
        $curl->setOption(CURLOPT_TIMEOUT, self::WEBHOOK_TIMEOUT);
        $curl->addHeader('Content-Type', 'application/json');
        $curl->addHeader('X-Guzco-Signature', $signature);
        $curl->addHeader('X-Guzco-Event', 'order_placed');
        $curl->post($url, $json);

        $status = $curl->getStatus();
        $this->logger->info("[Guzco Radar] Webhook response: HTTP {$status}");

        if ($status < 200 || $status >= 300) {
            throw new \RuntimeException("Webhook returned HTTP {$status}");
        }
    }
}
