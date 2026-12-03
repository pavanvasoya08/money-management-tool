<?php

declare(strict_types=1);

namespace App\Controllers\Sales;

use App\Core\App;
use App\Core\Paginator;
use App\Core\Request;
use App\Core\Response;
use App\Exceptions\HttpException;
use App\Services\Export\TableExport;
use App\Services\Product\CatalogService;
use App\Services\Sales\Analytics\AnalyticsFilter;
use App\Services\Sales\Analytics\ReportScheduleService;
use App\Services\Sales\Analytics\SalesAnalyticsService;
use App\Services\Sales\Analytics\SalesReconciliationService;
use App\Services\Sales\Analytics\SalesReportService;
use App\Services\Sales\Analytics\SavedReportService;

/**
 * Phase 9C — sales analytics screens, reports (view / export / print), saved filters, scheduled reports, the
 * report execution history and the sales data consistency checks. Every number comes from the analytics services;
 * every action is authorised by route middleware and, for columns and sections, by the sales_analytics actions.
 */
final class SalesAnalyticsController extends SalesBaseController
{
    private const AC = ['Sales' => '/sales', 'Analytics' => '/sales/analytics'];
    private SalesReportService $reports;
    private SalesAnalyticsService $analytics;

    public function __construct()
    {
        $this->reports = new SalesReportService(App::db());
        $this->analytics = new SalesAnalyticsService(App::db());
    }

    // ------------------------------------------------------------------ shared

    /** Filters from the query string, or the user's default saved filters when the page is opened bare. @return array<string, mixed> */
    private function f(Request $request, string $screen): array
    {
        $q = $request->query;
        unset($q['page'], $q['format'], $q['tab']);
        if ($q === [] && ($saved = (new SavedReportService(App::db()))->defaultFor($this->user(), $screen)) !== null) {
            $q = $saved;
        }
        return AnalyticsFilter::normalize($q);
    }

    private function can(string $action): bool
    {
        return SalesReportService::can($this->user(), $action);
    }

    private function need(string $action): void
    {
        if (!$this->can($action)) {
            throw new HttpException(403, 'You do not have permission for this part of sales analytics.');
        }
    }

    /** Granularity for charts: chosen, else by range length. @param array<string, mixed> $f */
    private static function granularity(array $f): string
    {
        if ($f['granularity'] !== '') {
            return $f['granularity'];
        }
        $days = (int) ((strtotime((string) $f['to']) - strtotime((string) $f['from'])) / 86400);
        return $days <= 45 ? 'day' : ($days <= 200 ? 'week' : ($days <= 800 ? 'month' : 'quarter'));
    }

    /** Filter options limited to what the user may filter by. @return array<string, mixed> */
    private function filterOptions(): array
    {
        $db = App::db();
        $me = $this->user();
        $accounts = $db->select("SELECT a.id, a.name, p.name AS platform_name FROM ecommerce_seller_accounts a JOIN ecommerce_platforms p ON p.id = a.platform_id ORDER BY p.name, a.name");
        $allowed = App::dataAccess()->allowedResourceIds($me, AnalyticsFilter::MODULE, 'seller_account');
        if ($allowed !== null) {
            $accounts = array_values(array_filter($accounts, static fn ($a) => in_array((int) $a['id'], $allowed, true)));
        }
        $catalog = new CatalogService($db);
        return [
            'platforms' => $db->select('SELECT id, name FROM ecommerce_platforms ORDER BY display_order, name'),
            'accounts' => $accounts,
            'gsts' => $db->select('SELECT id, gstin FROM gst_registrations WHERE is_archived = 0 ORDER BY gstin'),
            'warehouses' => $db->select("SELECT id, code, name FROM warehouses WHERE status <> 'archived' ORDER BY code"),
            'activities' => $db->select('SELECT id, name FROM gst_business_activities WHERE is_active = 1 ORDER BY sort_order, name'),
            'products' => $this->can('view_product_analytics') ? $db->select("SELECT id, name, sku FROM products WHERE status <> 'archived' ORDER BY name LIMIT 1000") : [],
            'categories' => $this->can('view_product_analytics') ? $catalog->categoryTree() : [],
            'brands' => $this->can('view_product_analytics') ? $catalog->brands() : [],
            'customers' => $this->can('view_customer_analytics') ? $db->select("SELECT id, customer_code, COALESCE(business_name, name) AS name FROM sales_customers WHERE status <> 'merged' ORDER BY customer_code LIMIT 500") : [],
        ];
    }

