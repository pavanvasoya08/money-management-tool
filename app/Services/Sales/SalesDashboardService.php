<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Core\App;
use App\Core\Database;
use App\Support\BusinessDate;
use App\Support\Money;

/**
 * Sales dashboard figures within the user's record scope. Order value is NOT revenue: there are no invoices
 * until Phase 9B and no payment records until later phases, so the dashboard shows order value, discounts, tax
 * and shipping of the orders, and the payment status as reported — never "revenue", "invoiced" or "outstanding".
 * Cancelled and rejected orders are excluded from the value totals.
 */
final class SalesDashboardService
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $f @return array<string, mixed> */
    public function summary(array $user, array $f): array
    {
        [$w, $p] = $this->where($user, $f);
        $from = ' FROM sales_orders o WHERE ' . $w;
        $today = BusinessDate::today();
        $month = substr($today, 0, 7) . '-01';
        $counts = ['total' => 0, 'today' => 0, 'month' => 0];
        $row = $this->db->first("SELECT COUNT(*) AS total, SUM(CASE WHEN o.order_date = ? THEN 1 ELSE 0 END) AS today, SUM(CASE WHEN o.order_date >= ? THEN 1 ELSE 0 END) AS month {$from}",
            array_merge([$today, $month], $p));
        foreach ($counts as $k => $_) {
            $counts[$k] = (int) ($row[$k] ?? 0);
        }
        $byStatus = array_fill_keys(array_keys(SalesOrderService::STATUSES), 0);
        foreach ($this->db->select("SELECT o.status, COUNT(*) AS n {$from} GROUP BY o.status", $p) as $r) {
            $byStatus[$r['status']] = (int) $r['n'];
        }
        $stages = [];
        foreach ($this->db->select("SELECT o.fulfillment_stage, COUNT(*) AS n {$from} AND o.status NOT IN ('cancelled', 'rejected') GROUP BY o.fulfillment_stage", $p) as $r) {
            $stages[(string) $r['fulfillment_stage']] = (int) $r['n'];
        }
        $live = " AND o.status NOT IN ('cancelled', 'rejected')";
        $t = $this->db->first("SELECT COALESCE(SUM(o.total_quantity), 0) AS qty, COALESCE(SUM(o.grand_total), 0) AS value, COALESCE(SUM(o.item_discount_total + o.order_discount_amount), 0) AS discount,
            COALESCE(SUM(o.tax_total), 0) AS tax, COALESCE(SUM(o.shipping_charges), 0) AS shipping, COUNT(*) AS n {$from}{$live}", $p);
        $payments = [];
        foreach ($this->db->select("SELECT o.payment_status, COUNT(*) AS n, COALESCE(SUM(o.grand_total), 0) AS value {$from}{$live} GROUP BY o.payment_status", $p) as $r) {
            $payments[$r['payment_status']] = ['n' => (int) $r['n'], 'value' => Money::fromDb($r['value'])];
        }
        return [
            'counts' => $counts, 'status' => $byStatus, 'stages' => $stages,
            'totals' => ['quantity' => $t['qty'], 'value' => Money::fromDb($t['value']), 'discount' => Money::fromDb($t['discount']), 'tax' => Money::fromDb($t['tax']),
                'shipping' => Money::fromDb($t['shipping']), 'orders' => (int) $t['n']],
            'payments' => $payments,
            'by_platform' => $this->db->select("SELECT COALESCE(p.name, 'Manual / own channels') AS name, o.order_source, COUNT(*) AS n, COALESCE(SUM(o.grand_total), 0) AS value
                FROM sales_orders o LEFT JOIN ecommerce_platforms p ON p.id = o.platform_id WHERE {$w}{$live} GROUP BY p.name, o.order_source ORDER BY value DESC LIMIT 20", $p),
            'by_account' => $this->db->select("SELECT a.name, a.account_code, COUNT(*) AS n, COALESCE(SUM(o.grand_total), 0) AS value
                FROM sales_orders o JOIN ecommerce_seller_accounts a ON a.id = o.seller_account_id WHERE {$w}{$live} GROUP BY a.name, a.account_code ORDER BY value DESC LIMIT 20", $p),
            'recent' => $this->db->select("SELECT o.id, o.order_number, o.order_source, o.order_date, o.status, o.payment_status, o.grand_total, o.currency, c.name AS customer_name, p.name AS platform_name
                FROM sales_orders o LEFT JOIN sales_customers c ON c.id = o.customer_id LEFT JOIN ecommerce_platforms p ON p.id = o.platform_id WHERE {$w} ORDER BY o.id DESC LIMIT 10", $p),
            'attention' => [
                'review' => (int) $this->db->scalar("SELECT COUNT(*) {$from} AND o.tax_status = 'review_required' AND o.status = 'draft'", $p),
                'approvals' => (int) $this->db->scalar("SELECT COUNT(*) {$from} AND o.approval_stage IS NOT NULL", $p),
                'marketplace_cancelled' => (int) $this->db->scalar("SELECT COUNT(*) {$from} AND o.external_cancelled = 1 AND o.status NOT IN ('cancelled', 'rejected')", $p),
            ],
        ];
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $f @return array{0: string, 1: list<mixed>} */
    private function where(array $user, array $f): array
    {
        [$w, $p] = App::dataAccess()->constrain($user, SalesOrderService::MODULE, 'o');
        $map = ['source' => 'o.order_source', 'platform' => 'o.platform_id', 'account' => 'o.seller_account_id', 'gst' => 'o.gst_registration_id', 'warehouse' => 'o.warehouse_id',
            'status' => 'o.status', 'payment' => 'o.payment_status', 'fulfillment' => 'o.fulfillment_status', 'customer' => 'o.customer_id'];
        foreach ($map as $k => $col) {
            if (($f[$k] ?? '') !== '') {
                $w .= " AND {$col} = ?";
                $p[] = $f[$k];
            }
        }
        foreach (['from' => '>=', 'to' => '<='] as $k => $op) {
            if (($f[$k] ?? '') !== '' && BusinessDate::isValid((string) $f[$k])) {
                $w .= " AND o.order_date {$op} ?";
                $p[] = $f[$k];
            }
        }
        return [$w, $p];
    }
}
