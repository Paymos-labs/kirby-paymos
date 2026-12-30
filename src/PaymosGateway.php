<?php

declare(strict_types=1);

namespace Paymos\Kirby;

use InvalidArgumentException;
use RuntimeException;

/**
 * Zero-extension PHP 8.1+ Paymos Merchant API client for Kirby CMS (4 & 5).
 *
 * Uses the single canonical endpoint https://api.paymos.io for both Sandbox
 * (pk_test_*) and Production (pk_live_*), canonical HMAC-SHA256 request signing
 * (X-Request-Timestamp + Authorization: HMAC-SHA256 {api_key}:{base64}), and
 * dual-v1 X-Webhook-Signature verification (t={unix},v1={hex}).
 */
final class PaymosGateway
{
    public const VERSION = '1.0.1';

    public const DEFAULT_BASE_URL = 'https://api.paymos.io';

    public const DEFAULT_WEBHOOK_TOLERANCE = 300;

    /**
     * 4 accepted stablecoins (USDT, USDC, USD1, DAI) + 1 gold-backed asset (XAUT).
     *
     * @var list<string>
     */
    public const SUPPORTED_ASSETS = [
        'USDT',
        'USDC',
        'USD1',
        'DAI',
        'XAUT',
    ];

    /**
     * 13 mainnet networks supported for incoming deposits.
     *
     * @var list<string>
     */
    public const SUPPORTED_NETWORKS = [
        'TRC20',
        'ERC20',
        'BEP20',
        'POLYGON',
        'ARBITRUM',
        'OPTIMISM',
        'BASE',
        'TON',
        'AVAX',
        'SOL',
        'NEAR',
        'PLASMA',
        'SUI',
    ];

    /**
     * 11 mainnet networks supported for outgoing withdrawals (NEAR and SUI are deposit-only).
     *
     * @var list<string>
     */
    public const SUPPORTED_WITHDRAWAL_NETWORKS = [
        'TRC20',
        'ERC20',
        'BEP20',
        'POLYGON',
        'ARBITRUM',
        'OPTIMISM',
        'BASE',
        'TON',
        'AVAX',
        'SOL',
        'PLASMA',
    ];

    /**
     * Server-calculated refund modes accepted by POST /v1/refunds.
     *
     * @var list<string>
     */
    public const SUPPORTED_REFUND_MODES = [
        'full',
        'overpayment',
    ];

    private string $apiKey;
    private string $apiSecret;
    private string $projectId;
    private string $webhookSecret;
    private string $baseUrl;
    private string $defaultCurrency;
    private int $timeoutSeconds;

    /** @var callable|null */
    private $transport;

    /** @var callable|null */
    private $clock;

    /**
     * @param callable|null $transport Optional HTTP transport for testing:
     *                                 fn(string $method, string $url, array<string, string> $headers, string $body): array{status:int, body:string}
     * @param callable|null $clock     Optional Unix-seconds clock returning int.
     */
    public function __construct(
        string $apiKey = '',
        string $apiSecret = '',
        string $projectId = '',
        string $webhookSecret = '',
        string $baseUrl = self::DEFAULT_BASE_URL,
        string $defaultCurrency = 'USD',
        int $timeoutSeconds = 15,
        ?callable $transport = null,
        ?callable $clock = null
    ) {
        self::assertNoHeaderInjection($apiKey, 'apiKey');
        self::assertNoHeaderInjection($apiSecret, 'apiSecret');
        $this->apiKey = trim($apiKey);
        $this->apiSecret = trim($apiSecret);
        $this->projectId = trim($projectId);
        $this->webhookSecret = trim($webhookSecret);
        $this->baseUrl = self::normalizeBaseUrl($baseUrl);
        $this->defaultCurrency = self::normalizeCurrency($defaultCurrency ?: 'USD');
        $this->timeoutSeconds = max(5, min(60, $timeoutSeconds));
        $this->transport = $transport;
        $this->clock = $clock;
    }