    /** @param array<string, mixed> $f @param array<string, mixed> $data */
    private function screen(string $template, string $title, string $screen, array $f, array $data, array $filterSet = []): Response
    {
        $variants = [];
        if (($f['product'] ?? '') !== '' && in_array('variant', $filterSet, true)) {
            $variants = App::db()->select('SELECT id, name, sku FROM product_variants WHERE product_id = ? ORDER BY name', [$f['product']]);
        }
        return $this->view('sales/analytics/' . $template, $data + ['title' => $title, 'breadcrumbs' => self::AC + [$title => null], 'f' => $f, 'screen' => $screen,
            'opts' => $this->filterOptions() + ['variants' => $variants], 'filterSet' => $filterSet, 'saved' => (new SavedReportService(App::db()))->list($this->user(), $screen),
            'withCharts' => true]);
    }

    /** Run a report for display with pagination. @param array<string, mixed> $f @return array{0: array<string, mixed>, 1: Paginator} */
    private function reportPage(string $key, array $f, Request $request, int $per = 25): array
    {
        $page = max(1, (int) $request->input('page', 1));
        $isRegister = in_array($key, SalesReportService::REGISTERS, true);
        $res = $this->reports->run($this->user(), $key, $f, $isRegister ? $page : null, $per);
        if ($isRegister) {
            return [$res, new Paginator($res['rows'], $res['total'], $page, $per)];
        }
        return [$res, new Paginator(array_slice($res['rows'], ($page - 1) * $per, $per), count($res['rows']), $page, $per)];
    }

    // ------------------------------------------------------------------ screens

    public function dashboard(Request $request): Response
    {
        $f = $this->f($request, 'dashboard');
        $me = $this->user();
        $d = $this->analytics->dashboard($me, $f);
        $gran = self::granularity($f);
        $top = [];
        if ($this->can('view_reports')) {
            if ($this->can('view_product_analytics')) {
                $prod = $this->reports->run($me, 'product', $f)['rows'];
                $byQty = $prod;
                usort($byQty, static fn ($a, $b) => (float) $b['qty'] <=> (float) $a['qty']);
                $top['products_qty'] = array_slice($byQty, 0, 5);
                $top['products_value'] = array_slice($prod, 0, 5);
                $top['categories'] = array_slice($this->reports->run($me, 'category', $f)['rows'], 0, 5);
            }
            if ($this->can('view_platform_analytics')) {
                $top['platforms'] = array_slice($this->reports->run($me, 'platform', $f)['rows'], 0, 5);
            }
            if ($this->can('view_seller_analytics')) {
                $top['accounts'] = array_slice($this->reports->run($me, 'account', $f)['rows'], 0, 5);
            }
            if ($this->can('view_customer_analytics')) {
                $top['customers'] = array_slice($this->reports->run($me, 'customer', $f)['rows'], 0, 5);
            }
        }
        return $this->screen('dashboard', 'Sales Analytics', 'dashboard', $f, ['d' => $d, 'trend' => $this->analytics->trend($me, $f, $gran, $d['daily']), 'gran' => $gran, 'top' => $top],
            ['source', 'platform', 'account', 'gst', 'warehouse', 'activity']);
    }

    public function overview(Request $request): Response
    {
        $f = $this->f($request, 'overview');
        $gran = $f['granularity'] !== '' ? $f['granularity'] : 'month';
        $key = ['day' => 'daily', 'week' => 'weekly', 'month' => 'monthly', 'quarter' => 'quarterly', 'fy' => 'fy'][$gran];
        [$res, $rows] = $this->reportPage($key, $f, $request, 40);
        return $this->screen('overview', 'Sales Overview', 'overview', $f, ['res' => $res, 'rows' => $rows, 'key' => $key, 'gran' => $gran,
            'trend' => $this->analytics->trend($this->user(), $f, $gran)], ['source', 'platform', 'account', 'gst', 'warehouse', 'activity', 'granularity', 'product', 'category', 'brand']);
    }

