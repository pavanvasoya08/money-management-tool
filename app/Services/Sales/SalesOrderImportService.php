<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\DomainRuleException;
use App\Exceptions\ValidationException;
use App\Services\Integrations\OrderImportService;
use App\Services\Integrations\OrderIngestionInterface;
use App\Support\Money;
use App\Support\Qty;

/**
 * Marketplace orders → ERP sales orders. Registered as the Phase 8C OrderIngestionInterface, so imports that passed
 * Phase 8C validation (all SKUs mapped) become sales orders through the central SalesOrderService:
 *
 * - idempotent: one order per platform + seller account + external order id (unique key) and per import
 *   idempotency key — retries and new revisions never create a second order;
 * - the original marketplace order id, import reference and reported total are kept;
 * - GST registration and warehouse come from the seller account's defaults; the buyer becomes a marketplace customer;
 * - later marketplace updates are recorded in the import history, never applied over the ERP order automatically
 *   (a reported cancellation is flagged on the order for a person to act on);
 * - imports that cannot become orders (unmapped SKUs, missing defaults, invalid data) go to the exception queue
 *   with their reason — nothing is discarded silently.
 *
 * Only Shopify, WooCommerce and Amazon SP-API imports exist (Phase 8C). Other marketplaces have no import.
 */
final class SalesOrderImportService implements OrderIngestionInterface
{
    public const ERROR_TYPES = ['unmapped_sku' => 'Unmapped marketplace SKU', 'missing_gst_registration' => 'No GST registration for the seller account',
        'missing_warehouse' => 'No warehouse for the seller account', 'validation' => 'Marketplace data incomplete or invalid', 'tax' => 'Tax configuration missing', 'other' => 'Other problem'];
    public const OUTCOMES = ['created' => 'Order created', 'already_imported' => 'Already imported', 'update_recorded' => 'Marketplace update recorded', 'exception' => 'Sent to exception queue', 'failed' => 'Failed'];

    /** The user running the queue (null when called by the background worker). */
    private ?array $actor = null;

    public function __construct(private readonly Database $db)
    {
    }

    /** The ingestion hook registered at boot (resolves the database when used). */
    public static function ingestion(): OrderIngestionInterface
    {
        return new class implements OrderIngestionInterface {
            public function ingest(array $import, array $items): string
            {
                return (new SalesOrderImportService(App::db()))->asUser(SalesOrderImportService::$runAs)->ingest($import, $items);
            }
        };
    }

    /** User on whose behalf queued imports are turned into orders (set by the import page; null for the worker). */
    public static ?array $runAs = null;

    public function asUser(?array $user): self
    {
        $this->actor = $user;
        return $this;
    }

