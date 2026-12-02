<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Core\Database;
use App\Support\FieldCipher;
use App\Support\Money;
use App\Support\Qty;
use App\Support\Uuid;

/**
 * Marketplace order imports — the safe queue in front of the Phase 9 ingestion service.
 *
 * - Idempotent: one row per integration + external order id (and a global idempotency key adapter:account:id).
 *   Importing the same order again only updates it when the payload changed (new revision); duplicates are
 *   impossible.
 * - Validated: id, dates, currency, items with positive quantities, non-negative amounts, and every SKU mapped to
 *   an approved ERP product. Orders that fail stay in the queue as "needs review" with the reasons — nothing is
 *   dropped and nothing is guessed.
 * - Sensitive data: only the minimal buyer data (name) is kept, encrypted with APP_KEY; the raw marketplace payload
 *   is encrypted too. Neither is ever logged.
 * - Orders are NOT turned into sales orders here (Phase 9).
 */
final class OrderImportService
{
    public const STATUSES = ['pending_ingestion' => 'Validated — waiting to become a sales order', 'ingested' => 'Ingested', 'needs_review' => 'Needs review', 'ignored' => 'Ignored'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Store or update one normalized order. Returns created | updated | unchanged.
     * @param array<string, mixed> $i @param array<string, mixed> $o normalized order
     */
    public function upsert(array $i, array $o): string
    {
        $ext = trim((string) ($o['external_order_id'] ?? ''));
        if ($ext === '') {
            throw new IntegrationException('Order without an external id.', 'data', false, 'order_without_id');
        }
        $raw = (string) json_encode($o['raw'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $hash = hash('sha256', $raw);
        $existing = $this->db->first('SELECT * FROM ecommerce_order_imports WHERE integration_id = ? AND external_order_id = ?', [$i['id'], mb_substr($ext, 0, 100)]);
        if ($existing !== null && hash_equals((string) $existing['payload_hash'], $hash)) {
            $this->db->update('ecommerce_order_imports', ['last_seen_at' => now()], ['id' => $existing['id']]);
            return 'unchanged';
        }
        [$items, $errors] = $this->items($i, $o);
        $errors = array_merge($errors, $this->validate($o, $items));
        $account = $this->db->first('SELECT platform_id FROM ecommerce_seller_accounts WHERE id = ?', [$i['seller_account_id']]);
        $customer = array_filter((array) ($o['customer'] ?? []), static fn ($v) => $v !== null && $v !== '');
        $row = [
            'order_date' => $o['order_date'] ?? null, 'external_updated_at' => $o['updated_at'] ?? null, 'order_status' => self::cut($o['order_status'] ?? null, 40),
            'payment_status' => self::cut($o['payment_status'] ?? null, 40), 'fulfillment_status' => self::cut($o['fulfillment_status'] ?? null, 40),
            'fulfillment_channel' => self::cut($o['fulfillment_channel'] ?? null, 40), 'currency' => strlen((string) ($o['currency'] ?? '')) === 3 ? strtoupper((string) $o['currency']) : null,
            'items_total' => Money::toDb((int) ($o['items_total'] ?? 0)), 'discount_total' => Money::toDb((int) ($o['discount_total'] ?? 0)), 'tax_total' => Money::toDb((int) ($o['tax_total'] ?? 0)),
            'shipping_total' => Money::toDb((int) ($o['shipping_total'] ?? 0)), 'fee_total' => isset($o['fee_total']) && $o['fee_total'] !== null ? Money::toDb((int) $o['fee_total']) : null,
            'grand_total' => Money::toDb((int) ($o['grand_total'] ?? 0)), 'item_count' => count($items),
            'ship_city' => self::cut($o['ship_city'] ?? null, 100), 'ship_state' => self::cut($o['ship_state'] ?? null, 100), 'ship_postal_code' => self::cut($o['ship_postal_code'] ?? null, 20),
            'ship_country' => strlen((string) ($o['ship_country'] ?? '')) === 2 ? strtoupper((string) $o['ship_country']) : null,
            'customer_ciphertext' => $customer !== [] ? FieldCipher::encrypt((string) json_encode($customer, JSON_UNESCAPED_UNICODE)) : null,
            'raw_ciphertext' => FieldCipher::encrypt($raw), 'payload_hash' => $hash,
            'validation_errors' => $errors === [] ? null : mb_substr(implode("\n", array_merge($errors, (array) ($o['warnings'] ?? []))), 0, 4000),
            'last_seen_at' => now(), 'updated_at' => now(),
        ];
        if ($errors === [] && ($o['warnings'] ?? []) !== []) {
            $row['validation_errors'] = mb_substr(implode("\n", (array) $o['warnings']), 0, 4000);
        }
        return $this->db->transaction(function () use ($i, $ext, $existing, $row, $items, $errors, $account): string {
            if ($existing === null) {
                $id = $this->db->insert('ecommerce_order_imports', $row + [
                    'uuid' => Uuid::v4(), 'integration_id' => $i['id'], 'seller_account_id' => $i['seller_account_id'], 'platform_id' => (int) $account['platform_id'],
                    'external_order_id' => mb_substr($ext, 0, 100), 'idempotency_key' => mb_substr($i['adapter'] . ':' . $i['seller_account_id'] . ':' . $ext, 0, 191),
                    'import_status' => $errors === [] ? 'pending_ingestion' : 'needs_review', 'revision' => 1, 'first_seen_at' => now(), 'created_at' => now(),
                ]);
                $result = 'created';
            } else {
                $id = (int) $existing['id'];
                $status = $existing['import_status'] === 'ignored' ? 'ignored' : ($errors === [] ? 'pending_ingestion' : 'needs_review');
                $this->db->update('ecommerce_order_imports', $row + ['import_status' => $status, 'revision' => (int) $existing['revision'] + 1], ['id' => $id]);
                $this->db->execute('DELETE FROM ecommerce_order_import_items WHERE order_import_id = ?', [$id]);
                $result = 'updated';
            }
            foreach ($items as $it) {
                $this->db->insert('ecommerce_order_import_items', $it + ['order_import_id' => $id]);
            }
            return $result;
        });
    }

    /**
     * Offer pending imports to the order ingestion service (Phase 9A sales orders). Each import is handled on its own:
     * a failure marks that import "needs review" with the reason and the others continue. Returns how many were ingested.
     */
    public function ingestPending(int $limit = 200): int
    {
        if (OrderIngestion::service() === null) {
            return 0;
        }
        $n = 0;
        foreach ($this->db->select("SELECT id FROM ecommerce_order_imports WHERE import_status = 'pending_ingestion' ORDER BY id LIMIT " . (int) $limit) as $r) {
            if ($this->ingestOne((int) $r['id']) !== null) {
                $n++;
            }
        }
        return $n;
    }

    /** Ingest one pending import; returns the order reference, or null when it could not be ingested (reason recorded). */
    public function ingestOne(int $id): ?string
    {
        $svc = OrderIngestion::service();
        $r = $this->db->first("SELECT * FROM ecommerce_order_imports WHERE id = ? AND import_status = 'pending_ingestion'", [$id]);
        if ($svc === null || $r === null) {
            return null;
        }
        $r['customer'] = $r['customer_ciphertext'] !== null ? (array) json_decode(FieldCipher::decrypt((string) $r['customer_ciphertext']), true) : [];
        unset($r['customer_ciphertext'], $r['raw_ciphertext']);
        try {
            $ref = $svc->ingest($r, $this->db->select('SELECT * FROM ecommerce_order_import_items WHERE order_import_id = ? ORDER BY id', [$r['id']]));
        } catch (\App\Exceptions\DomainRuleException | \App\Exceptions\ValidationException $e) {
            $msg = $e instanceof \App\Exceptions\ValidationException ? implode(' ', array_map(static fn ($m) => is_array($m) ? implode(' ', $m) : (string) $m, $e->errors)) : $e->getMessage();
            $this->db->update('ecommerce_order_imports', ['import_status' => 'needs_review', 'validation_errors' => mb_substr('Order management: ' . $msg, 0, 4000), 'updated_at' => now()], ['id' => $r['id']]);
            return null;
        }
        $this->db->update('ecommerce_order_imports', ['import_status' => 'ingested', 'ingestion_ref' => mb_substr($ref, 0, 100), 'updated_at' => now()], ['id' => $r['id']]);
        return $ref;
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $f @return list<array<string, mixed>> */
    public function list(array $user, array $f = [], int $limit = 300): array
    {
        [$w, $p] = IntegrationService::scopeSql($user, 'o.seller_account_id');
        foreach (['integration' => 'o.integration_id', 'status' => 'o.import_status', 'account' => 'o.seller_account_id'] as $k => $col) {
            if (($f[$k] ?? '') !== '') {
                $w .= " AND {$col} = ?";
                $p[] = $f[$k];
            }
        }
        if (($f['q'] ?? '') !== '') {
            $w .= ' AND o.external_order_id LIKE ?';
            $p[] = '%' . $f['q'] . '%';
        }
        if (($f['from'] ?? '') !== '') {
            $w .= ' AND o.order_date >= ?';
            $p[] = $f['from'] . ' 00:00:00';
        }
        if (($f['to'] ?? '') !== '') {
            $w .= ' AND o.order_date <= ?';
            $p[] = $f['to'] . ' 23:59:59';
        }
        return $this->db->select("SELECT o.id, o.uuid, o.integration_id, o.seller_account_id, o.external_order_id, o.order_date, o.order_status, o.payment_status, o.fulfillment_status, o.currency,
                o.grand_total, o.item_count, o.import_status, o.validation_errors, o.revision, o.last_seen_at, o.ship_city, o.ship_state, i.name AS integration_name, i.adapter, i.environment, a.name AS account_name
            FROM ecommerce_order_imports o JOIN ecommerce_integrations i ON i.id = o.integration_id JOIN ecommerce_seller_accounts a ON a.id = o.seller_account_id
            WHERE {$w} ORDER BY o.order_date DESC, o.id DESC LIMIT " . (int) $limit, $p);
    }

    /** @return array<string, mixed>|null without decrypted data */
    public function find(int $id): ?array
    {
        return $this->db->first('SELECT o.*, i.name AS integration_name, i.adapter, i.environment, a.name AS account_name FROM ecommerce_order_imports o
            JOIN ecommerce_integrations i ON i.id = o.integration_id JOIN ecommerce_seller_accounts a ON a.id = o.seller_account_id WHERE o.id = ?', [$id]);
    }

    /** @return list<array<string, mixed>> */
    public function itemsOf(int $id): array
    {
        return $this->db->select('SELECT it.*, p.name AS product_name, p.product_code, v.name AS variant_name FROM ecommerce_order_import_items it
            LEFT JOIN products p ON p.id = it.product_id LEFT JOIN product_variants v ON v.id = it.variant_id WHERE it.order_import_id = ? ORDER BY it.id', [$id]);
    }

    /** Decrypted buyer data — for authorised users only, never logged. @param array<string, mixed> $o @return array<string, string> */
    public function customer(array $o): array
    {
        return $o['customer_ciphertext'] !== null ? array_map('strval', (array) json_decode(FieldCipher::decrypt((string) $o['customer_ciphertext']), true)) : [];
    }

    /** The raw payload with secrets and contact data masked. @param array<string, mixed> $o */
    public function maskedRaw(array $o): array
    {
        return (array) Masker::data((array) json_decode(FieldCipher::decrypt((string) $o['raw_ciphertext']), true));
    }

    /** Re-check validation after mappings were fixed. @param array<string, mixed> $o */
    public function revalidate(array $o): bool
    {
        $i = (new IntegrationService($this->db))->find((int) $o['integration_id']);
        $raw = (array) json_decode(FieldCipher::decrypt((string) $o['raw_ciphertext']), true);
        $this->db->update('ecommerce_order_imports', ['payload_hash' => str_repeat('0', 64)], ['id' => $o['id']]); // force a refresh
        $this->upsert($i, AdapterRegistry::get((string) $i['adapter'])->normalizeOrder($raw));
        return $this->db->scalar('SELECT import_status FROM ecommerce_order_imports WHERE id = ?', [$o['id']]) === 'pending_ingestion';
    }

    /** @param array<string, mixed> $o @param array<string, mixed> $user */
    public function ignore(array $o, string $reason, array $user): void
    {
        if (trim($reason) === '') {
            throw \App\Exceptions\ValidationException::withMessage('reason', 'A reason is required.');
        }
        $this->db->update('ecommerce_order_imports', ['import_status' => 'ignored', 'validation_errors' => mb_substr('Ignored by ' . $user['name'] . ': ' . $reason, 0, 4000), 'updated_at' => now()], ['id' => $o['id']]);
        \App\Core\App::activity()->log('integrations.order_ignored', 'Ignored imported order ' . $o['external_order_id'], 'integration', (int) $o['integration_id'], module: IntegrationService::MODULE,
            newValues: ['reason' => $reason]);
    }

    /** @param array<string, mixed> $i @param array<string, mixed> $o @return array{0: list<array<string, mixed>>, 1: list<string>} */
    private function items(array $i, array $o): array
    {
        $items = [];
        $errors = [];
        foreach ((array) ($o['items'] ?? []) as $it) {
            $mapping = null;
            if (($it['listing_key'] ?? null) !== null) {
                $mapping = $this->db->first("SELECT m.* FROM ecommerce_product_mappings m JOIN ecommerce_marketplace_listings l ON l.id = m.listing_id
                    WHERE l.integration_id = ? AND l.listing_key = ? AND m.status = 'approved'", [$i['id'], $it['listing_key']]);
            }
            if ($mapping === null && ($it['sku'] ?? '') !== '') {
                $mapping = $this->db->first("SELECT m.* FROM ecommerce_product_mappings m JOIN ecommerce_marketplace_listings l ON l.id = m.listing_id
                    WHERE l.integration_id = ? AND l.sku = ? AND m.status = 'approved'", [$i['id'], $it['sku']]);
            }
            if ($mapping === null) {
                $errors[] = 'Item "' . ($it['sku'] ?? $it['title'] ?? '?') . '" has no approved product mapping.';
            }
            $items[] = ['external_item_id' => self::cut($it['external_item_id'] ?? null, 100), 'sku' => self::cut($it['sku'] ?? null, 100),
                'external_product_id' => self::cut($it['external_product_id'] ?? null, 150), 'mapping_id' => $mapping['id'] ?? null, 'product_id' => $mapping['product_id'] ?? null,
                'variant_id' => $mapping['variant_id'] ?? null, 'title' => self::cut($it['title'] ?? null, 255), 'quantity' => Qty::toDb((int) ($it['quantity'] ?? 0)),
                'unit_price' => Money::toDb((int) ($it['unit_price'] ?? 0)), 'discount' => Money::toDb((int) ($it['discount'] ?? 0)), 'tax' => Money::toDb((int) ($it['tax'] ?? 0)),
                'shipping' => Money::toDb((int) ($it['shipping'] ?? 0)), 'line_total' => Money::toDb((int) ($it['line_total'] ?? 0))];
        }
        return [$items, $errors];
    }

    /** @param array<string, mixed> $o @param list<array<string, mixed>> $items @return list<string> */
    private function validate(array $o, array $items): array
    {
        $e = [];
        if (($o['order_date'] ?? null) === null) {
            $e[] = 'The order date is missing.';
        }
        if (strlen((string) ($o['currency'] ?? '')) !== 3) {
            $e[] = 'The currency is missing.';
        }
        if ($items === []) {
            $e[] = 'The order has no items.';
        }
        foreach ($items as $it) {
            if (Qty::fromDb($it['quantity']) <= 0) {
                $e[] = 'Item "' . ($it['sku'] ?? '?') . '" has no quantity.';
            }
        }
        foreach (['items_total', 'tax_total', 'shipping_total', 'grand_total', 'discount_total'] as $k) {
            if ((int) ($o[$k] ?? 0) < 0) {
                $e[] = 'Negative ' . str_replace('_', ' ', $k) . '.';
            }
        }
        return $e;
    }

    private static function cut(mixed $v, int $len): ?string
    {
        return $v === null || $v === '' ? null : mb_substr((string) $v, 0, $len);
    }
}
