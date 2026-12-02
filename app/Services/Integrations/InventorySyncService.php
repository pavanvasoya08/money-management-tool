<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Core\Database;
use App\Services\Inventory\StockQueryService;
use App\Support\BusinessDate;
use App\Support\Qty;

/**
 * Inventory sync: the ERP tells the marketplace how much it may sell — never the physical stock.
 *
 *   offered = Σ over the seller account's mapped warehouses of max(0, sellable − expired − on hold − reserved)
 *             − safety stock, capped by the marketplace stock limit, and never below 0.
 *
 * Stock is read from the Phase 7 ledger (StockQueryService::availableFor) and is never written: no stock movement,
 * no second ledger. Each push is recorded once (idempotency key per job and mapping) with the figures used.
 *
 * Before pushing, the current marketplace quantity is compared with what the ERP last set. A difference means
 * someone changed it on the marketplace; depending on the integration's conflict policy it goes to the conflict
 * queue (manual review, default), is overwritten with a logged warning (ERP wins), or is left alone (marketplace
 * wins). Quantities are never overwritten silently.
 */
final class InventorySyncService
{
    public function __construct(private readonly Database $db)
    {
    }

    /** Warehouses mapped to the seller account today (Phase 8B). @return list<int> */
    public function warehouses(int $accountId): array
    {
        $today = BusinessDate::today();
        return array_map('intval', array_column($this->db->select("SELECT DISTINCT warehouse_id FROM ecommerce_seller_account_warehouse_mappings WHERE seller_account_id = ? AND status = 'active'
            AND effective_from <= ? AND (effective_to IS NULL OR effective_to >= ?)", [$accountId, $today, $today]), 'warehouse_id'));
    }

    /**
     * What the marketplace may be offered for one mapping.
     * @param array<string, mixed> $i @param array<string, mixed> $m mapping
     * @return array{warehouses: list<int>, available: int, reserved: int, safety: int, limit: ?int, computed: int, detail: array<string, int>}
     */
    public function compute(array $i, array $m): array
    {
        $wh = $this->warehouses((int) $i['seller_account_id']);
        $a = (new StockQueryService($this->db))->availableFor((int) $m['product_id'], $m['variant_id'] !== null ? (int) $m['variant_id'] : null, $wh);
        $free = 0;
        foreach ($a['warehouses'] as $q) {
            $free += max(0, $q); // a warehouse short of stock never borrows from another one's free stock
        }
        $safety = $m['safety_stock_override'] !== null ? Qty::fromDb($m['safety_stock_override']) : Qty::fromDb($i['safety_stock']);
        $limit = $m['max_qty_override'] !== null ? Qty::fromDb($m['max_qty_override']) : ($i['max_qty_limit'] !== null ? Qty::fromDb($i['max_qty_limit']) : null);
        $computed = max(0, $free - $safety);
        if ($limit !== null) {
            $computed = min($computed, $limit);
        }
        $computed -= $computed % Qty::SCALE; // marketplaces sell whole units: round down, never up
        return ['warehouses' => $wh, 'available' => $free, 'reserved' => $a['reserved'], 'safety' => $safety, 'limit' => $limit, 'computed' => $computed,
            'detail' => ['sellable' => $a['sellable'], 'expired' => $a['expired'], 'on_hold' => $a['on_hold'], 'reserved' => $a['reserved']]];
    }

    /** Approved mappings that take part in inventory sync. @param array<string, mixed> $i @param list<string>|null $only mapping ids @return list<array<string, mixed>> */
    public function mappings(array $i, ?array $only = null): array
    {
        $sql = "SELECT m.*, l.listing_key, l.sku AS listing_sku, l.inventory_item_id, l.external_product_id, l.external_variant_id, l.manages_stock, l.attributes, l.marketplace_qty, l.removed_at
            FROM ecommerce_product_mappings m JOIN ecommerce_marketplace_listings l ON l.id = m.listing_id WHERE m.integration_id = ? AND m.status = 'approved' AND m.inventory_sync = 1";
        $p = [$i['id']];
        if ($only !== null) {
            $ids = array_map('intval', $only);
            if ($ids === []) {
                return [];
            }
            $sql .= ' AND m.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $p = array_merge($p, $ids);
        }
        return $this->db->select($sql . ' ORDER BY m.id', $p);
    }

    /**
     * Push one mapping. Returns the record status (pushed, unchanged, skipped, conflict); throws on API failure
     * (the record is marked failed first).
     * @param array<string, mixed> $i @param array<string, mixed> $m
     */
    public function push(array $i, IntegrationContext $ctx, array $m, int $jobId, bool $overrideConflict): string
    {
        $key = 'inv-' . $jobId . '-' . $m['id'];
        $prev = $this->db->first('SELECT * FROM ecommerce_inventory_sync_records WHERE idempotency_key = ?', [$key]);
        if ($prev !== null && in_array($prev['status'], ['pushed', 'unchanged', 'skipped', 'conflict'], true)) {
            return (string) $prev['status']; // already done in an earlier attempt of this job — never push twice
        }
        $listing = ['sku' => $m['listing_sku'], 'listing_key' => $m['listing_key'], 'inventory_item_id' => $m['inventory_item_id'], 'external_product_id' => $m['external_product_id'],
            'external_variant_id' => $m['external_variant_id'], 'attributes' => $m['attributes']];
        $c = $this->compute($i, $m);
        $row = ['integration_id' => $i['id'], 'mapping_id' => $m['id'], 'job_id' => $jobId, 'warehouse_ids' => implode(',', $c['warehouses']), 'erp_available' => Qty::toDb($c['available']),
            'reserved_qty' => Qty::toDb($c['reserved']), 'safety_stock' => Qty::toDb($c['safety']), 'max_limit' => $c['limit'] === null ? null : Qty::toDb($c['limit']),
            'computed_qty' => Qty::toDb($c['computed']), 'status' => 'pending', 'idempotency_key' => $key, 'created_at' => now()];
        $recordId = $prev !== null ? (int) $prev['id'] : $this->db->insert('ecommerce_inventory_sync_records', $row);
        if ($prev !== null) {
            $this->db->update('ecommerce_inventory_sync_records', array_diff_key($row, ['idempotency_key' => 1, 'created_at' => 1]), ['id' => $recordId]);
        }
        $finish = function (string $status, string $message, ?int $before = null, ?int $pushed = null) use ($recordId): string {
            $this->db->update('ecommerce_inventory_sync_records', ['status' => $status, 'message' => mb_substr($message, 0, 500),
                'marketplace_qty_before' => $before === null ? null : Qty::toDb($before), 'pushed_qty' => $pushed === null ? null : Qty::toDb($pushed)], ['id' => $recordId]);
            return $status;
        };
        if ($m['removed_at'] !== null) {
            return $finish('skipped', 'The listing no longer exists on the marketplace.');
        }
        if (!(int) $m['manages_stock']) {
            return $finish('skipped', 'The marketplace does not track stock for this listing (stock management is off there).');
        }
        if ($c['warehouses'] === []) {
            return $finish('skipped', 'The seller account has no warehouse mapped (Phase 8B) — nothing is offered.');
        }
        $conflicts = new ConflictService($this->db);
        if (!$overrideConflict && $conflicts->hasOpen((int) $m['listing_id'], 'inventory_quantity')) {
            return $finish('conflict', 'An open conflict waits for review; nothing was pushed.');
        }
        $adapter = AdapterRegistry::get((string) $i['adapter']);
        try {
            $current = $adapter->currentQuantity($ctx, $listing);
        } catch (IntegrationException $e) {
            $finish('failed', $e->getMessage());
            throw $e;
        }
        $last = $this->db->scalar("SELECT pushed_qty FROM ecommerce_inventory_sync_records WHERE mapping_id = ? AND status IN ('pushed', 'unchanged') AND pushed_qty IS NOT NULL AND id <> ? ORDER BY id DESC LIMIT 1",
            [$m['id'], $recordId]);
        $lastQ = $last !== null && $last !== false ? Qty::fromDb($last) : null;
        if ($current !== null) {
            $this->db->update('ecommerce_marketplace_listings', ['marketplace_qty' => Qty::toDb($current), 'updated_at' => now()], ['id' => $m['listing_id']]);
        }
        if (!$overrideConflict && $lastQ !== null && $current !== null && $current !== $lastQ) {
            $policy = (string) $i['conflict_policy'];
            if ($policy === 'manual_review') {
                $conflicts->open($i, (int) $m['listing_id'], (int) $m['id'], 'inventory_quantity', Qty::format($c['computed']) . ' (ERP last set ' . Qty::format($lastQ) . ')', Qty::format($current));
                return $finish('conflict', 'The marketplace quantity changed from ' . Qty::format($lastQ) . ' to ' . Qty::format($current) . ' outside the ERP — sent to the conflict queue.', $current);
            }
            if ($policy === 'marketplace') {
                $ctx->log->log('inventory', 'warning', 'Marketplace quantity ' . Qty::format($current) . ' kept for ' . $m['listing_sku'] . ' (policy: marketplace wins).', [], 'mapping:' . $m['id']);
                return $finish('skipped', 'Marketplace changed the quantity to ' . Qty::format($current) . '; kept (policy: marketplace wins).', $current);
            }
            $ctx->log->log('inventory', 'warning', 'Overwriting marketplace quantity ' . Qty::format($current) . ' with ERP quantity ' . Qty::format($c['computed']) . ' for ' . $m['listing_sku'] . ' (policy: ERP wins).', [], 'mapping:' . $m['id']);
        }
        if ($current !== null && $current === $c['computed']) {
            return $finish('unchanged', 'Marketplace already shows ' . Qty::format($current) . '.', $current, $current);
        }
        try {
            $r = $adapter->pushInventory($ctx, $listing, $c['computed'], $current, $key);
        } catch (IntegrationException $e) {
            if ($e->category === 'conflict') {
                $conflicts->open($i, (int) $m['listing_id'], (int) $m['id'], 'inventory_quantity', Qty::format($c['computed']), 'changed while syncing');
                return $finish('conflict', $e->getMessage(), $current);
            }
            $finish('failed', $e->getMessage(), $current);
            throw $e;
        }
        $this->db->update('ecommerce_marketplace_listings', ['marketplace_qty' => Qty::toDb($r['pushed_qty']), 'updated_at' => now()], ['id' => $m['listing_id']]);
        $ctx->log->log('inventory', 'info', $m['listing_sku'] . ': ' . $r['message'] . ' (available ' . Qty::format($c['available']) . ', safety ' . Qty::format($c['safety'])
            . ($c['limit'] !== null ? ', limit ' . Qty::format($c['limit']) : '') . ').', [], 'mapping:' . $m['id']);
        return $finish('pushed', $r['message'], $current, $r['pushed_qty']);
    }

    /**
     * When a product import reports a quantity that differs from what the ERP last set, open a conflict (never
     * overwrite). Only for approved mappings with inventory sync on and the manual-review policy.
     * @param array<string, mixed> $i
     */
    public function checkImported(array $i, int $listingId, ?int $marketplaceQty): void
    {
        if ($marketplaceQty === null || $i['conflict_policy'] !== 'manual_review' || !(int) $i['inventory_sync_enabled']) {
            return;
        }
        $m = $this->db->first("SELECT * FROM ecommerce_product_mappings WHERE listing_id = ? AND status = 'approved' AND inventory_sync = 1", [$listingId]);
        if ($m === null) {
            return;
        }
        $last = $this->db->scalar("SELECT pushed_qty FROM ecommerce_inventory_sync_records WHERE mapping_id = ? AND status IN ('pushed', 'unchanged') AND pushed_qty IS NOT NULL ORDER BY id DESC LIMIT 1", [$m['id']]);
        if ($last === null || $last === false || Qty::fromDb($last) === $marketplaceQty) {
            return;
        }
        (new ConflictService($this->db))->open($i, $listingId, (int) $m['id'], 'inventory_quantity', 'ERP last set ' . Qty::format(Qty::fromDb($last)), Qty::format($marketplaceQty));
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $f @return list<array<string, mixed>> */
    public function records(array $user, array $f = [], int $limit = 300): array
    {
        [$w, $p] = IntegrationService::scopeSql($user, 'i.seller_account_id');
        foreach (['integration' => 'r.integration_id', 'status' => 'r.status', 'mapping' => 'r.mapping_id', 'job' => 'r.job_id'] as $k => $col) {
            if (($f[$k] ?? '') !== '') {
                $w .= " AND {$col} = ?";
                $p[] = $f[$k];
            }
        }
        return $this->db->select("SELECT r.*, i.name AS integration_name, l.sku, l.title AS listing_title, p.name AS product_name, v.name AS variant_name
            FROM ecommerce_inventory_sync_records r JOIN ecommerce_integrations i ON i.id = r.integration_id JOIN ecommerce_product_mappings m ON m.id = r.mapping_id
            JOIN ecommerce_marketplace_listings l ON l.id = m.listing_id JOIN products p ON p.id = m.product_id LEFT JOIN product_variants v ON v.id = m.variant_id
            WHERE {$w} ORDER BY r.id DESC LIMIT " . (int) $limit, $p);
    }
}
