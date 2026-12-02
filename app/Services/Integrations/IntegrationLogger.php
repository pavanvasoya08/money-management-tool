<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Core\Database;

/**
 * Writes ecommerce_sync_logs rows. Every message and context passes through the Masker, so tokens, secrets,
 * signatures and buyer contact data never reach the log. Logging never breaks a sync: failures are swallowed.
 */
final class IntegrationLogger
{
    public const TYPES = [
        'auth' => 'Authentication', 'product' => 'Product sync', 'inventory' => 'Inventory sync', 'order' => 'Order sync', 'webhook' => 'Webhook',
        'request' => 'API request', 'rate_limit' => 'Rate limit', 'error' => 'Error', 'retry' => 'Retry', 'system' => 'System',
    ];

    private ?int $jobId = null;

    /** @param array<string, mixed>|null $integration */
    public function __construct(private readonly Database $db, private readonly ?array $integration = null, private readonly ?int $userId = null)
    {
    }

    public function forJob(?int $jobId): self
    {
        $c = clone $this;
        $c->jobId = $jobId;
        return $c;
    }

    public function jobId(): ?int
    {
        return $this->jobId;
    }

    /** @param array<string, mixed> $context */
    public function log(string $type, string $level, string $message, array $context = [], ?string $externalRef = null, ?string $category = null): void
    {
        $this->write([
            'log_type' => isset(self::TYPES[$type]) ? $type : 'system', 'level' => in_array($level, ['info', 'warning', 'error'], true) ? $level : 'info',
            'message' => mb_substr(Masker::text($message), 0, 500), 'external_ref' => $externalRef !== null ? mb_substr($externalRef, 0, 150) : null,
            'error_category' => $category, 'context' => $context === [] ? null : (string) json_encode(Masker::data($context), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
        ]);
    }

    /** @param array<string, mixed> $context */
    public function request(string $method, string $url, ?int $status, int $ms, string $level, string $message, array $context = [], ?string $category = null): void
    {
        $this->write([
            'log_type' => 'request', 'level' => $level, 'message' => mb_substr(Masker::text($message), 0, 500), 'http_method' => strtoupper($method),
            'endpoint' => Masker::endpoint($url), 'http_status' => $status, 'duration_ms' => $ms, 'error_category' => $category,
            'context' => $context === [] ? null : (string) json_encode(Masker::data($context), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
        ]);
    }

    /** @param array<string, mixed> $row */
    private function write(array $row): void
    {
        try {
            $this->db->insert('ecommerce_sync_logs', $row + [
                'integration_id' => $this->integration['id'] ?? null, 'seller_account_id' => $this->integration['seller_account_id'] ?? null,
                'job_id' => $this->jobId, 'created_by' => $this->userId, 'created_at' => now(),
            ]);
        } catch (\Throwable) {
            // Never let logging break a sync.
        }
    }
}