    /** @param array<string, mixed> $import @param list<array<string, mixed>> $items */
    public function ingest(array $import, array $items): string
    {
        $i = $this->db->first('SELECT i.*, a.platform_id, a.default_gst_registration_id, a.default_warehouse_id, a.name AS account_name FROM ecommerce_integrations i
            JOIN ecommerce_seller_accounts a ON a.id = i.seller_account_id WHERE i.id = ?', [$import['integration_id']]) ?? throw new DomainRuleException('Integration not found.');
        $key = 'mkt:' . $import['idempotency_key'];
        $existing = $this->db->first('SELECT * FROM sales_orders WHERE idempotency_key = ? OR (platform_id = ? AND seller_account_id = ? AND external_order_id = ?)',
            [$key, $i['platform_id'], $i['seller_account_id'], $import['external_order_id']]);
        if ($existing !== null) {
            return $this->recordUpdate($existing, $import, $i);
        }
        $problems = [];
        if ($i['default_gst_registration_id'] === null) {
            $problems[] = ['missing_gst_registration', null, 'Set a default GST registration on seller account ' . $i['account_name'] . ' (Phase 8B).'];
        }
        if ($i['default_warehouse_id'] === null) {
            $problems[] = ['missing_warehouse', null, 'Set a default warehouse on seller account ' . $i['account_name'] . ' (Phase 8B).'];
        }
        $lines = [];
        foreach ($items as $it) {
            if ($it['product_id'] === null) {
                $problems[] = ['unmapped_sku', $it['sku'], 'Marketplace SKU ' . ($it['sku'] ?? '?') . ' has no approved product mapping.'];
                continue;
            }
            $qty = Qty::fromDb($it['quantity']);
            $lines[] = ['product_id' => (int) $it['product_id'], 'variant_id' => $it['variant_id'] !== null ? (int) $it['variant_id'] : null, 'quantity' => Qty::toInput($qty),
                'unit_price' => Money::toDb(Money::fromDb($it['unit_price'])), 'discount_type' => Money::fromDb($it['discount']) > 0 ? 'amount' : 'none',
                'discount_value' => Money::fromDb($it['discount']) > 0 ? Money::toDb(Money::fromDb($it['discount'])) : '', 'description' => $it['title'],
                'source_unit_price' => Money::fromDb($it['unit_price']), 'source_tax_amount' => Money::fromDb($it['tax'])];
        }
        if ($problems !== []) {
            $this->exception($import, $i, $problems);
            throw new DomainRuleException(implode(' ', array_column($problems, 2)));
        }
        $customer = (array) ($import['customer'] ?? []);
        [$customerId, $addressId] = (new CustomerService($this->db))->forMarketplace((int) $i['platform_id'], (string) $import['external_order_id'],
            ['name' => ($customer['name'] ?? null) ?: 'Buyer — ' . $i['account_name'], 'city' => $import['ship_city'] ?? null, 'state' => $import['ship_state'] ?? null, 'pin' => $import['ship_postal_code'] ?? null, 'country' => $import['ship_country'] ?? 'IN'], $this->actor);
        $data = ['order_source' => 'marketplace', 'platform_id' => $i['platform_id'], 'seller_account_id' => $i['seller_account_id'], 'external_order_id' => $import['external_order_id'],
            'customer_id' => $customerId, 'shipping_address_id' => $addressId, 'gst_registration_id' => $i['default_gst_registration_id'], 'warehouse_id' => $i['default_warehouse_id'],
            'order_date' => substr((string) ($import['order_date'] ?? now()), 0, 10), 'currency' => $import['currency'] ?: 'INR',
            'shipping_charges' => Money::fromDb($import['shipping_total']) > 0 ? Money::toDb(Money::fromDb($import['shipping_total'])) : '',
            'customer_notes' => null, 'internal_notes' => 'Imported from ' . $i['name'] . ' (marketplace status: ' . ($import['order_status'] ?? '?') . ').', 'items' => $lines];
        $payment = match ((string) ($import['payment_status'] ?? '')) {
            'paid' => 'paid', 'pending', 'authorized' => 'payment_pending', 'partially_paid' => 'partially_paid', default => 'unpaid',
        };
        $svc = new SalesOrderService($this->db);
        try {
            $orderId = $svc->create($data, $this->actor ?? ['id' => null, 'name' => 'Marketplace import'], ['import' => true, 'idempotency_key' => $key, 'import_reference' => $import['uuid'] ?? null,
                'source_grand_total' => Money::toDb(Money::fromDb($import['grand_total'])), 'imported_at' => now(), 'payment_status' => $payment]);
        } catch (\PDOException) {
            // A concurrent run created it first: the unique keys hold — return that order.
            $existing = $this->db->first('SELECT * FROM sales_orders WHERE idempotency_key = ?', [$key]) ?? throw new DomainRuleException('The order could not be created.');
            return $this->recordUpdate($existing, $import, $i);
        } catch (ValidationException $e) {
            $msg = implode(' ', array_map(static fn ($m) => is_array($m) ? implode(' ', $m) : (string) $m, $e->errors));
            $this->exception($import, $i, [['validation', null, $msg]]);
            throw new DomainRuleException($msg);
        }
        $order = $svc->find($orderId);
        $importId = $this->history($import, $i, $orderId, 'created', 'Created ' . $order['order_number'] . ($order['tax_status'] === 'review_required' ? ' — tax needs review before confirmation' : ''), $items);
        $this->resolveErrors((int) $import['id'], 'Order ' . $order['order_number'] . ' created');
        if ($payment !== 'unpaid') {
            $svc->statusLog($orderId, 'payment', 'unpaid', $payment, 'Reported by the marketplace', $this->actor);
        }
        if ($this->actor !== null && (bool) App::settings()->get('sales_auto_confirm_imports', false) && $order['tax_status'] !== 'review_required'
            && App::gate()->allows($this->actor, SalesOrderService::MODULE . '.confirm')) {
            try {
                $svc->confirm($order, $this->actor);
            } catch (DomainRuleException | ValidationException $e) {
                $svc->activityLog($orderId, 'auto_confirm_failed', 'Automatic confirmation did not run: ' . $e->getMessage(), $this->actor);
            }
        }
        unset($importId);
        return (string) $order['order_number'];
    }

    /**
     * Run the import queue: hand every validated Phase 8C import to the order service, and put imports that need review
     * into the exception queue. @param array<string, mixed>|null $user @return array{created: int, exceptions: int}
     */
    public function processQueue(?array $user): array
    {
        $this->actor = $user;
        self::$runAs = $user;
        $before = (int) $this->db->scalar("SELECT COUNT(*) FROM sales_order_imports WHERE outcome = 'created'");
        $imports = new OrderImportService($this->db);
        foreach ($this->db->select("SELECT id FROM ecommerce_order_imports WHERE import_status = 'pending_ingestion' ORDER BY id LIMIT 500") as $r) {
            $imports->ingestOne((int) $r['id']);
        }
        $exceptions = 0;
        foreach ($this->db->select("SELECT o.*, i.name AS integration_name FROM ecommerce_order_imports o JOIN ecommerce_integrations i ON i.id = o.integration_id WHERE o.import_status = 'needs_review' ORDER BY o.id LIMIT 500") as $o) {
            $exceptions += $this->recordReview($o);
        }
        return ['created' => (int) $this->db->scalar("SELECT COUNT(*) FROM sales_order_imports WHERE outcome = 'created'") - $before, 'exceptions' => $exceptions];
    }

    /**
     * Retry one exception: the Phase 8C import is re-validated (after the SKU was mapped, a default set …) and, when it
     * passes, becomes an order. Safe to repeat — never a duplicate order. @param array<string, mixed> $error @param array<string, mixed> $user
     */
    public function retry(array $error, array $user): ?string
    {
        if ($error['status'] !== 'open') {
            throw new DomainRuleException('Only open exceptions can be retried.');
        }
        $this->actor = $user;
        self::$runAs = $user;
        $imports = new OrderImportService($this->db);
        $import = $imports->find((int) $error['ecommerce_order_import_id']) ?? throw new DomainRuleException('The marketplace import no longer exists.');
        if ($import['import_status'] === 'ingested') {
            $this->resolveErrors((int) $import['id'], 'Already imported');
            return (string) $import['ingestion_ref'];
        }
        if ($import['import_status'] === 'ignored') {
            throw new DomainRuleException('The marketplace import was ignored in Order sync.');
        }
        $this->db->execute("UPDATE sales_order_import_errors SET attempts = attempts + 1, updated_at = ? WHERE ecommerce_order_import_id = ? AND status = 'open'", [now(), $import['id']]);
        if ($import['import_status'] === 'needs_review') {
            $imports->revalidate($import);
        }
        $ref = $imports->ingestOne((int) $import['id']);
        if ($ref === null) {
            $this->recordReview($imports->find((int) $import['id']) + ['integration_name' => '']);
        }
        App::activity()->log('sales.import_retried', 'Retried marketplace order ' . $import['external_order_id'] . ($ref !== null ? ' → ' . $ref : ' (still failing)'), 'ecommerce_order_import', (int) $import['id'], module: SalesOrderService::MODULE);
        return $ref;
    }

    /** @param array<string, mixed> $error @param array<string, mixed> $user */
    public function ignore(array $error, string $note, array $user): void
    {
        if (trim($note) === '') {
            throw ValidationException::withMessage('note', 'Say why the exception is ignored.');
        }
        if ($error['status'] !== 'open') {
            throw new DomainRuleException('This exception is already closed.');
        }
        $this->db->update('sales_order_import_errors', ['status' => 'ignored', 'open_key' => null, 'resolution_note' => mb_substr($note, 0, 255), 'resolved_by' => $user['id'], 'resolved_at' => now(), 'updated_at' => now()], ['id' => $error['id']]);
        App::activity()->log('sales.import_error_ignored', 'Ignored import exception for ' . $error['external_order_id'], 'ecommerce_order_import', (int) $error['ecommerce_order_import_id'], module: SalesOrderService::MODULE,
            newValues: ['note' => $note]);
    }

    /** @param array<string, mixed> $f @return list<array<string, mixed>> */
    public function errors(array $f = [], int $limit = 300): array
    {
        $w = '1 = 1';
        $p = [];
        foreach (['status' => 'e.status', 'type' => 'e.error_type'] as $k => $col) {
            if (($f[$k] ?? '') !== '') {
                $w .= " AND {$col} = ?";
                $p[] = $f[$k];
            }
        }
        if (($f['status'] ?? '') === '') {
            $w .= " AND e.status = 'open'";
        }
        return $this->db->select("SELECT e.*, oi.integration_id, i.name AS integration_name, a.name AS account_name, u.name AS resolved_by_name FROM sales_order_import_errors e
            LEFT JOIN ecommerce_order_imports oi ON oi.id = e.ecommerce_order_import_id LEFT JOIN ecommerce_integrations i ON i.id = oi.integration_id
            LEFT JOIN ecommerce_seller_accounts a ON a.id = oi.seller_account_id LEFT JOIN users u ON u.id = e.resolved_by WHERE {$w} ORDER BY e.id DESC LIMIT " . (int) $limit, $p);
    }

    /** @return list<array<string, mixed>> */
    public function history(?array $import = null, ?array $i = null, ?int $orderId = null, ?string $outcome = null, ?string $message = null, array $items = []): int|array
    {
        if ($import === null) {
            return $this->db->select('SELECT h.*, o.order_number, p.name AS platform_name, a.name AS account_name, u.name AS user_name FROM sales_order_imports h
                LEFT JOIN sales_orders o ON o.id = h.sales_order_id LEFT JOIN ecommerce_platforms p ON p.id = h.platform_id LEFT JOIN ecommerce_seller_accounts a ON a.id = h.seller_account_id
                LEFT JOIN users u ON u.id = h.user_id ORDER BY h.id DESC LIMIT 300');
        }
        $id = $this->db->insert('sales_order_imports', ['ecommerce_order_import_id' => $import['id'], 'source_revision' => (int) ($import['revision'] ?? 1), 'platform_id' => $i['platform_id'] ?? null,
            'seller_account_id' => $i['seller_account_id'] ?? null, 'external_order_id' => mb_substr((string) $import['external_order_id'], 0, 100), 'sales_order_id' => $orderId, 'outcome' => $outcome,
            'message' => $message !== null ? mb_substr($message, 0, 500) : null, 'user_id' => $this->actor['id'] ?? null, 'created_at' => now()]);
        foreach ($items as $it) {
            $this->db->insert('sales_order_import_items', ['import_id' => $id, 'external_item_id' => $it['external_item_id'] ?? null, 'sku' => $it['sku'] ?? null, 'product_id' => $it['product_id'] ?? null,
                'variant_id' => $it['variant_id'] ?? null, 'quantity' => $it['quantity'] ?? '0', 'unit_price' => $it['unit_price'] ?? '0.00', 'mapping' => ($it['product_id'] ?? null) !== null ? 'mapped' : 'unmapped']);
        }
        return $id;
    }

    /** Counts for the dashboard / import page. @return array<string, int> */
    public function counts(): array
    {
        return ['open_errors' => (int) $this->db->scalar("SELECT COUNT(*) FROM sales_order_import_errors WHERE status = 'open'"),
            'waiting' => (int) $this->db->scalar("SELECT COUNT(*) FROM ecommerce_order_imports WHERE import_status = 'pending_ingestion'"),
            'review' => (int) $this->db->scalar("SELECT COUNT(*) FROM ecommerce_order_imports WHERE import_status = 'needs_review'"),
            'imported' => (int) $this->db->scalar("SELECT COUNT(*) FROM sales_orders WHERE order_source = 'marketplace'")];
    }

    // ---------------------------------------------------------------- internals

    /** A marketplace import that already has an order: record it, never overwrite the order. @param array<string, mixed> $order @param array<string, mixed> $import @param array<string, mixed> $i */
    private function recordUpdate(array $order, array $import, array $i): string
    {
        $last = (int) $this->db->scalar("SELECT MAX(source_revision) FROM sales_order_imports WHERE sales_order_id = ?", [$order['id']]);
        $rev = (int) ($import['revision'] ?? 1);
        $cancelled = in_array(strtolower((string) ($import['order_status'] ?? '')), ['cancelled', 'canceled'], true);
        if ($rev > $last) {
            $this->history($import, $i, (int) $order['id'], 'update_recorded', 'Marketplace revision ' . $rev . ' (status ' . ($import['order_status'] ?? '?') . ') recorded; the ERP order was not changed'
                . ((int) $order['manually_modified'] ? ' because it was corrected in the ERP' : '') . '.');
            $svc = new SalesOrderService($this->db);
            $svc->activityLog((int) $order['id'], 'marketplace_update', 'The marketplace sent revision ' . $rev . ' of this order (status ' . ($import['order_status'] ?? '?') . '). Review and change the order if needed.', $this->actor);
            if ($cancelled && !(int) $order['external_cancelled']) {
                $this->db->update('sales_orders', ['external_cancelled' => 1, 'updated_at' => now()], ['id' => $order['id']]);
                $svc->activityLog((int) $order['id'], 'marketplace_cancelled', 'The marketplace reports this order as cancelled. Cancel it in the ERP (with approval if confirmed) — external references are kept.', $this->actor);
            }
        } else {
            $this->history($import, $i, (int) $order['id'], 'already_imported', 'Already imported as ' . $order['order_number'] . '; no new order created.');
        }
        $this->resolveErrors((int) $import['id'], 'Order ' . $order['order_number'] . ' exists');
        return (string) $order['order_number'];
    }

    /** Record exceptions from a Phase 8C "needs review" import. @param array<string, mixed> $o */
    private function recordReview(array $o): int
    {
        if ($this->db->scalar("SELECT 1 FROM sales_order_import_errors WHERE ecommerce_order_import_id = ? AND status = 'open'", [$o['id']])) {
            return 0; // already in the exception queue with its reasons
        }
        $problems = [];
        foreach (preg_split('/\R/', (string) ($o['validation_errors'] ?? '')) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^Item "(.+)" has no approved product mapping\.$/', $line, $m) === 1) {
                $problems[] = ['unmapped_sku', $m[1], 'Marketplace SKU ' . $m[1] . ' has no approved product mapping — map it in Product mapping, then retry.'];
            } elseif (str_contains($line, 'GST registration')) {
                $problems[] = ['missing_gst_registration', null, $line];
            } elseif (str_contains($line, 'warehouse')) {
                $problems[] = ['missing_warehouse', null, $line];
            } else {
                $problems[] = ['validation', null, $line];
            }
        }
        if ($problems === []) {
            $problems[] = ['other', null, 'The marketplace import needs review in Order sync.'];
        }
        $i = ['platform_id' => $o['platform_id'] ?? null, 'seller_account_id' => $o['seller_account_id'] ?? null];
        return $this->exception($o, $i, $problems);
    }

    /** @param array<string, mixed> $import @param array<string, mixed> $i @param list<array{0: string, 1: ?string, 2: string}> $problems */
    private function exception(array $import, array $i, array $problems): int
    {
        $grouped = [];
        foreach ($problems as [$type, $sku, $msg]) {
            $k = $type . "\0" . ($sku ?? '');
            $grouped[$k] = isset($grouped[$k]) ? [$type, $sku, $grouped[$k][2] . ' ' . $msg] : [$type, $sku, $msg];
        }
        $problems = array_values($grouped);
        $new = 0;
        $importId = null;
        foreach ($problems as [$type, $sku, $msg]) {
            $key = mb_substr($import['id'] . ':' . $type . ':' . ($sku ?? ''), 0, 191);
            $open = $this->db->first('SELECT id FROM sales_order_import_errors WHERE open_key = ?', [$key]);
            if ($open !== null) {
                $this->db->update('sales_order_import_errors', ['message' => mb_substr($msg, 0, 500), 'updated_at' => now()], ['id' => $open['id']]);
                continue;
            }
            $importId ??= $this->history($import, $i, null, 'exception', implode(' ', array_column($problems, 2)));
            $this->db->insert('sales_order_import_errors', ['ecommerce_order_import_id' => $import['id'], 'import_id' => $importId, 'external_order_id' => mb_substr((string) $import['external_order_id'], 0, 100),
                'error_type' => isset(self::ERROR_TYPES[$type]) ? $type : 'other', 'sku' => $sku !== null ? mb_substr($sku, 0, 100) : null, 'message' => mb_substr($msg, 0, 500), 'status' => 'open',
                'open_key' => $key, 'created_at' => now(), 'updated_at' => now()]);
            $new++;
        }
        return $new;
    }

    private function resolveErrors(int $importId, string $note): void
    {
        $this->db->execute("UPDATE sales_order_import_errors SET status = 'resolved', open_key = NULL, resolution_note = ?, resolved_by = ?, resolved_at = ?, updated_at = ?
            WHERE ecommerce_order_import_id = ? AND status = 'open'", [mb_substr($note, 0, 255), $this->actor['id'] ?? null, now(), now(), $importId]);
    }
}
