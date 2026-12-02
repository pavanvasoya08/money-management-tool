<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\DomainRuleException;
use App\Support\FieldCipher;

/**
 * Incoming webhooks (Shopify, WooCommerce). The public endpoint only verifies and queues — processing happens in
 * the background worker:
 *
 *  1. find the integration by its unguessable endpoint token (unknown → 404, logged);
 *  2. verify the platform signature over the RAW body with the stored secret, constant-time (bad → 401);
 *  3. check the source shop / site and refuse stale deliveries (platform timestamp older than the configured age);
 *  4. store the event once — the unique (integration, delivery id) key makes replays and duplicate deliveries
 *     no-ops (200, logged as duplicate);
 *  5. encrypt the payload, queue it, and answer 200 quickly.
 *
 * Every delivery is logged (outcome, topic, delivery id, remote IP); signatures and payloads are never logged.
 */
final class WebhookService
{
    public const MAX_BODY = 2_000_000;
    public const OUTCOMES = ['accepted' => 'Accepted', 'duplicate' => 'Duplicate (ignored)', 'invalid_signature' => 'Invalid signature', 'stale' => 'Too old (replay protection)',
        'unknown_endpoint' => 'Unknown endpoint', 'disabled' => 'Integration not active', 'unsupported' => 'Not supported', 'malformed' => 'Malformed', 'ping' => 'Ping'];
    public const EVENT_STATUSES = ['queued' => 'Queued', 'processing' => 'Processing', 'processed' => 'Processed', 'failed' => 'Failed', 'ignored' => 'Ignored'];
    /** Topics worth subscribing to, per adapter. */
    public const TOPICS = [
        'shopify' => ['orders/create' => 'New order', 'orders/updated' => 'Order changed', 'orders/cancelled' => 'Order cancelled', 'products/update' => 'Product changed',
            'inventory_levels/update' => 'Inventory level changed'],
        'woocommerce' => ['order.created' => 'New order', 'order.updated' => 'Order changed', 'product.updated' => 'Product changed'],
    ];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Handle one delivery. @param array<string, string> $headers lower-case names
     * @return array{0: int, 1: string} HTTP status and a short public message
     */
    public function receive(string $adapterKey, string $token, array $headers, string $body, ?string $ip): array
    {
        $now = now();
        $i = preg_match('/^[a-f0-9]{40}$/', $token) === 1
            ? $this->db->first('SELECT * FROM ecommerce_integrations WHERE webhook_token = ? AND adapter = ?', [$token, $adapterKey]) : null;
        if ($i === null) {
            $this->logDelivery(null, null, $headers, 'unknown_endpoint', 404, $ip, 'No integration uses this endpoint.');
            return [404, 'Not found'];
        }
        $adapter = AdapterRegistry::get((string) $i['adapter']);
        if (!in_array('webhooks', $adapter->capabilities(), true)) {
            $this->logDelivery($i, null, $headers, 'unsupported', 404, $ip, 'This platform has no HTTP webhooks.');
            return [404, 'Not found'];
        }
        if (strlen($body) > self::MAX_BODY) {
            $this->logDelivery($i, null, $headers, 'malformed', 413, $ip, 'Body too large.');
            return [413, 'Payload too large'];
        }
        if ($i['status'] === 'archived') {
            $this->logDelivery($i, null, $headers, 'disabled', 410, $ip, 'The integration is archived.');
            return [410, 'Gone'];
        }
        $ctx = (new IntegrationRuntime($this->db))->context($i);
        try {
            $ev = $adapter->verifyWebhook($ctx, $headers, $body);
        } catch (IntegrationException $e) {
            $outcome = $e->category === 'authentication' ? 'invalid_signature' : ($e->category === 'configuration' ? 'disabled' : 'malformed');
            $status = $outcome === 'invalid_signature' ? 401 : ($outcome === 'disabled' ? 503 : 400);
            $this->logDelivery($i, null, $headers, $outcome, $status, $ip, $e->getMessage());
            return [$status, $outcome === 'invalid_signature' ? 'Unauthorized' : 'Rejected'];
        }
        if (!empty($ev['ping'])) {
            $this->logDelivery($i, null, $headers, 'ping', 200, $ip, 'Webhook activation ping.');
            return [200, 'OK'];
        }
        if ($i['status'] !== 'active') {
            $this->logDelivery($i, null, $headers, 'disabled', 503, $ip, 'The integration is ' . $i['status'] . '; the platform will retry later.', $ev);
            return [503, 'Not active'];
        }
        $maxAge = max(1, (int) App::settings()->get('integration_webhook_max_age_hours', 48));
        if ($ev['triggered_at'] !== null && $ev['triggered_at'] < now('-' . $maxAge . ' hours')) {
            $this->logDelivery($i, null, $headers, 'stale', 400, $ip, 'Triggered at ' . $ev['triggered_at'] . ' UTC — older than ' . $maxAge . ' h.', $ev);
            return [400, 'Stale'];
        }
        if ($ev['triggered_at'] !== null && $ev['triggered_at'] > now('+15 minutes')) {
            $this->logDelivery($i, null, $headers, 'stale', 400, $ip, 'Timestamp in the future.', $ev);
            return [400, 'Stale'];
        }
        try {
            $eventId = $this->db->insert('ecommerce_webhook_events', ['integration_id' => $i['id'], 'external_event_id' => mb_substr($ev['event_id'], 0, 150), 'topic' => mb_substr($ev['topic'], 0, 80),
                'triggered_at' => $ev['triggered_at'], 'received_at' => $now, 'payload_ciphertext' => FieldCipher::encrypt($body), 'payload_hash' => hash('sha256', $body),
                'status' => in_array($ev['kind'], ['order', 'product'], true) ? 'queued' : 'ignored', 'error' => in_array($ev['kind'], ['order', 'product'], true) ? null : 'Topic not used by the ERP',
                'created_at' => $now, 'updated_at' => $now]);
        } catch (\PDOException) {
            $this->logDelivery($i, null, $headers, 'duplicate', 200, $ip, 'Already received (delivery id ' . $ev['event_id'] . ').', $ev);
            return [200, 'OK'];
        }
        $this->logDelivery($i, $eventId, $headers, 'accepted', 200, $ip, 'Queued for processing.', $ev);
        if (in_array($ev['kind'], ['order', 'product'], true)) {
            $this->queueProcessing($i);
        }
        return [200, 'OK'];
    }