    public function trends(Request $request): Response
    {
        $f = $this->f($request, 'trends');
        $me = $this->user();
        $gran = self::granularity($f);
        return $this->screen('trends', 'Sales Trends', 'trends', $f, ['gran' => $gran, 'trend' => $this->analytics->trend($me, $f, $gran),
            'platforms' => $this->can('view_platform_analytics') ? $this->analytics->platformSeries($me, $f, $gran) : null,
            'growth' => $this->can('view_customer_analytics') ? $this->analytics->customers($me, $f)['growth'] : null,
            'compare' => $this->analytics->compare($me, $f, $gran)], ['source', 'platform', 'account', 'gst', 'warehouse', 'granularity', 'product', 'variant', 'category', 'brand', 'compare']);
    }

    public function platforms(Request $request): Response
    {
        $this->need('view_platform_analytics');
        $f = $this->f($request, 'platforms');
        [$res, $rows] = $this->reportPage('platform', $f, $request, 50);
        return $this->screen('dimension', 'Platform Performance', 'platforms', $f, ['res' => $res, 'rows' => $rows, 'key' => 'platform',
            'chart' => $this->dimensionChart($res, 'total'), 'drill' => 'platform'], ['source', 'gst', 'warehouse', 'activity', 'status']);
    }

    public function accounts(Request $request): Response
    {
        $this->need('view_seller_analytics');
        $f = $this->f($request, 'accounts');
        [$res, $rows] = $this->reportPage('account', $f, $request, 50);
        return $this->screen('dimension', 'Seller Account Performance', 'accounts', $f, ['res' => $res, 'rows' => $rows, 'key' => 'account',
            'chart' => $this->dimensionChart($res, 'total'), 'drill' => 'account'], ['platform', 'gst', 'warehouse', 'activity', 'status']);
    }

    public function products(Request $request): Response
    {
        $this->need('view_product_analytics');
        $f = $this->f($request, 'products');
        [$res, $rows] = $this->reportPage('product', $f, $request, 25);
        $all = $res['rows'];
        $byQty = $all;
        usort($byQty, static fn ($a, $b) => (float) $b['qty'] <=> (float) $a['qty']);
        $cancels = array_values(array_filter($all, static fn ($r) => (float) $r['cancelled_qty'] > 0));
        usort($cancels, static fn ($a, $b) => (float) $b['cancelled_qty'] <=> (float) $a['cancelled_qty']);
        return $this->screen('products', 'Product Performance', 'products', $f, ['res' => $res, 'rows' => $rows, 'best' => array_slice($byQty, 0, 10), 'cancels' => array_slice($cancels, 0, 10),
            'slow' => $this->analytics->slowProducts($this->user(), $f), 'slowMax' => (int) setting('sales_slow_moving_quantity', 2),
            'trend' => $f['product'] !== '' ? $this->analytics->trend($this->user(), $f, self::granularity($f)) : null],
            ['source', 'platform', 'account', 'gst', 'warehouse', 'product', 'variant', 'category', 'brand']);
    }

    public function categories(Request $request): Response
    {
        $this->need('view_product_analytics');
        $f = $this->f($request, 'categories');
        [$res, $rows] = $this->reportPage('category', $f, $request, 50);
        $brands = $this->reports->run($this->user(), 'brand', $f);
        return $this->screen('categories', 'Category Performance', 'categories', $f, ['res' => $res, 'rows' => $rows, 'brands' => $brands, 'chart' => $this->dimensionChart($res, 'taxable')],
            ['source', 'platform', 'account', 'gst', 'warehouse', 'category', 'brand']);
    }

    public function customers(Request $request): Response
    {
        $this->need('view_customer_analytics');
        $f = $this->f($request, 'customers');
        [$res, $rows] = $this->reportPage('customer', $f, $request, 25);
        return $this->screen('customers', 'Customer Analytics', 'customers', $f, ['c' => $this->analytics->customers($this->user(), $f), 'res' => $res, 'rows' => $rows],
            ['source', 'platform', 'account', 'gst', 'warehouse']);
    }

