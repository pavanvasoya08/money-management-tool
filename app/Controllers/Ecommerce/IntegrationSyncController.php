<?php

declare(strict_types=1);

namespace App\Controllers\Ecommerce;

use App\Core\App;
use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Exceptions\AuthorizationException;
use App\Exceptions\HttpException;
use App\Exceptions\ValidationException;
use App\Services\Export\TableExport;
use App\Services\Integrations\ConflictService;
use App\Services\Integrations\IntegrationErrorService;
use App\Services\Integrations\IntegrationLogQuery;
use App\Services\Integrations\IntegrationService;
use App\Services\Integrations\InventorySyncService;
use App\Services\Integrations\OrderImportService;
use App\Services\Integrations\ProductMappingService;
use App\Services\Integrations\SyncJobService;
use App\Services\Integrations\WebhookService;
use App\Services\Ecommerce\SellerAccountService;
use App\Support\Qty;

/**
 * Integration work pages (Phase 8C): product mapping, inventory sync and conflicts, imported orders, scheduler,
 * sync jobs, webhooks, logs, the failed-sync queue and retry management. Every record is reached through its
 * integration, which is loaded inside the seller-account record scope (404 outside it).
 */
final class IntegrationSyncController extends Controller
{
    private const P = IntegrationController::P;
    private const CRUMB = ['E-commerce' => '/ecommerce', 'Integrations' => '/ecommerce/integrations'];

    private IntegrationService $svc;

    public function __construct()
    {
        $this->svc = new IntegrationService(App::db());
    }

    // ---------------------------------------------------------------- product mapping

    public function mappings(Request $request): Response
    {
        $f = $this->filters($request, ['integration', 'state', 'q']);
        $maps = new ProductMappingService(App::db());
        $integration = $f['integration'] !== '' ? $this->integration((int) $f['integration']) : null;
        return $this->view('ecommerce/integrations/mappings', ['title' => 'Product mapping', 'breadcrumbs' => self::CRUMB + ['Product mapping' => null], 'f' => $f,
            'rows' => $maps->listings($this->user(), $f), 'counts' => $maps->counts($this->user(), $integration ? (int) $integration['id'] : null),
            'integrations' => $this->integrationOptions(), 'integration' => $integration, 'history' => $integration ? $maps->historyFor((int) $integration['id'], 30) : [],
            'products' => App::db()->select("SELECT p.id, p.name, p.product_code, p.sku FROM products p WHERE p.status = 'active' ORDER BY p.name LIMIT 2000"),
            'variants' => App::db()->select("SELECT v.id, v.product_id, v.name, v.sku FROM product_variants v JOIN products p ON p.id = v.product_id WHERE v.status = 'active' AND p.status = 'active' ORDER BY v.name LIMIT 5000")]);
    }

    public function exportUnmapped(Request $request): Response
    {
        $f = $this->filters($request, ['integration', 'state', 'q']);
        $f['state'] = $f['state'] ?: 'unmapped';
        $rows = [];
        foreach ((new ProductMappingService(App::db()))->listings($this->user(), $f, 5000) as $r) {
            $rows[] = ['integration' => $r['integration_name'], 'sku' => (string) $r['sku'], 'title' => (string) $r['title'], 'catalog' => (string) ($r['catalog_id'] ?? ''),
                'external' => (string) ($r['external_variant_id'] ?: $r['external_product_id']), 'status' => (string) $r['listing_status'],
                'mapping' => $r['mapping_status'] ? ProductMappingService::STATUSES[$r['mapping_status']] : 'Unmapped', 'product' => (string) ($r['product_name'] ?? '')];
        }
        App::activity()->log('integrations.mappings_exported', 'Exported the listing mapping report (' . count($rows) . ' rows)', null, null, module: IntegrationService::MODULE);
        $format = $request->string('format', 'csv');
        return (new TableExport('Marketplace listings — ' . ($f['state'] === 'unmapped' ? 'unmapped' : $f['state']), [
            'integration' => ['label' => 'Integration'], 'sku' => ['label' => 'Marketplace SKU'], 'title' => ['label' => 'Listing title'], 'catalog' => ['label' => 'ASIN / catalog id'],
            'external' => ['label' => 'External id'], 'status' => ['label' => 'Listing status'], 'mapping' => ['label' => 'Mapping'], 'product' => ['label' => 'ERP product'],
        ], $rows, ['Generated ' . gmdate('Y-m-d H:i') . ' UTC by ' . $this->user()['name']]))->response(isset(TableExport::FORMATS[$format]) ? $format : 'csv', 'listing-mappings');
    }

