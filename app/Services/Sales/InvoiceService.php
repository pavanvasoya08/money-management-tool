<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\DomainRuleException;
use App\Exceptions\HttpException;
use App\Exceptions\ValidationException;
use App\Services\Approval\ApprovalEngine;
use App\Services\Product\TaxConfigService;
use App\Support\BusinessDate;
use App\Support\FieldCipher;
use App\Support\Money;
use App\Support\Percent;
use App\Support\Qty;
use App\Support\Uuid;

/**
 * Sales invoices generated from Phase 9A orders.
 *
 * - Only eligible orders (confirmed and later, not on hold, a GST registration, place of supply and verified tax).
 * - Quantities: an order quantity is invoiced once. Every active invoice (draft to posted) counts; the check runs
 *   again under a lock on the order when the invoice is created, edited and posted. Partial invoicing only when the
 *   setting allows it.
 * - Tax per line from the Phase 6 tax configuration on the INVOICE date (an approved order override is kept); missing
 *   or unverifiable tax blocks posting until an authorised override is approved. CGST + SGST or IGST from the place
 *   of supply. Amounts use the exact Phase 9A calculator; the header reconciles with the lines.
 * - Complete snapshots: supplier (GST registration and principal address), customer, addresses, products, prices,
 *   tax, bank details (encrypted) — PDFs are built from the snapshots, never from the masters.
 * - Statuses: draft → pending approval → approved → posted; cancelled or reversed later. A posted invoice is never
 *   edited or deleted; its number (drawn at posting, per GST registration series) is never reused.
 *
 * Not a GST compliance engine: no e-invoice IRN, e-way bill, GSTR-1 / 3B or ITC (Phase 13). Credit / debit notes are
 * Phase 10 — a reversal only records the credit note reference to be issued there.
 */
final class InvoiceService
{
    public const MODULE = 'sales_invoices';
    public const SUBJECT = 'sales_invoice';
    public const SUBJECT_CANCEL = 'sales_invoice_cancel';
    public const SUBJECT_REVERSE = 'sales_invoice_reverse';
    public const STATUSES = ['draft' => 'Draft', 'pending_approval' => 'Pending approval', 'approved' => 'Approved', 'posted' => 'Posted', 'cancelled' => 'Cancelled', 'reversed' => 'Reversed'];
    public const ACTIVE = ['draft', 'pending_approval', 'approved', 'posted'];
    public const ELIGIBLE_ORDER = ['confirmed', 'processing', 'ready_for_fulfillment', 'partially_fulfilled', 'fulfilled'];