    public function invoices(Request $request): Response
    {
        $f = $this->f($request, 'invoices_screen');
        [$res, $rows] = $this->reportPage('invoices', $f, $request, 25);
        return $this->screen('invoices', 'Invoice Analytics', 'invoices_screen', $f, ['i' => $this->analytics->invoices($this->user(), $f), 'res' => $res, 'rows' => $rows,
            'trend' => $this->analytics->trend($this->user(), $f, self::granularity($f))], ['platform', 'account', 'gst', 'invoice_status']);
    }

    public function discounts(Request $request): Response
    {
        $f = $this->f($request, 'discounts_screen');
        if ($f['group'] === '' || !isset(SalesReportService::GROUPS['discounts'][$f['group']])) {
            $f['group'] = 'product';
        }
        [$res, $rows] = $this->reportPage('discounts', $f, $request, 25);
        $d = $this->analytics->dashboard($this->user(), $f)['sales'];
        return $this->screen('report_screen', 'Discount Analytics', 'discounts_screen', $f, ['res' => $res, 'rows' => $rows, 'key' => 'discounts', 'groups' => SalesReportService::GROUPS['discounts'],
            'kpis' => $this->can('view_sales_values') ? [['Gross value', $d['gross'], 'money'], ['Total discounts', $d['discount'], 'money'], ['Discount rate', SalesReportService::pct($d['discount'], $d['gross']) ?: '0.0%', 'text'],
                ['Taxable value after discounts', $d['taxable'], 'money']] : []], ['platform', 'account', 'gst', 'warehouse', 'product', 'category', 'brand']);
    }

    public function tax(Request $request): Response
    {
        $this->need('view_tax_values');
        $f = $this->f($request, 'tax_screen');
        if ($f['group'] === '' || !isset(SalesReportService::GROUPS['tax'][$f['group']])) {
            $f['group'] = 'gst';
        }
        [$res, $rows] = $this->reportPage('tax', $f, $request, 50);
        $hsn = $this->reports->run($this->user(), 'hsn', $f);
        return $this->screen('tax', 'Tax Summary', 'tax_screen', $f, ['res' => $res, 'rows' => $rows, 'hsn' => $hsn, 'groups' => SalesReportService::GROUPS['tax']], ['platform', 'account', 'gst', 'product', 'category']);
    }

    public function fulfillment(Request $request): Response
    {
        $f = $this->f($request, 'fulfillment_screen');
        [$res, $rows] = $this->reportPage('fulfillment', $f, $request, 25);
        return $this->screen('fulfillment', 'Fulfillment Analytics', 'fulfillment_screen', $f, ['k' => $this->analytics->fulfillmentKpis($this->user(), $f),
            'w' => $this->analytics->warehouseKpis($this->user(), $f), 'res' => $res, 'rows' => $rows, 'trend' => $this->analytics->trend($this->user(), $f, self::granularity($f))],
            ['platform', 'account', 'warehouse', 'fulfillment']);
    }

    public function dispatch(Request $request): Response
    {
        $f = $this->f($request, 'dispatch_screen');
        [$res, $rows] = $this->reportPage('delivery', $f, $request, 25);
        return $this->screen('dispatch', 'Dispatch Analytics', 'dispatch_screen', $f, ['k' => $this->analytics->fulfillmentKpis($this->user(), $f),
            'b' => $this->analytics->dispatchBreakdown($this->user(), $f), 'res' => $res, 'rows' => $rows], ['platform', 'account', 'warehouse']);
    }

    public function profitability(Request $request): Response
    {
        $this->need('view_profitability');
        $f = $this->f($request, 'profitability_screen');
        if ($f['group'] === '' || !isset(SalesReportService::GROUPS['profitability'][$f['group']])) {
            $f['group'] = 'product';
        }
        [$res, $rows] = $this->reportPage('profitability', $f, $request, 50);
        return $this->screen('report_screen', 'Profitability Analysis', 'profitability_screen', $f, ['res' => $res, 'rows' => $rows, 'key' => 'profitability',
            'groups' => SalesReportService::GROUPS['profitability'], 'kpis' => $this->profitKpis($res), 'estimate' => true], ['platform', 'account', 'warehouse', 'product', 'category', 'brand']);
    }