    public function storeMapping(Request $request): Response
    {
        $listing = App::db()->first('SELECT * FROM ecommerce_marketplace_listings WHERE id = ?', [(int) $request->input('listing_id', 0)]);
        if ($listing === null) {
            throw ValidationException::withMessage('listing_id', 'Choose a listing.');
        }
        $i = $this->integration((int) $listing['integration_id']);
        $product = (int) $request->input('product_id', 0);
        $variant = (int) $request->input('variant_id', 0);
        if (preg_match('/^(\d+):(\d+)$/', $request->string('target', ''), $m) === 1) {
            [$product, $variant] = [(int) $m[1], (int) $m[2]];
        }
        $approve = $request->input('approve_now') && App::gate()->allows($this->user(), self::P . 'approve_product_mappings')
            && !(bool) App::settings()->get('integration_mapping_four_eyes', false);
        (new ProductMappingService(App::db()))->map($i, (int) $listing['id'], $product, $variant > 0 ? $variant : null, (bool) $approve,
            trim($request->string('note', '')), $this->user());
        return $this->back($request, 'ecommerce.integrations.mappings', ['integration' => $i['id']])
            ->with('success', $approve ? 'Listing mapped and approved.' : 'Listing mapped — waiting for approval.');
    }

    public function decideMapping(Request $request, string $mapping): Response
    {
        $maps = new ProductMappingService(App::db());
        $m = $this->mapping($mapping);
        $maps->decide($m, $request->string('decision', ''), trim($request->string('note', '')), $this->user());
        return $this->back($request, 'ecommerce.integrations.mappings', ['integration' => $m['integration_id']])
            ->with('success', $request->string('decision') === 'approved' ? 'Mapping approved — the listing can now sync inventory and orders.' : 'Mapping rejected.');
    }

    public function endMapping(Request $request, string $mapping): Response
    {
        $m = $this->mapping($mapping);
        (new ProductMappingService(App::db()))->end($m, trim($request->string('reason', '')), $this->user());
        return $this->back($request, 'ecommerce.integrations.mappings', ['integration' => $m['integration_id']])->with('success', 'Mapping ended. The listing is unmapped again.');
    }

    public function mappingInventory(Request $request, string $mapping): Response
    {
        $m = $this->mapping($mapping);
        $parse = static function (string $v, string $field): ?int {
            $v = trim($v);
            if ($v === '') {
                return null;
            }
            return Qty::parse($v) ?? throw ValidationException::withMessage($field, 'Enter a quantity or leave empty.');
        };
        (new ProductMappingService(App::db()))->setInventoryOptions($m, (bool) $request->input('inventory_sync'), $parse($request->string('safety_stock', ''), 'safety_stock'),
            $parse($request->string('max_qty', ''), 'max_qty'), $this->user());
        return $this->back($request, 'ecommerce.integrations.inventory', ['integration' => $m['integration_id']])->with('success', 'Inventory options saved for ' . ($m['listing_sku'] ?? 'the listing') . '.');
    }

    // ---------------------------------------------------------------- inventory

