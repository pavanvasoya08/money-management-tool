<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\AuthorizationException;
use App\Exceptions\DomainRuleException;
use App\Exceptions\HttpException;
use App\Exceptions\ValidationException;
use App\Services\Approval\ApprovalEngine;
use App\Services\Inventory\ProductInventoryService;
use App\Services\Inventory\ReservationService;
use App\Services\Inventory\StockQueryService;
use App\Services\Product\PricingService;
use App\Services\Product\ProductService;
use App\Services\Product\TaxConfigService;
use App\Support\BusinessDate;
use App\Support\Money;
use App\Support\Percent;
use App\Support\Qty;
use App\Support\SalesView;
use App\Support\Uuid;

/**
 * The central sales order service — every order, manual or imported, is created and changed here.
 *
 * - Totals are always recalculated on the server (OrderCalculator); browser totals are never read.
 * - Tax comes from the Phase 6 product tax configuration for the order's GST registration and date, split by the
 *   place of supply (Phase 4 states). Missing or ambiguous tax blocks confirmation until fixed or overridden by an
 *   authorised user (with approval). This is not a GST compliance engine (Phase 13).
 * - Three separate statuses: order, payment and fulfilment, with controlled transitions and full history.
 * - Confirming reserves stock through the Phase 7 ReservationService (no second ledger, no stock deduction —
 *   dispatch is Phase 9B). Cancelling releases those reservations. Confirmed orders are never deleted.
 * - Approvals (Phase 2 engine): exceptions (discount limit, price below minimum, price / tax overrides), value
 *   (thresholds on the confirmation workflow), changes to confirmed orders, cancellations.
 */
final class SalesOrderService
{
    public const MODULE = 'sales_orders';
    public const SOURCES = ['manual' => 'Manual ERP order', 'marketplace' => 'Marketplace', 'website' => 'Own website', 'offline' => 'Offline sale', 'other' => 'Other custom platform'];
    public const STATUSES = ['draft' => 'Draft', 'pending_confirmation' => 'Pending confirmation', 'confirmed' => 'Confirmed', 'on_hold' => 'On hold', 'processing' => 'Processing',
        'ready_for_fulfillment' => 'Ready for fulfillment', 'partially_fulfilled' => 'Partially fulfilled', 'fulfilled' => 'Fulfilled', 'cancelled' => 'Cancelled', 'rejected' => 'Rejected'];
    public const PAYMENT = ['unpaid' => 'Unpaid', 'partially_paid' => 'Partially paid', 'paid' => 'Paid', 'payment_pending' => 'Payment pending', 'failed' => 'Failed',
        'refunded' => 'Refunded (Phase 10)', 'partially_refunded' => 'Partially refunded (Phase 10)'];
    public const PAYMENT_SETTABLE = ['unpaid', 'partially_paid', 'paid', 'payment_pending', 'failed'];
    public const FULFILLMENT = ['not_started' => 'Not started', 'pending' => 'Pending', 'partially_fulfilled' => 'Partially fulfilled', 'fulfilled' => 'Fulfilled', 'cancelled' => 'Cancelled'];
    /** Allowed order-status transitions (9B posts partially_fulfilled / fulfilled). */
    public const TRANSITIONS = [
        'draft' => ['pending_confirmation', 'confirmed', 'cancelled'],
        'pending_confirmation' => ['confirmed', 'rejected', 'draft', 'cancelled'],
        'confirmed' => ['processing', 'on_hold', 'cancelled', 'partially_fulfilled', 'fulfilled'],
        'processing' => ['ready_for_fulfillment', 'on_hold', 'cancelled', 'partially_fulfilled', 'fulfilled'],
        'ready_for_fulfillment' => ['processing', 'on_hold', 'cancelled', 'partially_fulfilled', 'fulfilled'],
        'on_hold' => ['confirmed', 'processing', 'ready_for_fulfillment', 'cancelled'],
        'rejected' => ['draft', 'cancelled'],
        'partially_fulfilled' => ['fulfilled'],
        'fulfilled' => [],
        'cancelled' => [],
    ];
    public const OPEN = ['confirmed', 'processing', 'ready_for_fulfillment', 'on_hold'];
    public const REASONS = ['discount_limit' => 'Discount above the limit', 'below_minimum_price' => 'Price below the minimum selling price', 'price_override' => 'Selling price overridden',
        'tax_override' => 'Tax rate overridden'];
    public const SUBJECT = 'sales_order';
    public const SUBJECT_CHANGE = 'sales_order_change';
    public const SUBJECT_CANCEL = 'sales_order_cancel';

    /** Message of the last failed automatic step (e.g. stock could not be reserved after an approval). */
    public static ?string $lastFailure = null;

    public function __construct(private readonly Database $db)
    {
    }

    /** Registered once per process, even when the approval engine is rebuilt. */
    private static bool $listening = false;

    public static function registerApprovalListener(): void
    {
        if (self::$listening) {
            return;
        }
        self::$listening = true;
        foreach ([self::SUBJECT, self::SUBJECT_CHANGE, self::SUBJECT_CANCEL] as $subject) {
            ApprovalEngine::onDecision($subject, static function (array $request, string $status): void {
                (new self(App::db()))->applyDecision($request, $status);
            });
        }
    }

