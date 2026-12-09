# Paymos Crypto Payments for Kirby CMS

Official [Paymos](https://paymos.io) custodial crypto payment gateway plugin for **Kirby CMS 4 and 5**.

Accept **4 stablecoins** (**USDT, USDC, USD1, DAI**) and **1 gold-backed asset** (**XAUT**) across **13 mainnet networks** for deposits (`TRC20`, `ERC20`, `BEP20`, `POLYGON`, `ARBITRUM`, `OPTIMISM`, `BASE`, `TON`, `AVAX`, `SOL`, `NEAR`, `PLASMA`, `SUI`) and **11 networks** for withdrawals (`NEAR` and `Sui` are deposit-only). All settled transfers credit a unified merchant balance per asset in a double-entry ledger with no rolling reserves, no forced conversion, a standard **1.0%** incoming processing fee, and **0% Paymos withdrawal commission** (only the disclosed network route fee applies).

- Website: [paymos.io](https://paymos.io)
- Overview & Quickstart: [paymos.io/docs/overview](https://paymos.io/docs/overview)
- Server SDK & Signing Spec: [paymos.io/docs/server-sdks](https://paymos.io/docs/server-sdks)
- Webhooks Reference: [paymos.io/docs/webhooks](https://paymos.io/docs/webhooks)

## Features

- **Zero external PHP extensions** — pure PHP 8.1+ client using native PHP stream transport with TLS verification and safe UTF-8 handling even when `ext-mbstring` is absent.
- **Single API base URL** — `https://api.paymos.io` serves both Sandbox (`pk_test_*`) and Production (`pk_live_*`) environments based on your API key.
- **Canonical HMAC-SHA256 signing** — sends `X-Request-Timestamp` and `Authorization: HMAC-SHA256 {api_key}:{base64_signature}` matching the Paymos SDK conformance specification.
- **Verified webhook route + Kirby hook** — registers `POST /paymos/webhook`, validates `X-Webhook-Signature` (`t={unix},v1={hex}`) with dual-`v1` secret rotation, constant-time `hash_equals`, and a 300-second replay window, then triggers `paymos.webhook:received`.
- **Kirby site/page helpers & checkout button snippet** — `$site->paymosGateway()`, `$page->paymosGateway()`, and `snippet('paymos/button', [...])`.

## Installation

### Composer (recommended)

```bash
composer require paymos/kirby-paymos
```

`getkirby/composer-installer` automatically installs the plugin into `site/plugins/paymos`.

### Manual / ZIP

Download the release archive and extract it into `site/plugins/paymos` so that `site/plugins/paymos/index.php` exists.

## Configuration

Add your Paymos credentials to `site/config/config.php` (load secrets from environment variables rather than committing them to Git):

```php
<?php

return [
    'paymos.kirby-paymos' => [
        'apiKey' => getenv('PAYMOS_API_KEY') ?: '',           // pk_test_... or pk_live_...
        'apiSecret' => getenv('PAYMOS_API_SECRET') ?: '',
        'projectId' => getenv('PAYMOS_PROJECT_ID') ?: '',     // prj_...
        'webhookSecret' => getenv('PAYMOS_WEBHOOK_SECRET') ?: '', // whsec_...
        'baseUrl' => 'https://api.paymos.io',
        'defaultCurrency' => 'USD',
    ],
];
```

## Usage

### Create, fetch, cancel invoices, and issue refunds

Use `$site->paymosGateway()` or `$page->paymosGateway()` in controllers, routes, or templates:

```php
<?php

$paymos = $site->paymosGateway();

// Create a hosted checkout invoice (POST /v1/invoices)
$invoice = $paymos->createInvoice([
    'amount' => '49.50',
    'currency' => 'USD',
    'external_order_id' => 'kirby-order-1001',
    'network' => 'TRC20', // Optional: pre-select one of the 13 deposit networks
    'products' => [
        [
            'title' => 'Studio License',
            'description' => 'Single-site digital download',
            'quantity' => 1,
            'unit_amount' => '49.50',
        ],
    ],
]);

// Redirect customer to $invoice['payment_url'] or render the button snippet
$status = $paymos->getInvoice($invoice['invoice_id']);

// Cancel an unpaid invoice (POST /v1/invoices/{id}/cancel)
$paymos->cancelInvoice($invoice['invoice_id'], 'Customer cancelled checkout');

// Create a server-calculated full or overpayment refund (POST /v1/refunds)
$refund = $paymos->createRefund($invoice['invoice_id'], 'full', 'refund-kirby-order-1001');
```

### Render the checkout button snippet

```php
<?php snippet('paymos/button', [
    'invoice' => $invoice,
    'label' => 'Pay with Crypto via Paymos',
    'class' => 'btn btn-primary',
    'target' => '_self',
]) ?>
```

The snippet validates that the checkout URL uses `https://`, escapes HTML attributes via `htmlspecialchars()` and button text via Kirby's `esc()` (with `htmlspecialchars()` fallback), and automatically sets `rel="noopener noreferrer"` when `target` is `_blank`.

### Handle verified webhooks

Configure your Paymos webhook endpoint in the Merchant Dashboard to point to:

```text
https://your-kirby-site.example/paymos/webhook
```

Listen to the `paymos.webhook:received` hook in `site/config/config.php`:

```php
<?php

return [
    'hooks' => [
        'paymos.webhook:received' => function (array $payload, string $rawBody, string $signature) {
            $type = $payload['event_type'] ?? '';
            $data = $payload['data'] ?? [];

            if ($type === 'invoice.paid' || $type === 'invoice.paid_over') {
                $invoiceId = $data['invoice_id'] ?? null;
                // Fulfill the order idempotently using $payload['event_id']
            }
        },
    ],
];
```

Requests with a missing/invalid `X-Webhook-Signature` or a timestamp outside the 300-second replay window are rejected before the hook runs. All webhook error responses use RFC 9457 Problem Details (`Content-Type: application/problem+json; charset=utf-8`) with `X-Content-Type-Options: nosniff`, `Cache-Control: no-store`, and static safe error messages:

```json
{
  "type": "https://paymos.io/docs/errors/codes#invalid_signature",
  "title": "Unauthorized",
  "status": 401,
  "detail": "Invalid Paymos webhook signature.",
  "code": "invalid_signature"
}
```

Error codes returned by `POST /paymos/webhook`:

- `401` (`invalid_signature`) — missing, malformed, expired, or invalid `X-Webhook-Signature` (also returned fail-closed when the webhook secret or gateway configuration is missing/invalid, preventing configuration or secret-presence disclosure).
- `400` (`invalid_payload`) — verified request body is not a valid JSON object.
- `500` (`webhook_processing_failed`) — an unexpected failure occurred while executing `paymos.webhook:received`.

## Testing

Run the standalone conformance and unit test suite with PHP 8.1+:

```bash
php tests/PaymosGatewayTest.php
```

## License

MIT — © 2026 Paymos Labs