    public function inventory(Request $request): Response
    {
        $f = $this->filters($request, ['integration', 'status']);
        $db = App::db();
        $inv = new InventorySyncService($db);
        $preview = [];
        $integration = $f['integration'] !== '' ? $this->integration((int) $f['integration']) : null;
        if ($integration !== null) {
            foreach ($inv->mappings($integration) as $m) {
                $preview[] = $m + ['calc' => $inv->compute($integration, $m)];
            }
        }
        return $this->view('ecommerce/integrations/inventory', ['title' => 'Inventory sync', 'breadcrumbs' => self::CRUMB + ['Inventory sync' => null], 'f' => $f,
            'records' => $inv->records($this->user(), $f), 'conflicts' => (new ConflictService($db))->list($this->user(), ['integration' => $f['integration'], 'status' => 'open']),
            'integrations' => $this->integrationOptions(), 'integration' => $integration, 'preview' => $preview,
            'warehouses' => $integration ? $db->select('SELECT id, code, name FROM warehouses WHERE id IN (' . (implode(',', $inv->warehouses((int) $integration['seller_account_id'])) ?: '0') . ')') : []]);
    }

    public function resolveConflict(Request $request, string $conflict): Response
    {
        $c = (new ConflictService(App::db()))->find($this->intParam($conflict)) ?? throw new HttpException(404, 'Conflict not found.');
        $this->integration((int) $c['integration_id']);
        $job = (new ConflictService(App::db()))->resolve($c, $request->string('decision', ''), trim($request->string('note', '')), $this->user());
        return $this->back($request, 'ecommerce.integrations.inventory', ['integration' => $c['integration_id']])
            ->with('success', 'Conflict resolved.' . ($job !== null ? ' The ERP quantity will be pushed by job #' . $job . '.' : ''));
    }

    // ---------------------------------------------------------------- orders

    public function orders(Request $request): Response
    {
        $f = $this->filters($request, ['integration', 'status', 'q', 'from', 'to']);
        return $this->view('ecommerce/integrations/orders', ['title' => 'Order sync', 'breadcrumbs' => self::CRUMB + ['Order sync' => null], 'f' => $f,
            'rows' => (new OrderImportService(App::db()))->list($this->user(), $f), 'integrations' => $this->integrationOptions()]);
    }

    public function order(Request $request, string $order): Response
    {
        $svc = new OrderImportService(App::db());
        $o = $svc->find($this->intParam($order)) ?? throw new HttpException(404, 'Imported order not found.');
        $i = $this->integration((int) $o['integration_id']);
        $showRaw = $request->string('raw', '') === '1';
        if ($showRaw) {
            App::activity()->log('integrations.order_payload_viewed', 'Viewed the masked payload of imported order ' . $o['external_order_id'], 'integration', (int) $i['id'], module: IntegrationService::MODULE);
        }
        return $this->view('ecommerce/integrations/order', ['title' => 'Imported order ' . $o['external_order_id'], 'breadcrumbs' => self::CRUMB + ['Order sync' => route('ecommerce.integrations.orders'), $o['external_order_id'] => null],
            'o' => $o, 'i' => $i, 'items' => $svc->itemsOf((int) $o['id']), 'customer' => $svc->customer($o), 'raw' => $showRaw ? $svc->maskedRaw($o) : null]);
    }

    public function revalidateOrder(Request $request, string $order): Response
    {
        $svc = new OrderImportService(App::db());
        $o = $svc->find($this->intParam($order)) ?? throw new HttpException(404, 'Imported order not found.');
        $this->integration((int) $o['integration_id']);
        $ok = $svc->revalidate($o);
        return $this->redirectRoute('ecommerce.integrations.orders.show', ['order' => $o['id']])
            ->with($ok ? 'success' : 'error', $ok ? 'The order now passes validation. It becomes a sales order on the next import run (Sales → Order Imports).' : 'The order still needs review — see the reasons below.');
    }

    public function ignoreOrder(Request $request, string $order): Response
    {
        $svc = new OrderImportService(App::db());
        $o = $svc->find($this->intParam($order)) ?? throw new HttpException(404, 'Imported order not found.');
        $this->integration((int) $o['integration_id']);
        $svc->ignore($o, trim($request->string('reason', '')), $this->user());
        return $this->redirectRoute('ecommerce.integrations.orders.show', ['order' => $o['id']])->with('success', 'The imported order is ignored; it will not be offered to order management.');
    }