    /** @param array<string, mixed> $res @return list<array{0: string, 1: mixed, 2: string}> */
    private function profitKpis(array $res): array
    {
        $t = $res['totals'] ?? [];
        $out = [];
        foreach (['sales' => 'Sales value (excl. tax)', 'cost' => 'Cost of goods', 'profit' => 'Estimated gross profit', 'margin' => 'Estimated margin', 'uncosted' => 'Quantity without cost'] as $k => $label) {
            if (array_key_exists($k, $t) && isset($res['columns'][$k])) {
                $out[] = [$label, $t[$k], match ($k) { 'margin' => 'text', 'uncosted' => 'qty', default => 'money' }];
            }
        }
        return $out;
    }

    /** Horizontal bar chart data from a dimension report. @param array<string, mixed> $res @return array<string, mixed>|null */
    private function dimensionChart(array $res, string $col): ?array
    {
        if (!isset($res['columns'][$col]) || $res['rows'] === []) {
            return null;
        }
        $rows = array_slice($res['rows'], 0, 10);
        return ['type' => 'hbar', 'money' => true, 'labels' => array_map(static fn ($r) => (string) $r['name'], $rows),
            'series' => [['label' => $res['columns'][$col]['label'], 'values' => array_map(static fn ($r) => is_int($r[$col]) ? $r[$col] / 100 : 0, $rows)]]];
    }

    // ------------------------------------------------------------------ reports

    public function reportIndex(Request $request): Response
    {
        $me = $this->user();
        $groups = [];
        foreach (SalesReportService::REPORTS as $k => $r) {
            if ($this->reports->allowed($me, $k)) {
                $groups[$r[2]][$k] = $r;
            }
        }
        return $this->view('sales/analytics/reports', ['title' => 'Sales Reports', 'breadcrumbs' => self::AC + ['Reports' => null], 'groups' => $groups]);
    }

    public function report(Request $request, string $report): Response
    {
        if (!isset(SalesReportService::REPORTS[$report])) {
            throw new HttpException(404, 'Report not found.');
        }
        $f = $this->f($request, $report);
        [$res, $rows] = $this->reportPage($report, $f, $request, 50);
        $set = ['source', 'platform', 'account', 'gst', 'warehouse', 'activity', 'status', 'payment', 'fulfillment'];
        if (in_array($report, ['orders', 'product', 'variant', 'category', 'brand', 'discounts', 'tax', 'hsn', 'profitability', 'daily', 'weekly', 'monthly', 'quarterly', 'fy'], true)) {
            $set = array_merge($set, ['product', 'variant', 'category', 'brand']);
        }
        if (in_array($report, ['orders', 'invoices', 'cancellations', 'dispatch', 'delivery'], true)) {
            $set[] = 'q';
        }
        if ($report === 'invoices') {
            $set[] = 'invoice_status';
        }
        if (in_array($report, ['orders', 'invoices', 'outstanding', 'cancellations'], true)) {
            $set[] = 'customer';
        }
        return $this->screen('report', $res['title'], $report, $f, ['res' => $res, 'rows' => $rows, 'key' => $report, 'groups' => SalesReportService::GROUPS[$report] ?? []], $set)
            ->header('X-Robots-Tag', 'noindex');
    }

    public function export(Request $request, string $report): Response
    {
        $format = $request->string('format', 'csv');
        if (!isset(ReportScheduleService::FORMAT_PERMISSION[$format])) {
            throw new HttpException(400, 'Unsupported format.');
        }
        $this->need(ReportScheduleService::FORMAT_PERMISSION[$format]);
        $f = $this->f($request, $report);
        $res = $this->reports->run($this->user(), $report, $f);
        (new ReportScheduleService(App::db()))->logInteractive($this->user(), $report, 'export', $format, $f, count($res['rows']));
        App::activity()->log('sales.report_exported', "Exported sales report \"{$res['title']}\" as {$format} (" . count($res['rows']) . ' rows)', module: AnalyticsFilter::MODULE,
            newValues: ['report' => $report, 'format' => $format, 'filters' => AnalyticsFilter::query($f), 'columns' => array_keys($res['columns'])]);
        $meta = $res['meta'];
        if ($res['notice'] !== null) {
            $meta[] = $res['notice'];
        }
        return (new TableExport($res['title'], $res['columns'], $res['rows'], $meta, $res['totals']))->response($format, 'sales-' . $report);
    }

