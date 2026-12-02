<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\DomainRuleException;
use App\Exceptions\ValidationException;

/**
 * Marketplace listings and their mapping to Phase 6 products / variants.
 *
 * - Listings are stored once per integration and external identity (listing_key); importing again updates them.
 *   Imported titles, statuses and attributes live on the listing row only — ERP product master data is never
 *   changed by a sync.
 * - Suggestions are made ONLY on an exact SKU match (case-insensitive, trimmed) with exactly one active product or
 *   variant; never on name similarity. A suggestion is not a mapping until someone with approval rights approves it.
 * - Duplicate prevention: one open mapping per listing (listing_lock) and one approved listing per ERP product /
 *   variant per integration (product_lock). Every change is kept in the mapping history.
 */
final class ProductMappingService
{
    public const STATUSES = ['suggested' => 'Suggested (SKU match)', 'pending_approval' => 'Pending approval', 'approved' => 'Approved', 'rejected' => 'Rejected', 'ended' => 'Ended'];
    public const OPEN = ['suggested', 'pending_approval', 'approved'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Insert or update one imported listing. Returns [listing id, created?, changed fields].
     * @param array<string, mixed> $i @param array<string, mixed> $l normalized listing @param array<string, string> $rules
     * @return array{0: int, 1: bool, 2: list<string>}
     */
    public function upsertListing(array $i, array $l, array $rules): array
    {
        $key = mb_substr((string) $l['listing_key'], 0, 191);
        if ($key === '') {
            throw new IntegrationException('A listing without an id was returned.', 'data', false, 'listing_without_key');
        }
        $row = [
            'external_product_id' => self::cut($l['external_product_id'] ?? null, 150), 'external_variant_id' => self::cut($l['external_variant_id'] ?? null, 150),
            'external_listing_id' => self::cut($l['external_listing_id'] ?? null, 150), 'catalog_id' => self::cut($l['catalog_id'] ?? null, 60),
            'inventory_item_id' => self::cut($l['inventory_item_id'] ?? null, 150), 'currency' => isset($l['currency']) && $l['currency'] !== '' ? strtoupper(substr((string) $l['currency'], 0, 3)) : null,
            'price' => $l['price'] !== null ? \App\Support\Money::toDb((int) $l['price']) : null,
            'marketplace_qty' => $l['marketplace_qty'] !== null ? \App\Support\Qty::toDb((int) $l['marketplace_qty']) : null, 'manages_stock' => !empty($l['manages_stock']) ? 1 : 0,
            'last_seen_at' => now(), 'removed_at' => null, 'updated_at' => now(),
        ];
        // Field rules: imported fields are stored on the listing (marketplace data) unless the rule says "do not sync".
        foreach (['title' => 'title', 'listing_status' => 'listing_status', 'sku' => 'sku'] as $field => $col) {
            if (($rules[$field] ?? 'import_only') !== 'disabled') {
                $row[$col] = self::cut($l[$col] ?? null, $col === 'title' ? 255 : ($col === 'sku' ? 100 : 40));
            }
        }
        if (($rules['attributes'] ?? 'import_only') !== 'disabled') {
            $row['attributes'] = json_encode($l['attributes'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $existing = $this->db->first('SELECT * FROM ecommerce_marketplace_listings WHERE integration_id = ? AND listing_key = ?', [$i['id'], $key]);
        if ($existing === null) {
            $id = $this->db->insert('ecommerce_marketplace_listings', $row + ['integration_id' => $i['id'], 'listing_key' => $key, 'created_at' => now()]);
            return [$id, true, []];
        }
        $changed = [];
        foreach (['sku', 'title', 'listing_status'] as $c) {
            if (array_key_exists($c, $row) && (string) ($existing[$c] ?? '') !== (string) ($row[$c] ?? '')) {
                $changed[] = $c;
            }
        }
        $this->db->update('ecommerce_marketplace_listings', $row, ['id' => $existing['id']]);
        if (in_array('sku', $changed, true)) {
            // The marketplace SKU changed under an open mapping: flag it for review instead of silently keeping it.
            foreach ($this->db->select("SELECT * FROM ecommerce_product_mappings WHERE listing_id = ? AND status IN ('suggested', 'pending_approval', 'approved')", [$existing['id']]) as $m) {
                (new ConflictService($this->db))->open($i, (int) $existing['id'], (int) $m['id'], 'sku', (string) ($m['sku'] ?? ''), (string) ($row['sku'] ?? ''));
            }
        }
        return [(int) $existing['id'], false, $changed];
    }

    /**
     * Suggest a mapping when the listing SKU matches exactly one active ERP product or variant SKU.
     * @param array<string, mixed> $i @return string|null what happened ("suggested", "ambiguous", "none")
     */
    public function suggest(array $i, int $listingId): ?string
    {
        $l = $this->db->first('SELECT * FROM ecommerce_marketplace_listings WHERE id = ?', [$listingId]);
        if ($l === null || ($l['sku'] ?? '') === '' || $this->db->scalar("SELECT 1 FROM ecommerce_product_mappings WHERE listing_id = ? AND status IN ('suggested', 'pending_approval', 'approved', 'rejected')", [$listingId])) {
            return null;
        }
        $sku = mb_strtolower(trim((string) $l['sku']));
        $matches = $this->db->select("SELECT v.product_id, v.id AS variant_id FROM product_variants v JOIN products p ON p.id = v.product_id
                WHERE LOWER(TRIM(v.sku)) = ? AND v.status = 'active' AND p.status = 'active'
            UNION ALL SELECT p.id AS product_id, NULL AS variant_id FROM products p WHERE LOWER(TRIM(p.sku)) = ? AND p.status = 'active'
                AND NOT EXISTS (SELECT 1 FROM product_variants v2 WHERE v2.product_id = p.id AND v2.status = 'active')", [$sku, $sku]);
        if (count($matches) !== 1) {
            return $matches === [] ? 'none' : 'ambiguous';
        }
        $m = $matches[0];
        if ($this->db->scalar("SELECT 1 FROM ecommerce_product_mappings WHERE product_lock = ?", [$this->productLock($i, (int) $m['product_id'], $m['variant_id'] !== null ? (int) $m['variant_id'] : null)])) {
            return 'ambiguous'; // that product is already mapped to another listing of this integration
        }
        try {
            $id = $this->db->insert('ecommerce_product_mappings', ['integration_id' => $i['id'], 'listing_id' => $listingId, 'product_id' => (int) $m['product_id'],
                'variant_id' => $m['variant_id'] !== null ? (int) $m['variant_id'] : null, 'sku' => $l['sku'], 'source' => 'sku_suggestion', 'status' => 'suggested',
                'listing_lock' => (string) $listingId, 'inventory_sync' => 1, 'created_at' => now(), 'updated_at' => now()]);
        } catch (\PDOException) {
            return null;
        }
        $this->history($id, 'suggested', null, 'suggested', 'Exact SKU match "' . $l['sku'] . '"', null);
        return 'suggested';
    }

    /**
     * Map a listing by hand (pending approval), or approve directly when the user may approve mappings.
     * @param array<string, mixed> $i @param array<string, mixed> $user
     */
    public function map(array $i, int $listingId, int $productId, ?int $variantId, bool $approveNow, string $note, array $user): int
    {
        (new IntegrationService($this->db))->assertWritable($i);
        $l = $this->db->first('SELECT * FROM ecommerce_marketplace_listings WHERE id = ? AND integration_id = ?', [$listingId, $i['id']]);
        if ($l === null) {
            throw ValidationException::withMessage('listing_id', 'Choose a listing of this integration.');
        }
        $p = $this->db->first('SELECT id, status FROM products WHERE id = ?', [$productId]);
        if ($p === null || $p['status'] !== 'active') {
            throw ValidationException::withMessage('product_id', 'Choose an active product.');
        }
        $hasVariants = (bool) $this->db->scalar("SELECT 1 FROM product_variants WHERE product_id = ? AND status = 'active'", [$productId]);
        if ($variantId !== null) {
            if (!$this->db->scalar("SELECT 1 FROM product_variants WHERE id = ? AND product_id = ? AND status = 'active'", [$variantId, $productId])) {
                throw ValidationException::withMessage('variant_id', 'Choose an active variant of the product.');
            }
        } elseif ($hasVariants) {
            throw ValidationException::withMessage('variant_id', 'This product has variants — map the listing to one variant.');
        }
        $open = $this->db->first("SELECT * FROM ecommerce_product_mappings WHERE listing_lock = ?", [(string) $listingId]);
        if ($open !== null) {
            throw new DomainRuleException('This listing already has a ' . strtolower(self::STATUSES[$open['status']]) . ' mapping. Approve, reject or end it first.');
        }
        $plock = $this->productLock($i, $productId, $variantId);
        if ($this->db->scalar('SELECT 1 FROM ecommerce_product_mappings WHERE product_lock = ?', [$plock])) {
            throw new DomainRuleException('That product is already mapped to another listing of this integration (one listing per product per seller account).');
        }
        $id = $this->db->transaction(function () use ($i, $l, $productId, $variantId, $listingId, $note, $user): int {
            $id = $this->db->insert('ecommerce_product_mappings', ['integration_id' => $i['id'], 'listing_id' => $listingId, 'product_id' => $productId, 'variant_id' => $variantId,
                'sku' => $l['sku'], 'source' => 'manual', 'status' => 'pending_approval', 'listing_lock' => (string) $listingId, 'inventory_sync' => 1,
                'decision_note' => $note !== '' ? mb_substr($note, 0, 255) : null, 'created_by' => $user['id'], 'updated_by' => $user['id'], 'created_at' => now(), 'updated_at' => now()]);
            $this->history($id, 'created', null, 'pending_approval', $note !== '' ? $note : 'Mapped by hand', (int) $user['id']);
            return $id;
        });
        App::activity()->log('integrations.mapping_created', "Mapped listing {$l['sku']} of {$i['name']}", 'integration', (int) $i['id'], module: IntegrationService::MODULE,
            newValues: ['mapping' => $id, 'product' => $productId, 'variant' => $variantId]);
        if ($approveNow) {
            $this->decide($this->find($id), 'approved', $note, $user);
        }
        return $id;
    }

    /** Approve or reject a suggested / pending mapping. @param array<string, mixed> $m @param array<string, mixed> $user */
    public function decide(array $m, string $decision, string $note, array $user): void
    {
        if (!in_array($m['status'], ['suggested', 'pending_approval'], true)) {
            throw new DomainRuleException('Only suggested or pending mappings can be approved or rejected.');
        }
        if (!in_array($decision, ['approved', 'rejected'], true)) {
            throw ValidationException::withMessage('decision', 'Approve or reject.');
        }
        if ($decision === 'rejected' && trim($note) === '') {
            throw ValidationException::withMessage('note', 'Say why the mapping is rejected.');
        }
        if ($decision === 'approved' && $m['status'] === 'pending_approval' && (int) ($m['created_by'] ?? 0) === (int) $user['id'] && !App::gate()->isSuperAdmin($user)
            && (bool) App::settings()->get('integration_mapping_four_eyes', false)) {
            throw new DomainRuleException('Another user must approve a mapping you created (four-eyes rule in Integration settings).');
        }
        $set = ['status' => $decision, 'approved_by' => $user['id'], 'approved_at' => now(), 'decision_note' => trim($note) !== '' ? mb_substr(trim($note), 0, 255) : $m['decision_note'],
            'updated_by' => $user['id'], 'updated_at' => now()];
        if ($decision === 'approved') {
            $set['product_lock'] = $this->productLock(['id' => $m['integration_id']], (int) $m['product_id'], $m['variant_id'] !== null ? (int) $m['variant_id'] : null);
        } else {
            $set['listing_lock'] = null;
            $set['product_lock'] = null;
        }
        try {
            $n = $this->db->execute('UPDATE ecommerce_product_mappings SET ' . implode(', ', array_map(static fn ($k) => "{$k} = ?", array_keys($set))) . " WHERE id = ? AND status = ?",
                array_merge(array_values($set), [$m['id'], $m['status']]));
        } catch (\PDOException) {
            throw new DomainRuleException('That product is already mapped to another listing of this integration.');
        }
        if ($n !== 1) {
            throw new DomainRuleException('The mapping was changed by someone else. Please refresh.');
        }
        $this->history((int) $m['id'], $decision, (string) $m['status'], $decision, $note, (int) $user['id']);
        App::activity()->log('integrations.mapping_' . $decision, ucfirst($decision) . ' mapping #' . $m['id'] . ' (' . ($m['sku'] ?? '') . ')', 'integration', (int) $m['integration_id'],
            module: IntegrationService::MODULE, newValues: ['mapping' => (int) $m['id'], 'note' => $note]);
    }

    /** End an approved mapping (the listing becomes unmapped; history is kept). @param array<string, mixed> $m @param array<string, mixed> $user */
    public function end(array $m, string $reason, array $user): void
    {
        if (!in_array($m['status'], self::OPEN, true)) {
            throw new DomainRuleException('This mapping is already closed.');
        }
        if (trim($reason) === '') {
            throw ValidationException::withMessage('reason', 'A reason is required.');
        }
        $this->db->update('ecommerce_product_mappings', ['status' => 'ended', 'listing_lock' => null, 'product_lock' => null, 'ended_at' => now(), 'decision_note' => mb_substr($reason, 0, 255),
            'updated_by' => $user['id'], 'updated_at' => now()], ['id' => $m['id']]);
        $this->history((int) $m['id'], 'ended', (string) $m['status'], 'ended', $reason, (int) $user['id']);
        App::activity()->log('integrations.mapping_ended', 'Ended mapping #' . $m['id'], 'integration', (int) $m['integration_id'], module: IntegrationService::MODULE, newValues: ['reason' => $reason]);
    }

    /** Per-mapping inventory overrides. @param array<string, mixed> $m @param array<string, mixed> $user */
    public function setInventoryOptions(array $m, bool $sync, ?int $safety, ?int $max, array $user): void
    {
        $this->db->update('ecommerce_product_mappings', ['inventory_sync' => $sync ? 1 : 0, 'safety_stock_override' => $safety === null ? null : \App\Support\Qty::toDb($safety),
            'max_qty_override' => $max === null ? null : \App\Support\Qty::toDb($max), 'updated_by' => $user['id'], 'updated_at' => now()], ['id' => $m['id']]);
        $this->history((int) $m['id'], 'inventory_options', null, null, ($sync ? 'Inventory sync on' : 'Inventory sync off') . ($safety !== null ? ', safety ' . \App\Support\Qty::format($safety) : '')
            . ($max !== null ? ', max ' . \App\Support\Qty::format($max) : ''), (int) $user['id']);
    }

    public function find(int $id): ?array
    {
        return $this->db->first('SELECT m.*, l.sku AS listing_sku, l.title AS listing_title, l.listing_key, l.external_product_id, l.external_variant_id, l.catalog_id, l.marketplace_qty,
                l.listing_status, p.name AS product_name, p.product_code, p.sku AS product_sku, v.name AS variant_name, v.sku AS variant_sku, au.name AS approved_by_name, cu.name AS created_by_name
            FROM ecommerce_product_mappings m JOIN ecommerce_marketplace_listings l ON l.id = m.listing_id JOIN products p ON p.id = m.product_id LEFT JOIN product_variants v ON v.id = m.variant_id
            LEFT JOIN users au ON au.id = m.approved_by LEFT JOIN users cu ON cu.id = m.created_by WHERE m.id = ?', [$id]);
    }

    /** Listings with their open mapping. @param array<string, mixed> $user @param array<string, mixed> $f @return list<array<string, mixed>> */
    public function listings(array $user, array $f = [], int $limit = 500): array
    {
        [$w, $p] = IntegrationService::scopeSql($user, 'i.seller_account_id');
        $w .= ' AND l.removed_at IS NULL';
        if (($f['integration'] ?? '') !== '') {
            $w .= ' AND l.integration_id = ?';
            $p[] = (int) $f['integration'];
        }
        $state = (string) ($f['state'] ?? '');
        if ($state === 'unmapped') {
            $w .= " AND m.id IS NULL";
        } elseif ($state !== '' && isset(self::STATUSES[$state])) {
            $w .= ' AND m.status = ?';
            $p[] = $state;
        }
        if (($f['q'] ?? '') !== '') {
            $w .= ' AND (l.sku LIKE ? OR l.title LIKE ? OR l.catalog_id LIKE ? OR l.external_product_id LIKE ?)';
            array_push($p, '%' . $f['q'] . '%', '%' . $f['q'] . '%', '%' . $f['q'] . '%', '%' . $f['q'] . '%');
        }
        return $this->db->select("SELECT l.*, i.name AS integration_name, i.adapter, i.environment, m.id AS mapping_id, m.status AS mapping_status, m.source AS mapping_source, m.product_id, m.variant_id,
                m.created_by AS mapping_created_by, p.name AS product_name, p.product_code, v.name AS variant_name, COALESCE(v.sku, p.sku) AS erp_sku
            FROM ecommerce_marketplace_listings l JOIN ecommerce_integrations i ON i.id = l.integration_id
            LEFT JOIN ecommerce_product_mappings m ON m.listing_id = l.id AND m.status IN ('suggested', 'pending_approval', 'approved')
            LEFT JOIN products p ON p.id = m.product_id LEFT JOIN product_variants v ON v.id = m.variant_id
            WHERE {$w} ORDER BY CASE WHEN m.id IS NULL THEN 0 WHEN m.status = 'suggested' THEN 1 WHEN m.status = 'pending_approval' THEN 2 ELSE 3 END, l.sku, l.title LIMIT " . (int) $limit, $p);
    }

    /** @return list<array<string, mixed>> */
    public function historyFor(int $integrationId, int $limit = 200): array
    {
        return $this->db->select('SELECT h.*, m.sku, l.title AS listing_title, p.name AS product_name, u.name AS user_name FROM ecommerce_product_mapping_history h
            JOIN ecommerce_product_mappings m ON m.id = h.mapping_id JOIN ecommerce_marketplace_listings l ON l.id = m.listing_id JOIN products p ON p.id = m.product_id
            LEFT JOIN users u ON u.id = h.user_id WHERE m.integration_id = ? ORDER BY h.id DESC LIMIT ' . (int) $limit, [$integrationId]);
    }

    /** Counts for the mapping page / dashboard. @param array<string, mixed> $user @return array<string, int> */
    public function counts(array $user, ?int $integrationId = null): array
    {
        [$w, $p] = IntegrationService::scopeSql($user, 'i.seller_account_id');
        if ($integrationId !== null) {
            $w .= ' AND l.integration_id = ?';
            $p[] = $integrationId;
        }
        $r = $this->db->first("SELECT COUNT(*) AS listings,
                SUM(CASE WHEN m.id IS NULL THEN 1 ELSE 0 END) AS unmapped, SUM(CASE WHEN m.status = 'suggested' THEN 1 ELSE 0 END) AS suggested,
                SUM(CASE WHEN m.status = 'pending_approval' THEN 1 ELSE 0 END) AS pending, SUM(CASE WHEN m.status = 'approved' THEN 1 ELSE 0 END) AS approved
            FROM ecommerce_marketplace_listings l JOIN ecommerce_integrations i ON i.id = l.integration_id
            LEFT JOIN ecommerce_product_mappings m ON m.listing_id = l.id AND m.status IN ('suggested', 'pending_approval', 'approved') WHERE {$w} AND l.removed_at IS NULL", $p) ?? [];
        return array_map('intval', $r + ['listings' => 0, 'unmapped' => 0, 'suggested' => 0, 'pending' => 0, 'approved' => 0]);
    }

    /** @param array<string, mixed> $i */
    private function productLock(array $i, int $productId, ?int $variantId): string
    {
        return $i['id'] . ':' . $productId . ':' . ($variantId ?? 0);
    }

    private function history(int $mappingId, string $action, ?string $from, ?string $to, ?string $note, ?int $userId): void
    {
        $this->db->insert('ecommerce_product_mapping_history', ['mapping_id' => $mappingId, 'action' => $action, 'from_status' => $from, 'to_status' => $to,
            'note' => $note !== null && $note !== '' ? mb_substr($note, 0, 255) : null, 'user_id' => $userId, 'created_at' => now()]);
    }

    private static function cut(mixed $v, int $len): ?string
    {
        return $v === null || $v === '' ? null : mb_substr((string) $v, 0, $len);
    }
}
