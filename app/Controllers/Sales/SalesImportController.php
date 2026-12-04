<?php

declare(strict_types=1);

namespace App\Controllers\Sales;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Exceptions\HttpException;
use App\Services\Sales\SalesOrderImportService;
use App\Services\SettingsService;

/**
 * Marketplace order imports (from Phase 8C): the queue waiting to become sales orders, the exception queue
 * (unmapped SKUs, missing seller-account defaults, invalid data) with retry and ignore, and the import history.
 * Also the sales settings page. No live marketplace connection is started from here — orders arrive through the
 * Phase 8C integrations (Shopify, WooCommerce, Amazon SP-API) only.
 */
final class SalesImportController extends SalesBaseController
{
    private SalesOrderImportService $svc;

    public function __construct()
    {
        $this->svc = new SalesOrderImportService(App::db());
    }

    public function index(Request $request): Response
    {
        $f = ['status' => $request->string('status'), 'type' => $request->string('type')];
        $f['status'] = in_array($f['status'], ['open', 'resolved', 'ignored'], true) ? $f['status'] : '';
        $f['type'] = isset(SalesOrderImportService::ERROR_TYPES[$f['type']]) ? $f['type'] : '';
        return $this->view('sales/imports/index', ['title' => 'Marketplace order imports', 'breadcrumbs' => self::CRUMB + ['Imports' => null], 'f' => $f,
            'counts' => $this->svc->counts(), 'errors' => $this->svc->errors($f), 'history' => $this->svc->history(),
            'waiting' => App::db()->select("SELECT o.id, o.external_order_id, o.order_date, o.grand_total, o.currency, i.name AS integration_name, a.name AS account_name FROM ecommerce_order_imports o
                JOIN ecommerce_integrations i ON i.id = o.integration_id JOIN ecommerce_seller_accounts a ON a.id = o.seller_account_id WHERE o.import_status = 'pending_ingestion' ORDER BY o.id LIMIT 100")]);
    }

    public function run(Request $request): Response
    {
        $r = $this->svc->processQueue($this->user());
        App::activity()->log('sales.import_run', "Processed the marketplace import queue: {$r['created']} order(s) created, {$r['exceptions']} new exception(s)", module: self::M);
        return $this->back(route('sales.imports.index'), "{$r['created']} order(s) created from validated marketplace imports; {$r['exceptions']} new exception(s) need attention.");
    }

    public function retry(Request $request, string $id): Response
    {
        $e = $this->error($id);
        $ref = $this->svc->retry($e, $this->user());
        return $this->back(route('sales.imports.index'), $ref !== null ? "Imported as {$ref}." : 'Still failing — see the reason in the exception queue.', $ref !== null ? 'success' : 'error');
    }

    public function ignore(Request $request, string $id): Response
    {
        $e = $this->error($id);
        $this->svc->ignore($e, $request->string('note'), $this->user());
        return $this->back(route('sales.imports.index'), 'Exception ignored. The marketplace order is kept in Order sync but no sales order is created.');
    }

    public function settings(Request $request): Response
    {
        $defs = array_filter(SettingsService::definitions(), static fn ($d) => in_array($d['group'], ['sales', 'sales_invoicing', 'sales_returns'], true));
        $values = [];
        foreach (array_keys($defs) as $k) {
            $values[$k] = App::settings()->get($k);
        }
        return $this->view('sales/settings', ['title' => 'Sales settings', 'breadcrumbs' => self::CRUMB + ['Settings' => null], 'defs' => $defs, 'values' => $values,
            'workflows' => App::db()->select("SELECT id, workflow_key, name, is_active FROM approval_workflows WHERE workflow_key LIKE 'sales_%' ORDER BY id")]);
    }

    public function saveSettings(Request $request): Response
    {
        App::settings()->update($request->all(), (int) $this->user()['id'], ['sales', 'sales_invoicing', 'sales_returns']);
        return $this->back(route('sales.settings'), 'Sales settings saved.');
    }

    /** @return array<string, mixed> */
    private function error(string $id): array
    {
        return App::db()->first('SELECT * FROM sales_order_import_errors WHERE id = ?', [$this->intParam($id)]) ?? throw new HttpException(404, 'Exception not found.');
    }
}
