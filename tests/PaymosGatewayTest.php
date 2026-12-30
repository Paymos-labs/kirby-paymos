<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/PaymosGateway.php';

use Paymos\Kirby\PaymosGateway;

$passed = 0;
$failed = 0;

function assertTrue(bool $condition, string $name): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "  PASS: {$name}\n";
    } else {
        $failed++;
        echo "  FAIL: {$name}\n";
    }
}

function assertThrows(callable $fn, string $expectedClass, string $name): void
{
    try {
        $fn();
        assertTrue(false, "{$name} (expected {$expectedClass}, none thrown)");
    } catch (\Throwable $e) {
        assertTrue($e instanceof $expectedClass, "{$name} (got " . get_class($e) . ': ' . $e->getMessage() . ')');
    }
}

/**
 * @param array<string, mixed> $resp
 * @param list<string> $forbiddenSubstrings
 */
function assertProblemArray(
    mixed $resp,
    int $status,
    string $title,
    string $code,
    string $detail,
    string $name,
    array $forbiddenSubstrings = []
): void {
    if (!is_array($resp)) {
        assertTrue(false, "{$name} (expected array response)");
        return;
    }
    $headers = is_array($resp['headers'] ?? null) ? $resp['headers'] : [];
    $body = is_array($resp['body'] ?? null) ? $resp['body'] : [];
    $expectedType = 'https://paymos.io/docs/errors/codes#' . $code;
    $serialized = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $noLeaks = is_string($serialized);
    if ($noLeaks) {
        foreach ($forbiddenSubstrings as $secret) {
            if (stripos($serialized, $secret) !== false) {
                $noLeaks = false;
                break;
            }
        }
    }

    $ok = ($resp['status'] ?? null) === $status
        && ($headers['Content-Type'] ?? null) === 'application/problem+json; charset=utf-8'
        && ($headers['X-Content-Type-Options'] ?? null) === 'nosniff'
        && ($headers['Cache-Control'] ?? null) === 'no-store'
        && !array_key_exists('error', $body)
        && array_keys($body) === ['type', 'title', 'status', 'detail', 'code']
        && ($body['type'] ?? null) === $expectedType
        && ($body['title'] ?? null) === $title
        && ($body['status'] ?? null) === $status
        && ($body['detail'] ?? null) === $detail
        && ($body['code'] ?? null) === $code
        && $noLeaks;

    assertTrue($ok, $name);
}

/**
 * @param list<string> $forbiddenSubstrings
 */
function assertProblemKirbyResponse(
    mixed $resp,
    int $status,
    string $title,
    string $code,
    string $detail,
    string $name,
    array $forbiddenSubstrings = []
): void {
    if (!$resp instanceof \Kirby\Http\Response) {
        assertTrue(false, "{$name} (expected Kirby\\Http\\Response)");
        return;
    }
    $raw = $resp->body();
    $decoded = json_decode($raw, true);
    $body = is_array($decoded) ? $decoded : [];
    $headers = $resp->headers();
    $expectedType = 'https://paymos.io/docs/errors/codes#' . $code;
    $noLeaks = true;
    foreach ($forbiddenSubstrings as $secret) {
        if (stripos($raw, $secret) !== false) {
            $noLeaks = false;
            break;
        }
    }

    $ok = $resp->code() === $status
        && $resp->type() === 'application/problem+json'
        && strtolower($resp->charset()) === 'utf-8'
        && ($headers['Content-Type'] ?? null) === 'application/problem+json; charset=utf-8'
        && ($headers['X-Content-Type-Options'] ?? null) === 'nosniff'
        && ($headers['Cache-Control'] ?? null) === 'no-store'
        && str_contains($raw, '"type":"' . $expectedType . '"')
        && !array_key_exists('error', $body)
        && array_keys($body) === ['type', 'title', 'status', 'detail', 'code']
        && ($body['type'] ?? null) === $expectedType
        && ($body['title'] ?? null) === $title
        && ($body['status'] ?? null) === $status
        && ($body['detail'] ?? null) === $detail
        && ($body['code'] ?? null) === $code
        && $noLeaks;

    assertTrue($ok, $name);
}

echo "Running paymos/kirby-paymos tests...\n";

// 1. Amount formatting and validation
assertTrue(PaymosGateway::formatAmount('99.90') === '99.9', 'formats decimal amount');
assertTrue(PaymosGateway::formatAmount('0025.00') === '25', 'strips leading and trailing zeros');
assertTrue(PaymosGateway::formatAmount('0.000001') === '0.000001', 'preserves small positive decimal');
assertTrue(PaymosGateway::formatAmount(42) === '42', 'formats integer amount');
assertTrue(PaymosGateway::formatAmount('0.00', true) === '0', 'allows zero when allowZero is true');
assertTrue(PaymosGateway::formatAmount(0, true) === '0', 'allows integer zero when allowZero is true');
assertThrows(fn () => PaymosGateway::formatAmount('-0.01', true), InvalidArgumentException::class, 'rejects negative amount even when allowZero is true');
assertThrows(fn () => PaymosGateway::formatAmount('0'), InvalidArgumentException::class, 'rejects zero amount');
assertThrows(fn () => PaymosGateway::formatAmount('0.00'), InvalidArgumentException::class, 'rejects zero decimal amount');
assertThrows(fn () => PaymosGateway::formatAmount('-10.00'), InvalidArgumentException::class, 'rejects negative amount');
assertThrows(fn () => PaymosGateway::formatAmount('.50'), InvalidArgumentException::class, 'rejects missing leading digit');
assertThrows(fn () => PaymosGateway::formatAmount('abc'), InvalidArgumentException::class, 'rejects non-numeric amount');

// 2. Product facts constants check
assertTrue(count(PaymosGateway::SUPPORTED_ASSETS) === 5, 'supports 5 assets (4 stablecoins + XAUT)');
assertTrue(count(PaymosGateway::SUPPORTED_NETWORKS) === 13, 'supports 13 deposit networks');
assertTrue(count(PaymosGateway::SUPPORTED_WITHDRAWAL_NETWORKS) === 11, 'supports 11 withdrawal networks');
assertTrue(!in_array('NEAR', PaymosGateway::SUPPORTED_WITHDRAWAL_NETWORKS, true), 'NEAR is deposit-only');
assertTrue(!in_array('SUI', PaymosGateway::SUPPORTED_WITHDRAWAL_NETWORKS, true), 'SUI is deposit-only');

