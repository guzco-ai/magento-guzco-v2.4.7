# Guzco Magento 2.4.7 Module

This is a Guzco Integration specifically designed to be compatible with Magento v2.4.7 and Adobe Commerce 2.4.7+.

## How it works

1. Customer places an order
2. The module publishes the order ID to Magento's built-in message queue (sub-millisecond, zero impact on checkout)
3. A background consumer picks up the message, builds the order payload, and sends it to Guzco 
4. Guzco then applies Guzco Radar Intelligence to the event.
5. The admin order view displays a Guzco Radar card that loads results directly from the platform

### Why asynchronous

The webhook call happens in a background process via Magento's message queue, not during the checkout request. This means we cannot block any orders. Furthermore, we have:

- **Zero checkout delay** — the plugin only inserts one queue message during order placement
- **No impact on store performance** — the HTTP call runs in a separate consumer process
- **Reliable delivery** — the consumer retries up to 3 times with exponential backoff (2s, 4s, 8s) before giving up. Failures are logged but never trigger queue redelivery, preventing retry amplification.
- **Pluggable transport** — uses the MySQL queue driver by default. To switch to RabbitMQ for high-volume deployments, change `connection="db"` to `connection="amqp"` in `queue_publisher.xml`, `queue_topology.xml`, and `queue_consumer.xml`.

## Installation

Clone the repository and copy the module into your Magento installation:

```bash
git clone git@github.com:guzco-ai/magento-guzco-v2.4.7.git
cd magento-guzco--v2.4.7
```

```bash
mkdir -p app/code/Guzco/Radar
cp -r src/* app/code/Guzco/Radar/
bin/magento module:enable Guzco_Radar
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento cache:flush
```

## Configuration

Admin → Stores → Configuration → General → Guzco Radar:

- **Enabled**: Yes/No
- **Webhook URL**: Your Guzco Radar endpoint, must use HTTPS (e.g., `https://platform.guzco.ai/webhooks/magento/v2.4.7/your-token`)
- **Webhook Secret**: Shared secret for HMAC signature verification

### CSP configuration

The module includes a CSP whitelist for the platform domain (`etc/adminhtml/csp_whitelist.xml`). The host value must match the Guzco Radar platform domain used in the webhook URL.

## Prerequisites

**Magento cron must be running.** The message queue consumer is managed by Magento's `consumers_runner` cron job. Without cron, webhooks will be queued but never sent.

Most production Magento installations already have cron configured via system crontab:

```
* * * * * php /path/to/magento/bin/magento cron:run >> /var/log/magento.cron.log 2>&1
```

## Message queue consumer

The consumer runs automatically via Magento's `consumers_runner` cron job. To start it manually:

```bash
bin/magento queue:consumers:start guzcoRadarWebhookConsumer
```

To verify the consumer is registered:

```bash
bin/magento queue:consumers:list | grep guzco
```

**Note on code changes:** Once the consumer process is spawned, it stays running and processes messages immediately. However, it keeps the PHP code in memory. If you update the module's PHP files, the running consumer still uses the old code. The cron will eventually restart it, or you can force a restart by killing the process and letting cron respawn it.

## Order detail card

The module adds a **Guzco Radar** card to the order detail page in the admin (Sales → Orders → click an order). The card content is loaded from the Guzco Radar platform via a secure, signed embed URL. This means:

- The card UI is managed by the platform and can be updated without module deploys
- No order data is stored locally by the module
- The embed URL is signed with HMAC-SHA256 and expires after 1 hour

The card has three states:
- **Awaiting analysis** — loading indicator, automatically polls for results
- **Analyzed** — risk level with flagged rule labels
- **Not analyzed** — displayed when the order was not processed by Radar

If the platform is unreachable, a fallback message is shown.

## Security

- The webhook URL must use HTTPS — HTTP URLs are rejected
- The webhook secret is stored **encrypted at rest** in Magento's database using AES-256
- The secret is decrypted only in memory at the moment of signing
- Every webhook request is signed with **HMAC-SHA256**
- The signature is sent in the `X-Guzco-Signature` header
- The event type is sent in the `X-Guzco-Event` header
- The receiving platform verifies the signature before processing — unauthorized requests are rejected with HTTP 401
- The admin embed URL is signed and time-limited to prevent unauthorized access
- CSP `connect-src` is whitelisted for the platform domain only

## Architecture

```
Checkout flow (instant):
  Order placed → afterPlace plugin → publish order ID to queue → return

Background (within ~1 minute):
  Consumer picks up message → load order → build JSON payload →
  sign with HMAC-SHA256 → POST to Guzco Radar

Admin UI:
  Order detail page → Guzco Radar card → fetch signed embed URL →
  platform returns risk level + triggered rules
```

## File structure

```
src/
  registration.php                          — Registers module with Magento
  etc/
    module.xml                              — Module declaration
    di.xml                                  — Plugin registration on OrderManagementInterface
    acl.xml                                 — Access control for configuration
    config.xml                              — Default config values
    communication.xml                       — Message queue topic definition
    queue_publisher.xml                     — Publish to MySQL queue
    queue_topology.xml                      — Binds topic to named queue
    queue_consumer.xml                      — Maps queue to consumer handler
    adminhtml/
      system.xml                            — Admin configuration fields
      csp_whitelist.xml                     — CSP whitelist for platform domain
  Helper/
    Config.php                              — Reads config values, decrypts secret
  Plugin/
    AfterPlaceOrder.php                     — Publishes order ID to message queue
  Model/
    WebhookConsumer.php                     — Sends webhook with retry
  Block/
    Adminhtml/Order/View/
      Radar.php                             — Block for order detail card
  view/
    adminhtml/
      layout/
        sales_order_view.xml                — Injects card into order view
      templates/
        order/view/radar.phtml              — Card shell with embed loader
  Test/
    Unit/                                   — PHPUnit unit tests
composer.json                               — Composer package definition
phpunit.xml                                 — PHPUnit configuration
LICENSE                                     — Proprietary license
```

## Tests

The module includes unit tests covering the Config helper, the webhook consumer, and the admin block.

```bash
vendor/bin/phpunit app/code/Guzco/Radar/Test/Unit
```