    /**
     * Build a PaymosGateway instance from a Kirby plugin options array.
     *
     * @param array<string, mixed> $config
     */
    public static function fromConfig(
        array $config,
        ?callable $transport = null,
        ?callable $clock = null
    ): self {
        return new self(
            (string) ($config['apiKey'] ?? ''),
            (string) ($config['apiSecret'] ?? ''),
            (string) ($config['projectId'] ?? ''),
            (string) ($config['webhookSecret'] ?? ''),
            (string) ($config['baseUrl'] ?? self::DEFAULT_BASE_URL),
            (string) ($config['defaultCurrency'] ?? 'USD'),
            isset($config['timeout']) && is_numeric($config['timeout']) ? (int) $config['timeout'] : 15,
            $transport,
            $clock
        );
    }

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    public function getDefaultCurrency(): string
    {
        return $this->defaultCurrency;
    }

    public function hasWebhookSecret(): bool
    {
        return $this->webhookSecret !== '';
    }

    /**
     * Normalize a decimal amount string without relying on floating-point rounding.
     *
     * By default requires a strictly positive value; pass $allowZero = true for
     * non-negative line-item unit amounts (e.g. "0.00" free items).
     */
    public static function formatAmount(string|int|float $amount, bool $allowZero = false): string
    {
        $raw = trim((string) $amount);
        if (!preg_match('/^\d+(\.\d{1,18})?$/', $raw)) {
            throw new InvalidArgumentException("Invalid Paymos decimal amount: {$raw}");
        }

        $normalized = ltrim($raw, '0');
        if ($normalized === '' || str_starts_with($normalized, '.')) {
            $normalized = '0' . $normalized;
        }
        if (str_contains($normalized, '.')) {
            $normalized = rtrim(rtrim($normalized, '0'), '.');
        }
        if (!$allowZero && preg_match('/[1-9]/', $normalized) !== 1) {
            throw new InvalidArgumentException('Paymos amount must be strictly positive.');
        }

        return $normalized;
    }

