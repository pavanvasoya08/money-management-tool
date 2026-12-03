<?php

declare(strict_types=1);

namespace App\Services\Sales\Analytics;

use App\Core\App;
use App\Core\Database;
use App\Support\Money;
use App\Support\Qty;

/**
 * Internal sales data consistency checks (Phase 9C). Compares the stored order, invoice, dispatch, delivery and
 * reservation records with each other and lists every exception. Read-only: nothing is corrected automatically.
 * Not a marketplace settlement reconciliation (Phase 10) and not a GST reconciliation (Phase 13).
 *
 * Every check runs within the user's analytics scope and the order-date range of the filters.
 */
final class SalesReconciliationService
{
    /** key => [title, explanation] */
    public const CHECKS = [
        'order_totals' => ['Order header vs items', 'Σ item taxable value, Σ item tax and Σ line totals + charges + round-off must equal the order header.'],
        'invoice_totals' => ['Invoice header vs items', 'Σ invoice line taxable value, Σ line tax (and its CGST / SGST / IGST / cess rows) and Σ line totals + charges + round-off must equal the invoice header.'],
        'over_invoiced' => ['Over-invoiced quantities', 'Active invoices (draft, pending, approved, posted) of an order line add up to more than the ordered quantity.'],
        'duplicate_invoices' => ['Duplicate invoice references', 'The same invoice number appears more than once for a GST registration.'],
        'missing_invoices' => ['Dispatched but not invoiced', 'Goods were dispatched (posted) for more than the posted invoices of the order line cover.'],
        'over_dispatched' => ['Over-dispatched quantities', 'Posted dispatches of an order line exceed the ordered quantity, or differ from the line\'s fulfilled quantity.'],
        'over_delivered' => ['Delivered more than dispatched', 'A dispatch line records a larger delivered quantity than was dispatched.'],
        'reservations' => ['Reservation inconsistencies', 'Open reserved quantity plus dispatched quantity is more than ordered, or a cancelled order still holds an open reservation.'],
        'incomplete_fulfillment' => ['Incomplete or inconsistent fulfillment', 'Orders marked fulfilled with quantities still pending, partly fulfilled orders without a posted dispatch, or cancelled orders with posted dispatches.'],
        'unlinked_dispatches' => ['Unlinked dispatch records', 'Posted dispatches without a stock document, stock-tracked dispatch lines without a stock-document line, or dispatches linked to a cancelled / reversed invoice.'],
    ];
    private const ROW_LIMIT = 200;

