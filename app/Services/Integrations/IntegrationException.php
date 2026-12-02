<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use RuntimeException;

/**
 * A normalized integration failure. Every adapter and the HTTP client turn platform errors into one of the
 * categories below, so retries, the error queue and the UI treat Shopify, WooCommerce and Amazon alike.
 * Messages never contain tokens, secrets or buyer data.
 */
final class IntegrationException extends RuntimeException
{
    public const CATEGORIES = [
        'authentication' => 'Authentication failed', 'authorization' => 'Not authorized (scope / permission)', 'rate_limit' => 'Rate limited',
        'network' => 'Network error', 'timeout' => 'Timed out', 'validation' => 'Rejected by the marketplace (validation)', 'not_found' => 'Not found',
        'conflict' => 'Conflict (changed elsewhere)', 'server' => 'Marketplace server error', 'configuration' => 'Configuration incomplete',
        'data' => 'Unexpected data', 'unsupported' => 'Not supported',
    ];
    /** Categories that may succeed if tried again later. Validation, configuration and data errors are permanent. */
    public const RETRYABLE = ['rate_limit', 'network', 'timeout', 'server'];

    public function __construct(
        string $message,
        public readonly string $category = 'server',
        public readonly bool $retryable = false,
        public readonly ?string $errorCode = null,
        public readonly ?int $httpStatus = null,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }

    public static function configuration(string $message): self
    {
        return new self($message, 'configuration', false, 'configuration');
    }

    public static function unsupported(string $message): self
    {
        return new self($message, 'unsupported', false, 'unsupported');
    }

    /** Map an HTTP status to a category (adapters refine with the platform's error codes). */
    public static function fromStatus(int $status, string $message, ?string $code = null, ?int $retryAfter = null): self
    {
        $category = match (true) {
            $status === 401 => 'authentication',
            $status === 403 => 'authorization',
            $status === 404 => 'not_found',
            $status === 409 || $status === 412 => 'conflict',
            $status === 429 => 'rate_limit',
            $status === 408 => 'timeout',
            $status >= 500 => 'server',
            default => 'validation',
        };
        return new self($message, $category, in_array($category, self::RETRYABLE, true), $code ?? 'http_' . $status, $status, $retryAfter);
    }
}