    /**
     * Safe substring helper that works whether ext-mbstring is loaded or not.
     */
    public static function safeSubstr(string $value, int $maxLength): string
    {
        if ($maxLength <= 0 || $value === '') {
            return '';
        }
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $maxLength, 'UTF-8');
        }
        if ($maxLength <= 65535 && preg_match('/^.{0,' . $maxLength . '}/us', $value, $matches) === 1) {
            return $matches[0];
        }

        return substr($value, 0, $maxLength);
    }

    /**
     * Validate that a URL uses an explicit https scheme with a non-empty host and no userinfo.
     */
    public static function isValidHttpUrl(string $url): bool
    {
        if (preg_match('/[\r\n\x00]/', $url) === 1) {
            return false;
        }
        $trimmed = trim($url);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            return false;
        }
        if (!str_starts_with(strtolower($trimmed), 'https://')) {
            return false;
        }
        $parsed = parse_url($trimmed);
        if (!is_array($parsed)) {
            return false;
        }
        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));

        return $scheme === 'https'
            && !empty($parsed['host'])
            && !isset($parsed['user'])
            && !isset($parsed['pass']);
    }

    /**
     * Build a canonical RFC 3986 query string with sorted keys and sorted repeated values.
     *
     * @param array<string, scalar|list<scalar>|null> $params
     */
    public static function buildCanonicalQuery(array $params): string
    {
        if ($params === []) {
            return '';
        }

        $filtered = [];
        foreach ($params as $key => $value) {
            if ($value === null) {
                continue;
            }
            $strKey = (string) $key;
            if (is_array($value)) {
                $items = [];
                foreach ($value as $item) {
                    if ($item !== null) {
                        $items[] = is_bool($item) ? ($item ? 'true' : 'false') : (string) $item;
                    }
                }
                if ($items !== []) {
                    sort($items, SORT_STRING);
                    $filtered[$strKey] = $items;
                }
            } else {
                $filtered[$strKey] = [is_bool($value) ? ($value ? 'true' : 'false') : (string) $value];
            }
        }

        if ($filtered === []) {
            return '';
        }

        ksort($filtered, SORT_STRING);
        $pairs = [];
        foreach ($filtered as $key => $values) {
            $encodedKey = rawurlencode($key);
            foreach ($values as $val) {
                $pairs[] = $encodedKey . '=' . rawurlencode($val);
            }
        }

        return '?' . implode('&', $pairs);
    }

    /**
     * Construct the canonical Paymos string-to-sign.
     *
     * Format: "{timestamp}\n{METHOD}\n{path}\n{query}\n{body_hash}"
     * Body hash is "" (empty string) when the request body is empty.
     */
    public static function stringToSign(
        string $timestamp,
        string $method,
        string $path,
        string $query = '',
        string $body = ''
    ): string {
        $bodyHash = $body === '' ? '' : hash('sha256', $body);

        return $timestamp . "\n" . strtoupper($method) . "\n" . $path . "\n" . $query . "\n" . $bodyHash;
    }

    /**
     * Compute the base64 HMAC-SHA256 signature for a Paymos Merchant API request.
     */
    public static function signRequest(
        string $apiSecret,
        string $timestamp,
        string $method,
        string $path,
        string $query = '',
        string $body = ''
    ): string {
        $stringToSign = self::stringToSign($timestamp, $method, $path, $query, $body);

        return base64_encode(hash_hmac('sha256', $stringToSign, $apiSecret, true));
    }

    /**
     * Build the canonical Paymos Authorization header value:
     *   "HMAC-SHA256 {api_key}:{base64_signature}"
     */
    public static function authorizationHeader(
        string $apiKey,
        string $apiSecret,
        string $timestamp,
        string $method,
        string $path,
        string $query = '',
        string $body = ''
    ): string {
        $signature = self::signRequest($apiSecret, $timestamp, $method, $path, $query, $body);

        return "HMAC-SHA256 {$apiKey}:{$signature}";
    }

    /**
     * Create a hosted Paymos checkout invoice via POST /v1/invoices.
     *
     * @param array{
     *     amount: string|int|float,
     *     currency?: string,
     *     external_order_id?: string,
     *     externalOrderId?: string,
     *     project_id?: string,
     *     network?: string|null,
     *     client_id?: string|null,
     *     customer_fee_percent?: int|string|null,
     *     products?: list<array<string, mixed>>|null
     * } $params
     * @return array<string, mixed>
     */
    public function createInvoice(array $params): array
    {
        $projectId = trim((string) ($params['project_id'] ?? $this->projectId));
        if ($this->apiKey === '' || $this->apiSecret === '' || $projectId === '') {
            throw new InvalidArgumentException('PaymosGateway requires non-empty apiKey, apiSecret, and projectId.');
        }

        $amount = self::formatAmount($params['amount'] ?? '');
        $currency = self::normalizeCurrency((string) ($params['currency'] ?? $this->defaultCurrency));
        $externalOrderId = trim((string) ($params['external_order_id'] ?? $params['externalOrderId'] ?? ''));
        if ($externalOrderId === '' || strlen($externalOrderId) > 128) {
            throw new InvalidArgumentException('external_order_id is required (1-128 characters).');
        }

        $payload = [
            'project_id' => $projectId,
            'amount' => $amount,
            'currency' => $currency,
            'external_order_id' => $externalOrderId,
        ];

        if (isset($params['network']) && is_string($params['network']) && trim($params['network']) !== '') {
            $network = strtoupper(trim($params['network']));
            if (!in_array($network, self::SUPPORTED_NETWORKS, true)) {
                throw new InvalidArgumentException("Unsupported Paymos deposit network: {$network}");
            }
            if (in_array($currency, self::SUPPORTED_ASSETS, true)) {
                $payload['network'] = $network;
            }
        }

        if (isset($params['client_id']) && is_string($params['client_id']) && trim($params['client_id']) !== '') {
            $payload['client_id'] = self::safeSubstr(trim($params['client_id']), 200);
        }

        if (isset($params['customer_fee_percent']) && $params['customer_fee_percent'] !== '') {
            if (!is_numeric($params['customer_fee_percent'])) {
                throw new InvalidArgumentException('customer_fee_percent must be an integer between 0 and 100.');
            }
            $feePercent = (int) $params['customer_fee_percent'];
            if ($feePercent < 0 || $feePercent > 100 || (string) $feePercent !== trim((string) $params['customer_fee_percent'])) {
                throw new InvalidArgumentException('customer_fee_percent must be an integer between 0 and 100.');
            }
            $payload['customer_fee_percent'] = $feePercent;
        }

        if (isset($params['products']) && is_array($params['products']) && $params['products'] !== []) {
            if (count($params['products']) > 50) {
                throw new InvalidArgumentException('Invoice products list cannot exceed 50 items.');
            }
            $sanitizedProducts = [];
            foreach ($params['products'] as $item) {
                if (!is_array($item)) {
                    throw new InvalidArgumentException('Each invoice product item must be an array.');
                }
                $title = trim((string) ($item['title'] ?? ''));
                if ($title === '') {
                    throw new InvalidArgumentException('Each invoice product item requires a non-empty title.');
                }
                $quantity = isset($item['quantity']) && is_int($item['quantity']) ? $item['quantity'] : (int) ($item['quantity'] ?? 0);
                if ($quantity < 1) {
                    throw new InvalidArgumentException('Each invoice product item requires quantity >= 1.');
                }
                $unitAmount = self::formatAmount($item['unit_amount'] ?? '', true);
                $cleanItem = [
                    'title' => self::safeSubstr($title, 200),
                    'quantity' => $quantity,
                    'unit_amount' => $unitAmount,
                ];
                if (isset($item['description']) && is_string($item['description']) && trim($item['description']) !== '') {
                    $cleanItem['description'] = self::safeSubstr(trim($item['description']), 2000);
                }
                $sanitizedProducts[] = $cleanItem;
            }
            $payload['products'] = $sanitizedProducts;
        }

        $response = $this->request('POST', '/v1/invoices', $payload);
        $invoiceId = (string) ($response['invoice_id'] ?? '');
        $paymentUrl = (string) ($response['payment_url'] ?? '');
        if ($invoiceId === '' || $paymentUrl === '') {
            throw new RuntimeException('Paymos createInvoice returned incomplete response (missing invoice_id or payment_url).');
        }

        $response['invoice_id'] = $invoiceId;
        $response['payment_url'] = $paymentUrl;
        $response['status'] = (string) ($response['status'] ?? 'awaiting_client');
        $response['amount'] = (string) ($response['order']['amount'] ?? $amount);
        $response['currency'] = (string) ($response['order']['currency'] ?? $currency);

        return $response;
    }

    /**
     * Retrieve an invoice snapshot via GET /v1/invoices/{id}.
     *
     * @return array<string, mixed>
     */
    public function getInvoice(string $invoiceId): array
    {
        $this->assertAuthConfigured();
        $cleanId = self::validateResourceId($invoiceId, 'invoiceId');

        return $this->request('GET', '/v1/invoices/' . rawurlencode($cleanId), null);
    }

    /**
     * Cancel an open invoice via POST /v1/invoices/{id}/cancel.
     *
     * @return array<string, mixed>
     */
    public function cancelInvoice(string $invoiceId, string $reason = 'Cancelled by merchant'): array
    {
        $this->assertAuthConfigured();
        $cleanId = self::validateResourceId($invoiceId, 'invoiceId');
        $cleanReason = self::safeSubstr(trim($reason), 500);
        if ($cleanReason === '') {
            throw new InvalidArgumentException('Invoice cancel requires a non-empty reason.');
        }

        return $this->request('POST', '/v1/invoices/' . rawurlencode($cleanId) . '/cancel', [
            'reason' => $cleanReason,
        ]);
    }

    /**
     * Create a server-calculated full or overpayment refund via POST /v1/refunds.
     *
     * Refund amount, currency, network, and destination address are calculated server-side
     * from the first saved invoice deposit and are never sent in the request body.
     *
     * @return array<string, mixed>
     */
    public function createRefund(string $invoiceId, string $mode, string $externalOrderId): array
    {
        $this->assertAuthConfigured();
        $cleanInvoiceId = self::validateResourceId($invoiceId, 'invoiceId');
        $cleanMode = strtolower(trim($mode));
        if (!in_array($cleanMode, self::SUPPORTED_REFUND_MODES, true)) {
            throw new InvalidArgumentException('Refund mode must be "full" or "overpayment".');
        }

        $cleanOrderId = trim($externalOrderId);
        if ($cleanOrderId === '' || self::utf16Length($cleanOrderId) > 200) {
            throw new InvalidArgumentException('Refund external_order_id is required (max 200 UTF-16 code units).');
        }

        return $this->request('POST', '/v1/refunds', [
            'invoice_id' => $cleanInvoiceId,
            'mode' => $cleanMode,
            'external_order_id' => $cleanOrderId,
        ]);
    }

    /**
     * Generate a canonical X-Webhook-Signature header value ("t={unix},v1={hex}").
     */
    public function signWebhook(string $rawBody, ?int $timestamp = null, ?string $secret = null): string
    {
        $effectiveSecret = trim($secret ?? $this->webhookSecret);
        if ($effectiveSecret === '') {
            throw new InvalidArgumentException('A non-empty webhookSecret is required to sign a webhook.');
        }

        $ts = $timestamp ?? $this->now();
        $digest = hash_hmac('sha256', "{$ts}.{$rawBody}", $effectiveSecret);

        return "t={$ts},v1={$digest}";
    }

    /**
     * Verify a Paymos X-Webhook-Signature header ("t={unix},v1={hex}") with dual-v1
     * secret rotation support, constant-time comparison, and replay window protection.
     */
    public function verifyWebhook(
        string $rawBody,
        string $signatureHeader,
        int $toleranceSeconds = self::DEFAULT_WEBHOOK_TOLERANCE,
        ?int $now = null,
        ?string $secret = null
    ): bool {
        if ($toleranceSeconds < 0) {
            throw new InvalidArgumentException('Webhook toleranceSeconds must be non-negative.');
        }

        $effectiveSecret = trim($secret ?? $this->webhookSecret);
        $header = trim($signatureHeader);
        if ($effectiveSecret === '' || $header === '') {
            return false;
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            $kv = explode('=', trim($part), 2);
            if (count($kv) !== 2) {
                continue;
            }
            $key = trim($kv[0]);
            $value = trim($kv[1]);
            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1' && preg_match('/^[a-fA-F0-9]{64}$/', $value) === 1) {
                $signatures[] = strtolower($value);
            }
        }

        if ($timestamp === null || $signatures === []) {
            return false;
        }

        $current = $now ?? $this->now();
        if (abs($current - $timestamp) > $toleranceSeconds) {
            return false;
        }

        $expected = hash_hmac('sha256', "{$timestamp}.{$rawBody}", $effectiveSecret);
        foreach ($signatures as $candidate) {
            if (hash_equals($expected, $candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve expected is_test flag from an API key prefix.
     * pk_live_* / rk_live_* -> false (Production), pk_test_* / rk_test_* -> true (Sandbox), otherwise null.
     */
    public static function resolveApiKeyIsTest(string $apiKey): ?bool
    {
        $clean = trim($apiKey);
        if (str_starts_with($clean, 'pk_live_') || str_starts_with($clean, 'rk_live_')) {
            return false;
        }
        if (str_starts_with($clean, 'pk_test_') || str_starts_with($clean, 'rk_test_')) {
            return true;
        }

        return null;
    }

    /**
     * Resolve expected is_test flag from an explicit webhook signing secret prefix.
     * whsec_live_* -> false (Production), whsec_test_* -> true (Sandbox), generic whsec_* -> null.
     */
    public static function resolveWebhookSecretIsTest(string $webhookSecret): ?bool
    {
        $clean = trim($webhookSecret);
        if (str_starts_with($clean, 'whsec_live_')) {
            return false;
        }
        if (str_starts_with($clean, 'whsec_test_')) {
            return true;
        }

        return null;
    }

    /**
     * Enforce environment parity across configured apiKey, webhook signing secret prefix,
     * and strict boolean data.is_test in the decoded webhook payload.
     *
     * @param array<string, mixed> $event
     * @throws RuntimeException with code 403 on environment_mismatch
     */
    public function assertWebhookEnvironment(array $event, ?string $secret = null): void
    {
        $effectiveSecret = trim($secret ?? $this->webhookSecret);
        $apiKeyIsTest = self::resolveApiKeyIsTest($this->apiKey);
        $secretIsTest = self::resolveWebhookSecretIsTest($effectiveSecret);

        if ($apiKeyIsTest !== null && $secretIsTest !== null && $apiKeyIsTest !== $secretIsTest) {
            throw new RuntimeException(
                'Paymos webhook environment mismatch (environment_mismatch): webhook secret prefix conflicts with configured API key.',
                403
            );
        }

        $expectedIsTest = $apiKeyIsTest ?? $secretIsTest;
        if ($expectedIsTest === null) {
            return;
        }

        $data = $event['data'] ?? null;
        if (
            !is_array($data)
            || !array_key_exists('is_test', $data)
            || !is_bool($data['is_test'])
            || $data['is_test'] !== $expectedIsTest
        ) {
            throw new RuntimeException(
                'Paymos webhook environment mismatch (environment_mismatch): payload data.is_test does not match configured environment.',
                403
            );
        }
    }

    /**
     * Verify a webhook signature, enforce environment parity, and return the decoded JSON event array.
     *
     * Throws RuntimeException with code 401 (invalid signature), 400 (invalid JSON payload),
     * or 403 (environment_mismatch).
     *
     * @return array<string, mixed>
     */
    public function parseWebhookEvent(
        string $rawBody,
        string $signatureHeader,
        int $toleranceSeconds = self::DEFAULT_WEBHOOK_TOLERANCE,
        ?int $now = null,
        ?string $secret = null
    ): array {
        if (!$this->verifyWebhook($rawBody, $signatureHeader, $toleranceSeconds, $now, $secret)) {
            throw new RuntimeException('Invalid Paymos webhook signature.', 401);
        }

        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new RuntimeException('Invalid Paymos webhook JSON payload.', 400);
        }

        $this->assertWebhookEnvironment($decoded, $secret);

        return $decoded;
    }

    private function assertAuthConfigured(): void
    {
        if ($this->apiKey === '' || $this->apiSecret === '') {
            throw new InvalidArgumentException('PaymosGateway requires non-empty apiKey and apiSecret.');
        }
    }

    private function now(): int
    {
        if ($this->clock !== null) {
            return (int) ($this->clock)();
        }

        return time();
    }

    private static function assertNoHeaderInjection(string $value, string $name): void
    {
        if (preg_match('/[\r\n\x00]/', $value) === 1) {
            throw new InvalidArgumentException("Paymos {$name} must not contain CR, LF, or NUL characters.");
        }
    }

    private static function normalizeBaseUrl(string $baseUrl): string
    {
        self::assertNoHeaderInjection($baseUrl, 'baseUrl');
        $trimmed = trim($baseUrl);
        if ($trimmed === '') {
            return self::DEFAULT_BASE_URL;
        }
        if (preg_match('/[\x00-\x20\x7F]/', $trimmed) === 1) {
            throw new InvalidArgumentException('Paymos baseUrl must not contain whitespace or control characters.');
        }
        if (
            str_contains($trimmed, '?')
            || str_contains($trimmed, '#')
            || str_contains($trimmed, '@')
            || str_contains($trimmed, '\\')
            || str_contains($trimmed, '%')
        ) {
            throw new InvalidArgumentException('Paymos baseUrl must not contain userinfo, query, fragment, percent-encoding, or backslashes.');
        }
        if (!str_starts_with(strtolower($trimmed), 'https://')) {
            throw new InvalidArgumentException('Paymos baseUrl must use the https:// scheme.');
        }

        $parsed = parse_url($trimmed);
        if (!is_array($parsed)) {
            throw new InvalidArgumentException('Paymos baseUrl is malformed.');
        }
        if (strtolower((string) ($parsed['scheme'] ?? '')) !== 'https') {
            throw new InvalidArgumentException('Paymos baseUrl must use the https:// scheme.');
        }
        if (
            isset($parsed['user'])
            || isset($parsed['pass'])
            || isset($parsed['query'])
            || isset($parsed['fragment'])
        ) {
            throw new InvalidArgumentException('Paymos baseUrl must not contain userinfo, query, or fragment.');
        }
        $rawPath = (string) ($parsed['path'] ?? '');
        if ($rawPath !== '' && $rawPath !== '/') {
            throw new InvalidArgumentException('Paymos baseUrl must not contain a path prefix or redundant trailing slashes.');
        }
        $host = (string) ($parsed['host'] ?? '');
        if ($host === '') {
            throw new InvalidArgumentException('Paymos baseUrl must include a non-empty host.');
        }

        $ipCandidate = $host;
        if (str_starts_with($host, '[') || str_ends_with($host, ']')) {
            if (!str_starts_with($host, '[') || !str_ends_with($host, ']')) {
                throw new InvalidArgumentException('Paymos baseUrl contains an invalid IPv6 host literal.');
            }
            $ipCandidate = substr($host, 1, -1);
            if (filter_var($ipCandidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                throw new InvalidArgumentException('Paymos baseUrl contains an invalid IPv6 host literal.');
            }
        }

        $lowerHost = strtolower(rtrim($ipCandidate, '.'));
        if (
            $lowerHost === ''
            || $lowerHost === 'localhost'
            || str_ends_with($lowerHost, '.localhost')
            || str_ends_with($lowerHost, '.local')
            || str_ends_with($lowerHost, '.internal')
        ) {
            throw new InvalidArgumentException('Paymos baseUrl must not target localhost or internal hosts.');
        }

        if (filter_var($ipCandidate, FILTER_VALIDATE_IP) !== false) {
            if (filter_var($ipCandidate, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw new InvalidArgumentException('Paymos baseUrl must not target private, loopback, link-local, or reserved IP addresses.');
            }
            $packed = @inet_pton($ipCandidate);
            $v4MappedPrefix = str_repeat("\x00", 10) . "\xff\xff";
            if ($packed !== false && strlen($packed) === 16 && str_starts_with($packed, $v4MappedPrefix)) {
                $mappedV4 = inet_ntop(substr($packed, 12, 4));
                if ($mappedV4 === false || filter_var($mappedV4, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                    throw new InvalidArgumentException('Paymos baseUrl must not target private, loopback, link-local, or reserved IP addresses.');
                }
            }
        } elseif (preg_match('/^(?:0x[0-9a-f]+|[0-9]+)(?:\.(?:0x[0-9a-f]+|[0-9]+)){0,3}$/', $lowerHost) === 1) {
            throw new InvalidArgumentException('Paymos baseUrl must not use non-canonical numeric IP literals.');
        }

        return $rawPath === '/' ? substr($trimmed, 0, -1) : $trimmed;
    }

    private static function normalizeCurrency(string $currency): string
    {
        $clean = strtoupper(trim($currency));
        if (preg_match('/^[A-Z0-9]{2,10}$/', $clean) !== 1) {
            throw new InvalidArgumentException("Invalid Paymos currency code: {$currency}");
        }

        return $clean;
    }

    private static function validateResourceId(string $id, string $name): string
    {
        $clean = trim($id);
        if (preg_match('/^[a-zA-Z0-9_-]{4,128}$/', $clean) !== 1) {
            throw new InvalidArgumentException("Invalid Paymos {$name} format.");
        }

        return $clean;
    }

    private static function utf16Length(string $value): int
    {
        $characters = preg_match_all('/./us', $value);
        $surrogatePairs = preg_match_all('/[\x{10000}-\x{10FFFF}]/u', $value);
        if ($characters === false || $surrogatePairs === false) {
            return strlen($value);
        }

        return $characters + $surrogatePairs;
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $payload = null, string $query = ''): array
    {
        $body = $payload !== null ? json_encode($payload, JSON_THROW_ON_ERROR) : '';
        $timestamp = (string) $this->now();
        $headers = [
            'Accept' => 'application/json',
            'Authorization' => self::authorizationHeader(
                $this->apiKey,
                $this->apiSecret,
                $timestamp,
                $method,
                $path,
                $query,
                $body
            ),
            'User-Agent' => 'paymos-kirby/' . self::VERSION,
            'X-Request-Timestamp' => $timestamp,
        ];
        if ($body !== '') {
            $headers['Content-Type'] = 'application/json';
        }

        $url = $this->baseUrl . $path . $query;
        if ($this->transport !== null) {
            /** @var array{status:int, body:string} $res */
            $res = ($this->transport)($method, $url, $headers, $body);
            $status = (int) ($res['status'] ?? 0);
            $rawBody = (string) ($res['body'] ?? '');
        } else {
            [$status, $rawBody] = $this->streamRequest($method, $url, $headers, $body);
        }

        $decoded = $rawBody !== '' ? json_decode($rawBody, true) : null;
        if ($status < 200 || $status >= 300) {
            $detail = is_array($decoded)
                ? (string) ($decoded['detail'] ?? $decoded['message'] ?? $decoded['title'] ?? 'API request failed')
                : 'API request failed';
            throw new RuntimeException("Paymos API HTTP {$status}: {$detail}", $status);
        }

        if (!is_array($decoded)) {
            throw new RuntimeException('Paymos API returned unexpected non-object JSON.');
        }

        return $decoded;
    }

    /**
     * Zero-extension HTTP transport backed by PHP's native HTTP stream wrapper.
     *
     * @param array<string, string> $headers
     * @return array{0:int, 1:string}
     */
    private function streamRequest(string $method, string $url, array $headers, string $body): array
    {
        $headerLines = [];
        foreach ($headers as $key => $value) {
            self::assertNoHeaderInjection($key, 'header name');
            self::assertNoHeaderInjection($value, "header '{$key}'");
            $headerLines[] = "{$key}: {$value}";
        }

        $httpOptions = [
            'method' => $method,
            'header' => implode("\r\n", $headerLines),
            'ignore_errors' => true,
            'follow_location' => 0,
            'max_redirects' => 0,
            'timeout' => $this->timeoutSeconds,
        ];
        if ($body !== '') {
            $httpOptions['content'] = $body;
        }

        $context = stream_context_create([
            'http' => $httpOptions,
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $http_response_header = [];
        $raw = @file_get_contents($url, false, $context);
        if ($raw === false) {
            $lastError = error_get_last();
            $message = is_array($lastError) ? (string) ($lastError['message'] ?? 'connection failed') : 'connection failed';
            throw new RuntimeException("Paymos HTTP request failed for {$method} {$url}: {$message}");
        }

        $status = 0;
        foreach ($http_response_header as $line) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})\b/', $line, $matches) === 1) {
                $status = (int) $matches[1];
            }
        }

        return [$status, $raw];
    }
}
