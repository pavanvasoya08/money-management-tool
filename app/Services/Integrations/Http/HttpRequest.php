<?php

declare(strict_types=1);

namespace App\Services\Integrations\Http;

/** One outgoing API request. Headers are kept with their original names; lookups are case-insensitive. */
final class HttpRequest
{
    /** @param array<string, string> $headers @param array<string, scalar|list<scalar>> $query */
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        public readonly array $headers = [],
        public readonly ?string $body = null,
        public readonly array $query = [],
    ) {
    }

    /** The URL with the query string appended (RFC 3986 encoding, repeated keys for lists joined by commas). */
    public function fullUrl(): string
    {
        if ($this->query === []) {
            return $this->url;
        }
        $parts = [];
        foreach ($this->query as $k => $v) {
            $parts[] = rawurlencode((string) $k) . '=' . rawurlencode(is_array($v) ? implode(',', array_map('strval', $v)) : (string) $v);
        }
        return $this->url . (str_contains($this->url, '?') ? '&' : '?') . implode('&', $parts);
    }

    public function withHeader(string $name, string $value): self
    {
        $headers = $this->headers;
        foreach (array_keys($headers) as $k) {
            if (strcasecmp($k, $name) === 0) {
                unset($headers[$k]);
            }
        }
        $headers[$name] = $value;
        return new self($this->method, $this->url, $headers, $this->body, $this->query);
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