// 3. Canonical query string building (RFC 3986, sorted keys, sorted repeated values)
assertTrue(
    PaymosGateway::buildCanonicalQuery([
        'status' => ['paid_over', 'paid'],
        'project_id' => 'prj/a',
        'limit' => 50,
        'unused' => null,
    ]) === '?limit=50&project_id=prj%2Fa&status=paid&status=paid_over',
    'builds canonical RFC 3986 sorted query string'
);
assertTrue(PaymosGateway::buildCanonicalQuery([]) === '', 'empty query array produces empty string');

// 4. Canonical Paymos SDK conformance vectors (plugins/sdk-conformance/contract.json)
assertTrue(
    PaymosGateway::authorizationHeader(
        'pk_test_key',
        'sk_test_secret',
        '1700000000',
        'POST',
        '/v1/invoices',
        '',
        '{"amount":"10.00"}'
    ) === 'HMAC-SHA256 pk_test_key:AS+pbf8GlSGee9Oh5XhpasBpXB488AGEoqjDMx+dwak=',
    'matches canonical post_signing vector'
);
assertTrue(
    PaymosGateway::authorizationHeader(
        'pk_test_key',
        'sk_test_secret',
        '1700000000',
        'POST',
        '/v1/invoices/inv_74BPZFhr9qy9Uz2fbRkdJX/cancel',
        '',
        ''
    ) === 'HMAC-SHA256 pk_test_key:3vOr/bIyVDPQWapX33E1H5tdzAseP+orHIX0q/HNuR8=',
    'matches canonical post_empty_body_signing vector'
);
assertTrue(
    PaymosGateway::authorizationHeader(
        'pk_test_key',
        'sk_test_secret',
        '1700000000',
        'GET',
        '/v1/invoices',
        '?limit=50&project_id=prj%2Fa&status=paid&status=paid_over',
        ''
    ) === 'HMAC-SHA256 pk_test_key:O8M5GGSzzJAgj5w1jDViIWS4njJvohvnZi7+twuG+e0=',
    'matches canonical get_query_signing vector'
);

// 5. Safe substring fallback and URL validation
assertTrue(PaymosGateway::VERSION === '1.0.1', 'PaymosGateway VERSION is 1.0.1');
assertTrue(PaymosGateway::safeSubstr('hello world', 5) === 'hello', 'safeSubstr truncates ASCII');
assertTrue(PaymosGateway::safeSubstr('Привет мир', 6) === 'Привет', 'safeSubstr truncates multibyte UTF-8');
assertTrue(PaymosGateway::isValidHttpUrl('https://pay.paymos.io/i/inv_123'), 'accepts valid https URL');
assertTrue(!PaymosGateway::isValidHttpUrl('http://pay.paymos.io/i/inv_123'), 'rejects insecure http URL');
assertTrue(!PaymosGateway::isValidHttpUrl('https://user:pass@pay.paymos.io/i/inv_123'), 'rejects URL with userinfo');
assertTrue(!PaymosGateway::isValidHttpUrl('javascript:alert(1)'), 'rejects javascript URL');
assertTrue(!PaymosGateway::isValidHttpUrl('//evil.example/path'), 'rejects scheme-relative URL');
assertThrows(fn () => new PaymosGateway('pk_test_a', 'sk_test_b', 'prj_1', '', 'http://api.paymos.io'), InvalidArgumentException::class, 'rejects non-HTTPS baseUrl');
assertThrows(fn () => new PaymosGateway('pk_test_a', 'sk_test_b', 'prj_1', '', 'https://localhost'), InvalidArgumentException::class, 'rejects localhost baseUrl');
assertThrows(fn () => new PaymosGateway('pk_test_a', 'sk_test_b', 'prj_1', '', 'https://127.0.0.1'), InvalidArgumentException::class, 'rejects loopback IP baseUrl');
assertThrows(fn () => new PaymosGateway('pk_test_a', 'sk_test_b', 'prj_1', '', 'https://169.254.169.254'), InvalidArgumentException::class, 'rejects link-local metadata IP baseUrl');
assertThrows(fn () => new PaymosGateway('pk_test_a', 'sk_test_b', 'prj_1', '', 'https://api.paymos.io/proxy'), InvalidArgumentException::class, 'rejects non-root path baseUrl');
assertThrows(fn () => new PaymosGateway('pk_test_a', 'sk_test_b', 'prj_1', '', 'https://api.paymos.io///'), InvalidArgumentException::class, 'rejects redundant trailing slashes baseUrl');
assertThrows(fn () => new PaymosGateway('pk_test_a', 'sk_test_b', 'prj_1', '', 'https://api.paymos.io%2f'), InvalidArgumentException::class, 'rejects percent-encoded authority baseUrl');
assertThrows(fn () => new PaymosGateway('pk_test_a', 'sk_test_b', 'prj_1', '', 'https://user:pass@api.paymos.io'), InvalidArgumentException::class, 'rejects userinfo baseUrl');
assertThrows(fn () => new PaymosGateway('pk_test_a', 'sk_test_b', 'prj_1', '', 'https://api.paymos.io?a=1'), InvalidArgumentException::class, 'rejects query baseUrl');
assertThrows(fn () => new PaymosGateway('pk_test_a', 'sk_test_b', 'prj_1', '', 'https://api.paymos.io#frag'), InvalidArgumentException::class, 'rejects fragment baseUrl');
assertTrue((new PaymosGateway('pk_test_a', 'sk_test_b', 'prj_1', '', 'https://api.paymos.io/'))->getBaseUrl() === 'https://api.paymos.io', 'accepts single trailing slash root baseUrl');

// 6. API calls with injectable transport & deterministic clock
$captured = [];
$mockResponse = ['status' => 201, 'body' => ''];
$gateway = new PaymosGateway(
    'pk_test_kirby',
    'sk_test_kirby',
    'prj_kirby_1',
    'whsec_test_secret',
    PaymosGateway::DEFAULT_BASE_URL,
    'USD',
    15,
    function (string $method, string $url, array $headers, string $body) use (&$captured, &$mockResponse): array {
        $captured = [
            'method' => $method,
            'url' => $url,
            'headers' => $headers,
            'body' => $body,
            'json' => $body !== '' ? json_decode($body, true) : null,
        ];
        return $mockResponse;
    },
    static fn (): int => 1700000000
);

