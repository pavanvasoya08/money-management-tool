<?php

declare(strict_types=1);

namespace App\Services\Sales\Analytics\Integration;

use App\Core\Database;
use App\Exceptions\HttpException;
use App\Services\Sales\Analytics\AnalyticsFilter;
use App\Services\Sales\Analytics\SalesAnalyticsService;
use App\Services\Sales\Analytics\SalesReportService;

/**
 * The Phase 9C side of the Phase 10 / 12 / 13 hooks: delegates to the analytics services, so later phases read the
 * same figures as the screens — with the caller's record scope and permissions, and never changing anything.
 */
final class SalesAnalyticsIntegration implements SalesSummarySource, OutputTaxSource
{
    private SalesAnalyticsService $analytics;
    private SalesReportService $reports;

    public function __construct(Database $db, private readonly MarketplaceChargesSource $charges = new NoVerifiedMarketplaceCharges())
    {
        $this->analytics = new SalesAnalyticsService($db);
        $this->reports = new SalesReportService($db);
    }

    public function periodSummary(array $user, string $from, string $to): array
    {
        if (!SalesReportService::can($user, 'view_dashboard') || !SalesReportService::can($user, 'view_sales_values')) {
            throw new HttpException(403, 'Sales figures need the sales analytics dashboard and sales value permissions.');
        }
        $f = AnalyticsFilter::normalize(['from' => $from, 'to' => $to]);
        $d = $this->analytics->dashboard($user, $f);
        $sales = $cost = 0;
        $uncosted = '0';
        if (SalesReportService::can($user, 'view_profitability') && SalesReportService::can($user, 'view_cost_data')) {
            $p = $this->reports->run($user, 'profitability', $f);
            $sales = (int) ($p['totals']['sales'] ?? 0);
            $cost = (int) ($p['totals']['cost'] ?? 0);
            $uncosted = (string) ($p['totals']['uncosted'] ?? '0');
        }
        return ['period' => ['from' => $f['from'], 'to' => $f['to']], 'committed_orders' => (int) $d['orders']['committed'],
            'order_taxable' => (int) $d['sales']['taxable'], 'order_tax' => (int) $d['sales']['tax'], 'order_value' => (int) $d['sales']['total'],
            'invoiced_taxable' => (int) ($d['invoices']['taxable'] ?? 0), 'invoiced_tax' => (int) ($d['invoices']['tax'] ?? 0), 'invoiced_value' => (int) $d['invoices']['value'],
            'invoice_count' => (int) $d['invoices']['count'], 'dispatched_sales_value' => $sales, 'dispatched_cost_estimate' => $cost, 'uncosted_quantity' => $uncosted,
            'marketplace_charges' => $this->charges->verifiedCharges($user, $f, 'platform'), 'money_unit' => 'paise'];
    }

    public function outputTax(array $user, string $from, string $to, ?int $gstRegistrationId = null): array
    {
        return $this->reports->run($user, 'tax', array_merge($this->filters($from, $to, $gstRegistrationId), ['group' => 'rate']))['rows'];
    }

    public function hsnSummary(array $user, string $from, string $to, ?int $gstRegistrationId = null): array
    {
        return $this->reports->run($user, 'hsn', $this->filters($from, $to, $gstRegistrationId))['rows'];
    }

    /** @return array<string, mixed> */
    private function filters(string $from, string $to, ?int $gst): array
    {
        return AnalyticsFilter::normalize(['from' => $from, 'to' => $to] + ($gst !== null ? ['gst' => (string) $gst] : []));
    }
}