    /** Reason of the last automatic step that failed (e.g. posting after approval). */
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
        foreach ([self::SUBJECT, self::SUBJECT_CANCEL, self::SUBJECT_REVERSE] as $subject) {
            ApprovalEngine::onDecision($subject, static function (array $request, string $status): void {
                (new self(App::db()))->applyDecision($request, $status);
            });
        }
    }

    // ================================================================ reading

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->first(self::SELECT . ' WHERE i.id = ?', [$id]);
    }

    /** Within the user's invoice scope (404 otherwise). @param array<string, mixed> $user @return array<string, mixed> */
    public function findFor(int $id, array $user): array
    {
        $i = $this->find($id);
        if ($i === null || !App::dataAccess()->canAccess($user, self::MODULE, $id)) {
            throw new HttpException(404, 'Invoice not found.');
        }
        return $i;
    }

    /** @return list<array<string, mixed>> */
    public function items(int $invoiceId): array
    {
        return $this->db->select('SELECT * FROM sales_invoice_items WHERE invoice_id = ? ORDER BY line_no', [$invoiceId]);
    }

    /** @return array<int, list<array<string, mixed>>> */
    public function itemTaxes(int $invoiceId): array
    {
        $out = [];
        foreach ($this->db->select('SELECT t.* FROM sales_invoice_item_taxes t JOIN sales_invoice_items i ON i.id = t.item_id WHERE i.invoice_id = ? ORDER BY t.item_id, t.tax_type', [$invoiceId]) as $r) {
            $out[(int) $r['item_id']][] = $r;
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function history(int $invoiceId): array
    {
        return $this->db->select('SELECT h.*, u.name AS user_name FROM sales_invoice_history h LEFT JOIN users u ON u.id = h.user_id WHERE h.invoice_id = ? ORDER BY h.id DESC', [$invoiceId]);
    }

    /** Invoices of an order the user may see. @param array<string, mixed> $user @return list<array<string, mixed>> */
    public function forOrder(int $orderId, array $user): array
    {
        [$w, $p] = App::dataAccess()->constrain($user, self::MODULE, 'i');
        return $this->db->select("SELECT i.id, i.invoice_number, i.invoice_date, i.status, i.grand_total, i.currency, i.document_type FROM sales_invoices i WHERE i.order_id = ? AND {$w} ORDER BY i.id",
            array_merge([$orderId], $p));
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $f @return array{rows: list<array<string, mixed>>, total: int} */
    public function list(array $user, array $f, int $page = 1, int $per = 25): array
    {
        [$w, $p] = App::dataAccess()->constrain($user, self::MODULE, 'i');
        foreach (['status' => 'i.status', 'gst' => 'i.gst_registration_id', 'customer' => 'i.customer_id', 'account' => 'i.seller_account_id', 'series' => 'i.series_id'] as $k => $col) {
            if (($f[$k] ?? '') !== '') {
                $w .= " AND {$col} = ?";
                $p[] = $f[$k];
            }
        }
        foreach (['from' => '>=', 'to' => '<='] as $k => $op) {
            if (($f[$k] ?? '') !== '' && BusinessDate::isValid((string) $f[$k])) {
                $w .= " AND i.invoice_date {$op} ?";
                $p[] = $f[$k];
            }
        }
        if (($f['q'] ?? '') !== '') {
            $like = '%' . trim((string) $f['q']) . '%';
            $w .= ' AND (i.invoice_number LIKE ? OR o.order_number LIKE ? OR o.external_order_id LIKE ? OR c.name LIKE ? OR c.business_name LIKE ?)';
            array_push($p, $like, $like, $like, $like, $like);
        }
        $from = ' FROM sales_invoices i JOIN sales_orders o ON o.id = i.order_id LEFT JOIN sales_customers c ON c.id = i.customer_id JOIN gst_registrations g ON g.id = i.gst_registration_id';
        $total = (int) $this->db->scalar("SELECT COUNT(*) {$from} WHERE {$w}", $p);
        $rows = $this->db->select("SELECT i.id, i.invoice_number, i.invoice_date, i.status, i.document_type, i.taxable_total, i.tax_total, i.grand_total, i.currency, i.tax_status,
                o.order_number, o.id AS order_id, c.name AS customer_name, g.gstin {$from} WHERE {$w} ORDER BY i.invoice_date DESC, i.id DESC LIMIT " . max(1, min(5000, $per)) . ' OFFSET ' . max(0, ($page - 1) * $per), $p);
        return ['rows' => $rows, 'total' => $total];
    }

    // ================================================================ eligibility and quantities

    /** Why an order cannot be invoiced, or null. @param array<string, mixed> $order */
    public function ineligibility(array $order): ?string
    {
        if (!in_array($order['status'], self::ELIGIBLE_ORDER, true)) {
            return 'Only confirmed orders can be invoiced (this one is ' . strtolower(SalesOrderService::STATUSES[$order['status']] ?? $order['status']) . ').';
        }
        if ($order['gst_registration_id'] === null) {
            return 'The order has no GST registration.';
        }
        if ($order['tax_status'] === 'review_required') {
            return 'The order needs a tax review first.';
        }
        if ($order['currency'] !== 'INR') {
            return 'Only INR orders can be invoiced in Phase 9B.';
        }
        if ($order['approval_stage'] !== null) {
            return 'A change or cancellation of the order is waiting for approval.';
        }
        return null;
    }

    /**
     * Per order item: ordered, invoiced (all active invoices, optionally except one) and remaining.
     * @return array<int, array{item: array<string, mixed>, ordered: int, invoiced: int, remaining: int}>
     */
    public function invoiceable(int $orderId, ?int $exceptInvoiceId = null): array
    {
        $out = [];
        foreach ((new SalesOrderService($this->db))->items($orderId) as $i) {
            $out[(int) $i['id']] = ['item' => $i, 'ordered' => Qty::fromDb($i['quantity']), 'invoiced' => 0, 'remaining' => Qty::fromDb($i['quantity'])];
        }
        $sql = "SELECT ii.order_item_id, SUM(ii.quantity) AS q FROM sales_invoice_items ii JOIN sales_invoices v ON v.id = ii.invoice_id
            WHERE v.order_id = ? AND v.status IN ('draft', 'pending_approval', 'approved', 'posted')" . ($exceptInvoiceId !== null ? ' AND v.id <> ?' : '') . ' GROUP BY ii.order_item_id';
        foreach ($this->db->select($sql, $exceptInvoiceId !== null ? [$orderId, $exceptInvoiceId] : [$orderId]) as $r) {
            if (isset($out[(int) $r['order_item_id']])) {
                $out[(int) $r['order_item_id']]['invoiced'] = Qty::fromDb($r['q']);
                $out[(int) $r['order_item_id']]['remaining'] = $out[(int) $r['order_item_id']]['ordered'] - Qty::fromDb($r['q']);
            }
        }
        return $out;
    }

    // ================================================================ creating and editing

    /**
     * Create a draft invoice. $data: series_id, template_id, invoice_date, notes, terms, items[order_item_id] =>
     * {quantity, tax_rate_override, tax_override_reason}. Without items every remaining quantity is invoiced.
     * @param array<string, mixed> $order @param array<string, mixed> $data @param array<string, mixed> $user
     */
    public function create(array $order, array $data, array $user): int
    {
        if (($why = $this->ineligibility($order)) !== null) {
            throw new DomainRuleException($why);
        }
        $id = $this->db->transaction(function () use ($order, $data, $user): int {
            $this->lockOrder((int) $order['id']);
            $prep = $this->prepare($order, $data, null);
            $id = $this->db->insert('sales_invoices', $prep['header'] + ['uuid' => Uuid::v4(), 'order_id' => $order['id'], 'status' => 'draft',
                'created_by' => $user['id'] ?? null, 'updated_by' => $user['id'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
            $this->writeItems($id, $prep);
            $this->log($id, 'created', null, 'draft', 'Draft created from order ' . $order['order_number'] . ' — ' . count($prep['items']) . ' line(s).', $user);
            return $id;
        });
        (new SalesOrderService($this->db))->activityLog((int) $order['id'], 'invoice_created', 'Draft invoice #' . $id . ' created.', $user);
        App::activity()->log('sales.invoice_created', 'Created a draft invoice for order ' . $order['order_number'], 'sales_invoice', $id, module: self::MODULE);
        return $id;
    }

    /** @param array<string, mixed> $invoice @param array<string, mixed> $data @param array<string, mixed> $user */
    public function updateDraft(array $invoice, array $data, array $user): void
    {
        if ($invoice['status'] !== 'draft') {
            throw new DomainRuleException('Only draft invoices can be edited. Posted invoices are never changed — cancel or reverse them.');
        }
        if (isset($data['version']) && (int) $data['version'] !== (int) $invoice['version']) {
            throw new DomainRuleException('This invoice was changed by someone else. Reload it and try again.');
        }
        $order = (new SalesOrderService($this->db))->find((int) $invoice['order_id']);
        $this->db->transaction(function () use ($invoice, $order, $data, $user): void {
            $this->lockOrder((int) $order['id']);
            $prep = $this->prepare($order, $data, $invoice);
            $n = $this->db->execute('UPDATE sales_invoices SET ' . implode(', ', array_map(static fn ($k) => "{$k} = ?", array_keys($prep['header']))) . ', updated_by = ?, updated_at = ?, version = version + 1
                WHERE id = ? AND status = ? AND version = ?', array_merge(array_values($prep['header']), [$user['id'] ?? null, now(), $invoice['id'], 'draft', $invoice['version']]));
            if ($n !== 1) {
                throw new DomainRuleException('This invoice was changed by someone else. Reload it and try again.');
            }
            $this->db->execute('DELETE FROM sales_invoice_item_taxes WHERE item_id IN (SELECT id FROM sales_invoice_items WHERE invoice_id = ?)', [$invoice['id']]);
            $this->db->execute('DELETE FROM sales_invoice_items WHERE invoice_id = ?', [$invoice['id']]);
            $this->writeItems((int) $invoice['id'], $prep);
            $this->log((int) $invoice['id'], 'edited', 'draft', 'draft', 'Draft edited and recalculated.', $user);
        });
    }

    /**
     * Validate quantities, resolve tax, build snapshots and calculate. @param array<string, mixed> $order @param array<string, mixed> $data
     * @return array{header: array<string, mixed>, items: list<array<string, mixed>>, calc: array<string, mixed>, review: list<string>, overrides: bool}
     */
    private function prepare(array $order, array $data, ?array $invoice): array
    {
        $date = trim((string) ($data['invoice_date'] ?? '')) ?: BusinessDate::today();
        if (!BusinessDate::isValid($date)) {
            throw ValidationException::withMessage('invoice_date', 'Enter a valid invoice date.');
        }
        if ($date > BusinessDate::today()) {
            throw ValidationException::withMessage('invoice_date', 'An invoice cannot be dated in the future.');
        }
        if ($date < (string) $order['order_date']) {
            throw ValidationException::withMessage('invoice_date', 'The invoice date cannot be before the order date (' . $order['order_date'] . ').');
        }
        $gstId = (int) $order['gst_registration_id'];
        $seriesId = (int) ($data['series_id'] ?? 0) ?: (int) ($invoice['series_id'] ?? 0);
        $series = $seriesId > 0 ? $this->db->first("SELECT * FROM sales_invoice_series WHERE id = ? AND gst_registration_id = ? AND status = 'active'", [$seriesId, $gstId]) : null;
        $series ??= $this->db->first("SELECT * FROM sales_invoice_series WHERE gst_registration_id = ? AND status = 'active' ORDER BY is_default DESC, id LIMIT 1", [$gstId]);
        if ($series === null) {
            throw ValidationException::withMessage('series_id', 'Set up an invoice series for GSTIN ' . ($order['gstin'] ?? '') . ' first (Sales → Invoice series).');
        }
        $templateId = (int) ($data['template_id'] ?? 0) ?: (int) ($invoice['template_id'] ?? 0);
        $template = $templateId > 0 ? $this->db->first("SELECT * FROM sales_invoice_templates WHERE id = ? AND status = 'active'", [$templateId]) : null;
        $template ??= $this->db->first("SELECT * FROM sales_invoice_templates WHERE status = 'active' ORDER BY is_default DESC, id LIMIT 1");

        $avail = $this->invoiceable((int) $order['id'], $invoice !== null ? (int) $invoice['id'] : null);
        $partialAllowed = (bool) App::settings()->get('sales_invoice_allow_partial', false);
        $posted = (array) ($data['items'] ?? []);
        $wanted = [];
        foreach ($avail as $oid => $a) {
            $raw = $posted[$oid] ?? $posted[(string) $oid] ?? null;
            if ($raw === null && $posted !== [] && $invoice === null) {
                $raw = ['quantity' => '0'];
            }
            $qIn = is_array($raw) ? trim((string) ($raw['quantity'] ?? '')) : '';
            if ($raw === null || ($qIn === '' && $posted === [])) {
                $q = $a['remaining'];
            } else {
                $q = $qIn === '' ? 0 : Qty::parse($qIn, 4);
                if ($q === null || $q < 0) {
                    throw ValidationException::withMessage("items.{$oid}.quantity", "Line {$a['item']['line_no']}: enter a quantity of 0 or more.");
                }
            }
            if ($q > $a['remaining']) {
                throw ValidationException::withMessage("items.{$oid}.quantity", "Line {$a['item']['line_no']}: only " . Qty::format(max(0, $a['remaining'])) . ' is left to invoice (' . Qty::format($a['invoiced']) . ' already on other invoices).');
            }
            if ($q > 0) {
                $wanted[$oid] = ['qty' => $q, 'raw' => is_array($raw) ? $raw : []];
            }
        }
        if ($wanted === []) {
            throw ValidationException::withMessage('items', 'Nothing is left to invoice on this order.');
        }
        if (!$partialAllowed) {
            $earlier = (int) $this->db->scalar("SELECT COUNT(*) FROM sales_invoices WHERE order_id = ? AND status IN ('draft', 'pending_approval', 'approved', 'posted')" . ($invoice !== null ? ' AND id <> ?' : ''),
                $invoice !== null ? [$order['id'], $invoice['id']] : [$order['id']]);
            $full = $earlier === 0 && count($wanted) === count($avail) && array_reduce(array_keys($wanted), static fn (bool $c, int $k) => $c && $wanted[$k]['qty'] === $avail[$k]['ordered'], true);
            if (!$full) {
                throw ValidationException::withMessage('items', 'Partial invoicing is turned off (Sales settings): one invoice must cover the whole order.');
            }
        }

        // Supply type from the GST registration's state and the order's place of supply.
        $gst = $this->db->first('SELECT g.*, s.code AS state_code, s.name AS state_name FROM gst_registrations g LEFT JOIN gst_states s ON s.id = g.state_id WHERE g.id = ?', [$gstId]);
        if ($gst === null || $gst['status'] !== 'active') {
            throw new DomainRuleException('The GST registration of the order is not active.');
        }
        $pos = $order['place_of_supply_state_id'] !== null ? $this->db->first('SELECT id, code, name FROM gst_states WHERE id = ?', [$order['place_of_supply_state_id']]) : null;
        $supply = $pos === null || $gst['state_code'] === null ? 'unknown' : ($gst['state_code'] === $pos['code'] ? 'intra_state' : 'inter_state');
        $review = [];
        if ($supply === 'unknown') {
            $review[] = 'The place of supply is unknown.';
        }

        $taxes = new TaxConfigService($this->db);
        $canOverride = true;
        $items = [];
        $lines = [];
        $overrides = false;
        $already = $this->invoicedDiscounts((int) $order['id'], $invoice !== null ? (int) $invoice['id'] : null);
        foreach ($wanted as $oid => $w) {
            $oi = $avail[$oid]['item'];
            $q = $w['qty'];
            $ordered = $avail[$oid]['ordered'];
            $totalDisc = Money::fromDb($oi['discount_amount']) + Money::fromDb($oi['order_discount_share']);
            $disc = $q === $avail[$oid]['remaining'] ? $totalDisc - ($already[$oid] ?? 0) : Qty::mulDiv($totalDisc, $q, $ordered);
            $tax = ['applicability' => 'unknown', 'rate' => 0, 'cess' => 0, 'source' => 'missing', 'config_id' => null, 'hsn' => $oi['hsn_code'], 'note' => null];
            if ($oi['tax_source'] === 'override') {
                $tax = ['applicability' => (string) $oi['tax_applicability'], 'rate' => Percent::fromDb($oi['tax_rate']), 'cess' => Percent::fromDb($oi['cess_rate']), 'source' => 'order_override',
                    'config_id' => $oi['tax_config_id'] !== null ? (int) $oi['tax_config_id'] : null, 'hsn' => $oi['hsn_code'], 'note' => 'Approved on the order: ' . ($oi['tax_override_reason'] ?? '')];
            } else {
                $conf = $taxes->resolve((int) $oi['product_id'], $oi['variant_id'] !== null ? (int) $oi['variant_id'] : null, $gstId, $date);
                if ($conf !== null && !((string) $conf['applicability'] === 'taxable' && $conf['rate_percent'] === null)) {
                    $tax = ['applicability' => (string) $conf['applicability'], 'rate' => $conf['rate_percent'] !== null ? Percent::fromDb($conf['rate_percent']) : 0,
                        'cess' => $conf['cess_rate'] !== null ? Percent::fromDb($conf['cess_rate']) : 0, 'source' => 'config', 'config_id' => (int) $conf['id'],
                        'hsn' => $conf['hsn_code'] ?? $conf['sac_code'] ?? $oi['hsn_code'], 'note' => null];
                    if ($tax['rate'] !== Percent::fromDb($oi['tax_rate']) && $oi['tax_applicability'] !== 'unknown') {
                        $tax['note'] = 'Rate on the order was ' . Percent::format(Percent::fromDb($oi['tax_rate'])) . '%; the configuration on the invoice date applies.';
                    }
                }
            }
            $ovr = trim((string) ($w['raw']['tax_rate_override'] ?? ''));
            if ($ovr !== '') {
                if (!Percent::isValidInput($ovr) || Percent::parse($ovr) > 100 * Percent::SCALE) {
                    throw ValidationException::withMessage("items.{$oid}.tax_rate_override", "Line {$oi['line_no']}: enter the GST rate in percent.");
                }
                $why = trim((string) ($w['raw']['tax_override_reason'] ?? ''));
                if ($why === '') {
                    throw ValidationException::withMessage("items.{$oid}.tax_override_reason", "Line {$oi['line_no']}: give the reason for the tax override.");
                }
                $tax = ['applicability' => 'taxable', 'rate' => Percent::parse($ovr), 'cess' => 0, 'source' => 'override', 'config_id' => $tax['config_id'], 'hsn' => $tax['hsn'],
                    'note' => 'Override: ' . mb_substr($why, 0, 200)];
                $overrides = true;
            }
            if ($tax['applicability'] === 'unknown') {
                $review[] = "Line {$oi['line_no']}: {$oi['product_name']} has no tax configuration for this GSTIN on " . $date . '.';
            }
            if ($series['document_type'] === 'bill_of_supply' && $tax['applicability'] === 'taxable' && $tax['rate'] > 0) {
                throw ValidationException::withMessage('series_id', 'A bill of supply cannot carry taxable lines — use a tax invoice series.');
            }
            $items[] = ['order_item' => $oi, 'qty' => $q, 'disc' => $disc, 'tax' => $tax];
            $lines[] = ['quantity' => $q, 'unit_price' => Money::fromDb($oi['unit_price']), 'discount_type' => $disc > 0 ? 'amount' : 'none', 'discount_percent' => null, 'discount_amount' => $disc,
                'applicability' => $tax['applicability'], 'rate' => $tax['rate'], 'cess' => $tax['cess'], 'inclusion' => (string) $oi['price_inclusion']];
        }
        unset($canOverride);
        // Shipping and other charges of the order go on its first invoice.
        $chargesTaken = (bool) $this->db->scalar("SELECT 1 FROM sales_invoices WHERE order_id = ? AND status IN ('draft', 'pending_approval', 'approved', 'posted') AND (shipping_charges > 0 OR other_charges > 0)"
            . ($invoice !== null ? ' AND id <> ?' : ''), $invoice !== null ? [$order['id'], $invoice['id']] : [$order['id']]);
        $ship = $chargesTaken ? 0 : Money::fromDb($order['shipping_charges']);
        $other = $chargesTaken ? 0 : Money::fromDb($order['other_charges']);
        $calc = OrderCalculator::calculate($lines, ['discount_type' => 'none', 'discount_percent' => null, 'discount_amount' => 0, 'shipping' => $ship, 'other' => $other,
            'supply' => $supply, 'rounding' => (string) App::settings()->get('sales_rounding', 'nearest_rupee')]);

        $addr = $this->db->first('SELECT a.*, s.name AS state_name, s.code AS state_code FROM gst_registration_addresses a LEFT JOIN gst_states s ON s.id = a.state_id
            WHERE a.gst_registration_id = ? ORDER BY a.is_principal DESC, a.id LIMIT 1', [$gstId]);
        $supplier = ['legal_name' => $gst['legal_name'], 'trade_name' => $gst['trade_name'], 'gstin' => $gst['gstin'], 'pan' => $gst['pan'] ?? null, 'state_name' => $gst['state_name'], 'state_code' => $gst['state_code'],
            'address' => $addr !== null ? trim(implode(', ', array_filter([$addr['address_line1'] ?? null, $addr['address_line2'] ?? null, $addr['city'] ?? null, $addr['state_name'] ?? null, $addr['pin_code'] ?? null]))) : null,
            'phone' => $gst['contact_phone'] ?? null, 'email' => $gst['contact_email'] ?? null];
        $c = $order['customer_id'] !== null ? $this->db->first('SELECT * FROM sales_customers WHERE id = ?', [$order['customer_id']]) : null;
        $customer = ['code' => $c['customer_code'] ?? null, 'name' => $c['name'] ?? 'Customer', 'business_name' => $c['business_name'] ?? null, 'gstin' => $c['gstin'] ?? null, 'type' => $c['customer_type'] ?? null];
        $bank = null;
        if ($template !== null && (int) $template['show_bank_details'] && $template['bank_account_id'] !== null) {
            $b = $this->db->first("SELECT * FROM bank_accounts WHERE id = ? AND status = 'active' AND is_archived = 0", [$template['bank_account_id']]);
            if ($b !== null) {
                $bank = FieldCipher::encrypt((string) json_encode(['bank_name' => $b['bank_name'], 'branch' => $b['branch_name'], 'holder' => $b['account_holder_name'],
                    'account_number' => FieldCipher::decrypt((string) $b['account_number_encrypted']), 'last4' => $b['account_number_last4'], 'ifsc' => $b['ifsc_code']]));
            }
        }
        $t = $calc['totals'];
        $header = ['series_id' => (int) $series['id'], 'template_id' => $template !== null ? (int) $template['id'] : null, 'gst_registration_id' => $gstId, 'financial_year' => InvoiceSeriesService::financialYear($date),
            'invoice_date' => $date, 'document_type' => $series['document_type'], 'customer_id' => $order['customer_id'], 'seller_account_id' => $order['seller_account_id'], 'platform_id' => $order['platform_id'],
            'supplier_snapshot' => json_encode($supplier, JSON_UNESCAPED_UNICODE), 'customer_snapshot' => json_encode($customer, JSON_UNESCAPED_UNICODE),
            'billing_snapshot' => $order['billing_snapshot'], 'shipping_snapshot' => $order['shipping_snapshot'], 'bank_snapshot_encrypted' => $bank,
            'place_of_supply_state_id' => $pos['id'] ?? null, 'place_of_supply' => $pos !== null ? $pos['name'] . ' (' . $pos['code'] . ')' : null, 'supply_type' => $supply, 'currency' => (string) $order['currency'],
            'items_gross' => Money::toDb($t['items_gross']), 'discount_total' => Money::toDb($t['item_discount_total']), 'taxable_total' => Money::toDb($t['taxable_total']),
            'cgst_total' => Money::toDb($t['cgst_total']), 'sgst_total' => Money::toDb($t['sgst_total']), 'igst_total' => Money::toDb($t['igst_total']), 'cess_total' => Money::toDb($t['cess_total']),
            'tax_total' => Money::toDb($t['tax_total']), 'shipping_charges' => Money::toDb($t['shipping_charges']), 'other_charges' => Money::toDb($t['other_charges']),
            'round_off' => Money::toDb($t['round_off']), 'grand_total' => Money::toDb($t['grand_total']),
            'tax_status' => $review !== [] ? 'review_required' : ($overrides ? 'overridden' : 'verified'),
            'calculation' => json_encode($calc['details'] + ['review' => $review, 'charges_on_this_invoice' => !$chargesTaken], JSON_UNESCAPED_UNICODE),
            'terms' => self::text($data['terms'] ?? null) ?? ($template['terms'] ?? null) ?? (string) App::settings()->get('sales_invoice_default_terms', ''),
            'notes' => self::text($data['notes'] ?? null)];
        return ['header' => $header, 'items' => $items, 'calc' => $calc, 'review' => $review, 'overrides' => $overrides];
    }

    /** @param array<string, mixed> $prep */
    private function writeItems(int $invoiceId, array $prep): void
    {
        foreach ($prep['items'] as $k => $it) {
            $oi = $it['order_item'];
            $c = $prep['calc']['lines'][$k];
            $itemId = $this->db->insert('sales_invoice_items', ['invoice_id' => $invoiceId, 'order_item_id' => $oi['id'], 'line_no' => $k + 1, 'product_id' => $oi['product_id'], 'variant_id' => $oi['variant_id'],
                'sku' => $oi['sku'], 'product_name' => $oi['product_name'], 'description' => $oi['description'], 'hsn_code' => $it['tax']['hsn'] !== null ? mb_substr((string) $it['tax']['hsn'], 0, 8) : null,
                'unit' => $oi['unit'], 'quantity' => Qty::toDb($it['qty']), 'unit_price' => $oi['unit_price'], 'gross_value' => Money::toDb($c['gross']), 'discount_amount' => Money::toDb($c['discount']),
                'taxable_value' => Money::toDb($c['taxable']), 'tax_applicability' => $it['tax']['applicability'], 'price_inclusion' => $oi['price_inclusion'], 'tax_rate' => Percent::toDb($it['tax']['rate']),
                'cess_rate' => Percent::toDb($it['tax']['cess']), 'tax_amount' => Money::toDb($c['tax']), 'line_total' => Money::toDb($c['total']), 'tax_source' => $it['tax']['source'],
                'tax_config_id' => $it['tax']['config_id'], 'tax_note' => $it['tax']['note'] !== null ? mb_substr((string) $it['tax']['note'], 0, 255) : null]);
            foreach ($c['split'] as $type => $s) {
                $this->db->insert('sales_invoice_item_taxes', ['item_id' => $itemId, 'tax_type' => $type, 'rate' => Percent::toDb($s['rate']), 'taxable_value' => Money::toDb($c['taxable']), 'amount' => Money::toDb($s['amount'])]);
            }
        }
    }

    // ================================================================ approval and posting

    /**
     * Send a draft for approval: tax overrides first (if any), then the invoice approval (amount steps). Inactive
     * workflows approve at once. @param array<string, mixed> $invoice @param array<string, mixed> $user @return array<string, mixed>
     */
    public function submit(array $invoice, array $user): array
    {
        if ($invoice['status'] !== 'draft') {
            throw new DomainRuleException('Only draft invoices can be sent for approval.');
        }
        if ($invoice['tax_status'] === 'review_required') {
            throw new DomainRuleException('Fix the tax review items first: ' . implode(' ', (array) (json_decode((string) $invoice['calculation'], true)['review'] ?? [])));
        }
        $this->recheckQuantities($invoice);
        self::$lastFailure = null;
        $this->submitStage($invoice, $invoice['tax_status'] === 'overridden' ? 'tax_override' : 'approval', $user);
        return $this->find((int) $invoice['id']);
    }

    /** @param array<string, mixed> $invoice @param array<string, mixed> $user */
    private function submitStage(array $invoice, string $stage, array $user): void
    {
        $n = $this->db->execute("UPDATE sales_invoices SET status = 'pending_approval', approval_stage = ?, updated_at = ? WHERE id = ? AND status IN ('draft', 'pending_approval')", [$stage, now(), $invoice['id']]);
        if ($n !== 1) {
            throw new DomainRuleException('This invoice was changed by someone else.');
        }
        if ($invoice['status'] === 'draft') {
            $this->log((int) $invoice['id'], 'submitted', 'draft', 'pending_approval', $stage === 'tax_override' ? 'Sent for tax override approval' : 'Sent for approval', $user);
        }
        $workflow = $stage === 'tax_override' ? 'sales_invoice_tax_override' : 'sales_invoice_approval';
        try {
            $req = App::approvals()->submit($workflow, self::SUBJECT, (int) $invoice['id'], Money::toFloat(Money::fromDb($invoice['grand_total'])),
                ($stage === 'tax_override' ? 'Tax override on invoice for order ' : 'Invoice for order ') . $invoice['order_number'], $user, self::MODULE . '.create');
        } catch (\Throwable $e) {
            $this->db->update('sales_invoices', ['status' => 'draft', 'approval_stage' => null], ['id' => $invoice['id']]);
            throw $e;
        }
        if ($req['status'] === 'pending') {
            $this->db->update('sales_invoices', ['approval_request_id' => (int) $req['id']], ['id' => $invoice['id']]);
        }
    }

    /** @param array<string, mixed> $request */
    public function applyDecision(array $request, string $status): void
    {
        $inv = $this->find((int) $request['subject_id']);
        if ($inv === null) {
            return;
        }
        $actor = $this->db->first('SELECT * FROM users WHERE id = ?', [(int) $request['requested_by']]) ?? ['id' => null];
        $decider = $this->db->first("SELECT u.* FROM approval_actions a JOIN users u ON u.id = a.acted_by WHERE a.request_id = ? AND a.action IN ('approved', 'rejected', 'approve', 'reject') ORDER BY a.id DESC LIMIT 1", [$request['id']]) ?? $actor;
        $note = (string) ($this->db->scalar('SELECT comment FROM approval_actions WHERE request_id = ? AND comment IS NOT NULL ORDER BY id DESC LIMIT 1', [$request['id']]) ?? '');
        if ($request['subject_type'] === self::SUBJECT) {
            $expected = $inv['approval_stage'] === 'tax_override' ? 'sales_invoice_tax_override' : 'sales_invoice_approval';
            if ($inv['status'] !== 'pending_approval' || DispatchService::workflowOf($this->db, $request) !== $expected) {
                return;
            }
            if ($status !== 'approved') {
                $this->db->update('sales_invoices', ['status' => 'draft', 'approval_stage' => null, 'approval_request_id' => null, 'updated_at' => now()], ['id' => $inv['id']]);
                $this->log((int) $inv['id'], $status === 'rejected' ? 'rejected' : 'withdrawn', 'pending_approval', 'draft', ($status === 'rejected' ? 'Rejected' : 'Approval request withdrawn') . ($note !== '' ? ': ' . $note : ''), $decider);
                return;
            }
            if ($inv['approval_stage'] === 'tax_override') {
                $this->log((int) $inv['id'], 'tax_override_approved', 'pending_approval', 'pending_approval', 'Tax override approved (request #' . $request['id'] . ').', $decider);
                $this->submitStage($this->find((int) $inv['id']), 'approval', $actor);
                return;
            }
            $this->db->update('sales_invoices', ['status' => 'approved', 'approval_stage' => null, 'approved_by' => $decider['id'] ?? null, 'approved_at' => now(), 'updated_at' => now()], ['id' => $inv['id']]);
            $this->log((int) $inv['id'], 'approved', 'pending_approval', 'approved', 'Approved' . ((int) ($decider['id'] ?? 0) !== (int) ($actor['id'] ?? 0) ? '' : ' (no approval step applied)') . '.', $decider);
            return;
        }
        $stage = $request['subject_type'] === self::SUBJECT_CANCEL ? 'cancellation' : 'reversal';
        if ($inv['approval_stage'] !== $stage) {
            return;
        }
        if ($status !== 'approved') {
            $this->db->update('sales_invoices', ['approval_stage' => null, 'approval_request_id' => null], ['id' => $inv['id']]);
            $this->log((int) $inv['id'], $stage . '_' . ($status === 'rejected' ? 'rejected' : 'withdrawn'), 'posted', 'posted', ucfirst($stage) . ' ' . ($status === 'rejected' ? 'rejected' : 'withdrawn') . ($note !== '' ? ': ' . $note : ''), $decider);
            return;
        }
        $reason = (string) ($stage === 'cancellation' ? $inv['cancel_reason'] : $inv['reversal_reason']);
        $stage === 'cancellation' ? $this->doCancel($inv, $reason, $actor, $decider) : $this->doReverse($inv, $reason, $actor, $decider);
    }

    /**
     * Post an approved invoice: under a lock on the order the quantities are checked again, the number is drawn from
     * the series, the invoice becomes immutable and its PDF is stored. Idempotent: a second call fails cleanly.
     * @param array<string, mixed> $invoice @param array<string, mixed> $user
     */
    public function post(array $invoice, array $user): array
    {
        if ($invoice['status'] === 'posted') {
            throw new DomainRuleException('This invoice is already posted as ' . $invoice['invoice_number'] . '.');
        }
        if ($invoice['status'] !== 'approved') {
            throw new DomainRuleException('Only approved invoices can be posted.');
        }
        $this->db->transaction(function () use ($invoice, $user): void {
            $this->lockOrder((int) $invoice['order_id']);
            $fresh = $this->find((int) $invoice['id']);
            if ($fresh['status'] !== 'approved') {
                throw new DomainRuleException('This invoice was posted or changed by someone else.');
            }
            $this->recheckQuantities($fresh);
            $series = $this->db->first("SELECT * FROM sales_invoice_series WHERE id = ? AND status = 'active'", [$fresh['series_id']])
                ?? throw new DomainRuleException('The invoice series is inactive. Choose another series on a new draft.');
            [$number, $seq, $fy] = (new InvoiceSeriesService($this->db))->next($series, (string) $fresh['invoice_date']);
            $n = $this->db->execute("UPDATE sales_invoices SET status = 'posted', invoice_number = ?, sequence_no = ?, financial_year = ?, posted_by = ?, posted_at = ?, updated_at = ?, version = version + 1
                WHERE id = ? AND status = 'approved'", [$number, $seq, $fy, $user['id'] ?? null, now(), now(), $invoice['id']]);
            if ($n !== 1) {
                throw new DomainRuleException('This invoice was posted by someone else.');
            }
            $this->log((int) $invoice['id'], 'posted', 'approved', 'posted', "Posted as {$number}. The invoice can no longer be edited.", $user);
            $posted = $this->find((int) $invoice['id']);
            $pdf = (new InvoicePdf())->render($posted, $this->items((int) $invoice['id']), $this->itemTaxes((int) $invoice['id']), $this->template($posted), false);
            $stored = SalesDocumentService::invoiceStore()->saveContent($pdf, 'pdf');
            $this->db->update('sales_invoices', ['pdf_stored_name' => $stored['stored'], 'pdf_sha256' => $stored['sha256']], ['id' => $invoice['id']]);
        });
        $posted = $this->find((int) $invoice['id']);
        (new SalesOrderService($this->db))->activityLog((int) $posted['order_id'], 'invoice_posted', 'Invoice ' . $posted['invoice_number'] . ' posted.', $user);
        App::activity()->log('sales.invoice_posted', 'Posted invoice ' . $posted['invoice_number'], 'sales_invoice', (int) $posted['id'], module: self::MODULE,
            newValues: ['number' => $posted['invoice_number'], 'order' => $posted['order_number']]);
        return $posted;
    }

    // ================================================================ cancellation and reversal

    /**
     * Drafts / pending / approved invoices are cancelled at once (a pending request is withdrawn). A posted invoice
     * is cancelled after the cancellation approval — unless goods were already dispatched against it, which needs a
     * reversal (credit note, Phase 10). The original invoice and its number are always kept.
     * @param array<string, mixed> $invoice @param array<string, mixed> $user
     */
    public function cancel(array $invoice, string $reason, array $user): string
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessage('reason', 'A cancellation reason is required.');
        }
        if (in_array($invoice['status'], ['cancelled', 'reversed'], true)) {
            throw new DomainRuleException('This invoice is already ' . $invoice['status'] . '.');
        }
        if ($invoice['status'] !== 'posted') {
            if ($invoice['status'] === 'pending_approval' && $invoice['approval_request_id'] !== null) {
                App::approvals()->cancel((int) $invoice['approval_request_id'], $user);
                $invoice = $this->find((int) $invoice['id']);
            }
            $this->doCancel($invoice, $reason, $user, $user);
            return 'cancelled';
        }
        if ($invoice['approval_stage'] !== null) {
            throw new DomainRuleException('A cancellation or reversal of this invoice is already waiting for approval.');
        }
        if ($this->db->scalar("SELECT 1 FROM sales_dispatches WHERE invoice_id = ? AND status IN ('dispatched', 'delivered', 'failed')", [$invoice['id']])) {
            throw new DomainRuleException('Goods were dispatched against this invoice. Use "Reverse" — the credit note is issued in Phase 10.');
        }
        return $this->requestPostedChange($invoice, 'cancellation', $reason, $user);
    }

    /** @param array<string, mixed> $invoice @param array<string, mixed> $user */
    public function reverse(array $invoice, string $reason, array $user): string
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessage('reason', 'A reason is required.');
        }
        if ($invoice['status'] !== 'posted') {
            throw new DomainRuleException('Only posted invoices can be reversed.');
        }
        if ($invoice['approval_stage'] !== null) {
            throw new DomainRuleException('A cancellation or reversal of this invoice is already waiting for approval.');
        }
        return $this->requestPostedChange($invoice, 'reversal', $reason, $user);
    }

    /** @param array<string, mixed> $invoice @param array<string, mixed> $user */
    private function requestPostedChange(array $invoice, string $stage, string $reason, array $user): string
    {
        $col = $stage === 'cancellation' ? 'cancel_reason' : 'reversal_reason';
        $this->db->update('sales_invoices', ['approval_stage' => $stage, $col => mb_substr($reason, 0, 255)], ['id' => $invoice['id']]);
        $this->log((int) $invoice['id'], $stage . '_requested', 'posted', 'posted', ucfirst($stage) . ' requested: ' . $reason, $user);
        try {
            $req = App::approvals()->submit($stage === 'cancellation' ? 'sales_invoice_cancellation' : 'sales_invoice_correction', $stage === 'cancellation' ? self::SUBJECT_CANCEL : self::SUBJECT_REVERSE,
                (int) $invoice['id'], Money::toFloat(Money::fromDb($invoice['grand_total'])), ucfirst($stage) . ' of invoice ' . $invoice['invoice_number'], $user, self::MODULE . ($stage === 'cancellation' ? '.cancel' : '.reverse'));
        } catch (\Throwable $e) {
            $this->db->update('sales_invoices', ['approval_stage' => null, $col => null], ['id' => $invoice['id']]);
            throw $e;
        }
        if ($req['status'] === 'pending') {
            $this->db->update('sales_invoices', ['approval_request_id' => (int) $req['id']], ['id' => $invoice['id']]);
            return 'pending';
        }
        return $stage === 'cancellation' ? 'cancelled' : 'reversed';
    }

    /** @param array<string, mixed> $invoice @param array<string, mixed> $actor @param array<string, mixed> $decider */
    private function doCancel(array $invoice, string $reason, array $actor, array $decider): void
    {
        $n = $this->db->execute("UPDATE sales_invoices SET status = 'cancelled', approval_stage = NULL, cancelled_by = ?, cancelled_at = ?, cancel_reason = ?, updated_at = ?, version = version + 1
            WHERE id = ? AND status = ?", [$actor['id'] ?? null, now(), mb_substr($reason, 0, 255), now(), $invoice['id'], $invoice['status']]);
        if ($n !== 1) {
            throw new DomainRuleException('This invoice was changed by someone else.');
        }
        $this->db->update('sales_dispatches', ['invoice_id' => null], ['invoice_id' => $invoice['id'], 'status' => 'draft']);
        $this->log((int) $invoice['id'], 'cancelled', (string) $invoice['status'], 'cancelled', 'Cancelled: ' . $reason . ($invoice['invoice_number'] ? ' — number ' . $invoice['invoice_number'] . ' stays used.' : '')
            . ((int) ($decider['id'] ?? 0) !== (int) ($actor['id'] ?? 0) ? ' Approved by ' . ($decider['name'] ?? 'approver') . '.' : ''), $actor);
        (new SalesOrderService($this->db))->activityLog((int) $invoice['order_id'], 'invoice_cancelled', 'Invoice ' . ($invoice['invoice_number'] ?? '(draft)') . ' cancelled: ' . $reason, $actor);
        App::activity()->log('sales.invoice_cancelled', 'Cancelled invoice ' . ($invoice['invoice_number'] ?? '#' . $invoice['id']), 'sales_invoice', (int) $invoice['id'], module: self::MODULE, newValues: ['reason' => $reason]);
    }

    /** @param array<string, mixed> $invoice @param array<string, mixed> $actor @param array<string, mixed> $decider */
    private function doReverse(array $invoice, string $reason, array $actor, array $decider): void
    {
        $ref = 'CN-PENDING/' . $invoice['invoice_number'];
        $n = $this->db->execute("UPDATE sales_invoices SET status = 'reversed', approval_stage = NULL, reversed_by = ?, reversed_at = ?, credit_note_reference = ?, updated_at = ?, version = version + 1
            WHERE id = ? AND status = 'posted'", [$actor['id'] ?? null, now(), mb_substr($ref, 0, 60), now(), $invoice['id']]);
        if ($n !== 1) {
            throw new DomainRuleException('This invoice was changed by someone else.');
        }
        $this->log((int) $invoice['id'], 'reversed', 'posted', 'reversed', 'Reversed: ' . $reason . '. Credit note to be issued in Phase 10 (reference ' . $ref . ').', $decider);
        (new SalesOrderService($this->db))->activityLog((int) $invoice['order_id'], 'invoice_reversed', 'Invoice ' . $invoice['invoice_number'] . ' reversed: ' . $reason, $actor);
        App::activity()->log('sales.invoice_reversed', 'Reversed invoice ' . $invoice['invoice_number'], 'sales_invoice', (int) $invoice['id'], module: self::MODULE, newValues: ['reason' => $reason, 'credit_note' => $ref]);
    }

    // ================================================================ PDF

    /** PDF bytes: the stored file of a posted invoice, or a "draft" preview built from the snapshots. @param array<string, mixed> $invoice */
    public function pdf(array $invoice): string
    {
        if ($invoice['pdf_stored_name'] !== null) {
            $bytes = SalesDocumentService::invoiceStore()->read((string) $invoice['pdf_stored_name']);
            if (hash('sha256', $bytes) !== $invoice['pdf_sha256']) {
                throw new DomainRuleException('The stored invoice PDF does not match its checksum.');
            }
            return $bytes;
        }
        return (new InvoicePdf())->render($invoice, $this->items((int) $invoice['id']), $this->itemTaxes((int) $invoice['id']), $this->template($invoice), !in_array($invoice['status'], ['posted', 'cancelled', 'reversed'], true));
    }

    /** @param array<string, mixed> $invoice @return array<string, mixed> */
    public function template(array $invoice): array
    {
        $t = $invoice['template_id'] !== null ? $this->db->first('SELECT * FROM sales_invoice_templates WHERE id = ?', [$invoice['template_id']]) : null;
        $t ??= ['title' => 'Tax Invoice', 'accent_color' => '#1d4ed8', 'header_note' => null, 'footer_note' => null, 'show_signature' => 1, 'signature_label' => 'Authorised Signatory', 'show_bank_details' => 0];
        $t['bank'] = $invoice['bank_snapshot_encrypted'] !== null ? (array) json_decode(FieldCipher::decrypt((string) $invoice['bank_snapshot_encrypted']), true) : null;
        if ($invoice['document_type'] === 'bill_of_supply') {
            $t['title'] = 'Bill of Supply';
        }
        return $t;
    }

    // ================================================================ internals

    /** Take the order's row lock (MySQL) / the write lock (SQLite) so two invoices cannot take the same quantity. */
    private function lockOrder(int $orderId): void
    {
        $this->db->execute('UPDATE sales_orders SET updated_at = updated_at WHERE id = ?', [$orderId]);
    }

    /** @param array<string, mixed> $invoice */
    private function recheckQuantities(array $invoice): void
    {
        $avail = $this->invoiceable((int) $invoice['order_id'], (int) $invoice['id']);
        foreach ($this->items((int) $invoice['id']) as $it) {
            $a = $avail[(int) $it['order_item_id']] ?? null;
            if ($a === null || Qty::fromDb($it['quantity']) > $a['remaining']) {
                throw new DomainRuleException("Line {$it['line_no']} would invoice more than ordered — another invoice already covers this quantity.");
            }
        }
        $order = $this->db->first('SELECT status FROM sales_orders WHERE id = ?', [$invoice['order_id']]);
        if (!in_array($order['status'] ?? '', self::ELIGIBLE_ORDER, true)) {
            throw new DomainRuleException('The order is no longer confirmed (' . ($order['status'] ?? '?') . ').');
        }
    }

    /** Discounts already on other active invoices, per order item (paise). @return array<int, int> */
    private function invoicedDiscounts(int $orderId, ?int $except): array
    {
        $out = [];
        foreach ($this->db->select("SELECT ii.order_item_id, SUM(ii.discount_amount) AS d FROM sales_invoice_items ii JOIN sales_invoices v ON v.id = ii.invoice_id
            WHERE v.order_id = ? AND v.status IN ('draft', 'pending_approval', 'approved', 'posted')" . ($except !== null ? ' AND v.id <> ?' : '') . ' GROUP BY ii.order_item_id', $except !== null ? [$orderId, $except] : [$orderId]) as $r) {
            $out[(int) $r['order_item_id']] = Money::fromDb($r['d']);
        }
        return $out;
    }

    /** @param array<string, mixed>|null $user */
    public function log(int $invoiceId, string $event, ?string $from, ?string $to, string $description, ?array $user): void
    {
        $this->db->insert('sales_invoice_history', ['invoice_id' => $invoiceId, 'event' => $event, 'from_status' => $from, 'to_status' => $to, 'description' => mb_substr($description, 0, 500),
            'user_id' => $user['id'] ?? null, 'created_at' => now()]);
    }

    private static function text(mixed $v): ?string
    {
        $v = trim((string) ($v ?? ''));
        return $v === '' ? null : mb_substr($v, 0, 2000);
    }

    private const SELECT = 'SELECT i.*, o.order_number, o.order_date, o.external_order_id, o.status AS order_status, s.name AS series_name, g.gstin, c.customer_code, c.name AS customer_name,
            p.name AS platform_name, sa.name AS account_name, cu.name AS created_by_name, au.name AS approved_by_name, pu.name AS posted_by_name, xu.name AS cancelled_by_name, ru.name AS reversed_by_name
        FROM sales_invoices i JOIN sales_orders o ON o.id = i.order_id JOIN sales_invoice_series s ON s.id = i.series_id JOIN gst_registrations g ON g.id = i.gst_registration_id
        LEFT JOIN sales_customers c ON c.id = i.customer_id LEFT JOIN ecommerce_platforms p ON p.id = i.platform_id LEFT JOIN ecommerce_seller_accounts sa ON sa.id = i.seller_account_id
        LEFT JOIN users cu ON cu.id = i.created_by LEFT JOIN users au ON au.id = i.approved_by LEFT JOIN users pu ON pu.id = i.posted_by LEFT JOIN users xu ON xu.id = i.cancelled_by
        LEFT JOIN users ru ON ru.id = i.reversed_by';
}
