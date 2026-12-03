<?php

declare(strict_types=1);

namespace App\Services\Sales\Analytics\Integration;

/**
 * Phase 12 hook: read-only sales figures of a period for the accounting and financial-statement phase. It reports
 * stored figures only and creates no journal entries; order value is not revenue and the cost figure is an estimate.
 */
interface SalesSummarySource
{
    /**
     * @param array<string, mixed> $user
     * @return array{period: array{from: string, to: string}, committed_orders: int, order_taxable: int, order_tax: int, order_value: int,
     *     invoiced_taxable: int, invoiced_tax: int, invoiced_value: int, invoice_count: int, dispatched_sales_value: int, dispatched_cost_estimate: int,
     *     uncosted_quantity: string, marketplace_charges: array<string, int>|null, money_unit: string}
     */
    public function periodSummary(array $user, string $from, string $to): array;
}
