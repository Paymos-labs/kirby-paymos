<?php

declare(strict_types=1);

namespace Kirby\Http;

/**
 * Minimal Kirby\Http\Response test double matching Kirby 4 & 5 signatures.
 */
class Response
{
    private string $body;
    private string $type;
    private int $code;
    /** @var array<string, string> */
    private array $headers;
    private string $charset;

    /**
     * @param array<string, mixed>|string $body
     * @param array<string, string>|null $headers
     */
    public function __construct(
        array|string $body = '',
        ?string $type = null,
        ?int $code = null,
        ?array $headers = null,
        ?string $charset = null
    ) {
        if (is_array($body)) {
            $this->body = (string) ($body['body'] ?? '');
            $this->type = (string) ($body['type'] ?? 'text/html');
            $this->code = (int) ($body['code'] ?? 200);
            $this->headers = is_array($body['headers'] ?? null) ? $body['headers'] : [];
            $this->charset = (string) ($body['charset'] ?? 'UTF-8');
            return;
        }

        $this->body = $body;
        $this->type = $type ?? 'text/html';
        $this->code = $code ?? 200;
        $this->headers = $headers ?? [];
        $this->charset = $charset ?? 'UTF-8';
    }

    /**
     * @param array<string, mixed>|string $body
     * @param array<string, string> $headers
     */
    public static function json(
        array|string $body = '',
        ?int $code = null,
        bool $pretty = false,
        array $headers = []
    ): static {
        $flags = $pretty ? JSON_PRETTY_PRINT : 0;
        $encoded = is_array($body) ? json_encode($body, $flags | JSON_THROW_ON_ERROR) : $body;

        return new static($encoded, 'application/json', $code ?? 200, $headers, 'UTF-8');
    }

    public function body(): string
    {
        return $this->body;
    }

    public function type(): string
    {
        return $this->type;
    }

    public function code(): int
    {
        return $this->code;
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        return $this->headers;
    }

    public function charset(): string
    {
        return $this->charset;
    }
}