    public function printReport(Request $request, string $report): Response
    {
        $this->need('print');
        $f = $this->f($request, $report);
        $res = $this->reports->run($this->user(), $report, $f);
        (new ReportScheduleService(App::db()))->logInteractive($this->user(), $report, 'print', 'html', $f, count($res['rows']));
        App::activity()->log('sales.report_printed', "Printed sales report \"{$res['title']}\" (" . count($res['rows']) . ' rows)', module: AnalyticsFilter::MODULE);
        return $this->view('sales/analytics/print', ['title' => $res['title'], 'res' => $res], 200, 'layouts/print');
    }

    // ------------------------------------------------------------------ saved filters

    public function saved(Request $request): Response
    {
        return $this->view('sales/analytics/saved', ['title' => 'Saved Reports', 'breadcrumbs' => self::AC + ['Saved reports' => null], 'rows' => (new SavedReportService(App::db()))->list($this->user())]);
    }

    public function saveFilter(Request $request): Response
    {
        $screen = $request->string('report');
        $filters = (array) $request->input('filters', []);
        $filters['keep_dates'] = $request->string('keep_dates');
        (new SavedReportService(App::db()))->save($this->user(), $screen, $request->string('name'), $filters, $request->string('is_default') === '1');
        $back = $request->string('back');
        return $this->back($back !== '' && str_starts_with($back, '/sales/analytics') ? $back : route('sales.analytics.saved'), 'Report filters saved.');
    }

    public function savedAction(Request $request, string $id): Response
    {
        $svc = new SavedReportService(App::db());
        $r = $svc->find($this->intParam($id), $this->user());
        match ($request->string('action')) {
            'delete' => $svc->delete((int) $r['id'], $this->user()),
            'default' => $svc->makeDefault((int) $r['id'], $this->user()),
            default => throw new HttpException(400, 'Unknown action.'),
        };
        return $this->back(route('sales.analytics.saved'), $request->string('action') === 'delete' ? 'Saved report deleted.' : 'Default updated.');
    }

    public function openSaved(Request $request, string $id): Response
    {
        $r = (new SavedReportService(App::db()))->find($this->intParam($id), $this->user());
        $q = (array) json_decode((string) $r['filters'], true);
        return $this->redirect(self::screenUrl((string) $r['report_key'], $q));
    }

    /** @param array<string, mixed> $q */
    public static function screenUrl(string $key, array $q = []): string
    {
        $routes = ['dashboard' => 'sales.analytics.dashboard', 'overview' => 'sales.analytics.overview', 'trends' => 'sales.analytics.trends', 'platforms' => 'sales.analytics.platforms',
            'accounts' => 'sales.analytics.accounts', 'products' => 'sales.analytics.products', 'categories' => 'sales.analytics.categories', 'customers' => 'sales.analytics.customers',
            'invoices_screen' => 'sales.analytics.invoices', 'discounts_screen' => 'sales.analytics.discounts', 'tax_screen' => 'sales.analytics.tax', 'fulfillment_screen' => 'sales.analytics.fulfillment',
            'dispatch_screen' => 'sales.analytics.dispatch', 'profitability_screen' => 'sales.analytics.profitability'];
        return isset($routes[$key]) ? route($routes[$key], $q) : route('sales.analytics.report', ['report' => $key] + $q);
    }

    // ------------------------------------------------------------------ schedules