    // ---------------------------------------------------------------- scheduler & jobs

    public function scheduler(Request $request): Response
    {
        $jobs = new SyncJobService(App::db());
        return $this->view('ecommerce/integrations/scheduler', ['title' => 'Sync scheduler', 'breadcrumbs' => self::CRUMB + ['Scheduler' => null],
            'integrations' => $this->svc->list($this->user()), 'queue' => $jobs->list($this->user(), ['open' => '1'], 100),
            'lastRun' => App::db()->scalar("SELECT MAX(started_at) FROM ecommerce_sync_jobs")]);
    }

    public function jobs(Request $request): Response
    {
        $f = $this->filters($request, ['integration', 'type', 'status', 'trigger', 'from', 'to', 'problem']);
        return $this->view('ecommerce/integrations/jobs', ['title' => 'Sync jobs', 'breadcrumbs' => self::CRUMB + ['Sync jobs' => null], 'f' => $f,
            'rows' => (new SyncJobService(App::db()))->list($this->user(), $f), 'integrations' => $this->integrationOptions()]);
    }

    public function job(Request $request, string $job): Response
    {
        $jobs = new SyncJobService(App::db());
        $j = $jobs->find($this->intParam($job)) ?? throw new HttpException(404, 'Job not found.');
        $this->integration((int) $j['integration_id']);
        $status = $request->string('items', '');
        return $this->view('ecommerce/integrations/job', ['title' => 'Sync job #' . $j['id'], 'breadcrumbs' => self::CRUMB + ['Sync jobs' => route('ecommerce.integrations.jobs'), '#' . $j['id'] => null],
            'j' => $j, 'items' => $jobs->items((int) $j['id'], in_array($status, ['failed', 'succeeded', 'skipped'], true) ? $status : ''), 'itemFilter' => $status,
            'logs' => (new IntegrationLogQuery(App::db()))->list($this->user(), ['job' => $j['id']], 200),
            'errors' => App::db()->select('SELECT * FROM ecommerce_integration_errors WHERE job_id = ? ORDER BY id DESC LIMIT 100', [$j['id']])]);
    }

    public function cancelJob(Request $request, string $job): Response
    {
        $jobs = new SyncJobService(App::db());
        $j = $jobs->find($this->intParam($job)) ?? throw new HttpException(404, 'Job not found.');
        $this->integration((int) $j['integration_id']);
        $jobs->cancel($j, trim($request->string('reason', '')), $this->user());
        return $this->redirectRoute('ecommerce.integrations.jobs.show', ['job' => $j['id']])->with('success', 'Job cancelled. A running job stops at its next checkpoint; finished records stay as they are.');
    }

    public function retryJob(Request $request, string $job): Response
    {
        $jobs = new SyncJobService(App::db());
        $j = $jobs->find($this->intParam($job)) ?? throw new HttpException(404, 'Job not found.');
        $this->integration((int) $j['integration_id']);
        $id = $jobs->retry($j, $this->user());
        return $this->redirectRoute('ecommerce.integrations.jobs.show', ['job' => $id])->with('success', 'Retry queued as job #' . $id . '.');
    }

    // ---------------------------------------------------------------- webhooks

    public function webhooks(Request $request): Response
    {
        $f = $this->filters($request, ['integration', 'status', 'outcome']);
        $hooks = new WebhookService(App::db());
        $rows = array_values(array_filter($this->svc->list($this->user()), static fn (array $i): bool => in_array($i['adapter'], ['shopify', 'woocommerce'], true)));
        return $this->view('ecommerce/integrations/webhooks', ['title' => 'Webhooks', 'breadcrumbs' => self::CRUMB + ['Webhooks' => null], 'f' => $f,
            'integrations' => $rows, 'events' => $hooks->events($this->user(), $f), 'deliveries' => $hooks->deliveries($this->user(), $f, 100),
            'options' => $this->integrationOptions()]);
    }

