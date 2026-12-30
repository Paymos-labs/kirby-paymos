<?php

declare(strict_types=1);

@include_once __DIR__ . '/vendor/autoload.php';

if (!class_exists(\Paymos\Kirby\PaymosGateway::class)) {
    require_once __DIR__ . '/src/PaymosGateway.php';
}

use Paymos\Kirby\PaymosGateway;

$buildGateway = static function (object $kirby): PaymosGateway {
    return PaymosGateway::fromConfig([
        'apiKey' => (string) $kirby->option('paymos.kirby-paymos.apiKey', ''),
        'apiSecret' => (string) $kirby->option('paymos.kirby-paymos.apiSecret', ''),
        'projectId' => (string) $kirby->option('paymos.kirby-paymos.projectId', ''),
        'webhookSecret' => (string) $kirby->option('paymos.kirby-paymos.webhookSecret', ''),
        'baseUrl' => (string) $kirby->option('paymos.kirby-paymos.baseUrl', PaymosGateway::DEFAULT_BASE_URL),
        'defaultCurrency' => (string) $kirby->option('paymos.kirby-paymos.defaultCurrency', 'USD'),
    ]);
};

$jsonResponse = static function (array $data, int $code) {
    $headers = [
        'Content-Type' => 'application/json; charset=utf-8',
        'X-Content-Type-Options' => 'nosniff',
        'Cache-Control' => 'no-store',
    ];

    if (class_exists(\Kirby\Http\Response::class)) {
        return \Kirby\Http\Response::json($data, $code, false, $headers);
    }

    return [
        'status' => $code,
        'headers' => $headers,
        'body' => $data,
    ];
};

$problemResponse = static function (int $status, string $code, string $detail, ?string $title = null) {
    $titles = [
        400 => 'Bad Request',
        401 => 'Unauthorized',
        403 => 'Forbidden',
        404 => 'Not Found',
        405 => 'Method Not Allowed',
        409 => 'Conflict',
        413 => 'Payload Too Large',
        422 => 'Unprocessable Content',
        429 => 'Too Many Requests',
        500 => 'Internal Server Error',
        502 => 'Bad Gateway',
        503 => 'Service Unavailable',
    ];
    $resolvedTitle = $title ?? ($titles[$status] ?? 'Internal Server Error');
    $payload = [
        'type' => 'https://paymos.io/docs/errors/codes#' . $code,
        'title' => $resolvedTitle,
        'status' => $status,
        'detail' => $detail,
        'code' => $code,
    ];
    $headers = [
        'Content-Type' => 'application/problem+json; charset=utf-8',
        'X-Content-Type-Options' => 'nosniff',
        'Cache-Control' => 'no-store',
    ];

    if (class_exists(\Kirby\Http\Response::class)) {
        return new \Kirby\Http\Response(
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'application/problem+json',
            $status,
            $headers,
            'utf-8'
        );
    }

    return [
        'status' => $status,
        'headers' => $headers,
        'body' => $payload,
    ];
};

Kirby::plugin('paymos/kirby-paymos', [
    'options' => [
        'apiKey' => '',
        'apiSecret' => '',
        'projectId' => '',
        'webhookSecret' => '',
        'baseUrl' => PaymosGateway::DEFAULT_BASE_URL,
        'defaultCurrency' => 'USD',
        'webhookTolerance' => PaymosGateway::DEFAULT_WEBHOOK_TOLERANCE,
    ],
    'snippets' => [
        'paymos/button' => __DIR__ . '/snippets/paymos-button.php',
    ],
    'routes' => [
        [
            'pattern' => 'paymos/webhook',
            'method' => 'POST',
            'action' => function () use ($buildGateway, $jsonResponse, $problemResponse) {
                $kirby = function_exists('kirby') ? kirby() : \Kirby::instance();
                $request = $kirby->request();

                $rawBody = '';
                $bodyObject = $request->body();
                if (is_object($bodyObject) && method_exists($bodyObject, 'contents')) {
                    $contents = $bodyObject->contents();
                    if (is_string($contents)) {
                        $rawBody = $contents;
                    } else {
                        $phpInput = file_get_contents('php://input');
                        $rawBody = is_string($phpInput) ? $phpInput : '';
                    }
                } else {
                    $phpInput = file_get_contents('php://input');
                    $rawBody = is_string($phpInput) ? $phpInput : '';
                }

                $signatureHeader = (string) (
                    $request->header('X-Webhook-Signature')
                    ?? $request->header('x-webhook-signature')
                    ?? $_SERVER['HTTP_X_WEBHOOK_SIGNATURE']
                    ?? ''
                );

                try {
                    $gateway = $buildGateway($kirby);
                } catch (\Throwable) {
                    if (\PHP_SAPI !== 'cli') {
                        error_log('Paymos Kirby webhook rejected: gateway configuration is invalid.');
                    }

                    return $problemResponse(
                        401,
                        'invalid_signature',
                        'Invalid Paymos webhook signature.'
                    );
                }

                if (!$gateway->hasWebhookSecret()) {
                    if (\PHP_SAPI !== 'cli') {
                        error_log('Paymos Kirby webhook rejected: webhook secret is not configured.');
                    }

                    return $problemResponse(
                        401,
                        'invalid_signature',
                        'Invalid Paymos webhook signature.'
                    );
                }

                $tolerance = (int) $kirby->option(
                    'paymos.kirby-paymos.webhookTolerance',
                    PaymosGateway::DEFAULT_WEBHOOK_TOLERANCE
                );
                if ($tolerance < 0) {
                    $tolerance = PaymosGateway::DEFAULT_WEBHOOK_TOLERANCE;
                }

                if (!$gateway->verifyWebhook($rawBody, $signatureHeader, $tolerance)) {
                    return $problemResponse(
                        401,
                        'invalid_signature',
                        'Invalid Paymos webhook signature.'
                    );
                }

                $event = json_decode($rawBody, true);
                if (!is_array($event) || ($event !== [] && array_is_list($event))) {
                    return $problemResponse(
                        400,
                        'invalid_payload',
                        'Invalid Paymos webhook JSON payload.'
                    );
                }

                try {
                    $gateway->assertWebhookEnvironment($event);
                } catch (\RuntimeException) {
                    if (\PHP_SAPI !== 'cli') {
                        error_log('Paymos Kirby webhook rejected: environment mismatch.');
                    }

                    return $problemResponse(
                        403,
                        'environment_mismatch',
                        'Paymos webhook environment does not match configured credentials.'
                    );
                }

                try {
                    $kirby->trigger('paymos.webhook:received', [
                        'payload' => $event,
                        'rawBody' => $rawBody,
                        'signature' => $signatureHeader,
                    ]);
                } catch (\Throwable) {
                    if (\PHP_SAPI !== 'cli') {
                        error_log('Paymos Kirby webhook processing failed in paymos.webhook:received hook.');
                    }

                    return $problemResponse(
                        500,
                        'webhook_processing_failed',
                        'Unable to process Paymos webhook event.'
                    );
                }

                return $jsonResponse([
                    'received' => true,
                    'event_id' => $event['event_id'] ?? null,
                    'event_type' => $event['event_type'] ?? null,
                ], 200);
            },
        ],
    ],
    'siteMethods' => [
        'paymosGateway' => function () use ($buildGateway): PaymosGateway {
            return $buildGateway($this->kirby());
        },
    ],
    'pageMethods' => [
        'paymosGateway' => function () use ($buildGateway): PaymosGateway {
            return $buildGateway($this->kirby());
        },
    ],
]);