// 6a. createInvoice
$mockResponse = [
    'status' => 201,
    'body' => json_encode([
        'invoice_id' => 'inv_kirby_001',
        'project_id' => 'prj_kirby_1',
        'status' => 'awaiting_client',
        'is_final' => false,
        'is_test' => true,
        'payment_url' => 'https://pay.paymos.io/i/inv_kirby_001',
        'order' => [
            'external_id' => 'kirby-order-1',
            'amount' => '49.5',
            'currency' => 'USDT',
        ],
    ], JSON_THROW_ON_ERROR),
];
$invoice = $gateway->createInvoice([
    'amount' => '49.50',
    'currency' => 'usdt',
    'external_order_id' => 'kirby-order-1',
    'network' => 'polygon',
    'client_id' => str_repeat('a', 250),
    'customer_fee_percent' => 50,
    'products' => [
        [
            'title' => 'Kirby Theme Pro',
            'description' => str_repeat('d', 1500),
            'quantity' => 1,
            'unit_amount' => '49.50',
            'image_url' => 'https://should-be-stripped.example/img.png',
        ],
        [
            'title' => 'Bonus Documentation Pack',
            'description' => str_repeat('x', 2500),
            'quantity' => 1,
            'unit_amount' => '0.00',
        ],
    ],
]);
assertTrue($captured['method'] === 'POST', 'createInvoice sends POST');
assertTrue($captured['url'] === 'https://api.paymos.io/v1/invoices', 'createInvoice targets canonical /v1/invoices');
assertTrue(str_starts_with($captured['headers']['Authorization'] ?? '', 'HMAC-SHA256 pk_test_kirby:'), 'createInvoice sends HMAC-SHA256 Authorization');
assertTrue(($captured['headers']['X-Request-Timestamp'] ?? '') === '1700000000', 'createInvoice sends X-Request-Timestamp');
assertTrue(($captured['headers']['User-Agent'] ?? '') === 'paymos-kirby/1.0.1', 'createInvoice sends paymos-kirby/1.0.1 User-Agent');
assertTrue(($captured['json']['network'] ?? '') === 'POLYGON', 'createInvoice normalizes network to POLYGON');
assertTrue(strlen((string) ($captured['json']['client_id'] ?? '')) === 200, 'createInvoice truncates client_id to 200 chars');
assertTrue(!isset($captured['json']['products'][0]['image_url']), 'createInvoice omits retired product image_url');
assertTrue(strlen((string) ($captured['json']['products'][0]['description'] ?? '')) === 1500, 'createInvoice preserves product description up to 2000 chars');
assertTrue(strlen((string) ($captured['json']['products'][1]['description'] ?? '')) === 2000, 'createInvoice truncates product description above 2000 chars');
assertTrue(($captured['json']['products'][1]['unit_amount'] ?? '') === '0', 'createInvoice allows 0.00 free product unit_amount');
assertTrue($invoice['invoice_id'] === 'inv_kirby_001', 'createInvoice returns invoice_id');
assertTrue($invoice['payment_url'] === 'https://pay.paymos.io/i/inv_kirby_001', 'createInvoice returns payment_url');

// Fiat invoices must omit network even when a valid network is passed
$gateway->createInvoice([
    'amount' => '25.00',
    'currency' => 'USD',
    'external_order_id' => 'kirby-order-fiat',
    'network' => 'TRC20',
]);
assertTrue(!array_key_exists('network', $captured['json']), 'createInvoice omits network on fiat USD invoice');

$gateway->createInvoice([
    'amount' => '30.00',
    'currency' => 'EUR',
    'external_order_id' => 'kirby-order-eur',
    'network' => 'ERC20',
]);
assertTrue(!array_key_exists('network', $captured['json']), 'createInvoice omits network on fiat EUR invoice');

foreach (PaymosGateway::SUPPORTED_ASSETS as $cryptoAsset) {
    $gateway->createInvoice([
        'amount' => '10.00',
        'currency' => $cryptoAsset,
        'external_order_id' => 'kirby-order-' . strtolower($cryptoAsset),
        'network' => 'ERC20',
    ]);
    assertTrue(($captured['json']['network'] ?? null) === 'ERC20', "createInvoice preserves network on supported crypto asset {$cryptoAsset}");
}

// Validation failures on createInvoice
assertThrows(
    fn () => $gateway->createInvoice([
        'amount' => '10',
        'external_order_id' => 'o-neg-item',
        'products' => [['title' => 'Bad', 'quantity' => 1, 'unit_amount' => '-1.00']],
    ]),
    InvalidArgumentException::class,
    'createInvoice rejects negative product unit_amount'
);
assertThrows(
    fn () => $gateway->createInvoice(['amount' => '10', 'external_order_id' => 'o1', 'network' => 'DOGE']),
    InvalidArgumentException::class,
    'createInvoice rejects unsupported network'
);
assertThrows(
    fn () => $gateway->createInvoice(['amount' => '10', 'external_order_id' => '']),
    InvalidArgumentException::class,
    'createInvoice rejects empty external_order_id'
);
assertThrows(
    fn () => $gateway->createInvoice(['amount' => '10', 'external_order_id' => 'o2', 'customer_fee_percent' => 101]),
    InvalidArgumentException::class,
    'createInvoice rejects customer_fee_percent > 100'
);

// 6b. getInvoice
$mockResponse = [
    'status' => 200,
    'body' => json_encode(['invoice_id' => 'inv_kirby_001', 'status' => 'paid'], JSON_THROW_ON_ERROR),
];
$fetched = $gateway->getInvoice('inv_kirby_001');
assertTrue($captured['method'] === 'GET', 'getInvoice sends GET');
assertTrue($captured['url'] === 'https://api.paymos.io/v1/invoices/inv_kirby_001', 'getInvoice targets /v1/invoices/{id}');
assertTrue($captured['body'] === '', 'getInvoice sends empty body');
assertTrue(!isset($captured['headers']['Content-Type']), 'getInvoice omits Content-Type on empty body');
assertTrue($fetched['status'] === 'paid', 'getInvoice returns decoded snapshot');
assertThrows(fn () => $gateway->getInvoice('../bad'), InvalidArgumentException::class, 'getInvoice rejects path traversal ID');

// 6c. cancelInvoice
$mockResponse = [
    'status' => 200,
    'body' => json_encode(['invoice_id' => 'inv_kirby_001', 'status' => 'cancelled'], JSON_THROW_ON_ERROR),
];
$cancelled = $gateway->cancelInvoice('inv_kirby_001', 'Customer changed mind');
assertTrue($captured['method'] === 'POST', 'cancelInvoice sends POST');
assertTrue($captured['url'] === 'https://api.paymos.io/v1/invoices/inv_kirby_001/cancel', 'cancelInvoice targets /v1/invoices/{id}/cancel');
assertTrue(($captured['json']['reason'] ?? '') === 'Customer changed mind', 'cancelInvoice sends reason payload');
assertTrue($cancelled['status'] === 'cancelled', 'cancelInvoice returns cancelled snapshot');
assertThrows(fn () => $gateway->cancelInvoice('inv_kirby_001', '   '), InvalidArgumentException::class, 'cancelInvoice rejects blank reason');

