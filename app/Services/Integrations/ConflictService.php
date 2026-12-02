<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\DomainRuleException;
use App\Exceptions\ValidationException;
use App\Support\Qty;

/**
 * The conflict queue: differences the ERP will not settle silently.
 *
 * - inventory_quantity: the marketplace quantity changed since the ERP last set it (someone edited it on the
 *   marketplace, or another tool did). With the "manual review" policy nothing is pushed until a person decides.
 * - sku: the marketplace SKU of a mapped listing changed.
 *
 * One open conflict per listing and field (open_key). Every decision is logged with its note.
 */
final class ConflictService
{
    public const STATUSES = ['open' => 'Open', 'resolved_erp' => 'Resolved — ERP value', 'resolved_marketplace' => 'Resolved — marketplace value', 'dismissed' => 'Dismissed'];
    public const FIELDS = ['inventory_quantity' => 'Inventory quantity', 'sku' => 'Marketplace SKU'];

    public function __construct(private readonly Database $db)
    {
    }

    /** @param array<string, mixed> $i */
    public function open(array $i, int $listingId, ?int $mappingId, string $field, string $erp, string $marketplace): int
    {
        $key = $listingId . ':' . $field;
        $existing = $this->db->first('SELECT id FROM ecommerce_sync_conflicts WHERE open_key = ?', [$key]);
        if ($existing !== null) {
            $this->db->update('ecommerce_sync_conflicts', ['erp_value' => mb_substr($erp, 0, 255), 'marketplace_value' => mb_substr($marketplace, 0, 255), 'updated_at' => now()], ['id' => $existing['id']]);
            return (int) $existing['id'];
        }
        $id = $this->db->insert('ecommerce_sync_conflicts', ['integration_id' => $i['id'], 'listing_id' => $listingId, 'mapping_id' => $mappingId, 'field' => $field,
            'erp_value' => mb_substr($erp, 0, 255), 'marketplace_value' => mb_substr($marketplace, 0, 255), 'status' => 'open', 'open_key' => $key, 'created_at' => now(), 'updated_at' => now()]);
        (new IntegrationLogger($this->db, $i))->log('inventory', 'warning', 'Conflict on ' . (self::FIELDS[$field] ?? $field) . ': ERP ' . $erp . ' / marketplace ' . $marketplace . ' — waiting for review.', [], 'listing:' . $listingId, 'conflict');
        return $id;
    }

    public function hasOpen(int $listingId, string $field): bool
    {
        return (bool) $this->db->scalar('SELECT 1 FROM ecommerce_sync_conflicts WHERE open_key = ?', [$listingId . ':' . $field]);
    }

    public function find(int $id): ?array
    {
        return $this->db->first('SELECT c.*, i.name AS integration_name, i.seller_account_id, l.sku, l.title AS listing_title FROM ecommerce_sync_conflicts c
            JOIN ecommerce_integrations i ON i.id = c.integration_id JOIN ecommerce_marketplace_listings l ON l.id = c.listing_id WHERE c.id = ?', [$id]);
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $f @return list<array<string, mixed>> */
    public function list(array $user, array $f = [], int $limit = 300): array
    {
        [$w, $p] = IntegrationService::scopeSql($user, 'i.seller_account_id');
        foreach (['integration' => 'c.integration_id', 'status' => 'c.status', 'field' => 'c.field'] as $k => $col) {
            if (($f[$k] ?? '') !== '') {
                $w .= " AND {$col} = ?";
                $p[] = $f[$k];
            }
        }
        return $this->db->select("SELECT c.*, i.name AS integration_name, l.sku, l.title AS listing_title, p.name AS product_name, u.name AS resolved_by_name
            FROM ecommerce_sync_conflicts c JOIN ecommerce_integrations i ON i.id = c.integration_id JOIN ecommerce_marketplace_listings l ON l.id = c.listing_id
            LEFT JOIN ecommerce_product_mappings m ON m.id = c.mapping_id LEFT JOIN products p ON p.id = m.product_id LEFT JOIN users u ON u.id = c.resolved_by
            WHERE {$w} ORDER BY c.status <> 'open', c.id DESC LIMIT " . (int) $limit, $p);
    }

    /**
     * Decide a conflict.
     *  - inventory: "erp" queues a push of the ERP quantity for this listing (overriding the marketplace value, logged);
     *    "marketplace" keeps the marketplace quantity and switches inventory sync off for this mapping.
     *  - sku: "erp" keeps the mapping and accepts the new SKU on it; "marketplace" ends the mapping (map it again).
     * @param array<string, mixed> $c @param array<string, mixed> $user @return int|null queued job id
     */
    public function resolve(array $c, string $decision, string $note, array $user): ?int
    {
        if ($c['status'] !== 'open') {
            throw new DomainRuleException('This conflict is already closed.');
        }
        if (!in_array($decision, ['erp', 'marketplace', 'dismiss'], true)) {
            throw ValidationException::withMessage('decision', 'Choose how to resolve the conflict.');
        }
        if (trim($note) === '') {
            throw ValidationException::withMessage('note', 'A resolution note is required.');
        }
        $i = (new IntegrationService($this->db))->find((int) $c['integration_id']) ?? throw new DomainRuleException('Integration not found.');
        $maps = new ProductMappingService($this->db);
        $m = $c['mapping_id'] !== null ? $maps->find((int) $c['mapping_id']) : null;
        $jobId = null;
        if ($c['field'] === 'inventory_quantity' && $m !== null) {
            if ($decision === 'erp') {
                $jobId = (new SyncJobService($this->db))->enqueue($i, 'inventory_push', 'selective', 'manual', ['mapping_ids' => [(string) $m['id']], 'override_conflict' => true], $user);
                $this->close($c, 'resolved_erp', $note, $user);
            } elseif ($decision === 'marketplace') {
                $maps->setInventoryOptions($m, false, $m['safety_stock_override'] !== null ? Qty::fromDb($m['safety_stock_override']) : null,
                    $m['max_qty_override'] !== null ? Qty::fromDb($m['max_qty_override']) : null, $user);
                $this->close($c, 'resolved_marketplace', $note, $user);
            }
        } elseif ($c['field'] === 'sku' && $m !== null) {
            if ($decision === 'erp') {
                $this->db->update('ecommerce_product_mappings', ['sku' => $c['marketplace_value'] !== '' ? $c['marketplace_value'] : null, 'updated_at' => now(), 'updated_by' => $user['id']], ['id' => $m['id']]);
                $this->close($c, 'resolved_erp', $note, $user);
            } elseif ($decision === 'marketplace') {
                $maps->end($m, 'Marketplace SKU changed: ' . $note, $user);
                $this->close($c, 'resolved_marketplace', $note, $user);
            }
        }
        if ($decision === 'dismiss' || ($m === null && $decision !== 'dismiss')) {
            $this->close($c, 'dismissed', $note, $user);
        }
        App::activity()->log('integrations.conflict_resolved', 'Resolved conflict #' . $c['id'] . ' (' . $decision . ')', 'integration', (int) $c['integration_id'], module: IntegrationService::MODULE,
            newValues: ['decision' => $decision, 'note' => $note]);
        return $jobId;
    }

    /** @param array<string, mixed> $c @param array<string, mixed> $user */
    private function close(array $c, string $status, string $note, array $user): void
    {
        $this->db->update('ecommerce_sync_conflicts', ['status' => $status, 'open_key' => null, 'resolution_note' => mb_substr(trim($note), 0, 255), 'resolved_by' => $user['id'],
            'resolved_at' => now(), 'updated_at' => now()], ['id' => $c['id']]);
    }
}