    // ================================================================ reading

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->first(self::SELECT . ' WHERE o.id = ?', [$id]);
    }

    /** Within the user's record scope (404 outside). @param array<string, mixed> $user @return array<string, mixed> */
    public function findFor(int $id, array $user): array
    {
        $o = $this->find($id);
        if ($o === null || !App::dataAccess()->canAccess($user, self::MODULE, $id)) {
            throw new HttpException(404, 'Order not found.');
        }
        return $o;
    }

    /** @return list<array<string, mixed>> */
    public function items(int $orderId): array
    {
        return $this->db->select('SELECT i.*, w.code AS warehouse_code, w.name AS warehouse_name FROM sales_order_items i LEFT JOIN warehouses w ON w.id = i.warehouse_id
            WHERE i.order_id = ? ORDER BY i.line_no', [$orderId]);
    }

    /** @return array<int, list<array<string, mixed>>> item id => tax rows */
    public function itemTaxes(int $orderId): array
    {
        $out = [];
        foreach ($this->db->select('SELECT t.* FROM sales_order_item_taxes t JOIN sales_order_items i ON i.id = t.item_id WHERE i.order_id = ? ORDER BY t.item_id, t.tax_type', [$orderId]) as $r) {
            $out[(int) $r['item_id']][] = $r;
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function allocations(int $orderId): array
    {
        return $this->db->select('SELECT a.*, w.code AS warehouse_code, w.name AS warehouse_name, i.line_no, i.product_name, i.sku, r.reservation_no, r.status AS reservation_status
            FROM sales_order_warehouse_allocations a JOIN sales_order_items i ON i.id = a.item_id JOIN warehouses w ON w.id = a.warehouse_id
            LEFT JOIN inventory_reservations r ON r.id = a.reservation_id WHERE a.order_id = ? ORDER BY i.line_no, w.code', [$orderId]);
    }

    /**
     * Stock picture per item: physical (sellable) and reserved stock in the allocated warehouses, what is free to sell,
     * what this order holds, and what is still to be fulfilled. @return list<array<string, mixed>>
     */
    public function stock(array $order): array
    {
        $out = [];
        $q = new StockQueryService($this->db);
        $allocs = [];
        foreach ($this->allocations((int) $order['id']) as $a) {
            $allocs[(int) $a['item_id']][] = $a;
        }
        foreach ($this->items((int) $order['id']) as $i) {
            $wh = array_map(static fn ($a) => (int) $a['warehouse_id'], $allocs[(int) $i['id']] ?? []) ?: array_filter([(int) ($i['warehouse_id'] ?? $order['warehouse_id'] ?? 0)]);
            $stockVariant = $this->stockVariant((int) $i['product_id'], $i['variant_id'] !== null ? (int) $i['variant_id'] : null);
            $s = (int) $i['tracks_inventory'] && $wh !== [] ? $q->availableFor((int) $i['product_id'], $stockVariant, array_values($wh)) : null;
            $held = 0;
            foreach ($allocs[(int) $i['id']] ?? [] as $a) {
                $held += $a['status'] === 'reserved' ? Qty::fromDb($a['quantity']) : 0;
            }
            $out[] = ['item' => $i, 'tracks' => (bool) (int) $i['tracks_inventory'], 'physical' => $s['sellable'] ?? null, 'reserved' => $s['reserved'] ?? null,
                'available' => $s !== null ? $s['available'] : null, 'held_by_order' => $held, 'pending' => Qty::fromDb($i['quantity']) - Qty::fromDb($i['fulfilled_quantity'])];
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function statusHistory(int $orderId): array
    {
        return $this->db->select('SELECT h.*, u.name AS user_name FROM sales_order_status_history h LEFT JOIN users u ON u.id = h.user_id WHERE h.order_id = ? ORDER BY h.id', [$orderId]);
    }

    /** @return list<array<string, mixed>> */
    public function activity(int $orderId): array
    {
        return $this->db->select('SELECT h.*, u.name AS user_name FROM sales_order_activity_history h LEFT JOIN users u ON u.id = h.user_id WHERE h.order_id = ? ORDER BY h.id DESC LIMIT 500', [$orderId]);
    }

    /**
     * Server-side filtered, paginated list. Searching by mobile only works for users who may see contact details.
     * @param array<string, mixed> $user @param array<string, mixed> $f @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function list(array $user, array $f, int $page = 1, int $per = 25): array
    {
        [$w, $p] = App::dataAccess()->constrain($user, self::MODULE, 'o');
        $map = ['source' => 'o.order_source', 'platform' => 'o.platform_id', 'account' => 'o.seller_account_id', 'customer' => 'o.customer_id', 'gst' => 'o.gst_registration_id',
            'warehouse' => 'o.warehouse_id', 'status' => 'o.status', 'payment' => 'o.payment_status', 'fulfillment' => 'o.fulfillment_status'];
        foreach ($map as $k => $col) {
            if (($f[$k] ?? '') !== '') {
                $w .= " AND {$col} = ?";
                $p[] = $f[$k];
            }
        }
        if (($f['from'] ?? '') !== '' && BusinessDate::isValid((string) $f['from'])) {
            $w .= ' AND o.order_date >= ?';
            $p[] = $f['from'];
        }
        if (($f['to'] ?? '') !== '' && BusinessDate::isValid((string) $f['to'])) {
            $w .= ' AND o.order_date <= ?';
            $p[] = $f['to'];
        }
        foreach (['min' => '>=', 'max' => '<='] as $k => $op) {
            if (($f[$k] ?? '') !== '' && Money::isValidInput((string) $f[$k])) {
                $w .= " AND o.grand_total {$op} ?";
                $p[] = Money::toDb(Money::parse((string) $f[$k]));
            }
        }
        if (($f['q'] ?? '') !== '') {
            $q = trim((string) $f['q']);
            $like = '%' . $q . '%';
            $parts = ['o.order_number LIKE ?', 'o.external_order_id LIKE ?', 'p.name LIKE ?', 'sa.name LIKE ?',
                'EXISTS (SELECT 1 FROM sales_order_items si WHERE si.order_id = o.id AND (si.sku LIKE ? OR si.product_name LIKE ?))'];
            array_push($p, $like, $like, $like, $like, $like, $like);
            if (App::gate()->allows($user, self::MODULE . '.view_customer_details')) {
                $parts[] = 'c.name LIKE ?';
                $parts[] = 'c.business_name LIKE ?';
                array_push($p, $like, $like);
            }
            if (SalesView::canSeeSensitive($user, 'customer_phone') && ($mk = CustomerService::mobileKey($q)) !== null && strlen($mk) >= 6) {
                $parts[] = 'c.mobile_key LIKE ?';
                $p[] = '%' . $mk . '%';
            }
            $w .= ' AND (' . implode(' OR ', $parts) . ')';
        }
        $from = ' FROM sales_orders o LEFT JOIN sales_customers c ON c.id = o.customer_id LEFT JOIN ecommerce_platforms p ON p.id = o.platform_id
            LEFT JOIN ecommerce_seller_accounts sa ON sa.id = o.seller_account_id LEFT JOIN gst_registrations g ON g.id = o.gst_registration_id LEFT JOIN warehouses w ON w.id = o.warehouse_id';
        $total = (int) $this->db->scalar("SELECT COUNT(*) {$from} WHERE {$w}", $p);
        $rows = $this->db->select("SELECT o.id, o.order_number, o.order_source, o.external_order_id, o.order_date, o.status, o.payment_status, o.fulfillment_status, o.grand_total, o.currency,
                o.total_quantity, o.tax_status, o.created_by, c.name AS customer_name, c.mobile AS customer_phone, c.email AS customer_email, p.name AS platform_name, sa.name AS account_name,
                g.gstin, w.code AS warehouse_code, (SELECT COUNT(*) FROM sales_order_items si WHERE si.order_id = o.id) AS item_count
            {$from} WHERE {$w} ORDER BY o.order_date DESC, o.id DESC LIMIT " . max(1, min(500, $per)) . ' OFFSET ' . max(0, ($page - 1) * $per), $p);
        return ['rows' => $rows, 'total' => $total];
    }

    // ================================================================ creating and editing drafts

    /**
     * Validate and price an order without saving it. $ctx['import'] = true for marketplace imports (marketplace prices are
     * the source, no price / discount permission checks). @param array<string, mixed> $data @param array<string, mixed> $user
     * @return array{header: array<string, mixed>, items: list<array<string, mixed>>, calc: array<string, mixed>, reasons: list<string>, review: list<string>}
     */
    public function prepare(array $data, array $user, ?array $existing = null, array $ctx = []): array
    {
        $import = !empty($ctx['import']);
        $can = fn (string $a): bool => $import || App::gate()->allows($user, self::MODULE . '.' . $a);
        $source = (string) ($data['order_source'] ?? $existing['order_source'] ?? 'manual');
        if (!isset(self::SOURCES[$source]) || ($source === 'marketplace' && !$import && ($existing['order_source'] ?? '') !== 'marketplace')) {
            throw ValidationException::withMessage('order_source', 'Choose the order source. Marketplace orders come from the import queue.');
        }
        $date = trim((string) ($data['order_date'] ?? '')) ?: BusinessDate::today();
        if (!BusinessDate::isValid($date)) {
            throw ValidationException::withMessage('order_date', 'Enter a valid order date.');
        }
        $due = trim((string) ($data['requested_delivery_date'] ?? ''));
        if ($due !== '' && (!BusinessDate::isValid($due) || $due < $date)) {
            throw ValidationException::withMessage('requested_delivery_date', 'The requested delivery date must be on or after the order date.');
        }
        $platform = self::intOrNull($data['platform_id'] ?? null);
        $account = self::intOrNull($data['seller_account_id'] ?? null);
        $acc = null;
        if ($account !== null) {
            $acc = $this->db->first('SELECT * FROM ecommerce_seller_accounts WHERE id = ?', [$account]);
            if ($acc === null || $acc['account_status'] === 'archived') {
                throw ValidationException::withMessage('seller_account_id', 'Choose an active seller account.');
            }
            $platform ??= (int) $acc['platform_id'];
            if ((int) $acc['platform_id'] !== $platform) {
                throw ValidationException::withMessage('seller_account_id', 'The seller account belongs to another platform.');
            }
            $allowed = App::dataAccess()->allowedResourceIds($user, self::MODULE, 'seller_account');
            if (!$import && $allowed !== null && !in_array($account, $allowed, true) && $account !== (int) ($existing['seller_account_id'] ?? 0)) {
                throw ValidationException::withMessage('seller_account_id', 'This seller account is not assigned to you.');
            }
        }
        if ($platform !== null && !$this->db->scalar("SELECT 1 FROM ecommerce_platforms WHERE id = ? AND status <> 'archived'", [$platform])) {
            throw ValidationException::withMessage('platform_id', 'Choose an active platform.');
        }
        $customerId = self::intOrNull($data['customer_id'] ?? null);
        $customer = $customerId !== null ? $this->db->first("SELECT * FROM sales_customers WHERE id = ? AND status = 'active'", [$customerId]) : null;
        if ($customerId !== null && $customer === null) {
            throw ValidationException::withMessage('customer_id', 'Choose an active customer.');
        }
        $addr = function (string $key, string $type) use ($data, $customerId): ?array {
            $id = self::intOrNull($data[$key] ?? null);
            if ($id === null) {
                return $customerId === null ? null : $this->db->first("SELECT a.*, s.name AS state_name, s.code AS state_code FROM sales_customer_addresses a LEFT JOIN gst_states s ON s.id = a.state_id
                    WHERE a.customer_id = ? AND a.address_type = ? AND a.status = 'active' ORDER BY a.is_default DESC, a.id LIMIT 1", [$customerId, $type]);
            }
            $a = $this->db->first("SELECT a.*, s.name AS state_name, s.code AS state_code FROM sales_customer_addresses a LEFT JOIN gst_states s ON s.id = a.state_id WHERE a.id = ? AND a.customer_id = ? AND a.status = 'active'", [$id, (int) $customerId]);
            if ($a === null) {
                throw ValidationException::withMessage($key, 'Choose an address of this customer.');
            }
            return $a;
        };
        $billing = $addr('billing_address_id', 'billing');
        $shipping = $addr('shipping_address_id', 'shipping');
        $gstId = self::intOrNull($data['gst_registration_id'] ?? null) ?? ($acc['default_gst_registration_id'] ?? null);
        $gst = null;
        if ($gstId !== null) {
            $gst = $this->db->first("SELECT g.id, g.gstin, g.status, s.code AS state_code, s.id AS state_id FROM gst_registrations g LEFT JOIN gst_states s ON s.id = g.state_id WHERE g.id = ?", [(int) $gstId]);
            if ($gst === null || !in_array($gst['status'], ['active'], true)) {
                throw ValidationException::withMessage('gst_registration_id', 'Choose an active GST registration.');
            }
        }
        $activity = self::intOrNull($data['business_activity_id'] ?? null);
        if ($activity !== null && !$this->db->scalar('SELECT 1 FROM gst_business_activities WHERE id = ? AND is_active = 1', [$activity])) {
            throw ValidationException::withMessage('business_activity_id', 'Choose an active business activity.');
        }
        $warehouse = self::intOrNull($data['warehouse_id'] ?? null) ?? ($acc['default_warehouse_id'] ?? null);
        if ($warehouse !== null && !$this->db->scalar("SELECT 1 FROM warehouses WHERE id = ? AND status = 'active'", [(int) $warehouse])) {
            throw ValidationException::withMessage('warehouse_id', 'Choose an active warehouse.');
        }
        $currency = strtoupper(trim((string) ($data['currency'] ?? 'INR')) ?: 'INR');
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            throw ValidationException::withMessage('currency', 'Use a 3-letter currency code.');
        }
        $posState = $shipping['state_id'] ?? $billing['state_id'] ?? null;
        $posCode = $shipping['state_code'] ?? $billing['state_code'] ?? null;
        $supply = $gst === null || $posCode === null || $gst['state_code'] === null ? 'unknown' : ($gst['state_code'] === $posCode ? 'intra_state' : 'inter_state');

        $review = [];
        $reasons = [];
        $limit = trim((string) App::settings()->get('sales_max_discount_percent', '10'));
        $maxDisc = Percent::isValidInput($limit) ? Percent::parse($limit) : 10 * Percent::SCALE;
        $pricing = new PricingService($this->db);
        $taxes = new TaxConfigService($this->db);
        $inv = new ProductInventoryService($this->db);
        $items = [];
        $calcLines = [];
        $n = 0;
        foreach ((array) ($data['items'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            [$pid, $vid] = self::parseItem($raw);
            if ($pid === 0) {
                continue;
            }
            $n++;
            $p = $this->db->first('SELECT * FROM products WHERE id = ?', [$pid]);
            if ($p === null) {
                throw ValidationException::withMessage("items.{$n}.item", "Line {$n}: choose a product.");
            }
            $v = $vid !== null ? $this->db->first('SELECT * FROM product_variants WHERE id = ? AND product_id = ?', [$vid, $pid]) : null;
            if ($vid !== null && $v === null) {
                throw ValidationException::withMessage("items.{$n}.item", "Line {$n}: choose a variant of the product.");
            }
            if ($vid === null && $this->db->scalar("SELECT 1 FROM product_variants WHERE product_id = ? AND status = 'active'", [$pid])) {
                throw ValidationException::withMessage("items.{$n}.item", "Line {$n}: {$p['name']} has variants — choose one.");
            }
            try {
                ProductService::assertUsable($p, $v);
            } catch (DomainRuleException $e) {
                throw ValidationException::withMessage("items.{$n}.item", "Line {$n}: " . $e->getMessage());
            }
            $cfg = $inv->config($pid);
            $qty = Qty::parse(trim((string) ($raw['quantity'] ?? '')), $cfg['decimals']);
            if ($qty === null || $qty <= 0) {
                throw ValidationException::withMessage("items.{$n}.quantity", "Line {$n}: enter a quantity greater than 0 (up to {$cfg['decimals']} decimals for {$cfg['unit_name']}).");
            }
            $list = $pricing->priceOn($pid, $vid, 'standard_selling', $date) ?? ($vid !== null ? $pricing->priceOn($pid, null, 'standard_selling', $date) : null);
            $min = $pricing->priceOn($pid, $vid, 'minimum_selling', $date) ?? ($vid !== null ? $pricing->priceOn($pid, null, 'minimum_selling', $date) : null);
            $priceIn = trim((string) ($raw['unit_price'] ?? ''));
            if ($priceIn === '') {
                if ($list === null) {
                    throw ValidationException::withMessage("items.{$n}.unit_price", "Line {$n}: {$p['name']} has no standard selling price — enter the price.");
                }
                $price = Money::fromDb($list['amount']);
            } elseif (!Money::isValidInput($priceIn)) {
                throw ValidationException::withMessage("items.{$n}.unit_price", "Line {$n}: enter a valid price (up to 2 decimals).");
            } else {
                $price = Money::parse($priceIn);
            }
            $listP = $list !== null ? Money::fromDb($list['amount']) : null;
            $overridden = !$import && $listP !== null && $price !== $listP;
            if ($overridden && !$can('override_pricing')) {
                throw ValidationException::withMessage("items.{$n}.unit_price", "Line {$n}: the standard selling price is " . Money::format($listP) . '. Changing it needs the "override pricing" permission.');
            }
            if ($overridden) {
                $reasons[] = 'price_override';
            }
            if (!$import && $min !== null && $price < Money::fromDb($min['amount'])) {
                $reasons[] = 'below_minimum_price';
            }
            [$dType, $dPct, $dAmt] = self::discount((string) ($raw['discount_type'] ?? 'none'), (string) ($raw['discount_value'] ?? ''), "items.{$n}.discount");
            if ($dType !== 'none' && !$can('manage_discounts')) {
                throw ValidationException::withMessage("items.{$n}.discount", 'Giving discounts needs the "manage discounts" permission.');
            }
            // Tax: configuration first; an override needs permission, a reason and approval.
            $ovr = trim((string) ($raw['tax_rate_override'] ?? ''));
            $tax = ['applicability' => 'unknown', 'rate' => 0, 'cess' => 0, 'inclusion' => 'exclusive', 'source' => 'missing', 'config_id' => null, 'hsn' => null, 'override_reason' => null];
            $conf = $taxes->resolve($pid, $vid, $gstId !== null ? (int) $gstId : null, $date);
            if ($conf !== null) {
                $tax = ['applicability' => (string) $conf['applicability'], 'rate' => $conf['rate_percent'] !== null ? Percent::fromDb($conf['rate_percent']) : 0,
                    'cess' => $conf['cess_rate'] !== null ? Percent::fromDb($conf['cess_rate']) : 0, 'inclusion' => (string) $conf['price_inclusion'], 'source' => 'config',
                    'config_id' => (int) $conf['id'], 'hsn' => $conf['hsn_code'] ?? $conf['sac_code'] ?? null, 'override_reason' => null];
                if ($tax['applicability'] === 'taxable' && $conf['rate_percent'] === null) {
                    $tax['applicability'] = 'unknown';
                    $tax['source'] = 'missing';
                }
            }
            if ($ovr !== '') {
                if (!$can('override_tax')) {
                    throw ValidationException::withMessage("items.{$n}.tax_rate_override", 'Overriding tax needs the "override tax" permission.');
                }
                if (!Percent::isValidInput($ovr) || Percent::parse($ovr) > 100 * Percent::SCALE) {
                    throw ValidationException::withMessage("items.{$n}.tax_rate_override", "Line {$n}: enter the GST rate in percent (e.g. 18).");
                }
                $why = trim((string) ($raw['tax_override_reason'] ?? ''));
                if ($why === '') {
                    throw ValidationException::withMessage("items.{$n}.tax_override_reason", "Line {$n}: give the reason for the tax override.");
                }
                $tax = ['applicability' => 'taxable', 'rate' => Percent::parse($ovr), 'cess' => 0, 'inclusion' => (string) ($raw['price_inclusion'] ?? $tax['inclusion']) === 'inclusive' ? 'inclusive' : 'exclusive',
                    'source' => 'override', 'config_id' => $tax['config_id'], 'hsn' => $tax['hsn'], 'override_reason' => mb_substr($why, 0, 255)];
                $reasons[] = 'tax_override';
            }
            if ($tax['applicability'] === 'unknown') {
                $review[] = "Line {$n}: {$p['name']} has no tax configuration for this GST registration and date.";
            }
            $whItem = self::intOrNull($raw['warehouse_id'] ?? null) ?? ($warehouse !== null ? (int) $warehouse : null);
            if ($whItem !== null && !$this->db->scalar("SELECT 1 FROM warehouses WHERE id = ? AND status = 'active'", [$whItem])) {
                throw ValidationException::withMessage("items.{$n}.warehouse_id", "Line {$n}: choose an active warehouse.");
            }
            $tracks = (bool) $cfg['tracks'];
            $desc = trim((string) ($raw['description'] ?? '')) ?: (string) ($p['short_description'] ?? '');
            $items[] = ['product_id' => $pid, 'variant_id' => $vid, 'sku' => $v['sku'] ?? $p['sku'], 'product_name' => mb_substr($p['name'] . ($v !== null ? ' — ' . $v['name'] : ''), 0, 255),
                'description' => $desc !== '' ? mb_substr($desc, 0, 500) : null, 'hsn_code' => $tax['hsn'] !== null ? mb_substr((string) $tax['hsn'], 0, 8) : null, 'unit' => (string) $p['unit'],
                'quantity' => $qty, 'unit_price' => $price, 'list_price' => $listP, 'price_overridden' => $overridden, 'discount_type' => $dType, 'discount_percent' => $dPct,
                'tax' => $tax, 'warehouse_id' => $whItem, 'tracks_inventory' => $tracks,
                'source_unit_price' => isset($raw['source_unit_price']) ? (int) $raw['source_unit_price'] : null, 'source_tax_amount' => isset($raw['source_tax_amount']) ? (int) $raw['source_tax_amount'] : null];
            $calcLines[] = ['quantity' => $qty, 'unit_price' => $price, 'discount_type' => $dType, 'discount_percent' => $dPct, 'discount_amount' => $dAmt,
                'applicability' => $tax['applicability'], 'rate' => $tax['rate'], 'cess' => $tax['cess'], 'inclusion' => $tax['inclusion']];
        }
        if ($items === []) {
            throw ValidationException::withMessage('items', 'Add at least one item.');
        }
        [$oType, $oPct, $oAmt] = self::discount((string) ($data['order_discount_type'] ?? 'none'), (string) ($data['order_discount_value'] ?? ''), 'order_discount_value');
        if ($oType !== 'none' && !$can('manage_discounts')) {
            throw ValidationException::withMessage('order_discount_value', 'Giving discounts needs the "manage discounts" permission.');
        }
        $ship = self::money((string) ($data['shipping_charges'] ?? ''), 'shipping_charges');
        $other = self::money((string) ($data['other_charges'] ?? ''), 'other_charges');
        $calc = OrderCalculator::calculate($calcLines, ['discount_type' => $oType, 'discount_percent' => $oPct, 'discount_amount' => $oAmt, 'shipping' => $ship, 'other' => $other,
            'supply' => $supply, 'rounding' => (string) App::settings()->get('sales_rounding', 'nearest_rupee')]);
        // Discount limit: per line and for the order, as a share of the value it applies to.
        if (!$import) {
            foreach ($calc['lines'] as $l) {
                if ($l['gross'] > 0 && $l['discount'] * Percent::HUNDRED > $maxDisc * $l['gross']) {
                    $reasons[] = 'discount_limit';
                }
            }
            $base = $calc['totals']['items_gross'] - $calc['totals']['item_discount_total'];
            if ($base > 0 && ($calc['totals']['item_discount_total'] + $calc['totals']['order_discount_amount']) * Percent::HUNDRED > $maxDisc * $calc['totals']['items_gross']) {
                $reasons[] = 'discount_limit';
            }
        }
        if ($supply === 'unknown' && array_filter($items, static fn ($i) => $i['tax']['applicability'] === 'taxable' && $i['tax']['rate'] > 0)) {
            $review[] = $gst === null ? 'Choose the GST registration the order is supplied from.' : 'The place of supply is unknown — give the customer a shipping (or billing) address with a state.';
        }
        if ($currency !== 'INR') {
            $review[] = 'Orders in ' . $currency . ' are not taxed automatically in Phase 9A.';
        }
        $header = ['order_source' => $source, 'platform_id' => $platform, 'seller_account_id' => $account, 'customer_id' => $customerId,
            'billing_address_id' => $billing['id'] ?? null, 'shipping_address_id' => $shipping['id'] ?? null,
            'billing_snapshot' => $billing !== null ? self::snapshot($billing) : null, 'shipping_snapshot' => $shipping !== null ? self::snapshot($shipping) : null,
            'place_of_supply_state_id' => $posState, 'gst_registration_id' => $gstId !== null ? (int) $gstId : null, 'business_activity_id' => $activity, 'warehouse_id' => $warehouse !== null ? (int) $warehouse : null,
            'order_date' => $date, 'requested_delivery_date' => $due !== '' ? $due : null, 'currency' => $currency, 'supply_type' => $supply,
            'order_discount_type' => $oType, 'order_discount_percent' => $oType === 'percent' ? Percent::toDb((int) $oPct) : null,
            'other_charges_label' => trim((string) ($data['other_charges_label'] ?? '')) !== '' ? mb_substr(trim((string) $data['other_charges_label']), 0, 100) : null,
            'internal_notes' => self::text($data['internal_notes'] ?? null), 'customer_notes' => self::text($data['customer_notes'] ?? null),
            'external_order_id' => self::text($data['external_order_id'] ?? null, 100), 'tax_status' => $review !== [] ? 'review_required' : (in_array('tax_override', $reasons, true) ? 'overridden' : 'calculated')];
        return ['header' => $header, 'items' => $items, 'calc' => $calc, 'reasons' => array_values(array_unique($reasons)), 'review' => array_values(array_unique($review))];
    }

    /** Create a draft order. @param array<string, mixed> $data @param array<string, mixed> $user */
    public function create(array $data, array $user, array $ctx = []): int
    {
        $prep = $this->prepare($data, $user, null, $ctx);
        $id = $this->persist(null, $prep, $user, $ctx);
        $this->activityLog($id, 'created', 'Order created' . (!empty($ctx['import']) ? ' from marketplace import' : '') . ' — ' . count($prep['items']) . ' item(s), total ' . Money::format($prep['calc']['totals']['grand_total']), $user);
        $this->statusLog($id, 'order', null, 'draft', null, $user);
        App::activity()->log('sales.order_created', 'Created sales order ' . $this->db->scalar('SELECT order_number FROM sales_orders WHERE id = ?', [$id]), 'sales_order', $id, module: self::MODULE,
            newValues: ['source' => $prep['header']['order_source'], 'items' => count($prep['items'])]);
        return $id;
    }

    /** @param array<string, mixed> $order @param array<string, mixed> $data @param array<string, mixed> $user */
    public function updateDraft(array $order, array $data, array $user): void
    {
        if ($order['status'] !== 'draft') {
            throw new DomainRuleException('Only draft orders can be edited directly. Confirmed orders are changed through a change request.');
        }
        if (isset($data['version']) && (int) $data['version'] !== (int) $order['version']) {
            throw new DomainRuleException('This order was changed by someone else. Reload it and try again.');
        }
        if ($order['order_source'] === 'marketplace') {
            $data['order_source'] = 'marketplace';
            $data['platform_id'] = $order['platform_id'];
            $data['seller_account_id'] = $order['seller_account_id'];
            $data['external_order_id'] = $order['external_order_id'];
        }
        $data = $this->keepItemsUnlessAllowed($order, $data, $user);
        $prep = $this->prepare($data, $user, $order);
        $this->persist((int) $order['id'], $prep, $user, ['manual_change' => $order['order_source'] === 'marketplace']);
        $this->activityLog((int) $order['id'], 'draft_updated', 'Draft updated — total ' . Money::format($prep['calc']['totals']['grand_total']), $user,
            ['total' => $order['grand_total']], ['total' => Money::toDb($prep['calc']['totals']['grand_total'])]);
    }

    /** Users without manage_order_items keep the existing lines (they may still change the header). @param array<string, mixed> $data @param array<string, mixed> $user */
    private function keepItemsUnlessAllowed(array $order, array $data, array $user): array
    {
        if (App::gate()->allows($user, self::MODULE . '.manage_order_items')) {
            return $data;
        }
        $data['items'] = array_map(static fn (array $i): array => ['product_id' => (int) $i['product_id'], 'variant_id' => $i['variant_id'], 'quantity' => Qty::toInput(Qty::fromDb($i['quantity'])),
            'unit_price' => Money::toDb(Money::fromDb($i['unit_price'])), 'discount_type' => $i['discount_type'],
            'discount_value' => $i['discount_type'] === 'percent' ? Percent::format(Percent::fromDb($i['discount_percent'])) : ($i['discount_type'] === 'amount' ? Money::toDb(Money::fromDb($i['discount_amount'])) : ''),
            'tax_rate_override' => $i['tax_source'] === 'override' ? Percent::format(Percent::fromDb($i['tax_rate'])) : '', 'tax_override_reason' => $i['tax_override_reason'],
            'warehouse_id' => $i['warehouse_id'], 'description' => $i['description']], $this->items((int) $order['id']));
        return $data;
    }

    // ================================================================ confirmation and approvals

    /** @param array<string, mixed> $order @param array<string, mixed> $user */
    public function confirm(array $order, array $user): array
    {
        if ($order['status'] !== 'draft') {
            throw new DomainRuleException('Only draft orders can be confirmed.');
        }
        $this->assertReady($order);
        $reasons = (array) json_decode((string) ($order['approval_reasons'] ?? '[]'), true);
        self::$lastFailure = null;
        $stage = $reasons !== [] ? 'exception' : 'value';
        $this->submitStage($order, $stage, $user);
        $after = $this->find((int) $order['id']);
        if ($after['status'] === 'draft' && self::$lastFailure !== null) {
            throw new DomainRuleException(self::$lastFailure);
        }
        return $after;
    }

    /** Checks before confirmation: customer, GST registration, tax, warehouse. @param array<string, mixed> $order */
    public function assertReady(array $order): void
    {
        $problems = [];
        if ($order['customer_id'] === null) {
            $problems[] = 'choose a customer';
        }
        if ($order['gst_registration_id'] === null) {
            $problems[] = 'choose the GST registration';
        }
        if ($order['tax_status'] === 'review_required') {
            $problems[] = 'fix the tax review items (missing tax configuration or place of supply), or have an authorised user override the tax';
        }
        foreach ($this->items((int) $order['id']) as $i) {
            if ((int) $i['tracks_inventory'] && $i['warehouse_id'] === null && !$this->db->scalar('SELECT 1 FROM sales_order_warehouse_allocations WHERE item_id = ?', [$i['id']])) {
                $problems[] = "allocate a warehouse to line {$i['line_no']}";
            }
        }
        if ($problems !== []) {
            throw new DomainRuleException('Before confirming: ' . implode('; ', array_unique($problems)) . '.');
        }
    }

    /** @param array<string, mixed> $order @param array<string, mixed> $user */
    private function submitStage(array $order, string $stage, array $user): void
    {
        $this->db->update('sales_orders', ['status' => 'pending_confirmation', 'approval_stage' => $stage, 'updated_at' => now()], ['id' => $order['id']]);
        if ($order['status'] !== 'pending_confirmation') {
            $this->statusLog((int) $order['id'], 'order', (string) $order['status'], 'pending_confirmation', $stage === 'exception' ? 'Needs exception approval' : null, $user);
        }
        $workflow = $stage === 'exception' ? 'sales_order_exception' : 'sales_order_confirmation';
        try {
            $req = App::approvals()->submit($workflow, self::SUBJECT, (int) $order['id'], Money::toFloat(Money::fromDb($order['grand_total'])),
                ($stage === 'exception' ? 'Exception approval' : 'Confirm') . " sales order {$order['order_number']}", $user, self::MODULE . '.confirm');
        } catch (\Throwable $e) {
            $this->db->update('sales_orders', ['status' => 'draft', 'approval_stage' => null, 'updated_at' => now()], ['id' => $order['id']]);
            $this->statusLog((int) $order['id'], 'order', 'pending_confirmation', 'draft', 'Submission failed', $user);
            throw $e;
        }
        if ($req['status'] === 'pending') {
            $this->db->update('sales_orders', ['approval_request_id' => (int) $req['id']], ['id' => $order['id']]);
            $this->activityLog((int) $order['id'], 'approval_requested', ($stage === 'exception' ? 'Sent for exception approval: ' . implode(', ', array_map(static fn ($r) => self::REASONS[$r] ?? $r,
                (array) json_decode((string) ($order['approval_reasons'] ?? '[]'), true))) : 'Sent for confirmation approval') . '.', $user);
        }
    }

    /** Approval decisions for confirmations, changes and cancellations. @param array<string, mixed> $request */
    public function applyDecision(array $request, string $status): void
    {
        $order = $this->find((int) $request['subject_id']);
        if ($order === null || !in_array($status, ['approved', 'rejected', 'cancelled'], true)) {
            return;
        }
        $actor = $this->db->first('SELECT * FROM users WHERE id = ?', [(int) $request['requested_by']]) ?? ['id' => null, 'name' => 'System'];
        if ($status === 'cancelled') { // the requester withdrew the request
            if ($request['subject_type'] === self::SUBJECT && $order['status'] === 'pending_confirmation') {
                $this->db->update('sales_orders', ['status' => 'draft', 'approval_stage' => null, 'approval_request_id' => null, 'updated_at' => now()], ['id' => $order['id']]);
                $this->statusLog((int) $order['id'], 'order', 'pending_confirmation', 'draft', 'Approval request withdrawn', $actor);
            } elseif ($request['subject_type'] === self::SUBJECT_CHANGE && $order['approval_stage'] === 'modification') {
                $this->db->update('sales_orders', ['pending_change' => null, 'approval_stage' => null], ['id' => $order['id']]);
                $this->activityLog((int) $order['id'], 'change_withdrawn', 'Change request withdrawn.', $actor);
            } elseif ($request['subject_type'] === self::SUBJECT_CANCEL && $order['approval_stage'] === 'cancellation') {
                $this->db->update('sales_orders', ['approval_stage' => null, 'cancel_reason' => null], ['id' => $order['id']]);
                $this->activityLog((int) $order['id'], 'cancellation_withdrawn', 'Cancellation request withdrawn.', $actor);
            }
            return;
        }
        $decider = $this->db->first("SELECT u.* FROM approval_actions a JOIN users u ON u.id = a.acted_by WHERE a.request_id = ? AND a.action IN ('approved', 'rejected', 'approve', 'reject') ORDER BY a.id DESC LIMIT 1", [$request['id']]) ?? $actor;
        $note = (string) ($this->db->scalar("SELECT comment FROM approval_actions WHERE request_id = ? AND comment IS NOT NULL ORDER BY id DESC LIMIT 1", [$request['id']]) ?? '');
        if ($request['subject_type'] === self::SUBJECT) {
            $expected = $order['approval_stage'] === 'exception' ? 'sales_order_exception' : 'sales_order_confirmation';
            if ($order['status'] !== 'pending_confirmation' || DispatchService::workflowOf($this->db, $request) !== $expected) {
                return; // a decision on an earlier stage, already handled
            }
            if ($status === 'rejected') {
                $this->transition($order, 'rejected', 'Approval rejected' . ($note !== '' ? ': ' . $note : ''), $decider);
                $this->db->update('sales_orders', ['approval_stage' => null], ['id' => $order['id']]);
                return;
            }
            $this->activityLog((int) $order['id'], 'approved', ($order['approval_stage'] === 'exception' ? 'Exception approved' : 'Confirmation approved') . ' (request #' . $request['id'] . ').', $decider);
            if ($order['approval_stage'] === 'exception') {
                $this->submitStage($this->find((int) $order['id']), 'value', $actor);
                return;
            }
            try {
                $this->finalizeConfirmation($this->find((int) $order['id']), $actor);
            } catch (DomainRuleException | ValidationException $e) {
                self::$lastFailure = 'The order was approved, but ' . lcfirst($e->getMessage()) . ' It stays a draft — adjust it and confirm again.';
                $this->db->update('sales_orders', ['status' => 'draft', 'approval_stage' => null, 'updated_at' => now()], ['id' => $order['id']]);
                $this->statusLog((int) $order['id'], 'order', 'pending_confirmation', 'draft', mb_substr('Stock could not be reserved: ' . $e->getMessage(), 0, 255), $actor);
                $this->activityLog((int) $order['id'], 'confirmation_failed', self::$lastFailure, $actor);
            }
            return;
        }
        if ($request['subject_type'] === self::SUBJECT_CHANGE) {
            $change = (array) json_decode((string) ($order['pending_change'] ?? ''), true);
            if ($change === []) {
                return;
            }
            if ($status === 'rejected') {
                $this->db->update('sales_orders', ['pending_change' => null, 'approval_stage' => null], ['id' => $order['id']]);
                $this->activityLog((int) $order['id'], 'change_rejected', 'Change request rejected' . ($note !== '' ? ': ' . $note : '') . '.', $decider);
                return;
            }
            try {
                $this->applyChange($order, $change, $actor);
            } catch (DomainRuleException | ValidationException $e) {
                self::$lastFailure = 'The change was approved but could not be applied: ' . $e->getMessage();
                $this->db->update('sales_orders', ['pending_change' => null, 'approval_stage' => null], ['id' => $order['id']]);
                $this->activityLog((int) $order['id'], 'change_failed', self::$lastFailure, $actor);
            }
            return;
        }
        if ($request['subject_type'] === self::SUBJECT_CANCEL) {
            if ($order['approval_stage'] !== 'cancellation') {
                return; // already handled
            }
            if ($status === 'rejected') {
                $this->db->update('sales_orders', ['approval_stage' => null, 'cancel_reason' => null], ['id' => $order['id']]);
                $this->activityLog((int) $order['id'], 'cancellation_rejected', 'Cancellation rejected' . ($note !== '' ? ': ' . $note : '') . '.', $decider);
                return;
            }
            $this->doCancel($order, (string) ($order['cancel_reason'] ?? 'Cancellation approved'), $actor);
        }
    }

    /**
     * Reserve stock for every allocation and mark the order confirmed — one transaction, so either every
     * reservation exists or none does. Products that do not track inventory are allocated without reservation.
     * @param array<string, mixed> $order @param array<string, mixed> $actor
     */
    public function finalizeConfirmation(array $order, array $actor): void
    {
        $this->db->transaction(function () use ($order, $actor): void {
            $this->ensureAllocations($order);
            $this->reserveAllocations($order, $actor);
            $n = $this->db->execute("UPDATE sales_orders SET status = 'confirmed', fulfillment_status = 'pending', fulfillment_stage = 'pending', approval_stage = NULL, confirmed_by = ?, confirmed_at = ?, updated_at = ?, version = version + 1
                WHERE id = ? AND status IN ('draft', 'pending_confirmation')", [$actor['id'] ?? null, now(), now(), $order['id']]);
            if ($n !== 1) {
                throw new DomainRuleException('The order was changed by someone else.');
            }
            $this->statusLog((int) $order['id'], 'order', (string) $order['status'], 'confirmed', null, $actor);
            $this->statusLog((int) $order['id'], 'fulfillment', (string) $order['fulfillment_status'], 'pending', null, $actor);
        });
        $this->activityLog((int) $order['id'], 'confirmed', 'Order confirmed; stock reserved for ' . $this->db->scalar("SELECT COUNT(*) FROM sales_order_warehouse_allocations WHERE order_id = ? AND status = 'reserved'", [$order['id']]) . ' allocation(s).', $actor);
        App::activity()->log('sales.order_confirmed', "Confirmed sales order {$order['order_number']}", 'sales_order', (int) $order['id'], module: self::MODULE);
    }

    // ================================================================ status changes

    /** @param array<string, mixed> $order @param array<string, mixed> $user */
    public function transition(array $order, string $to, ?string $reason, array $user): void
    {
        $from = (string) $order['status'];
        if (!in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
            throw new DomainRuleException('An order that is ' . strtolower(self::STATUSES[$from]) . ' cannot become ' . strtolower(self::STATUSES[$to] ?? $to) . '.');
        }
        $set = ['status' => $to, 'updated_at' => now(), 'updated_by' => $user['id'] ?? null];
        if ($to === 'on_hold') {
            $set['status_before_hold'] = $from;
        }
        $n = $this->db->execute('UPDATE sales_orders SET ' . implode(', ', array_map(static fn ($k) => "{$k} = ?", array_keys($set))) . ', version = version + 1 WHERE id = ? AND status = ?',
            array_merge(array_values($set), [$order['id'], $from]));
        if ($n !== 1) {
            throw new DomainRuleException('The order was changed by someone else. Please reload.');
        }
        $this->statusLog((int) $order['id'], 'order', $from, $to, $reason, $user);
        App::activity()->log('sales.order_status', "Sales order {$order['order_number']}: {$from} → {$to}", 'sales_order', (int) $order['id'], module: self::MODULE,
            oldValues: ['status' => $from], newValues: ['status' => $to, 'reason' => $reason]);
    }

    /** @param array<string, mixed> $order @param array<string, mixed> $user */
    public function hold(array $order, string $reason, array $user): void
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessage('reason', 'A reason is required.');
        }
        if (!in_array($order['status'], ['confirmed', 'processing', 'ready_for_fulfillment'], true)) {
            throw new DomainRuleException('Only confirmed, processing or ready orders can be put on hold.');
        }
        $this->transition($order, 'on_hold', $reason, $user);
    }

    /** @param array<string, mixed> $order @param array<string, mixed> $user */
    public function releaseHold(array $order, string $note, array $user): void
    {
        if ($order['status'] !== 'on_hold') {
            throw new DomainRuleException('The order is not on hold.');
        }
        $to = in_array($order['status_before_hold'], ['confirmed', 'processing', 'ready_for_fulfillment'], true) ? (string) $order['status_before_hold'] : 'confirmed';
        $this->transition($order, $to, $note !== '' ? $note : 'Hold released', $user);
    }

    /** confirmed → processing → ready for fulfillment (and back). @param array<string, mixed> $order @param array<string, mixed> $user */
    public function advance(array $order, string $to, array $user): void
    {
        if (!in_array($to, ['processing', 'ready_for_fulfillment'], true)) {
            throw new DomainRuleException('Unknown step.');
        }
        $this->transition($order, $to, null, $user);
    }

    /** Back from rejected to draft so it can be corrected. @param array<string, mixed> $order @param array<string, mixed> $user */
    public function reopen(array $order, array $user): void
    {
        $this->transition($order, 'draft', 'Reopened for correction', $user);
    }

    /** @param array<string, mixed> $order @param array<string, mixed> $user */
    public function setPaymentStatus(array $order, string $to, string $note, array $user): void
    {
        if (!in_array($to, self::PAYMENT_SETTABLE, true)) {
            throw ValidationException::withMessage('payment_status', 'Choose a payment status. Refund statuses come from Phase 10.');
        }
        if (in_array($order['status'], ['cancelled', 'rejected'], true)) {
            throw new DomainRuleException('The order is ' . $order['status'] . '.');
        }
        if (trim($note) === '') {
            throw ValidationException::withMessage('note', 'Note where the payment information comes from.');
        }
        if ($to === $order['payment_status']) {
            return;
        }
        $this->db->update('sales_orders', ['payment_status' => $to, 'updated_by' => $user['id'], 'updated_at' => now()], ['id' => $order['id']]);
        $this->statusLog((int) $order['id'], 'payment', (string) $order['payment_status'], $to, $note, $user);
        App::activity()->log('sales.payment_status', "Payment status of {$order['order_number']}: {$order['payment_status']} → {$to}", 'sales_order', (int) $order['id'], module: self::MODULE);
    }

    // ================================================================ cancellation

    /**
     * Drafts and rejected orders are cancelled at once; pending orders after withdrawing the approval request;
     * confirmed orders through the cancellation approval, which then releases the reservations. Nothing is deleted
     * and no refund is created.
     * @param array<string, mixed> $order @param array<string, mixed> $user
     */
    public function cancel(array $order, string $reason, array $user): string
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessage('reason', 'A cancellation reason is required.');
        }
        if (Qty::fromDb($this->db->scalar('SELECT COALESCE(SUM(fulfilled_quantity), 0) FROM sales_order_items WHERE order_id = ?', [$order['id']])) > 0) {
            throw new DomainRuleException('Part of this order was already fulfilled; returns are handled in Phase 10.');
        }
        $this->assertNoDownstream($order, 'cancelled');
        if (in_array($order['status'], ['draft', 'rejected'], true)) {
            $this->doCancel($order, $reason, $user);
            return 'cancelled';
        }
        if ($order['status'] === 'pending_confirmation') {
            if ($order['approval_request_id'] !== null) {
                App::approvals()->cancel((int) $order['approval_request_id'], $user); // only the requester may withdraw
            }
            $this->doCancel($this->find((int) $order['id']), $reason, $user);
            return 'cancelled';
        }
        if (!in_array($order['status'], self::OPEN, true)) {
            throw new DomainRuleException('An order that is ' . strtolower(self::STATUSES[$order['status']]) . ' cannot be cancelled.');
        }
        if ($order['approval_stage'] === 'cancellation') {
            throw new DomainRuleException('A cancellation request is already waiting for approval.');
        }
        $this->db->update('sales_orders', ['approval_stage' => 'cancellation', 'cancel_reason' => mb_substr($reason, 0, 255)], ['id' => $order['id']]);
        try {
            $req = App::approvals()->submit('sales_order_cancellation', self::SUBJECT_CANCEL, (int) $order['id'], Money::toFloat(Money::fromDb($order['grand_total'])),
                "Cancel sales order {$order['order_number']}", $user, self::MODULE . '.cancel');
        } catch (\Throwable $e) {
            $this->db->update('sales_orders', ['approval_stage' => null, 'cancel_reason' => null], ['id' => $order['id']]);
            throw $e;
        }
        if ($req['status'] === 'pending') {
            $this->activityLog((int) $order['id'], 'cancellation_requested', 'Cancellation requested: ' . $reason, $user);
            return 'pending';
        }
        return 'cancelled';
    }

    /**
     * Phase 9B guard: an order with active invoices or dispatches cannot be cancelled or changed silently — cancel
     * the invoice / dispatch first. Picking lists and packages are cancelled together with the order (no stock moved).
     * @param array<string, mixed> $order
     */
    private function assertNoDownstream(array $order, string $what): void
    {
        $inv = $this->db->scalar("SELECT COALESCE(invoice_number, 'a draft invoice') FROM sales_invoices WHERE order_id = ? AND status IN ('draft', 'pending_approval', 'approved', 'posted') ORDER BY id LIMIT 1", [$order['id']]);
        if ($inv !== null) {
            throw new DomainRuleException("The order has invoice {$inv}. Cancel or reverse the invoice before the order can be {$what}.");
        }
        $dsp = $this->db->scalar("SELECT dispatch_no FROM sales_dispatches WHERE order_id = ? AND status <> 'cancelled' ORDER BY id LIMIT 1", [$order['id']]);
        if ($dsp !== null) {
            throw new DomainRuleException("The order has dispatch {$dsp}. Cancel the dispatch before the order can be {$what}.");
        }
        if ($what === 'changed' && $this->db->scalar("SELECT 1 FROM sales_picking_tasks WHERE order_id = ? AND status <> 'cancelled'", [$order['id']])) {
            throw new DomainRuleException('Picking has started for this order. Cancel the picking lists before changing it.');
        }
    }

    /** @param array<string, mixed> $order @param array<string, mixed> $actor */
    private function doCancel(array $order, string $reason, array $actor): void
    {
        $this->db->transaction(function () use ($order, $reason, $actor): void {
            $released = $this->releaseAll($order, 'Order cancelled: ' . $reason, $actor);
            $to = 'cancelled';
            $this->transition($order, $to, $reason, $actor);
            $this->db->update('sales_orders', ['fulfillment_status' => 'cancelled', 'approval_stage' => null, 'cancelled_by' => $actor['id'] ?? null, 'cancelled_at' => now(),
                'cancel_reason' => mb_substr($reason, 0, 255)], ['id' => $order['id']]);
            $this->statusLog((int) $order['id'], 'fulfillment', (string) $order['fulfillment_status'], 'cancelled', $reason, $actor);
            $this->db->execute("UPDATE sales_picking_tasks SET status = 'cancelled', cancel_reason = ?, updated_at = ? WHERE order_id = ? AND status <> 'cancelled'", ['Order cancelled', now(), $order['id']]);
            $this->db->execute("UPDATE sales_packing_records SET status = 'cancelled', cancel_reason = ?, updated_at = ? WHERE order_id = ? AND status IN ('open', 'packed')", ['Order cancelled', now(), $order['id']]);
            $this->db->update('sales_orders', ['fulfillment_stage' => 'cancelled'], ['id' => $order['id']]);
            $this->activityLog((int) $order['id'], 'cancelled', 'Order cancelled: ' . $reason . ($released > 0 ? " ({$released} reservation(s) released)" : '') . '. No refund is created.', $actor);
        });
    }

    // ================================================================ changing confirmed orders

    /**
     * Request a change to a confirmed order: validated and priced now, applied after the modification approval
     * (reservations are released and made again for the new lines). Marketplace orders changed this way are marked
     * manually modified so later marketplace updates do not overwrite them.
     * @param array<string, mixed> $order @param array<string, mixed> $data @param array<string, mixed> $user
     */
    public function requestChange(array $order, array $data, array $user): string
    {
        if ((string) App::settings()->get('sales_confirmed_edit_policy', 'approval') === 'not_allowed') {
            throw new DomainRuleException('Confirmed orders cannot be changed (Sales settings). Cancel the order and create a new one.');
        }
        if (!in_array($order['status'], self::OPEN, true)) {
            throw new DomainRuleException('Only confirmed orders that are not fulfilled can be changed this way.');
        }
        if ($order['approval_stage'] !== null) {
            throw new DomainRuleException('Another request is waiting for approval on this order.');
        }
        if (Qty::fromDb($this->db->scalar('SELECT COALESCE(SUM(fulfilled_quantity), 0) FROM sales_order_items WHERE order_id = ?', [$order['id']])) > 0) {
            throw new DomainRuleException('Part of this order was already fulfilled.');
        }
        $this->assertNoDownstream($order, 'changed');
        if ($order['order_source'] === 'marketplace') {
            foreach (['order_source', 'platform_id', 'seller_account_id', 'external_order_id'] as $k) {
                $data[$k] = $order[$k];
            }
        }
        $data = $this->keepItemsUnlessAllowed($order, $data, $user);
        $prep = $this->prepare($data, $user, $order);
        if ($prep['review'] !== []) {
            throw new DomainRuleException('The changed order needs a tax review: ' . implode(' ', $prep['review']));
        }
        $reason = trim((string) ($data['change_reason'] ?? ''));
        if ($reason === '') {
            throw ValidationException::withMessage('change_reason', 'Say why the confirmed order is changed.');
        }
        $data['change_reason'] = $reason;
        $data['_requested_by'] = (int) $user['id'];
        $this->db->update('sales_orders', ['pending_change' => json_encode($data), 'approval_stage' => 'modification'], ['id' => $order['id']]);
        try {
            $req = App::approvals()->submit('sales_order_modification', self::SUBJECT_CHANGE, (int) $order['id'], Money::toFloat($prep['calc']['totals']['grand_total']),
                "Change sales order {$order['order_number']}" . ($order['order_source'] === 'marketplace' ? ' (marketplace correction)' : ''), $user, self::MODULE . '.edit_confirmed');
        } catch (\Throwable $e) {
            $this->db->update('sales_orders', ['pending_change' => null, 'approval_stage' => null], ['id' => $order['id']]);
            throw $e;
        }
        if ($req['status'] === 'pending') {
            $this->activityLog((int) $order['id'], 'change_requested', 'Change requested (new total ' . Money::format($prep['calc']['totals']['grand_total']) . '): ' . $reason, $user);
            return 'pending';
        }
        if (self::$lastFailure !== null && str_contains(self::$lastFailure, 'change')) {
            throw new DomainRuleException(self::$lastFailure);
        }
        return 'applied';
    }

    /** @param array<string, mixed> $order @param array<string, mixed> $data @param array<string, mixed> $actor */
    private function applyChange(array $order, array $data, array $actor): void
    {
        $requester = $this->db->first('SELECT * FROM users WHERE id = ?', [(int) ($data['_requested_by'] ?? $actor['id'])]) ?? $actor;
        $prep = $this->prepare($data, $requester, $order);
        $this->db->transaction(function () use ($order, $prep, $actor, $data): void {
            $this->releaseAll($order, 'Order changed', $actor);
            $this->persist((int) $order['id'], $prep, $actor, ['manual_change' => true, 'keep_status' => true]);
            $fresh = $this->find((int) $order['id']);
            $this->ensureAllocations($fresh);
            $this->reserveAllocations($fresh, $actor);
            $this->db->update('sales_orders', ['pending_change' => null, 'approval_stage' => null, 'manually_modified' => 1], ['id' => $order['id']]);
            $this->activityLog((int) $order['id'], 'changed', 'Confirmed order changed after approval: ' . ($data['change_reason'] ?? '') . ' — new total ' . Money::format($prep['calc']['totals']['grand_total']) . '.', $actor,
                ['total' => $order['grand_total']], ['total' => Money::toDb($prep['calc']['totals']['grand_total'])]);
        });
    }

    // ================================================================ warehouses and reservations

    /**
     * Replace the warehouse split of one item before it is reserved: [warehouse id => quantity string]. The quantities
     * must add up to the ordered quantity. @param array<string, mixed> $order @param array<string, string> $split @param array<string, mixed> $user
     */
    public function setAllocations(array $order, int $itemId, array $split, array $user): void
    {
        if (!in_array($order['status'], ['draft', 'confirmed', 'processing', 'ready_for_fulfillment', 'on_hold'], true)) {
            throw new DomainRuleException('Warehouses can be allocated on draft and confirmed orders only.');
        }
        $item = $this->db->first('SELECT * FROM sales_order_items WHERE id = ? AND order_id = ?', [$itemId, $order['id']]) ?? throw new DomainRuleException('Item not found.');
        if ($this->db->scalar("SELECT 1 FROM sales_order_warehouse_allocations WHERE item_id = ? AND status IN ('reserved', 'fulfilled')", [$itemId])) {
            throw new DomainRuleException('Release the reservation of this line before changing its warehouses.');
        }
        $decimals = (new ProductInventoryService($this->db))->config((int) $item['product_id'])['decimals'];
        $rows = [];
        $sum = 0;
        foreach ($split as $wh => $q) {
            $q = trim((string) $q);
            if ($q === '' || $q === '0') {
                continue;
            }
            $qty = Qty::parse($q, $decimals);
            if ($qty === null || $qty <= 0 || !$this->db->scalar("SELECT 1 FROM warehouses WHERE id = ? AND status = 'active'", [(int) $wh])) {
                throw ValidationException::withMessage('allocations', 'Enter a positive quantity for an active warehouse.');
            }
            $rows[(int) $wh] = $qty;
            $sum += $qty;
        }
        if ($sum !== Qty::fromDb($item['quantity'])) {
            throw ValidationException::withMessage('allocations', 'The warehouse quantities must add up to the ordered quantity (' . Qty::format(Qty::fromDb($item['quantity'])) . ').');
        }
        $this->db->transaction(function () use ($order, $item, $rows): void {
            $this->db->execute("DELETE FROM sales_order_warehouse_allocations WHERE item_id = ? AND status IN ('planned', 'released', 'not_reserved')", [$item['id']]);
            foreach ($rows as $wh => $q) {
                $this->db->insert('sales_order_warehouse_allocations', ['order_id' => $order['id'], 'item_id' => $item['id'], 'warehouse_id' => $wh, 'quantity' => Qty::toDb($q),
                    'status' => 'planned', 'created_at' => now(), 'updated_at' => now()]);
            }
            $this->db->update('sales_order_items', ['warehouse_id' => array_key_first($rows), 'updated_at' => now()], ['id' => $item['id']]);
        });
        $this->activityLog((int) $order['id'], 'allocation_changed', "Line {$item['line_no']} allocated: " . implode(', ', array_map(fn ($wh, $q) => $this->db->scalar('SELECT code FROM warehouses WHERE id = ?', [$wh]) . ' ' . Qty::format($q),
            array_keys($rows), $rows)), $user);
    }

    /** Reserve what is not reserved yet (after a release, or when stock arrived). @param array<string, mixed> $order @param array<string, mixed> $user */
    public function reserve(array $order, array $user): int
    {
        if (!in_array($order['status'], self::OPEN, true)) {
            throw new DomainRuleException('Stock is reserved for confirmed orders.');
        }
        return $this->db->transaction(function () use ($order, $user): int {
            $this->ensureAllocations($order);
            $n = $this->reserveAllocations($order, $user);
            $this->activityLog((int) $order['id'], 'reserved', "{$n} allocation(s) reserved.", $user);
            return $n;
        });
    }

    /** Release this order's reservations (the order stays as it is). @param array<string, mixed> $order @param array<string, mixed> $user */
    public function releaseReservations(array $order, string $reason, array $user): int
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessage('reason', 'A reason is required.');
        }
        $n = $this->db->transaction(fn (): int => $this->releaseAll($order, $reason, $user));
        $this->activityLog((int) $order['id'], 'reservation_released', "{$n} reservation(s) released: {$reason}", $user);
        return $n;
    }

    /** Planned allocations for items without any (item warehouse, else order warehouse). @param array<string, mixed> $order */
    private function ensureAllocations(array $order): void
    {
        foreach ($this->items((int) $order['id']) as $i) {
            if ($this->db->scalar("SELECT 1 FROM sales_order_warehouse_allocations WHERE item_id = ? AND status <> 'released'", [$i['id']])) {
                continue;
            }
            // reserving again after a release keeps the warehouse split that was chosen
            if ($this->db->execute("UPDATE sales_order_warehouse_allocations SET status = ?, reservation_id = NULL, reservation_item_id = NULL, updated_at = ? WHERE item_id = ? AND status = 'released'",
                [(int) $i['tracks_inventory'] ? 'planned' : 'not_reserved', now(), $i['id']]) > 0) {
                continue;
            }
            $wh = $i['warehouse_id'] ?? $order['warehouse_id'];
            if ($wh === null) {
                if ((int) $i['tracks_inventory']) {
                    throw new DomainRuleException("Line {$i['line_no']} has no warehouse.");
                }
                continue;
            }
            $this->db->execute("DELETE FROM sales_order_warehouse_allocations WHERE item_id = ? AND warehouse_id = ? AND status = 'released'", [$i['id'], $wh]);
            $this->db->insert('sales_order_warehouse_allocations', ['order_id' => $order['id'], 'item_id' => $i['id'], 'warehouse_id' => (int) $wh, 'quantity' => $i['quantity'],
                'status' => (int) $i['tracks_inventory'] ? 'planned' : 'not_reserved', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /**
     * One reservation per warehouse through the Phase 7 service (which checks free stock under a lock); the
     * allocations are linked to the reservation lines. Already reserved allocations are skipped — never twice.
     * @param array<string, mixed> $order @param array<string, mixed> $actor
     */
    private function reserveAllocations(array $order, array $actor): int
    {
        $byWh = [];
        foreach ($this->db->select("SELECT a.*, i.product_id, i.variant_id, i.tracks_inventory FROM sales_order_warehouse_allocations a JOIN sales_order_items i ON i.id = a.item_id
            WHERE a.order_id = ? AND a.status = 'planned'", [$order['id']]) as $a) {
            if (!(int) $a['tracks_inventory']) {
                $this->db->update('sales_order_warehouse_allocations', ['status' => 'not_reserved', 'updated_at' => now()], ['id' => $a['id']]);
                continue;
            }
            $sv = $this->stockVariant((int) $a['product_id'], $a['variant_id'] !== null ? (int) $a['variant_id'] : null);
            $key = $a['product_id'] . ':' . ($sv ?? 0);
            $byWh[(int) $a['warehouse_id']][$key]['product_id'] = (int) $a['product_id'];
            $byWh[(int) $a['warehouse_id']][$key]['variant_id'] = $sv;
            $byWh[(int) $a['warehouse_id']][$key]['qty'] = ($byWh[(int) $a['warehouse_id']][$key]['qty'] ?? 0) + Qty::fromDb($a['quantity']);
            $byWh[(int) $a['warehouse_id']][$key]['allocations'][] = (int) $a['id'];
        }
        $svc = new ReservationService($this->db);
        $days = (int) App::settings()->get('sales_reservation_expiry_days', 0);
        $count = 0;
        foreach ($byWh as $wh => $lines) {
            $resId = $svc->reserve(['reference_type' => 'sales_order', 'reference_no' => $order['order_number'], 'reference_id' => $order['id'], 'warehouse_id' => $wh,
                'expires_on' => $days > 0 ? BusinessDate::addDays(BusinessDate::today(), $days) : '', 'no_expiry' => $days === 0,
                'notes' => 'Sales order ' . $order['order_number'],
                'lines' => array_values(array_map(static fn ($l) => ['product_id' => $l['product_id'], 'variant_id' => $l['variant_id'], 'quantity' => Qty::toInput($l['qty'])], $lines))], $actor);
            foreach ($lines as $l) {
                $ri = $this->db->scalar('SELECT id FROM inventory_reservation_items WHERE reservation_id = ? AND product_id = ? AND ' . ($l['variant_id'] === null ? 'variant_id IS NULL' : 'variant_id = ?'),
                    $l['variant_id'] === null ? [$resId, $l['product_id']] : [$resId, $l['product_id'], $l['variant_id']]);
                foreach ($l['allocations'] as $aid) {
                    $this->db->update('sales_order_warehouse_allocations', ['status' => 'reserved', 'reservation_id' => $resId, 'reservation_item_id' => $ri, 'updated_at' => now()], ['id' => $aid]);
                    $count++;
                }
            }
        }
        return $count;
    }

    /** @param array<string, mixed> $order @param array<string, mixed> $actor */
    private function releaseAll(array $order, string $reason, array $actor): int
    {
        $svc = new ReservationService($this->db);
        $n = 0;
        foreach ($this->db->select("SELECT DISTINCT reservation_id FROM sales_order_warehouse_allocations WHERE order_id = ? AND status = 'reserved' AND reservation_id IS NOT NULL", [$order['id']]) as $r) {
            $res = $svc->find((int) $r['reservation_id']);
            if ($res !== null && in_array($res['status'], ['active', 'partially_fulfilled'], true)) {
                $svc->close($res, 'released', mb_substr($reason, 0, 250), $actor);
                $n++;
            }
        }
        $this->db->execute("UPDATE sales_order_warehouse_allocations SET status = 'released', updated_at = ? WHERE order_id = ? AND status IN ('reserved', 'planned')", [now(), $order['id']]);
        return $n;
    }

    // ================================================================ notes

    /** @param array<string, mixed> $order @param array<string, mixed> $user */
    public function addNote(array $order, string $type, string $body, array $user): int
    {
        if (!in_array($type, ['internal', 'comment'], true)) {
            throw ValidationException::withMessage('note_type', 'Choose a note type.');
        }
        if (trim($body) === '') {
            throw ValidationException::withMessage('body', 'Write the note.');
        }
        $id = $this->db->insert('sales_order_notes', ['order_id' => $order['id'], 'note_type' => $type, 'body' => mb_substr(trim($body), 0, 5000), 'created_by' => $user['id'], 'created_at' => now()]);
        $this->activityLog((int) $order['id'], 'note_added', ($type === 'internal' ? 'Internal note' : 'Comment') . ' added.', $user);
        return $id;
    }

    /** @return list<array<string, mixed>> */
    public function notes(int $orderId): array
    {
        return $this->db->select('SELECT n.*, u.name AS user_name FROM sales_order_notes n LEFT JOIN users u ON u.id = n.created_by WHERE n.order_id = ? ORDER BY n.id DESC', [$orderId]);
    }

    // ================================================================ internals

    /**
     * Write header and items (items of a draft — or of an approved change — are replaced).
     * @param array<string, mixed> $prep @param array<string, mixed> $user
     */
    private function persist(?int $id, array $prep, array $user, array $ctx = []): int
    {
        $h = $prep['header'];
        $t = $prep['calc']['totals'];
        $row = $h + [
            'total_quantity' => Qty::toDb($t['total_quantity']), 'items_gross' => Money::toDb($t['items_gross']), 'item_discount_total' => Money::toDb($t['item_discount_total']),
            'order_discount_amount' => Money::toDb($t['order_discount_amount']), 'shipping_charges' => Money::toDb($t['shipping_charges']), 'other_charges' => Money::toDb($t['other_charges']),
            'taxable_total' => Money::toDb($t['taxable_total']), 'cgst_total' => Money::toDb($t['cgst_total']), 'sgst_total' => Money::toDb($t['sgst_total']), 'igst_total' => Money::toDb($t['igst_total']),
            'cess_total' => Money::toDb($t['cess_total']), 'tax_total' => Money::toDb($t['tax_total']), 'round_off' => Money::toDb($t['round_off']), 'grand_total' => Money::toDb($t['grand_total']),
            'calculation' => json_encode($prep['calc']['details'] + ['review' => $prep['review']], JSON_UNESCAPED_UNICODE),
            'approval_reasons' => json_encode($prep['reasons']), 'updated_by' => $user['id'] ?? null, 'updated_at' => now(),
        ];
        foreach (['source_grand_total', 'import_reference', 'idempotency_key', 'imported_at', 'payment_status'] as $k) {
            if (array_key_exists($k, $ctx)) {
                $row[$k] = $ctx[$k];
            }
        }
        if (!empty($ctx['manual_change'])) {
            $row['manually_modified'] = 1;
        }
        return $this->db->transaction(function () use ($id, $row, $prep, $user, $ctx): int {
            if ($id === null) {
                for ($try = 0;; $try++) {
                    try {
                        $id = $this->db->insert('sales_orders', $row + ['uuid' => Uuid::v4(), 'order_number' => $this->nextNumber(), 'status' => $ctx['status'] ?? 'draft',
                            'fulfillment_status' => 'not_started', 'created_by' => $user['id'] ?? null, 'created_at' => now()]);
                        break;
                    } catch (\PDOException $e) {
                        if ($try >= 3 || !str_contains(strtolower($e->getMessage()), 'order_number')) {
                            throw $e;
                        }
                    }
                }
            } else {
                $this->db->execute('UPDATE sales_orders SET ' . implode(', ', array_map(static fn ($k) => "{$k} = ?", array_keys($row))) . ', version = version + 1 WHERE id = ?',
                    array_merge(array_values($row), [$id]));
                $this->db->execute('DELETE FROM sales_order_item_taxes WHERE item_id IN (SELECT id FROM sales_order_items WHERE order_id = ?)', [$id]);
                $this->db->execute('DELETE FROM sales_order_warehouse_allocations WHERE order_id = ?', [$id]);
                $this->db->execute('DELETE FROM sales_order_items WHERE order_id = ?', [$id]);
            }
            foreach ($prep['items'] as $k => $i) {
                $c = $prep['calc']['lines'][$k];
                $itemId = $this->db->insert('sales_order_items', ['order_id' => $id, 'line_no' => $k + 1, 'product_id' => $i['product_id'], 'variant_id' => $i['variant_id'], 'sku' => $i['sku'],
                    'product_name' => $i['product_name'], 'description' => $i['description'], 'hsn_code' => $i['hsn_code'], 'unit' => $i['unit'], 'quantity' => Qty::toDb($i['quantity']),
                    'unit_price' => Money::toDb($i['unit_price']), 'list_price' => $i['list_price'] !== null ? Money::toDb($i['list_price']) : null, 'price_overridden' => $i['price_overridden'] ? 1 : 0,
                    'discount_type' => $i['discount_type'], 'discount_percent' => $i['discount_type'] === 'percent' ? Percent::toDb((int) $i['discount_percent']) : null,
                    'discount_amount' => Money::toDb($c['discount']), 'order_discount_share' => Money::toDb($c['order_share']), 'taxable_value' => Money::toDb($c['taxable']),
                    'tax_applicability' => $i['tax']['applicability'], 'price_inclusion' => $i['tax']['inclusion'], 'tax_rate' => Percent::toDb($i['tax']['rate']),
                    'cess_rate' => Percent::toDb($i['tax']['cess']), 'tax_amount' => Money::toDb($c['tax']), 'line_total' => Money::toDb($c['total']), 'tax_source' => $i['tax']['source'],
                    'tax_config_id' => $i['tax']['config_id'], 'tax_override_reason' => $i['tax']['override_reason'],
                    'source_unit_price' => $i['source_unit_price'] !== null ? Money::toDb($i['source_unit_price']) : null, 'source_tax_amount' => $i['source_tax_amount'] !== null ? Money::toDb($i['source_tax_amount']) : null,
                    'warehouse_id' => $i['warehouse_id'], 'tracks_inventory' => $i['tracks_inventory'] ? 1 : 0, 'created_at' => now(), 'updated_at' => now()]);
                foreach ($c['split'] as $type => $s) {
                    $this->db->insert('sales_order_item_taxes', ['item_id' => $itemId, 'tax_type' => $type, 'rate' => Percent::toDb($s['rate']), 'taxable_value' => Money::toDb($c['taxable']),
                        'amount' => Money::toDb($s['amount'])]);
                }
            }
            return $id;
        });
    }

    private function nextNumber(): string
    {
        $prefix = (string) App::settings()->get('sales_order_prefix', 'SO') ?: 'SO';
        $max = 0;
        foreach ($this->db->select('SELECT order_number FROM sales_orders WHERE order_number LIKE ? ORDER BY id DESC LIMIT 50', [$prefix . '-%']) as $r) {
            $max = max($max, (int) substr((string) $r['order_number'], strlen($prefix) + 1));
        }
        return $prefix . '-' . str_pad((string) ($max + 1), 6, '0', STR_PAD_LEFT);
    }

    private function stockVariant(int $productId, ?int $variantId): ?int
    {
        return (new ProductInventoryService($this->db))->config($productId)['track_level'] === 'variant' ? $variantId : null;
    }

    public function statusLog(int $orderId, string $kind, ?string $from, string $to, ?string $reason, ?array $user): void
    {
        $this->db->insert('sales_order_status_history', ['order_id' => $orderId, 'status_kind' => $kind, 'from_status' => $from, 'to_status' => $to,
            'reason' => $reason !== null ? mb_substr($reason, 0, 255) : null, 'user_id' => $user['id'] ?? null, 'created_at' => now()]);
    }

    /** @param array<string, mixed>|null $old @param array<string, mixed>|null $new */
    public function activityLog(int $orderId, string $event, string $description, ?array $user, ?array $old = null, ?array $new = null): void
    {
        $this->db->insert('sales_order_activity_history', ['order_id' => $orderId, 'event' => $event, 'description' => mb_substr($description, 0, 500),
            'old_values' => $old !== null ? json_encode($old) : null, 'new_values' => $new !== null ? json_encode($new) : null, 'user_id' => $user['id'] ?? null, 'created_at' => now()]);
    }

    /** @param array<string, mixed> $raw @return array{0: int, 1: ?int} */
    private static function parseItem(array $raw): array
    {
        if (preg_match('/^(\d+):(\d+)$/', (string) ($raw['item'] ?? ''), $m) === 1) {
            return [(int) $m[1], (int) $m[2] > 0 ? (int) $m[2] : null];
        }
        return [(int) ($raw['product_id'] ?? 0), self::intOrNull($raw['variant_id'] ?? null)];
    }

    /** @return array{0: string, 1: ?int, 2: int} type, percent units, amount in paise */
    private static function discount(string $type, string $value, string $field): array
    {
        $value = trim($value);
        if ($type === 'none' || $value === '' || $value === '0') {
            return ['none', null, 0];
        }
        if ($type === 'percent') {
            if (!Percent::isValidInput($value)) {
                throw ValidationException::withMessage($field, 'Enter a discount percentage between 0 and 100 (up to 4 decimals).');
            }
            return ['percent', Percent::parse($value), 0];
        }
        if ($type === 'amount') {
            if (!Money::isValidInput($value)) {
                throw ValidationException::withMessage($field, 'Enter a discount amount (up to 2 decimals).');
            }
            return ['amount', null, Money::parse($value)];
        }
        throw ValidationException::withMessage($field, 'Choose a discount type.');
    }

    private static function money(string $v, string $field): int
    {
        $v = trim($v);
        if ($v === '') {
            return 0;
        }
        if (!Money::isValidInput($v)) {
            throw ValidationException::withMessage($field, 'Enter an amount (up to 2 decimals).');
        }
        return Money::parse($v);
    }

    /** @param array<string, mixed> $a */
    private static function snapshot(array $a): string
    {
        return (string) json_encode(array_intersect_key($a, array_flip(['label', 'contact_name', 'phone', 'line1', 'line2', 'city', 'state_name', 'state_code', 'pin_code', 'country'])), JSON_UNESCAPED_UNICODE);
    }

    private static function intOrNull(mixed $v): ?int
    {
        return $v === null || $v === '' || (int) $v <= 0 ? null : (int) $v;
    }

    private static function text(mixed $v, int $len = 5000): ?string
    {
        $v = trim((string) ($v ?? ''));
        return $v === '' ? null : mb_substr($v, 0, $len);
    }

    private const SELECT = 'SELECT o.*, c.name AS customer_name, c.customer_code, c.customer_type, c.business_name AS customer_business, c.mobile AS customer_phone, c.email AS customer_email,
            c.gstin AS customer_gstin, p.name AS platform_name, sa.name AS account_name, sa.account_code, g.gstin, gs.name AS gst_state_name, ba.name AS business_activity_name,
            w.code AS warehouse_code, w.name AS warehouse_name, ps.name AS place_of_supply_name, ps.code AS place_of_supply_code, cu.name AS created_by_name, cfu.name AS confirmed_by_name,
            cxu.name AS cancelled_by_name
        FROM sales_orders o LEFT JOIN sales_customers c ON c.id = o.customer_id LEFT JOIN ecommerce_platforms p ON p.id = o.platform_id
        LEFT JOIN ecommerce_seller_accounts sa ON sa.id = o.seller_account_id LEFT JOIN gst_registrations g ON g.id = o.gst_registration_id LEFT JOIN gst_states gs ON gs.id = g.state_id
        LEFT JOIN gst_business_activities ba ON ba.id = o.business_activity_id LEFT JOIN warehouses w ON w.id = o.warehouse_id LEFT JOIN gst_states ps ON ps.id = o.place_of_supply_state_id
        LEFT JOIN users cu ON cu.id = o.created_by LEFT JOIN users cfu ON cfu.id = o.confirmed_by LEFT JOIN users cxu ON cxu.id = o.cancelled_by';
}