// 6d. createRefund
$mockResponse = [
    'status' => 201,
    'body' => json_encode([
        'withdrawal_id' => 'wdr_ref_001',
        'invoice_id' => 'inv_kirby_001',
        'mode' => 'overpayment',
        'amount' => '2.50',
        'currency' => 'USDT',
        'network' => 'POLYGON',
        'status' => 'pending',
    ], JSON_THROW_ON_ERROR),
];
$refund = $gateway->createRefund('inv_kirby_001', 'overpayment', 'refund-kirby-1');
assertTrue($captured['method'] === 'POST', 'createRefund sends POST');
assertTrue($captured['url'] === 'https://api.paymos.io/v1/refunds', 'createRefund targets /v1/refunds');
assertTrue(
    array_keys($captured['json']) === ['invoice_id', 'mode', 'external_order_id'],
    'createRefund sends only canonical server-calculated refund fields'
);
assertTrue($refund['withdrawal_id'] === 'wdr_ref_001', 'createRefund returns withdrawal_id');
assertThrows(
    fn () => $gateway->createRefund('inv_kirby_001', 'partial', 'refund-kirby-2'),
    InvalidArgumentException::class,
    'createRefund rejects unsupported mode'
);

// 6e. RFC 7807 Problem Details HTTP error handling
$mockResponse = [
    'status' => 409,
    'body' => json_encode([
        'type' => 'about:blank',
        'title' => 'Conflict',
        'status' => 409,
        'detail' => 'Duplicate external_order_id.',
    ], JSON_THROW_ON_ERROR),
];
assertThrows(
    fn () => $gateway->createRefund('inv_kirby_001', 'full', 'refund-kirby-1'),
    RuntimeException::class,
    'HTTP 409 Problem Details throws RuntimeException'
);

// 7. Webhook signing, canonical dual-v1 vector, tampering, replay, and rotation
$vecBody = '{"event_id":"evt_123","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_123"}}';
$vecSig = '8f62822925c2d12af1b822edcc1e9392ce064c20d003cbbc11f131485348005b';
$vecHdr = 't=1700000000,v1=ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff,v1=' . $vecSig;

assertTrue(
    $gateway->signWebhook($vecBody, 1700000000) === 't=1700000000,v1=' . $vecSig,
    'signWebhook matches canonical webhook digest'
);
assertTrue(
    $gateway->verifyWebhook($vecBody, $vecHdr, 300, 1700000000),
    'matches canonical dual-v1 webhook vector'
);
assertTrue(
    $gateway->verifyWebhook(
        $vecBody,
        't=1700000000,v1=' . $vecSig . ',v1=0000000000000000000000000000000000000000000000000000000000000000',
        300,
        1700000000
    ),
    'accepts valid v1 in first slot during secret rotation'
);
assertTrue(!$gateway->verifyWebhook($vecBody . ' ', $vecHdr, 300, 1700000000), 'rejects tampered webhook body');
assertTrue(!$gateway->verifyWebhook($vecBody, $vecHdr, 300, 1700000301), 'rejects expired webhook timestamp');
assertTrue(!$gateway->verifyWebhook($vecBody, $vecHdr, 300, 1699999699), 'rejects future webhook timestamp');
assertTrue(!$gateway->verifyWebhook($vecBody, 't=1700000000,v1=not-hex', 300, 1700000000), 'rejects non-hex v1');
assertTrue(!$gateway->verifyWebhook($vecBody, '', 300, 1700000000), 'rejects empty signature header');
assertTrue(!$gateway->verifyWebhook($vecBody, $vecHdr, 300, 1700000000, 'whsec_wrong'), 'rejects wrong secret');

$sandboxBody = '{"event_id":"evt_sandbox_1","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_123","is_test":true}}';
$sandboxHdr = $gateway->signWebhook($sandboxBody, 1700000000);
$parsedEvent = $gateway->parseWebhookEvent($sandboxBody, $sandboxHdr, 300, 1700000000);
assertTrue(($parsedEvent['event_id'] ?? '') === 'evt_sandbox_1', 'parseWebhookEvent returns decoded event when data.is_test matches sandbox credentials');
assertThrows(
    fn () => $gateway->parseWebhookEvent($sandboxBody . '!', $sandboxHdr, 300, 1700000000),
    RuntimeException::class,
    'parseWebhookEvent throws on invalid signature'
);

// parseWebhookEvent enforces strict boolean data.is_test parity (code 403 environment_mismatch)
$missingIsTestThrew403 = false;
try {
    $gateway->parseWebhookEvent($vecBody, $vecHdr, 300, 1700000000);
} catch (RuntimeException $e) {
    $missingIsTestThrew403 = $e->getCode() === 403 && str_contains($e->getMessage(), 'environment_mismatch');
}
assertTrue($missingIsTestThrew403, 'parseWebhookEvent rejects missing data.is_test with code 403 environment_mismatch');

$liveGw = new PaymosGateway('pk_live_kirby', 'sk_live_kirby', 'prj_kirby_live', 'whsec_live_kirby');
$liveOkBody = '{"event_id":"evt_live_1","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_live","is_test":false}}';
$liveOkSig = $liveGw->signWebhook($liveOkBody, 1700000000);
assertTrue(($liveGw->parseWebhookEvent($liveOkBody, $liveOkSig, 300, 1700000000)['event_id'] ?? '') === 'evt_live_1', 'parseWebhookEvent accepts live payload with data.is_test=false');

foreach ([
    'sandbox true on live' => '{"event_id":"evt_m1","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_1","is_test":true}}',
    'string false on live' => '{"event_id":"evt_m2","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_1","is_test":"false"}}',
    'int 0 on live' => '{"event_id":"evt_m3","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_1","is_test":0}}',
    'null is_test on live' => '{"event_id":"evt_m4","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_1","is_test":null}}',
] as $caseLabel => $badEnvBody) {
    $badEnvSig = $liveGw->signWebhook($badEnvBody, 1700000000);
    $threw403 = false;
    try {
        $liveGw->parseWebhookEvent($badEnvBody, $badEnvSig, 300, 1700000000);
    } catch (RuntimeException $e) {
        $threw403 = $e->getCode() === 403 && str_contains($e->getMessage(), 'environment_mismatch');
    }
    assertTrue($threw403, "parseWebhookEvent rejects {$caseLabel} with code 403 environment_mismatch");
}