    public function requeueEvent(Request $request, string $event): Response
    {
        $e = App::db()->first('SELECT * FROM ecommerce_webhook_events WHERE id = ?', [$this->intParam($event)]) ?? throw new HttpException(404, 'Event not found.');
        $this->integration((int) $e['integration_id']);
        (new WebhookService(App::db()))->requeue($e, $this->user());
        return $this->back($request, 'ecommerce.integrations.webhooks', [])->with('success', 'The event is queued again.');
    }

    // ---------------------------------------------------------------- logs, failed queue, retries

    public function logs(Request $request): Response
    {
        $f = $this->filters($request, ['integration', 'platform', 'account', 'type', 'sync', 'status', 'level', 'category', 'ref', 'q', 'from', 'to']);
        return $this->view('ecommerce/integrations/logs', ['title' => 'Integration logs', 'breadcrumbs' => self::CRUMB + ['Logs' => null], 'f' => $f,
            'rows' => (new IntegrationLogQuery(App::db()))->list($this->user(), $f), 'integrations' => $this->integrationOptions(),
            'platforms' => (new SellerAccountService(App::db()))->platformOptions(), 'accounts' => $this->svc->accountOptions($this->user())]);
    }

    public function exportLogs(Request $request): Response
    {
        $f = $this->filters($request, ['integration', 'platform', 'account', 'type', 'sync', 'status', 'level', 'category', 'ref', 'q', 'from', 'to']);
        $rows = [];
        foreach ((new IntegrationLogQuery(App::db()))->list($this->user(), $f, 10000) as $r) {
            $rows[] = ['when' => $r['created_at'] . ' UTC', 'integration' => (string) ($r['integration_name'] ?? '—'), 'type' => $r['log_type'], 'level' => $r['level'], 'message' => $r['message'],
                'ref' => (string) $r['external_ref'], 'category' => (string) $r['error_category'], 'request' => trim(($r['http_method'] ?? '') . ' ' . ($r['endpoint'] ?? '')),
                'status' => (string) ($r['http_status'] ?? ''), 'ms' => (string) ($r['duration_ms'] ?? ''), 'job' => (string) ($r['job_id'] ?? '')];
        }
        App::activity()->log('integrations.logs_exported', 'Exported integration logs (' . count($rows) . ' rows)', null, null, module: IntegrationService::MODULE, newValues: array_filter($f));
        $format = $request->string('format', 'csv');
        return (new TableExport('Integration logs', ['when' => ['label' => 'When'], 'integration' => ['label' => 'Integration'], 'type' => ['label' => 'Type'], 'level' => ['label' => 'Level'],
            'message' => ['label' => 'Message'], 'ref' => ['label' => 'External ref'], 'category' => ['label' => 'Error category'], 'request' => ['label' => 'Request'], 'status' => ['label' => 'HTTP'],
            'ms' => ['label' => 'ms'], 'job' => ['label' => 'Job']], $rows, ['Generated ' . gmdate('Y-m-d H:i') . ' UTC by ' . $this->user()['name'], 'Secrets, tokens and buyer data are masked in logs.']))
            ->response(isset(TableExport::FORMATS[$format]) ? $format : 'csv', 'integration-logs');
    }

    public function failed(Request $request): Response
    {
        $f = $this->filters($request, ['integration', 'category', 'status', 'q']);
        if ($f['status'] === '') {
            $f['open'] = '1';
        }
        return $this->view('ecommerce/integrations/failed', ['title' => 'Failed sync queue', 'breadcrumbs' => self::CRUMB + ['Failed sync queue' => null], 'f' => $f,
            'rows' => (new IntegrationErrorService(App::db()))->list($this->user(), $f), 'integrations' => $this->integrationOptions(),
            'jobs' => (new SyncJobService(App::db()))->list($this->user(), ['status' => 'failed'], 50)]);
    }

