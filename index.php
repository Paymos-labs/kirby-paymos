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
    if (class_exists(\Kirby\Http\Response::class)) {
        return \Kirby\Http\Response::json($data, $code);
    }

    return [
        'status' => $code,
        'body' => $data,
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
            'action' => function () use ($buildGateway, $jsonResponse) {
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

                $gateway = $buildGateway($kirby);
                if (!$gateway->hasWebhookSecret()) {
                    return $jsonResponse(['error' => 'Paymos webhook secret is not configured.'], 500);
                }

                $tolerance = (int) $kirby->option(
                    'paymos.kirby-paymos.webhookTolerance',
                    PaymosGateway::DEFAULT_WEBHOOK_TOLERANCE
                );
                if ($tolerance < 0) {
                    $tolerance = PaymosGateway::DEFAULT_WEBHOOK_TOLERANCE;
                }

                if (!$gateway->verifyWebhook($rawBody, $signatureHeader, $tolerance)) {
                    return $jsonResponse(['error' => 'Invalid Paymos webhook signature.'], 401);
                }

                $event = json_decode($rawBody, true);
                if (!is_array($event)) {
                    return $jsonResponse(['error' => 'Invalid Paymos webhook JSON payload.'], 400);
                }

                $kirby->trigger('paymos.webhook:received', [
                    'payload' => $event,
                    'rawBody' => $rawBody,
                    'signature' => $signatureHeader,
                ]);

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