$conflictGw = new PaymosGateway('pk_live_kirby', 'sk_live_kirby', 'prj_kirby_live', 'whsec_test_conflict');
$conflictSig = $conflictGw->signWebhook($liveOkBody, 1700000000);
$conflictThrew403 = false;
try {
    $conflictGw->parseWebhookEvent($liveOkBody, $conflictSig, 300, 1700000000);
} catch (RuntimeException $e) {
    $conflictThrew403 = $e->getCode() === 403 && str_contains($e->getMessage(), 'environment_mismatch');
}
assertTrue($conflictThrew403, 'parseWebhookEvent rejects conflicting pk_live_* + whsec_test_* with code 403');

// 8. Snippet rendering and XSS escaping check
$renderSnippet = static function (array $vars): string {
    extract($vars, EXTR_SKIP);
    ob_start();
    require __DIR__ . '/../snippets/paymos-button.php';
    return trim((string) ob_get_clean());
};

$html = $renderSnippet([
    'paymentUrl' => 'https://pay.paymos.io/i/inv_kirby_001?ref="x"',
    'label' => 'Pay <script>alert(1)</script>',
    'class' => 'btn "quoted"',
    'target' => '_blank',
    'amount' => '49.50',
    'currency' => 'usdt',
    'invoiceId' => 'inv_kirby_001',
]);
assertTrue(str_contains($html, 'href="https://pay.paymos.io/i/inv_kirby_001?ref=&quot;x&quot;"'), 'snippet preserves URL scheme/path and escapes quotes in href');
assertTrue(str_contains($html, 'class="btn &quot;quoted&quot;"'), 'snippet escapes quotes in class attribute');
assertTrue(str_contains($html, 'rel="noopener noreferrer"'), 'snippet sets noopener noreferrer for _blank');
assertTrue(!str_contains($html, '<script>'), 'snippet escapes HTML tags in label');
assertTrue(str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt;'), 'snippet HTML-escapes script tag');
assertTrue(str_contains($html, 'data-paymos-currency="USDT"'), 'snippet normalizes currency attribute');
assertTrue($renderSnippet(['paymentUrl' => 'javascript:alert(1)']) === '', 'snippet refuses javascript: URL');

$fromInvoiceHtml = $renderSnippet([
    'invoice' => [
        'invoice_id' => 'inv_kirby_002',
        'payment_url' => 'https://pay.paymos.io/i/inv_kirby_002',
        'amount' => '25',
        'currency' => 'USDC',
    ],
]);
assertTrue(str_contains($fromInvoiceHtml, 'href="https://pay.paymos.io/i/inv_kirby_002"'), 'snippet accepts invoice array');
assertTrue(str_contains($fromInvoiceHtml, 'data-paymos-invoice-id="inv_kirby_002"'), 'snippet renders invoice_id attribute from invoice array');

$warnings = [];
set_error_handler(static function (int $errno, string $errstr) use (&$warnings): bool {
    $warnings[] = $errstr;
    return true;
});
$nonScalarInvoiceHtml = $renderSnippet([
    'invoice' => [
        'invoice_id' => ['not', 'scalar'],
        'payment_url' => 'https://pay.paymos.io/i/inv_kirby_003',
        'amount' => ['bad'],
        'currency' => true,
    ],
]);
restore_error_handler();
assertTrue($warnings === [], 'snippet ignores non-scalar invoice metadata without PHP warnings');
assertTrue(!str_contains($nonScalarInvoiceHtml, 'data-paymos-amount='), 'snippet omits non-scalar amount attribute');
assertTrue(!str_contains($nonScalarInvoiceHtml, 'data-paymos-currency='), 'snippet omits bool currency attribute');
assertTrue(!str_contains($nonScalarInvoiceHtml, 'data-paymos-invoice-id='), 'snippet omits non-scalar invoice_id attribute');

// 9. Kirby index.php plugin registration & webhook route check
if (!class_exists('Kirby', false)) {
    final class KirbyMockBody
    {
        /** @param string|array<string, mixed> $raw */
        public function __construct(private string|array $raw)
        {
        }

        /** @return string|array<string, mixed> */
        public function contents(): string|array
        {
            return $this->raw;
        }
    }

    final class KirbyMockRequest
    {
        /**
         * @param string|array<string, mixed> $rawBody
         * @param array<string, string> $headers
         */
        public function __construct(private string|array $rawBody, private array $headers)
        {
        }

        public function body(): KirbyMockBody
        {
            return new KirbyMockBody($this->rawBody);
        }

        public function header(string $name): ?string
        {
            foreach ($this->headers as $k => $v) {
                if (strcasecmp($k, $name) === 0) {
                    return $v;
                }
            }
            return null;
        }
    }

    final class Kirby
    {
        public static ?string $registeredId = null;
        /** @var array<string, mixed> */
        public static array $registeredDefinition = [];
        public static ?self $activeInstance = null;

        /** @var array<string, mixed> */
        private array $options;
        private KirbyMockRequest $request;
        /** @var callable|null */
        private $onTrigger;
        /** @var list<array{name:string, args:array<string, mixed>}> */
        public array $triggeredHooks = [];

        /** @param array<string, mixed> $options */
        public function __construct(array $options, KirbyMockRequest $request, ?callable $onTrigger = null)
        {
            $this->options = $options;
            $this->request = $request;
            $this->onTrigger = $onTrigger;
            self::$activeInstance = $this;
        }

        /** @param array<string, mixed> $definition */
        public static function plugin(string $id, array $definition): void
        {
            self::$registeredId = $id;
            self::$registeredDefinition = $definition;
        }

        public static function instance(): self
        {
            if (self::$activeInstance === null) {
                throw new RuntimeException('No active Kirby mock instance.');
            }
            return self::$activeInstance;
        }

        public function option(string $key, mixed $default = null): mixed
        {
            return $this->options[$key] ?? $default;
        }

        public function request(): KirbyMockRequest
        {
            return $this->request;
        }

        /** @param array<string, mixed> $args */
        public function trigger(string $name, array $args = []): void
        {
            $this->triggeredHooks[] = ['name' => $name, 'args' => $args];
            if ($this->onTrigger !== null) {
                ($this->onTrigger)($name, $args);
            }
        }
    }
}

require __DIR__ . '/../index.php';

assertTrue(Kirby::$registeredId === 'paymos/kirby-paymos', 'index.php registers paymos/kirby-paymos plugin');
assertTrue(
    (Kirby::$registeredDefinition['options']['baseUrl'] ?? '') === 'https://api.paymos.io',
    'index.php sets canonical baseUrl option'
);
assertTrue(
    array_key_exists('paymos/button', Kirby::$registeredDefinition['snippets'] ?? [])
    && is_file((string) Kirby::$registeredDefinition['snippets']['paymos/button']),
    'index.php registers paymos/button snippet pointing to existing file'
);

$route = Kirby::$registeredDefinition['routes'][0] ?? [];
assertTrue(($route['pattern'] ?? '') === 'paymos/webhook' && ($route['method'] ?? '') === 'POST', 'index.php registers POST paymos/webhook route');

// Test webhook route with valid fresh signature (bound to a user-defined route object just like Kirby Router::call())
$mockRoute = new class {};
$nowTs = time();
$freshSig = $gateway->signWebhook($vecBody, $nowTs, 'whsec_kirby_route');
$kirbyOk = new Kirby(
    [
        'paymos.kirby-paymos.webhookSecret' => 'whsec_kirby_route',
        'paymos.kirby-paymos.baseUrl' => 'https://api.paymos.io',
    ],
    new KirbyMockRequest($vecBody, ['X-Webhook-Signature' => $freshSig])
);
$okResp = $route['action']->call($mockRoute);
assertTrue(
    ($okResp['status'] ?? 0) === 200
    && ($okResp['headers']['Content-Type'] ?? '') === 'application/json; charset=utf-8'
    && ($okResp['headers']['X-Content-Type-Options'] ?? '') === 'nosniff'
    && ($okResp['headers']['Cache-Control'] ?? '') === 'no-store'
    && ($okResp['body']['received'] ?? false) === true,
    'webhook route returns HTTP 200 JSON with security headers for valid signature via Closure::call()'
);
assertTrue(
    count($kirbyOk->triggeredHooks) === 1
    && $kirbyOk->triggeredHooks[0]['name'] === 'paymos.webhook:received'
    && ($kirbyOk->triggeredHooks[0]['args']['payload']['event_id'] ?? '') === 'evt_123'
    && !array_key_exists('event', $kirbyOk->triggeredHooks[0]['args']),
    'webhook route triggers paymos.webhook:received hook with payload key (avoiding Kirby Event collision)'
);

// Test webhook route with invalid signature (RFC 9457 ProblemDetails, fallback array)
$kirbyBad = new Kirby(
    ['paymos.kirby-paymos.webhookSecret' => 'whsec_kirby_route'],
    new KirbyMockRequest($vecBody, ['X-Webhook-Signature' => 't=' . $nowTs . ',v1=' . str_repeat('0', 64)])
);
$badResp = $route['action']->call($mockRoute);
assertProblemArray(
    $badResp,
    401,
    'Unauthorized',
    'invalid_signature',
    'Invalid Paymos webhook signature.',
    'webhook route returns RFC 9457 401 ProblemDetails for invalid signature (fallback array)',
    ['whsec_kirby_route']
);
assertTrue($kirbyBad->triggeredHooks === [], 'webhook route does not trigger hook on invalid signature');

// Test webhook route handles Request\Body::contents() returning an array without PHP warnings
$arrayWarnings = [];
set_error_handler(static function (int $errno, string $errstr) use (&$arrayWarnings): bool {
    $arrayWarnings[] = $errstr;
    return true;
});
$kirbyArrayBody = new Kirby(
    ['paymos.kirby-paymos.webhookSecret' => 'whsec_kirby_route'],
    new KirbyMockRequest(['event_id' => 'evt_123'], ['X-Webhook-Signature' => $freshSig])
);
$arrayBodyResp = $route['action']->call($mockRoute);
restore_error_handler();
assertTrue($arrayWarnings === [], 'webhook route handles array contents() without PHP warnings');
assertProblemArray(
    $arrayBodyResp,
    401,
    'Unauthorized',
    'invalid_signature',
    'Invalid Paymos webhook signature.',
    'webhook route returns RFC 9457 401 ProblemDetails when array contents fallback fails verification'
);
assertTrue($kirbyArrayBody->triggeredHooks === [], 'webhook route does not trigger hook when array contents fallback fails verification');

// Test webhook route fails closed with uniform 401 when webhookSecret is not configured (no config/secret-presence oracle)
$kirbyUnconfigured = new Kirby(
    [],
    new KirbyMockRequest($vecBody, ['X-Webhook-Signature' => $freshSig])
);
$unconfiguredResp = $route['action']->call($mockRoute);
assertProblemArray(
    $unconfiguredResp,
    401,
    'Unauthorized',
    'invalid_signature',
    'Invalid Paymos webhook signature.',
    'webhook route fails closed with uniform RFC 9457 401 ProblemDetails when secret is unconfigured',
    ['webhookSecret', 'whsec_', 'configured']
);
assertTrue(
    $unconfiguredResp === $badResp,
    'unconfigured webhook secret response is identical to invalid signature response (no secret-presence oracle)'
);
assertTrue($kirbyUnconfigured->triggeredHooks === [], 'webhook route does not trigger hook when secret is unconfigured');

// Test webhook route catches misconfigured gateway exception with uniform 401 and zero leakage
$kirbyBadConfig = new Kirby(
    [
        'paymos.kirby-paymos.webhookSecret' => 'whsec_kirby_route',
        'paymos.kirby-paymos.baseUrl' => 'http://internal-secret-host.local:9000',
        'paymos.kirby-paymos.defaultCurrency' => 'BAD_SECRET_CURRENCY',
    ],
    new KirbyMockRequest($vecBody, ['X-Webhook-Signature' => $freshSig])
);
$badConfigResp = $route['action']->call($mockRoute);
assertProblemArray(
    $badConfigResp,
    401,
    'Unauthorized',
    'invalid_signature',
    'Invalid Paymos webhook signature.',
    'webhook route catches gateway config exception and returns uniform RFC 9457 401 with zero leakage',
    ['internal-secret-host', 'BAD_SECRET_CURRENCY', 'https:// scheme', 'baseUrl', 'whsec_kirby_route', 'configured']
);
assertTrue(
    $badConfigResp === $badResp,
    'misconfigured gateway response is identical to invalid signature response (no config-state oracle)'
);
assertTrue($kirbyBadConfig->triggeredHooks === [], 'webhook route does not trigger hook when gateway config is invalid');

// Test webhook route rejects invalid JSON payload with RFC 9457 400 ProblemDetails
$malformedBody = '{"broken":';
$malformedSig = $gateway->signWebhook($malformedBody, $nowTs, 'whsec_kirby_route');
$kirbyInvalidJson = new Kirby(
    ['paymos.kirby-paymos.webhookSecret' => 'whsec_kirby_route'],
    new KirbyMockRequest($malformedBody, ['X-Webhook-Signature' => $malformedSig])
);
$invalidJsonResp = $route['action']->call($mockRoute);
assertProblemArray(
    $invalidJsonResp,
    400,
    'Bad Request',
    'invalid_payload',
    'Invalid Paymos webhook JSON payload.',
    'webhook route returns RFC 9457 400 ProblemDetails for malformed JSON payload'
);
assertTrue($kirbyInvalidJson->triggeredHooks === [], 'webhook route does not trigger hook on malformed JSON payload');

// Test webhook route rejects non-object JSON list payload with RFC 9457 400 ProblemDetails
$listBody = '[1,2,3]';
$listSig = $gateway->signWebhook($listBody, $nowTs, 'whsec_kirby_route');
$kirbyListJson = new Kirby(
    ['paymos.kirby-paymos.webhookSecret' => 'whsec_kirby_route'],
    new KirbyMockRequest($listBody, ['X-Webhook-Signature' => $listSig])
);
$listJsonResp = $route['action']->call($mockRoute);
assertProblemArray(
    $listJsonResp,
    400,
    'Bad Request',
    'invalid_payload',
    'Invalid Paymos webhook JSON payload.',
    'webhook route returns RFC 9457 400 ProblemDetails for non-object JSON list payload'
);
assertTrue($kirbyListJson->triggeredHooks === [], 'webhook route does not trigger hook on JSON list payload');

// Test webhook route catches hook exception without leaking exception message
$kirbyHookCrash = new Kirby(
    ['paymos.kirby-paymos.webhookSecret' => 'whsec_kirby_route'],
    new KirbyMockRequest($vecBody, ['X-Webhook-Signature' => $freshSig]),
    static function (): void {
        throw new RuntimeException('SQLSTATE[28000]: password=super_secret_db_pw sk_live_leak123');
    }
);
$hookCrashResp = $route['action']->call($mockRoute);
assertProblemArray(
    $hookCrashResp,
    500,
    'Internal Server Error',
    'webhook_processing_failed',
    'Unable to process Paymos webhook event.',
    'webhook route catches hook exception and returns static RFC 9457 500 with zero exception-message leak',
    ['SQLSTATE', 'super_secret_db_pw', 'sk_live_leak123', 'password']
);

// 10. Kirby\Http\Response object mode verification (real Kirby 4 & 5 Response path)
require_once __DIR__ . '/KirbyHttpResponseStub.php';

$kirbyRespOk = new Kirby(
    [
        'paymos.kirby-paymos.webhookSecret' => 'whsec_kirby_route',
        'paymos.kirby-paymos.baseUrl' => 'https://api.paymos.io',
    ],
    new KirbyMockRequest($vecBody, ['X-Webhook-Signature' => $freshSig])
);
$okObjResp = $route['action']->call($mockRoute);
assertTrue(
    $okObjResp instanceof \Kirby\Http\Response
    && $okObjResp->code() === 200
    && $okObjResp->type() === 'application/json'
    && ($okObjResp->headers()['Content-Type'] ?? '') === 'application/json; charset=utf-8'
    && ($okObjResp->headers()['X-Content-Type-Options'] ?? '') === 'nosniff'
    && ($okObjResp->headers()['Cache-Control'] ?? '') === 'no-store'
    && (json_decode($okObjResp->body(), true)['received'] ?? false) === true,
    'Kirby\\Http\\Response mode returns HTTP 200 JSON with security headers'
);

$kirbyRespBadSig = new Kirby(
    ['paymos.kirby-paymos.webhookSecret' => 'whsec_kirby_route'],
    new KirbyMockRequest($vecBody, ['X-Webhook-Signature' => 't=' . $nowTs . ',v1=' . str_repeat('a', 64)])
);
$badSigObjResp = $route['action']->call($mockRoute);
assertProblemKirbyResponse(
    $badSigObjResp,
    401,
    'Unauthorized',
    'invalid_signature',
    'Invalid Paymos webhook signature.',
    'Kirby\\Http\\Response mode returns RFC 9457 401 ProblemDetails for invalid signature',
    ['whsec_kirby_route']
);

$kirbyRespUnconfigured = new Kirby(
    [],
    new KirbyMockRequest($vecBody, ['X-Webhook-Signature' => $freshSig])
);
$unconfiguredObjResp = $route['action']->call($mockRoute);
assertProblemKirbyResponse(
    $unconfiguredObjResp,
    401,
    'Unauthorized',
    'invalid_signature',
    'Invalid Paymos webhook signature.',
    'Kirby\\Http\\Response mode fails closed with uniform RFC 9457 401 ProblemDetails when secret is unconfigured',
    ['webhookSecret', 'whsec_', 'configured']
);
assertTrue(
    $unconfiguredObjResp instanceof \Kirby\Http\Response
    && $badSigObjResp instanceof \Kirby\Http\Response
    && $unconfiguredObjResp->code() === $badSigObjResp->code()
    && $unconfiguredObjResp->headers() === $badSigObjResp->headers()
    && $unconfiguredObjResp->body() === $badSigObjResp->body(),
    'Kirby\\Http\\Response mode unconfigured secret response matches invalid signature byte-for-byte'
);

$kirbyRespBadConfig = new Kirby(
    [
        'paymos.kirby-paymos.webhookSecret' => 'whsec_kirby_route',
        'paymos.kirby-paymos.baseUrl' => 'http://internal-secret-host.local:9000',
    ],
    new KirbyMockRequest($vecBody, ['X-Webhook-Signature' => $freshSig])
);
$badConfigObjResp = $route['action']->call($mockRoute);
assertProblemKirbyResponse(
    $badConfigObjResp,
    401,
    'Unauthorized',
    'invalid_signature',
    'Invalid Paymos webhook signature.',
    'Kirby\\Http\\Response mode catches config exception with uniform 401 and zero leakage',
    ['internal-secret-host', 'https:// scheme', 'baseUrl', 'configured']
);
assertTrue(
    $badConfigObjResp instanceof \Kirby\Http\Response
    && $badSigObjResp instanceof \Kirby\Http\Response
    && $badConfigObjResp->code() === $badSigObjResp->code()
    && $badConfigObjResp->headers() === $badSigObjResp->headers()
    && $badConfigObjResp->body() === $badSigObjResp->body(),
    'Kirby\\Http\\Response mode misconfigured gateway response matches invalid signature byte-for-byte'
);

$kirbyRespBadPayload = new Kirby(
    ['paymos.kirby-paymos.webhookSecret' => 'whsec_kirby_route'],
    new KirbyMockRequest($malformedBody, ['X-Webhook-Signature' => $malformedSig])
);
$badPayloadObjResp = $route['action']->call($mockRoute);
assertProblemKirbyResponse(
    $badPayloadObjResp,
    400,
    'Bad Request',
    'invalid_payload',
    'Invalid Paymos webhook JSON payload.',
    'Kirby\\Http\\Response mode returns RFC 9457 400 ProblemDetails for invalid JSON payload'
);

$kirbyRespHookCrash = new Kirby(
    ['paymos.kirby-paymos.webhookSecret' => 'whsec_kirby_route'],
    new KirbyMockRequest($vecBody, ['X-Webhook-Signature' => $freshSig]),
    static function (): void {
        throw new RuntimeException('SQLSTATE[28000]: password=super_secret_db_pw sk_live_leak123');
    }
);
$hookCrashObjResp = $route['action']->call($mockRoute);
assertProblemKirbyResponse(
    $hookCrashObjResp,
    500,
    'Internal Server Error',
    'webhook_processing_failed',
    'Unable to process Paymos webhook event.',
    'Kirby\\Http\\Response mode catches hook exception with zero leakage',
    ['SQLSTATE', 'super_secret_db_pw', 'sk_live_leak123', 'password']
);

// 11. Webhook route environment parity (R10-A4-07): HTTP 403 environment_mismatch before hook dispatch
$liveRouteBody = '{"event_id":"evt_live_route","event_type":"invoice.paid","version":1,"occurred_at":' . $nowTs . ',"data":{"invoice_id":"inv_live","is_test":false}}';
$sandboxRouteBody = '{"event_id":"evt_sbx_route","event_type":"invoice.paid","version":1,"occurred_at":' . $nowTs . ',"data":{"invoice_id":"inv_sbx","is_test":true}}';
$nonBoolRouteBody = '{"event_id":"evt_str_route","event_type":"invoice.paid","version":1,"occurred_at":' . $nowTs . ',"data":{"invoice_id":"inv_str","is_test":"false"}}';

$liveRouteSig = $gateway->signWebhook($liveRouteBody, $nowTs, 'whsec_live_route_key');
$sandboxOnLiveSig = $gateway->signWebhook($sandboxRouteBody, $nowTs, 'whsec_live_route_key');
$missingIsTestOnLiveSig = $gateway->signWebhook($vecBody, $nowTs, 'whsec_live_route_key');
$nonBoolOnLiveSig = $gateway->signWebhook($nonBoolRouteBody, $nowTs, 'whsec_live_route_key');

$kirbyLiveOk = new Kirby(
    [
        'paymos.kirby-paymos.apiKey' => 'pk_live_kirby_route',
        'paymos.kirby-paymos.webhookSecret' => 'whsec_live_route_key',
    ],
    new KirbyMockRequest($liveRouteBody, ['X-Webhook-Signature' => $liveRouteSig])
);
$liveOkResp = $route['action']->call($mockRoute);
assertTrue(
    $liveOkResp instanceof \Kirby\Http\Response
    && $liveOkResp->code() === 200
    && count($kirbyLiveOk->triggeredHooks) === 1,
    'webhook route accepts matching Live apiKey + whsec_live_* + data.is_test=false'
);

foreach ([
    'sandbox webhook against live apiKey' => [$sandboxRouteBody, $sandboxOnLiveSig, 'pk_live_kirby_route', 'whsec_live_route_key'],
    'missing data.is_test against live apiKey' => [$vecBody, $missingIsTestOnLiveSig, 'pk_live_kirby_route', 'whsec_live_route_key'],
    'non-boolean data.is_test against live apiKey' => [$nonBoolRouteBody, $nonBoolOnLiveSig, 'pk_live_kirby_route', 'whsec_live_route_key'],
    'conflicting pk_live_* and whsec_test_*' => [$liveRouteBody, $gateway->signWebhook($liveRouteBody, $nowTs, 'whsec_test_conflict'), 'pk_live_kirby_route', 'whsec_test_conflict'],
    'whsec_live_* without apiKey rejecting sandbox payload' => [$sandboxRouteBody, $sandboxOnLiveSig, '', 'whsec_live_route_key'],
] as $caseName => [$caseBody, $caseSig, $caseApiKey, $caseSecret]) {
    $kirbyMismatch = new Kirby(
        [
            'paymos.kirby-paymos.apiKey' => $caseApiKey,
            'paymos.kirby-paymos.webhookSecret' => $caseSecret,
        ],
        new KirbyMockRequest($caseBody, ['X-Webhook-Signature' => $caseSig])
    );
    $mismatchResp = $route['action']->call($mockRoute);
    assertProblemKirbyResponse(
        $mismatchResp,
        403,
        'Forbidden',
        'environment_mismatch',
        'Paymos webhook environment does not match configured credentials.',
        "webhook route returns HTTP 403 environment_mismatch for {$caseName}",
        ['whsec_live_route_key', 'whsec_test_conflict', 'pk_live_kirby_route']
    );
    assertTrue($kirbyMismatch->triggeredHooks === [], "webhook route does not trigger hooks on {$caseName}");
}

// Test siteMethods / pageMethods paymosGateway helper binding
$mockHolder = new class($kirbyOk) {
    public function __construct(private Kirby $k)
    {
    }

    public function kirby(): Kirby
    {
        return $this->k;
    }
};
$siteGateway = (Kirby::$registeredDefinition['siteMethods']['paymosGateway']->bindTo($mockHolder, $mockHolder))();
$pageGateway = (Kirby::$registeredDefinition['pageMethods']['paymosGateway']->bindTo($mockHolder, $mockHolder))();
assertTrue($siteGateway instanceof PaymosGateway, 'siteMethods paymosGateway returns PaymosGateway');
assertTrue($pageGateway instanceof PaymosGateway, 'pageMethods paymosGateway returns PaymosGateway');

echo "\nResults: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