    public function retryError(Request $request, string $error): Response
    {
        $svc = new IntegrationErrorService(App::db());
        $e = $svc->find($this->intParam($error)) ?? throw new HttpException(404, 'Error not found.');
        $this->integration((int) $e['integration_id']);
        $job = $svc->retry($e, $this->user());
        return $this->back($request, 'ecommerce.integrations.failed', [])->with('success', 'Retry queued as job #' . $job . '.');
    }

    public function resolveError(Request $request, string $error): Response
    {
        $svc = new IntegrationErrorService(App::db());
        $e = $svc->find($this->intParam($error)) ?? throw new HttpException(404, 'Error not found.');
        $this->integration((int) $e['integration_id']);
        $svc->resolve($e, $request->string('status', 'resolved'), trim($request->string('resolution_note', '')), $this->user());
        return $this->back($request, 'ecommerce.integrations.failed', [])->with('success', 'Error closed with your note.');
    }

    public function retries(Request $request): Response
    {
        $db = App::db();
        [$w, $p] = IntegrationService::scopeSql($this->user(), 'i.seller_account_id');
        return $this->view('ecommerce/integrations/retries', ['title' => 'Retry management', 'breadcrumbs' => self::CRUMB + ['Retries' => null],
            'jobs' => (new SyncJobService($db))->list($this->user(), ['problem' => '1'], 100),
            'scheduled' => $db->select("SELECT e.*, i.name AS integration_name FROM ecommerce_integration_errors e JOIN ecommerce_integrations i ON i.id = e.integration_id
                WHERE {$w} AND e.status IN ('open', 'retry_scheduled') AND e.retryable = 1 ORDER BY COALESCE(e.next_retry_at, e.created_at) LIMIT 200", $p),
            'exhausted' => $db->select("SELECT e.*, i.name AS integration_name FROM ecommerce_integration_errors e JOIN ecommerce_integrations i ON i.id = e.integration_id
                WHERE {$w} AND e.status = 'permanent' ORDER BY e.id DESC LIMIT 100", $p)]);
    }

    // ---------------------------------------------------------------- helpers

    /** @return array<string, mixed> */
    private function integration(int $id): array
    {
        return $this->svc->findFor($id, $this->user());
    }

    /** @return array<string, mixed> */
    private function mapping(string $id): array
    {
        $m = (new ProductMappingService(App::db()))->find($this->intParam($id)) ?? throw new HttpException(404, 'Mapping not found.');
        $i = $this->integration((int) $m['integration_id']);
        $a = (new SellerAccountService(App::db()))->find((int) $i['seller_account_id']);
        if ($a === null || !\App\Services\Ecommerce\SellerAccountAccess::can($this->user(), $a, 'edit')) {
            throw new AuthorizationException('You may not change mappings of this seller account.');
        }
        return $m;
    }

    /** @return array<int, string> */
    private function integrationOptions(): array
    {
        $out = [];
        foreach ($this->svc->list($this->user(), ['archived' => '1']) as $r) {
            $out[(int) $r['id']] = $r['name'] . ($r['environment'] === 'fixture' ? ' [test fixture]' : '') . ($r['status'] === 'archived' ? ' (archived)' : '');
        }
        return $out;
    }

    /** Back to the page the form came from (same site only), else the named route. @param array<string, mixed> $params */
    private function back(Request $request, string $route, array $params): Response
    {
        $to = $request->string('return_to', '');
        return str_starts_with($to, '/ecommerce/integrations') && !str_contains($to, '//') ? $this->redirect($to) : $this->redirectRoute($route, $params);
    }

    /** @param list<string> $keys @return array<string, string> */
    private function filters(Request $request, array $keys): array
    {
        $f = [];
        foreach ($keys as $k) {
            $f[$k] = trim($request->string($k, ''));
        }
        return $f;
    }
}