    /** Make sure a processing job exists for queued events (never a duplicate job). @param array<string, mixed> $i */
    public function queueProcessing(array $i, ?array $user = null): ?int
    {
        try {
            return (new SyncJobService($this->db))->enqueue($i, 'webhook_process', 'incremental', $user === null ? 'webhook' : 'manual', [], $user);
        } catch (DomainRuleException) {
            return null; // already queued, or the integration cannot run it now — the scheduler picks the events up
        }
    }

    /** @return list<array<string, mixed>> */
    public function events(array $user, array $f = [], int $limit = 200): array
    {
        [$w, $p] = IntegrationService::scopeSql($user, 'i.seller_account_id');
        foreach (['integration' => 'e.integration_id', 'status' => 'e.status'] as $k => $col) {
            if (($f[$k] ?? '') !== '') {
                $w .= " AND {$col} = ?";
                $p[] = $f[$k];
            }
        }
        return $this->db->select("SELECT e.id, e.integration_id, e.external_event_id, e.topic, e.triggered_at, e.received_at, e.status, e.attempts, e.processed_at, e.error, e.job_id, i.name AS integration_name
            FROM ecommerce_webhook_events e JOIN ecommerce_integrations i ON i.id = e.integration_id WHERE {$w} ORDER BY e.id DESC LIMIT " . (int) $limit, $p);
    }

    /** @return list<array<string, mixed>> */
    public function deliveries(array $user, array $f = [], int $limit = 200): array
    {
        [$w, $p] = IntegrationService::scopeSql($user, 'i.seller_account_id');
        $w = '(' . $w . ' OR d.integration_id IS NULL)';
        if (($f['integration'] ?? '') !== '') {
            $w .= ' AND d.integration_id = ?';
            $p[] = (int) $f['integration'];
        }
        if (($f['outcome'] ?? '') !== '') {
            $w .= ' AND d.outcome = ?';
            $p[] = $f['outcome'];
        }
        if (!App::gate()->isSuperAdmin($user)) {
            $w .= ' AND d.integration_id IS NOT NULL'; // unknown-endpoint probes are for Super Admins
        }
        return $this->db->select("SELECT d.*, i.name AS integration_name FROM ecommerce_webhook_logs d LEFT JOIN ecommerce_integrations i ON i.id = d.integration_id
            WHERE {$w} ORDER BY d.id DESC LIMIT " . (int) $limit, $p);
    }

    /** Decrypted payload for processing (never displayed). @return array<mixed> */
    public function payload(array $event): array
    {
        return (array) json_decode(FieldCipher::decrypt((string) $event['payload_ciphertext']), true);
    }

    /** Put a failed event back in the queue. @param array<string, mixed> $event @param array<string, mixed> $user */
    public function requeue(array $event, array $user): void
    {
        if ($event['status'] !== 'failed') {
            throw new DomainRuleException('Only failed events can be queued again.');
        }
        $this->db->update('ecommerce_webhook_events', ['status' => 'queued', 'error' => null, 'updated_at' => now()], ['id' => $event['id']]);
        $i = (new IntegrationService($this->db))->find((int) $event['integration_id']);
        $this->queueProcessing($i, $user);
        App::activity()->log('integrations.webhook_requeued', 'Queued webhook event #' . $event['id'] . ' again', 'integration', (int) $event['integration_id'], module: IntegrationService::MODULE);
    }

    /** @param array<string, mixed>|null $i @param array<string, string> $headers @param array<string, mixed>|null $ev */
    private function logDelivery(?array $i, ?int $eventId, array $headers, string $outcome, int $status, ?string $ip, string $message, ?array $ev = null): void
    {
        $keep = [];
        foreach ($headers as $k => $v) {
            if (preg_match('/^(x-shopify-(topic|shop-domain|webhook-id|event-id|triggered-at|api-version)|x-wc-webhook-(topic|resource|event|id|delivery-id|source)|user-agent|content-type)$/', $k)) {
                $keep[$k] = mb_substr($v, 0, 200);
            }
        }
        $this->db->insert('ecommerce_webhook_logs', ['integration_id' => $i['id'] ?? null, 'webhook_event_id' => $eventId, 'topic' => $ev['topic'] ?? ($keep['x-shopify-topic'] ?? $keep['x-wc-webhook-topic'] ?? null),
            'external_event_id' => $ev['event_id'] ?? ($keep['x-shopify-webhook-id'] ?? $keep['x-wc-webhook-delivery-id'] ?? null), 'outcome' => $outcome, 'http_status' => $status,
            'remote_ip' => $ip !== null ? mb_substr($ip, 0, 45) : null, 'message' => mb_substr(Masker::text($message), 0, 255), 'headers' => json_encode($keep), 'received_at' => now()]);
        if ($i !== null) {
            (new IntegrationLogger($this->db, $i))->log('webhook', in_array($outcome, ['accepted', 'duplicate', 'ping'], true) ? 'info' : 'warning',
                'Webhook ' . ($ev['topic'] ?? '') . ': ' . self::OUTCOMES[$outcome] . ' — ' . $message, [], isset($ev['event_id']) ? 'webhook:' . $ev['event_id'] : null);
        }
    }
}
