<?php

declare(strict_types=1);

namespace App\Services\Integrations\Http;

use App\Services\Integrations\IntegrationException;

/** An API response. Header names are stored lower-case. */
final class HttpResponse
{
    /** @var array<string, string> */
    public readonly array $headers;

    /** @param array<string, string> $headers */
    public function __construct(public readonly int $status, array $headers, public readonly string $body, public readonly int $durationMs = 0)
    {
        $h = [];
        foreach ($headers as $k => $v) {
            $h[strtolower((string) $k)] = (string) $v;
        }
        $this->headers = $h;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function ok(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /**
     * The body as a JSON object/array. A response that is not valid JSON is a validation failure of the API
     * contract — never treated as success.
     * @return array<mixed>
     */
    public function json(): array
    {
        if (trim($this->body) === '') {
            return [];
        }
        try {
            $data = json_decode($this->body, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            throw new IntegrationException('The marketplace returned a response that is not valid JSON.', 'data', false, 'invalid_json', $this->status);
        }
        if (!is_array($data)) {
            throw new IntegrationException('The marketplace returned an unexpected response.', 'data', false, 'unexpected_json', $this->status);
        }
        return $data;
    }
}