    public function schedules(Request $request): Response
    {
        $svc = new ReportScheduleService(App::db());
        $edit = null;
        $recipients = [];
        if ($request->input('edit') !== null) {
            $edit = $svc->findFor($this->intParam((string) $request->input('edit')), $this->user());
            $recipients = $svc->recipients((int) $edit['id']);
        }
        $me = $this->user();
        $reports = array_filter(SalesReportService::REPORTS, fn ($r, $k) => $this->reports->allowed($me, $k), ARRAY_FILTER_USE_BOTH);
        return $this->view('sales/analytics/schedules', ['title' => 'Scheduled Reports', 'breadcrumbs' => self::AC + ['Scheduled reports' => null], 'rows' => $svc->list($me),
            'edit' => $edit, 'recipients' => $recipients, 'new' => $request->string('new') === '1', 'reports' => $reports, 'mail' => ReportScheduleService::mailConfigured(),
            'users' => App::db()->select("SELECT id, name, email FROM users WHERE status = 'active' ORDER BY name"), 'opts' => $this->filterOptions()]);
    }

    public function saveSchedule(Request $request): Response
    {
        $svc = new ReportScheduleService(App::db());
        $id = (int) $request->input('id', 0);
        $s = $id > 0 ? $svc->findFor($id, $this->user()) : null;
        $sid = $svc->save($s, $request->all(), $this->user());
        return $this->redirectRoute('sales.analytics.schedules', ['edit' => $sid])->with('success', 'Schedule saved.');
    }

    public function scheduleAction(Request $request, string $id): Response
    {
        $svc = new ReportScheduleService(App::db());
        $s = $svc->findFor($this->intParam($id), $this->user());
        if ($request->string('action') === 'delete') {
            $svc->delete($s, $this->user());
            return $this->back(route('sales.analytics.schedules'), 'Schedule deleted. Files already produced stay in the execution history.');
        }
        if ($request->string('action') === 'run') {
            $r = $svc->run($s, 'run_now', $this->user());
            return $this->back(route('sales.analytics.history'), "Run finished: {$r['success']} delivered, {$r['skipped']} skipped, {$r['failed']} failed.");
        }
        throw new HttpException(400, 'Unknown action.');
    }

    public function history(Request $request): Response
    {
        return $this->view('sales/analytics/history', ['title' => 'Report Execution History', 'breadcrumbs' => self::AC + ['Execution history' => null],
            'rows' => (new ReportScheduleService(App::db()))->history($this->user()), 'all' => $this->can('view_history')]);
    }

    public function download(Request $request, string $id): Response
    {
        $l = (new ReportScheduleService(App::db()))->downloadable($this->intParam($id), $this->user());
        App::activity()->log('sales.scheduled_report_downloaded', 'Downloaded scheduled report #' . $l['id'], 'sales_report_execution_log', (int) $l['id'], module: AnalyticsFilter::MODULE);
        $mime = ['csv' => 'text/csv', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'pdf' => 'application/pdf'][$l['format']] ?? 'application/octet-stream';
        return ReportScheduleService::store()->response((string) $l['stored_name'], $mime, 'sales-' . $l['report_key'] . '-' . $l['period_from'] . '-' . $l['period_to'] . '.' . $l['format']);
    }

    // ------------------------------------------------------------------ reconciliation

    public function reconciliation(Request $request): Response
    {
        $f = $this->f($request, 'reconciliation');
        $svc = new SalesReconciliationService(App::db());
        $result = $request->string('run') === '1' ? $svc->run($this->user(), $f) : null;
        return $this->view('sales/analytics/reconciliation', ['title' => 'Sales Reconciliation', 'breadcrumbs' => self::AC + ['Reconciliation' => null], 'f' => $f, 'result' => $result,
            'logs' => App::db()->select('SELECT l.*, u.name AS user_name FROM sales_data_reconciliation_logs l LEFT JOIN users u ON u.id = l.run_by ORDER BY l.id DESC LIMIT 15'),
            'opts' => $this->filterOptions(), 'filterSet' => ['platform', 'account', 'gst', 'warehouse'], 'screen' => 'reconciliation', 'saved' => []]);
    }

    public function logReconciliation(Request $request): Response
    {
        $f = AnalyticsFilter::normalize($request->all());
        $svc = new SalesReconciliationService(App::db());
        $svc->log($this->user(), $f, $svc->run($this->user(), $f));
        return $this->back(route('sales.analytics.reconciliation', AnalyticsFilter::query($f) + ['run' => 1]), 'Check run saved to the log.');
    }
}