    public function __construct(private readonly Database $db)
    {
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $f @return array<string, array{title: string, explanation: string, count: int, rows: list<array<string, string>>}> */
    public function run(array $user, array $f): array
    {
        [$w, $p] = AnalyticsFilter::orders($user, $f);
        $out = [];
        foreach (self::CHECKS as $key => [$title, $explain]) {
            $rows = $this->{lcfirst(str_replace('_', '', ucwords($key, '_')))}($w, $p);
            $out[$key] = ['title' => $title, 'explanation' => $explain, 'count' => count($rows), 'rows' => array_slice($rows, 0, self::ROW_LIMIT)];
        }
        return $out;
    }

    /** Save a run summary (counts only). @param array<string, mixed> $user @param array<string, mixed> $f @param array<string, array<string, mixed>> $result */
    public function log(array $user, array $f, array $result): int
    {
        $counts = array_map(static fn ($r) => $r['count'], $result);
        $issues = array_sum($counts);
        $id = $this->db->insert('sales_data_reconciliation_logs', ['run_by' => (int) $user['id'], 'period_from' => $f['from'], 'period_to' => $f['to'], 'results' => json_encode($counts, JSON_THROW_ON_ERROR),
            'issue_count' => $issues, 'status' => $issues === 0 ? 'clean' : 'issues', 'created_at' => now()]);
        App::activity()->log('sales.reconciliation_run', "Ran sales data checks ({$issues} issue(s))", 'sales_data_reconciliation', $id, module: AnalyticsFilter::MODULE,
            newValues: ['from' => $f['from'], 'to' => $f['to'], 'counts' => $counts]);
        return $id;
    }

    private static function diff(mixed $a, mixed $b): bool
    {
        return Money::fromDb($a) !== Money::fromDb($b);
    }

    private static function money(mixed $v): string
    {
        return Money::format(Money::fromDb($v));
    }

    private static function qty(mixed $v): string
    {
        return Qty::format(Qty::fromDb($v));
    }

    /** @param list<mixed> $p @return list<array<string, string>> */
    private function orderTotals(string $w, array $p): array
    {
        $out = [];
        foreach ($this->db->select("SELECT o.id, o.order_number, o.taxable_total, o.tax_total, o.cgst_total, o.sgst_total, o.igst_total, o.cess_total, o.grand_total, o.shipping_charges, o.other_charges, o.round_off,
                (SELECT SUM(i.taxable_value) FROM sales_order_items i WHERE i.order_id = o.id) AS it, (SELECT SUM(i.tax_amount) FROM sales_order_items i WHERE i.order_id = o.id) AS ix,
                (SELECT SUM(i.line_total) FROM sales_order_items i WHERE i.order_id = o.id) AS il,
                (SELECT SUM(x.amount) FROM sales_order_item_taxes x JOIN sales_order_items i ON i.id = x.item_id WHERE i.order_id = o.id) AS ir
                FROM sales_orders o WHERE {$w}", $p) as $o) {
            $issues = [];
            if (self::diff($o['taxable_total'], $o['it'])) {
                $issues[] = 'taxable ' . self::money($o['taxable_total']) . ' vs items ' . self::money($o['it']);
            }
            if (self::diff($o['tax_total'], $o['ix'])) {
                $issues[] = 'tax ' . self::money($o['tax_total']) . ' vs items ' . self::money($o['ix']);
            }
            $split = Money::fromDb($o['cgst_total']) + Money::fromDb($o['sgst_total']) + Money::fromDb($o['igst_total']) + Money::fromDb($o['cess_total']);
            if ($split !== Money::fromDb($o['tax_total']) || ($o['ir'] !== null && Money::fromDb($o['ir']) !== $split)) {
                $issues[] = 'CGST + SGST + IGST + cess ' . Money::format($split) . ' vs tax ' . self::money($o['tax_total']);
            }
            $expected = Money::fromDb($o['il']) + Money::fromDb($o['shipping_charges']) + Money::fromDb($o['other_charges']) + Money::fromDb($o['round_off']);
            if ($expected !== Money::fromDb($o['grand_total'])) {
                $issues[] = 'total ' . self::money($o['grand_total']) . ' vs lines + charges + round-off ' . Money::format($expected);
            }
            if ($issues !== []) {
                $out[] = ['order' => $o['order_number'], 'order_id' => (string) $o['id'], 'reference' => '', 'detail' => implode('; ', $issues)];
            }
        }
        return $out;
    }

    /** @param list<mixed> $p @return list<array<string, string>> */
    private function invoiceTotals(string $w, array $p): array
    {
        $out = [];
        foreach ($this->db->select("SELECT v.id, v.invoice_number, v.status, o.order_number, o.id AS order_id, v.taxable_total, v.tax_total, v.cgst_total, v.sgst_total, v.igst_total, v.cess_total, v.grand_total,
                v.shipping_charges, v.other_charges, v.round_off,
                (SELECT SUM(ii.taxable_value) FROM sales_invoice_items ii WHERE ii.invoice_id = v.id) AS it, (SELECT SUM(ii.tax_amount) FROM sales_invoice_items ii WHERE ii.invoice_id = v.id) AS ix,
                (SELECT SUM(ii.line_total) FROM sales_invoice_items ii WHERE ii.invoice_id = v.id) AS il,
                (SELECT SUM(x.amount) FROM sales_invoice_item_taxes x JOIN sales_invoice_items ii ON ii.id = x.item_id WHERE ii.invoice_id = v.id) AS ir
                FROM sales_invoices v JOIN sales_orders o ON o.id = v.order_id WHERE {$w} AND v.status <> 'cancelled'", $p) as $v) {
            $issues = [];
            if (self::diff($v['taxable_total'], $v['it'])) {
                $issues[] = 'taxable ' . self::money($v['taxable_total']) . ' vs lines ' . self::money($v['it']);
            }
            if (self::diff($v['tax_total'], $v['ix'])) {
                $issues[] = 'tax ' . self::money($v['tax_total']) . ' vs lines ' . self::money($v['ix']);
            }
            $split = Money::fromDb($v['cgst_total']) + Money::fromDb($v['sgst_total']) + Money::fromDb($v['igst_total']) + Money::fromDb($v['cess_total']);
            if ($split !== Money::fromDb($v['tax_total']) || Money::fromDb($v['ir']) !== Money::fromDb($v['ix'])) {
                $issues[] = 'tax rows ' . self::money($v['ir']) . ' / split ' . Money::format($split) . ' vs tax ' . self::money($v['tax_total']);
            }
            $expected = Money::fromDb($v['il']) + Money::fromDb($v['shipping_charges']) + Money::fromDb($v['other_charges']) + Money::fromDb($v['round_off']);
            if ($expected !== Money::fromDb($v['grand_total'])) {
                $issues[] = 'total ' . self::money($v['grand_total']) . ' vs lines + charges + round-off ' . Money::format($expected);
            }
            if ($issues !== []) {
                $out[] = ['order' => $v['order_number'], 'order_id' => (string) $v['order_id'], 'reference' => (string) ($v['invoice_number'] ?? 'Draft #' . $v['id']), 'detail' => implode('; ', $issues)];
            }
        }
        return $out;
    }

    /** @param list<mixed> $p @return list<array<string, string>> */
    private function overInvoiced(string $w, array $p): array
    {
        $out = [];
        foreach ($this->db->select("SELECT o.id, o.order_number, i.line_no, i.product_name, i.quantity,
                (SELECT COALESCE(SUM(ii.quantity), 0) FROM sales_invoice_items ii JOIN sales_invoices v ON v.id = ii.invoice_id WHERE ii.order_item_id = i.id
                    AND v.status IN ('draft', 'pending_approval', 'approved', 'posted')) AS inv
                FROM sales_order_items i JOIN sales_orders o ON o.id = i.order_id WHERE {$w}", $p) as $r) {
            if (Qty::fromDb($r['inv']) > Qty::fromDb($r['quantity'])) {
                $out[] = ['order' => $r['order_number'], 'order_id' => (string) $r['id'], 'reference' => 'Line ' . $r['line_no'] . ' · ' . $r['product_name'],
                    'detail' => 'ordered ' . self::qty($r['quantity']) . ', on active invoices ' . self::qty($r['inv'])];
            }
        }
        return $out;
    }

    /** @param list<mixed> $p @return list<array<string, string>> */
    private function duplicateInvoices(string $w, array $p): array
    {
        $out = [];
        foreach ($this->db->select("SELECT v.gst_registration_id, v.invoice_number, COUNT(*) AS n, MIN(o.order_number) AS order_number, MIN(o.id) AS order_id
                FROM sales_invoices v JOIN sales_orders o ON o.id = v.order_id WHERE {$w} AND v.invoice_number IS NOT NULL
                GROUP BY v.gst_registration_id, v.invoice_number HAVING COUNT(*) > 1", $p) as $r) {
            $out[] = ['order' => $r['order_number'], 'order_id' => (string) $r['order_id'], 'reference' => (string) $r['invoice_number'], 'detail' => $r['n'] . ' invoices share this number'];
        }
        return $out;
    }

    /** @param list<mixed> $p @return list<array<string, string>> */
    private function missingInvoices(string $w, array $p): array
    {
        $out = [];
        $shipped = "'" . implode("', '", AnalyticsFilter::SHIPPED) . "'";
        foreach ($this->db->select("SELECT o.id, o.order_number, i.line_no, i.product_name,
                (SELECT COALESCE(SUM(di.quantity), 0) FROM sales_dispatch_items di JOIN sales_dispatches d ON d.id = di.dispatch_id WHERE di.order_item_id = i.id AND d.status IN ({$shipped})) AS disp,
                (SELECT COALESCE(SUM(ii.quantity), 0) FROM sales_invoice_items ii JOIN sales_invoices v ON v.id = ii.invoice_id WHERE ii.order_item_id = i.id AND v.status = 'posted') AS inv
                FROM sales_order_items i JOIN sales_orders o ON o.id = i.order_id WHERE {$w}", $p) as $r) {
            if (Qty::fromDb($r['disp']) > Qty::fromDb($r['inv'])) {
                $out[] = ['order' => $r['order_number'], 'order_id' => (string) $r['id'], 'reference' => 'Line ' . $r['line_no'] . ' · ' . $r['product_name'],
                    'detail' => 'dispatched ' . self::qty($r['disp']) . ', on posted invoices ' . self::qty($r['inv'])];
            }
        }
        return $out;
    }

    /** @param list<mixed> $p @return list<array<string, string>> */
    private function overDispatched(string $w, array $p): array
    {
        $out = [];
        $shipped = "'" . implode("', '", AnalyticsFilter::SHIPPED) . "'";
        foreach ($this->db->select("SELECT o.id, o.order_number, i.line_no, i.product_name, i.quantity, i.fulfilled_quantity,
                (SELECT COALESCE(SUM(di.quantity), 0) FROM sales_dispatch_items di JOIN sales_dispatches d ON d.id = di.dispatch_id WHERE di.order_item_id = i.id AND d.status IN ({$shipped})) AS disp
                FROM sales_order_items i JOIN sales_orders o ON o.id = i.order_id WHERE {$w}", $p) as $r) {
            $issues = [];
            if (Qty::fromDb($r['disp']) > Qty::fromDb($r['quantity'])) {
                $issues[] = 'dispatched ' . self::qty($r['disp']) . ' > ordered ' . self::qty($r['quantity']);
            }
            if (Qty::fromDb($r['disp']) !== Qty::fromDb($r['fulfilled_quantity'])) {
                $issues[] = 'fulfilled quantity on the line ' . self::qty($r['fulfilled_quantity']) . ' ≠ posted dispatches ' . self::qty($r['disp']);
            }
            if ($issues !== []) {
                $out[] = ['order' => $r['order_number'], 'order_id' => (string) $r['id'], 'reference' => 'Line ' . $r['line_no'] . ' · ' . $r['product_name'], 'detail' => implode('; ', $issues)];
            }
        }
        return $out;
    }

    /** @param list<mixed> $p @return list<array<string, string>> */
    private function overDelivered(string $w, array $p): array
    {
        $out = [];
        foreach ($this->db->select("SELECT o.id, o.order_number, d.dispatch_no, d.status, di.quantity, di.delivered_quantity FROM sales_dispatch_items di JOIN sales_dispatches d ON d.id = di.dispatch_id
                JOIN sales_orders o ON o.id = d.order_id WHERE {$w}", $p) as $r) {
            if (Qty::fromDb($r['delivered_quantity']) > Qty::fromDb($r['quantity']) || (Qty::fromDb($r['delivered_quantity']) > 0 && $r['status'] !== 'delivered')) {
                $out[] = ['order' => $r['order_number'], 'order_id' => (string) $r['id'], 'reference' => (string) $r['dispatch_no'],
                    'detail' => 'dispatched ' . self::qty($r['quantity']) . ', delivered ' . self::qty($r['delivered_quantity']) . ' (dispatch ' . str_replace('_', ' ', (string) $r['status']) . ')'];
            }
        }
        return $out;
    }

    /** @param list<mixed> $p @return list<array<string, string>> */
    private function reservations(string $w, array $p): array
    {
        $out = [];
        foreach ($this->db->select("SELECT o.id, o.order_number, o.status, i.line_no, i.product_name, i.quantity, i.fulfilled_quantity,
                (SELECT COALESCE(SUM(ri.quantity - ri.qty_fulfilled - ri.qty_released), 0) FROM sales_order_warehouse_allocations a JOIN inventory_reservation_items ri ON ri.id = a.reservation_item_id
                    WHERE a.item_id = i.id AND ri.status IN ('active', 'partially_fulfilled')) AS open_res
                FROM sales_order_items i JOIN sales_orders o ON o.id = i.order_id WHERE {$w} AND i.tracks_inventory = 1", $p) as $r) {
            $open = Qty::fromDb($r['open_res']);
            if ($open + Qty::fromDb($r['fulfilled_quantity']) > Qty::fromDb($r['quantity'])) {
                $out[] = ['order' => $r['order_number'], 'order_id' => (string) $r['id'], 'reference' => 'Line ' . $r['line_no'] . ' · ' . $r['product_name'],
                    'detail' => 'reserved ' . self::qty($open) . ' + dispatched ' . self::qty($r['fulfilled_quantity']) . ' > ordered ' . self::qty($r['quantity'])];
            } elseif ($open > 0 && in_array($r['status'], ['cancelled', 'rejected', 'fulfilled'], true)) {
                $out[] = ['order' => $r['order_number'], 'order_id' => (string) $r['id'], 'reference' => 'Line ' . $r['line_no'] . ' · ' . $r['product_name'],
                    'detail' => self::qty($open) . ' still reserved although the order is ' . $r['status']];
            }
        }
        return $out;
    }

    /** @param list<mixed> $p @return list<array<string, string>> */
    private function incompleteFulfillment(string $w, array $p): array
    {
        $out = [];
        $shipped = "'" . implode("', '", AnalyticsFilter::SHIPPED) . "'";
        foreach ($this->db->select("SELECT o.id, o.order_number, o.status, o.total_quantity,
                (SELECT COALESCE(SUM(i.fulfilled_quantity), 0) FROM sales_order_items i WHERE i.order_id = o.id) AS done,
                (SELECT COUNT(*) FROM sales_dispatches d WHERE d.order_id = o.id AND d.status IN ({$shipped})) AS posted
                FROM sales_orders o WHERE {$w} AND (o.status IN ('fulfilled', 'partially_fulfilled', 'cancelled', 'rejected'))", $p) as $r) {
            $pending = Qty::fromDb($r['total_quantity']) - Qty::fromDb($r['done']);
            $detail = match (true) {
                $r['status'] === 'fulfilled' && $pending > 0 => 'marked fulfilled but ' . Qty::format($pending) . ' still pending',
                $r['status'] === 'partially_fulfilled' && (int) $r['posted'] === 0 => 'partly fulfilled without a posted dispatch',
                $r['status'] === 'partially_fulfilled' && $pending <= 0 => 'everything dispatched but the order is still partly fulfilled',
                in_array($r['status'], ['cancelled', 'rejected'], true) && (int) $r['posted'] > 0 => $r['status'] . ' order with ' . $r['posted'] . ' posted dispatch(es)',
                default => null,
            };
            if ($detail !== null) {
                $out[] = ['order' => $r['order_number'], 'order_id' => (string) $r['id'], 'reference' => '', 'detail' => $detail];
            }
        }
        return $out;
    }

    /** @param list<mixed> $p @return list<array<string, string>> */
    private function unlinkedDispatches(string $w, array $p): array
    {
        $out = [];
        $shipped = "'" . implode("', '", AnalyticsFilter::SHIPPED) . "'";
        foreach ($this->db->select("SELECT o.id, o.order_number, d.dispatch_no, d.inventory_entry_id, v.status AS invoice_status, v.invoice_number,
                (SELECT COUNT(*) FROM sales_dispatch_items di WHERE di.dispatch_id = d.id AND di.tracks_inventory = 1 AND di.entry_item_id IS NULL) AS unlinked_lines,
                (SELECT COUNT(*) FROM inventory_entries e WHERE e.id = d.inventory_entry_id) AS entry_exists
                FROM sales_dispatches d JOIN sales_orders o ON o.id = d.order_id LEFT JOIN sales_invoices v ON v.id = d.invoice_id WHERE {$w} AND d.status IN ({$shipped})", $p) as $r) {
            $issues = [];
            if ($r['inventory_entry_id'] === null || (int) $r['entry_exists'] === 0) {
                $issues[] = 'no stock document linked';
            }
            if ((int) $r['unlinked_lines'] > 0) {
                $issues[] = $r['unlinked_lines'] . ' stock-tracked line(s) without a stock-document line';
            }
            if (in_array($r['invoice_status'], ['cancelled', 'reversed'], true)) {
                $issues[] = 'linked invoice ' . $r['invoice_number'] . ' is ' . $r['invoice_status'];
            }
            if ($issues !== []) {
                $out[] = ['order' => $r['order_number'], 'order_id' => (string) $r['id'], 'reference' => (string) $r['dispatch_no'], 'detail' => implode('; ', $issues)];
            }
        }
        return $out;
    }
}
