<?php

declare(strict_types=1);

use Paymos\Kirby\PaymosGateway;

/**
 * Kirby snippet: paymos/button
 *
 * Variables:
 * - string               $paymentUrl Hosted Paymos checkout URL (or pass $invoice['payment_url']).
 * - array<string, mixed> $invoice    Optional Paymos invoice array from createInvoice().
 * - string               $label      Button text (default: "Pay with Paymos").
 * - string               $class      CSS class list (default: "paymos-checkout-button").
 * - string               $target     Link target: _self | _blank | _parent | _top (default: "_self").
 * - string|int|float     $amount     Optional order amount metadata attribute.
 * - string               $currency   Optional order currency metadata attribute.
 * - string               $invoiceId  Optional invoice_id metadata attribute.
 */
$resolvedUrl = '';
if (isset($paymentUrl) && is_string($paymentUrl) && trim($paymentUrl) !== '') {
    $resolvedUrl = trim($paymentUrl);
} elseif (isset($invoice) && is_array($invoice) && isset($invoice['payment_url']) && is_string($invoice['payment_url'])) {
    $resolvedUrl = trim($invoice['payment_url']);
}

if (!PaymosGateway::isValidHttpUrl($resolvedUrl)) {
    return;
}

$resolvedLabel = isset($label) && is_string($label) && trim($label) !== ''
    ? trim($label)
    : 'Pay with Paymos';

$resolvedClass = isset($class) && is_string($class) && trim($class) !== ''
    ? trim($class)
    : 'paymos-checkout-button';

$allowedTargets = ['_self', '_blank', '_parent', '_top'];
$resolvedTarget = isset($target) && is_string($target) && in_array($target, $allowedTargets, true)
    ? $target
    : '_self';

$resolvedAmount = '';
if (isset($amount) && is_scalar($amount) && !is_bool($amount)) {
    $resolvedAmount = trim((string) $amount);
} elseif (isset($invoice) && is_array($invoice) && isset($invoice['amount']) && is_scalar($invoice['amount']) && !is_bool($invoice['amount'])) {
    $resolvedAmount = trim((string) $invoice['amount']);
}

$resolvedCurrency = '';
if (isset($currency) && is_string($currency)) {
    $resolvedCurrency = strtoupper(trim($currency));
} elseif (isset($invoice) && is_array($invoice) && isset($invoice['currency']) && is_scalar($invoice['currency']) && !is_bool($invoice['currency'])) {
    $resolvedCurrency = strtoupper(trim((string) $invoice['currency']));
}

$resolvedInvoiceId = '';
if (isset($invoiceId) && is_string($invoiceId)) {
    $resolvedInvoiceId = trim($invoiceId);
} elseif (isset($invoice) && is_array($invoice) && isset($invoice['invoice_id']) && is_scalar($invoice['invoice_id']) && !is_bool($invoice['invoice_id'])) {
    $resolvedInvoiceId = trim((string) $invoice['invoice_id']);
}

$escapeAttr = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

$escapeHtml = static function (string $value): string {
    if (function_exists('esc')) {
        return (string) esc($value, 'html');
    }

    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};

$attributes = [
    'href="' . $escapeAttr($resolvedUrl) . '"',
    'class="' . $escapeAttr($resolvedClass) . '"',
];

if ($resolvedTarget !== '_self') {
    $attributes[] = 'target="' . $escapeAttr($resolvedTarget) . '"';
}
if ($resolvedTarget === '_blank') {
    $attributes[] = 'rel="' . $escapeAttr('noopener noreferrer') . '"';
}
if ($resolvedInvoiceId !== '') {
    $attributes[] = 'data-paymos-invoice-id="' . $escapeAttr($resolvedInvoiceId) . '"';
}
if ($resolvedAmount !== '') {
    $attributes[] = 'data-paymos-amount="' . $escapeAttr($resolvedAmount) . '"';
}
if ($resolvedCurrency !== '') {
    $attributes[] = 'data-paymos-currency="' . $escapeAttr($resolvedCurrency) . '"';
}
?>
<a <?= implode(' ', $attributes) ?>><?= $escapeHtml($resolvedLabel) ?></a>
