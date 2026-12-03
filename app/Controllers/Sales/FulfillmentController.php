<?php

declare(strict_types=1);

namespace App\Controllers\Sales;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Exceptions\HttpException;
use App\Exceptions\ValidationException;
use App\Services\Export\TableExport;
use App\Services\Sales\DispatchService;
use App\Services\Sales\FulfillmentService;
use App\Services\Sales\SalesDocumentService;
use App\Services\Sales\SalesOrderService;
use App\Support\BusinessDate;
use App\Support\Qty;

/**
 * Warehouse fulfillment (Phase 9B): dashboard, picking lists, picking, verification, packages and reports.
 * Every record is limited to the user's warehouses (sales_fulfillment record scope).
 */
final class FulfillmentController extends SalesBaseController
{
    private FulfillmentService $svc;

    public function __construct()
    {
        $this->svc = new FulfillmentService(App::db());
    }

    public function dashboard(Request $request): Response
    {
        $me = $this->user();
        [$w, $p] = FulfillmentService::scopeSql($me, 'a.warehouse_id');
        $db = App::db();
        $toPick = $db->select("SELECT o.id, o.order_number, o.order_date, o.fulfillment_stage, w.code AS warehouse_code, a.warehouse_id, SUM(a.quantity) AS qty
            FROM sales_order_warehouse_allocations a JOIN sales_orders o ON o.id = a.order_id JOIN warehouses w ON w.id = a.warehouse_id
            WHERE {$w} AND a.status IN ('reserved', 'not_reserved') AND o.status IN ('confirmed', 'processing', 'ready_for_fulfillment', 'partially_fulfilled')
            AND NOT EXISTS (SELECT 1 FROM sales_picking_items pi JOIN sales_picking_tasks t ON t.id = pi.task_id WHERE pi.allocation_id = a.id AND t.status <> 'cancelled')
            GROUP BY o.id, o.order_number, o.order_date, o.fulfillment_stage, w.code, a.warehouse_id ORDER BY o.order_date, o.id LIMIT 25", $p);
        [$tw, $tp] = FulfillmentService::scopeSql($me, 't.warehouse_id');
        $count = static fn (string $sql, array $params): int => (int) $db->scalar($sql, $params);
        [$pw, $pp] = FulfillmentService::scopeSql($me, 'p.warehouse_id');
        [$dw, $dp] = FulfillmentService::scopeSql($me, 'd.warehouse_id', DispatchService::MODULE);
        $tiles = [
            'to_pick' => count($toPick),
            'open_picks' => $count("SELECT COUNT(*) FROM sales_picking_tasks t WHERE {$tw} AND t.status IN ('open', 'picking')", $tp),
            'to_verify' => $count("SELECT COUNT(*) FROM sales_picking_tasks t WHERE {$tw} AND t.status IN ('partially_picked', 'picked')", $tp),
            'packing' => $count("SELECT COUNT(*) FROM sales_packing_records p WHERE {$pw} AND p.status = 'open'", $pp),
            'packed' => $count("SELECT COUNT(*) FROM sales_packing_records p WHERE {$pw} AND p.status = 'packed' AND NOT EXISTS (SELECT 1 FROM sales_dispatch_packages dp WHERE dp.package_id = p.id AND dp.active_key IS NOT NULL)", $pp),
            'dispatch_today' => can('sales_dispatch.view') ? $count("SELECT COUNT(*) FROM sales_dispatches d WHERE {$dw} AND d.status IN ('dispatched', 'delivered', 'failed') AND d.dispatch_date = ?", array_merge($dp, [BusinessDate::today()])) : null,
        ];
        return $this->view('sales/fulfillment/dashboard', ['title' => 'Fulfillment', 'breadcrumbs' => self::CRUMB + ['Fulfillment' => null], 'tiles' => $tiles, 'toPick' => $toPick,
            'tasks' => $this->svc->tasks($me, ['open' => true], 15), 'packages' => $this->svc->packages($me, ['status' => 'packed'], 15)]);
    }

    // ---------------------------------------------------------------- picking

    public function picking(Request $request): Response
    {
        $f = ['status' => $request->string('status'), 'warehouse' => max(0, (int) $request->input('warehouse', 0)) ?: '', 'assigned' => $request->string('mine') === '1' ? (int) $this->user()['id'] : ''];
        $f['status'] = isset(FulfillmentService::TASK_STATUSES[$f['status']]) ? $f['status'] : '';
        return $this->view('sales/fulfillment/picking', ['title' => 'Picking lists', 'breadcrumbs' => self::CRUMB + ['Fulfillment' => route('sales.fulfillment.dashboard'), 'Picking lists' => null],
            'f' => $f, 'rows' => $this->svc->tasks($this->user(), $f), 'warehouses' => $this->warehouses()]);
    }

    public function createPicking(Request $request, string $id): Response
    {
        $order = (new SalesOrderService(App::db()))->findFor($this->intParam($id), $this->user());
        $wh = (int) $request->input('warehouse_id', 0);
        FulfillmentService::assertWarehouse($this->user(), $wh);
        $assign = (int) $request->input('assigned_to', 0) ?: null;
        if ($assign !== null && !can('sales_fulfillment.assign_picking')) {
            $assign = null;
        }
        $tid = $this->svc->createPicking($order, $wh, $assign, $this->user(), $request->string('notes'));
        return $this->redirectRoute('sales.picking.show', ['id' => $tid])->with('success', 'Picking list created. Batches and locations follow the removal policy — confirm what is actually picked.');
    }

    public function showPicking(Request $request, string $id): Response
    {
        $t = $this->svc->taskFor($this->intParam($id), $this->user());
        $items = $this->svc->taskItems((int) $t['id']);
        $batches = [];
        foreach ($items as $it) {
            if ((int) $it['tracks_inventory'] && !isset($batches[(int) $it['product_id']])) {
                $batches[(int) $it['product_id']] = App::db()->select("SELECT b.id, b.batch_no, b.expiry_date, b.status, COALESCE(SUM(s.quantity), 0) AS qty FROM inventory_batches b
                    JOIN inventory_stock_balances s ON s.batch_id = b.id JOIN inventory_stock_items si ON si.id = s.stock_item_id
                    WHERE b.product_id = ? AND si.warehouse_id = ? AND s.stock_state = 'sellable' AND s.quantity > 0 GROUP BY b.id, b.batch_no, b.expiry_date, b.status ORDER BY b.expiry_date, b.id",
                    [$it['product_id'], $t['warehouse_id']]);
            }
        }
        return $this->view('sales/fulfillment/picking_show', ['title' => $t['picking_no'], 'breadcrumbs' => self::CRUMB + ['Fulfillment' => route('sales.fulfillment.dashboard'), 'Picking lists' => route('sales.picking.index'), $t['picking_no'] => null],
            't' => $t, 'items' => $items, 'batches' => $batches, 'locations' => App::db()->select("SELECT id, code, name FROM warehouse_locations WHERE warehouse_id = ? AND status = 'active' ORDER BY code", [$t['warehouse_id']]),
            'pickers' => can('sales_fulfillment.assign_picking') ? $this->svc->pickers((int) $t['warehouse_id']) : [], 'history' => $this->svc->orderHistory((int) $t['order_id'], 'picking', (int) $t['id']),
            'serialTracked' => array_map(static fn ($it) => (new \App\Services\Inventory\ProductInventoryService(App::db()))->config((int) $it['product_id'])['serial_tracking'], array_column($items, null, 'id'))]);
    }

    public function recordPick(Request $request, string $id): Response
    {
        $t = $this->svc->taskFor($this->intParam($id), $this->user());
        $lines = [];
        foreach ((array) $request->input('lines', []) as $k => $raw) {
            if (is_array($raw)) {
                $lines[(int) $k] = array_intersect_key($raw, array_flip(['picked_quantity', 'batch_id', 'location_id', 'serial_numbers', 'verify_sku', 'discrepancy_reason', 'expired_override']));
            }
        }
        $this->svc->recordPick($t, $lines, $this->user());
        $after = $this->svc->task((int) $t['id']);
        return $this->back(route('sales.picking.show', ['id' => $t['id']]), $after['approval_stage'] === 'expired_override' ? 'Saved. The expired-batch override is waiting for approval.' : 'Picked quantities saved.');
    }

    public function verify(Request $request, string $id): Response
    {
        $r = $this->svc->verify($this->svc->taskFor($this->intParam($id), $this->user()), $this->user());
        return $this->back(route('sales.picking.show', ['id' => $id]), $r === 'verified' ? 'Verified — the picked goods can be packed.' : 'The short pick is waiting for discrepancy approval.');
    }

    public function assign(Request $request, string $id): Response
    {
        $this->svc->assign($this->svc->taskFor($this->intParam($id), $this->user()), (int) $request->input('assigned_to', 0) ?: null, $this->user());
        return $this->back(route('sales.picking.show', ['id' => $id]), 'Picker updated.');
    }

    public function cancelPicking(Request $request, string $id): Response
    {
        $this->svc->cancelPicking($this->svc->taskFor($this->intParam($id), $this->user()), $request->string('reason'), $this->user());
        return $this->back(route('sales.picking.show', ['id' => $id]), 'Picking list cancelled.');
    }

    /** Printable picking list (HTML, no navigation). */
    public function printPicking(Request $request, string $id): Response
    {
        $t = $this->svc->taskFor($this->intParam($id), $this->user());
        return $this->view('sales/fulfillment/picking_print', ['title' => $t['picking_no'], 't' => $t, 'items' => $this->svc->taskItems((int) $t['id'])], 200, 'layouts/print');
    }

    // ---------------------------------------------------------------- packing

    public function packing(Request $request): Response
    {
        $f = ['status' => $request->string('status'), 'warehouse' => max(0, (int) $request->input('warehouse', 0)) ?: ''];
        $f['status'] = isset(FulfillmentService::PACKAGE_STATUSES[$f['status']]) ? $f['status'] : '';
        return $this->view('sales/fulfillment/packing', ['title' => 'Packing', 'breadcrumbs' => self::CRUMB + ['Fulfillment' => route('sales.fulfillment.dashboard'), 'Packing' => null],
            'f' => $f, 'rows' => $this->svc->packages($this->user(), $f), 'warehouses' => $this->warehouses(), 'waiting' => $this->waitingToPack()]);
    }

    public function createPackage(Request $request, string $id): Response
    {
        $order = (new SalesOrderService(App::db()))->findFor($this->intParam($id), $this->user());
        $wh = (int) $request->input('warehouse', 0);
        FulfillmentService::assertWarehouse($this->user(), $wh);
        return $this->packageForm($order, null, $wh);
    }

    public function storePackage(Request $request, string $id): Response
    {
        $order = (new SalesOrderService(App::db()))->findFor($this->intParam($id), $this->user());
        FulfillmentService::assertWarehouse($this->user(), (int) $request->input('warehouse_id', 0));
        $pid = $this->svc->savePackage($order, null, $this->packageInput($request) + ['warehouse_id' => (int) $request->input('warehouse_id', 0)], $this->user());
        return $this->redirectRoute('sales.packages.show', ['id' => $pid])->with('success', 'Package started. Confirm it when it is sealed.');
    }

    public function showPackage(Request $request, string $id): Response
    {
        $p = $this->svc->packageFor($this->intParam($id), $this->user());
        return $this->view('sales/fulfillment/package_show', ['title' => $p['package_ref'], 'breadcrumbs' => self::CRUMB + ['Fulfillment' => route('sales.fulfillment.dashboard'), 'Packing' => route('sales.packing.index'), $p['package_ref'] => null],
            'p' => $p, 'items' => $this->svc->packageItems((int) $p['id']), 'history' => $this->svc->orderHistory((int) $p['order_id'], 'package', (int) $p['id']),
            'documents' => App::db()->select("SELECT d.*, u.name AS uploaded_by_name FROM sales_fulfillment_documents d LEFT JOIN users u ON u.id = d.uploaded_by WHERE d.owner_type = 'package' AND d.owner_id = ? AND d.status = 'active' ORDER BY d.id DESC", [$p['id']])]);
    }

    public function editPackage(Request $request, string $id): Response
    {
        $p = $this->svc->packageFor($this->intParam($id), $this->user());
        return $this->packageForm((new SalesOrderService(App::db()))->find((int) $p['order_id']), $p, (int) $p['warehouse_id']);
    }

    public function updatePackage(Request $request, string $id): Response
    {
        $p = $this->svc->packageFor($this->intParam($id), $this->user());
        $this->svc->savePackage((new SalesOrderService(App::db()))->find((int) $p['order_id']), $p, $this->packageInput($request), $this->user());
        return $this->back(route('sales.packages.show', ['id' => $p['id']]), 'Package updated.');
    }

    public function confirmPackage(Request $request, string $id): Response
    {
        $this->svc->confirmPackage($this->svc->packageFor($this->intParam($id), $this->user()), $this->user());
        return $this->back(route('sales.packages.show', ['id' => $id]), 'Package packed — ready for dispatch.');
    }

    public function cancelPackage(Request $request, string $id): Response
    {
        $this->svc->cancelPackage($this->svc->packageFor($this->intParam($id), $this->user()), $request->string('reason'), $this->user());
        return $this->back(route('sales.packages.show', ['id' => $id]), 'Package unpacked; its items can be packed again.');
    }

    public function uploadPackageDocument(Request $request, string $id): Response
    {
        $p = $this->svc->packageFor($this->intParam($id), $this->user());
        $this->storeDocument('package', (int) $p['id'], (int) $p['order_id'], $request, ['image' => 'Package image', 'supporting' => 'Supporting document']);
        return $this->back(route('sales.packages.show', ['id' => $p['id']]), 'File uploaded.');
    }

    /** Download a package or dispatch document after the warehouse check. */
    public function document(Request $request, string $doc): Response
    {
        $d = App::db()->first("SELECT * FROM sales_fulfillment_documents WHERE id = ? AND status = 'active'", [$this->intParam($doc)]) ?? throw new HttpException(404, 'Document not found.');
        $module = $d['owner_type'] === 'package' ? FulfillmentService::MODULE : DispatchService::MODULE;
        if (!can($module . '.view')) {
            throw new HttpException(404, 'Document not found.');
        }
        $wh = (int) App::db()->scalar($d['owner_type'] === 'package' ? 'SELECT warehouse_id FROM sales_packing_records WHERE id = ?' : 'SELECT warehouse_id FROM sales_dispatches WHERE id = ?', [$d['owner_id']]);
        FulfillmentService::assertWarehouse($this->user(), $wh, $module);
        App::activity()->log('sales.fulfillment_document_downloaded', 'Downloaded ' . $d['original_name'], 'sales_fulfillment_document', (int) $d['id'], module: FulfillmentService::MODULE);
        return SalesDocumentService::fulfillmentStore()->response((string) $d['stored_name'], (string) $d['mime_type'], (string) $d['original_name'], $request->string('inline') === '1');
    }

    // ---------------------------------------------------------------- reports

    public function reports(Request $request): Response
    {
        $from = BusinessDate::isValid($request->string('from')) ? $request->string('from') : BusinessDate::addDays(BusinessDate::today(), -30);
        $to = BusinessDate::isValid($request->string('to')) ? $request->string('to') : BusinessDate::today();
        $rows = $this->reportRows($from, $to);
        if ($request->string('export') !== '') {
            $cols = ['warehouse' => ['label' => 'Warehouse'], 'picked' => ['label' => 'Picked qty'], 'packed' => ['label' => 'Packed qty'], 'packages' => ['label' => 'Packages', 'type' => 'number'],
                'dispatches' => ['label' => 'Dispatches', 'type' => 'number'], 'dispatched' => ['label' => 'Dispatched qty'], 'delivered' => ['label' => 'Delivered dispatches', 'type' => 'number'],
                'failed' => ['label' => 'Failed / RTO', 'type' => 'number'], 'short' => ['label' => 'Short picks', 'type' => 'number']];
            App::activity()->log('sales.fulfillment_report_exported', "Exported the fulfillment report {$from} to {$to}", module: FulfillmentService::MODULE);
            return (new TableExport('Fulfillment report', $cols, $rows, ["{$from} to {$to}"]))
                ->response($request->string('export') === 'xlsx' ? 'xlsx' : 'csv', 'fulfillment-report');
        }
        return $this->view('sales/fulfillment/reports', ['title' => 'Fulfillment reports', 'breadcrumbs' => self::CRUMB + ['Fulfillment' => route('sales.fulfillment.dashboard'), 'Reports' => null],
            'from' => $from, 'to' => $to, 'rows' => $rows, 'daily' => $this->daily($from, $to)]);
    }

    // ---------------------------------------------------------------- internals

    /** @return list<array<string, mixed>> */
    private function warehouses(): array
    {
        [$w, $p] = FulfillmentService::scopeSql($this->user(), 'w.id');
        return App::db()->select("SELECT w.id, w.code, w.name FROM warehouses w WHERE {$w} AND w.status = 'active' ORDER BY w.code", $p);
    }

    /** Orders with verified picked goods not yet packed, in the user's warehouses. @return list<array<string, mixed>> */
    private function waitingToPack(): array
    {
        [$w, $p] = FulfillmentService::scopeSql($this->user(), 't.warehouse_id');
        return App::db()->select("SELECT o.id, o.order_number, t.warehouse_id, w.code AS warehouse_code, SUM(pi.picked_quantity) AS picked,
                (SELECT COALESCE(SUM(k.quantity), 0) FROM sales_packing_items k JOIN sales_packing_records pk ON pk.id = k.package_id WHERE pk.order_id = o.id AND pk.warehouse_id = t.warehouse_id AND pk.status <> 'cancelled') AS packed
            FROM sales_picking_tasks t JOIN sales_picking_items pi ON pi.task_id = t.id JOIN sales_orders o ON o.id = t.order_id JOIN warehouses w ON w.id = t.warehouse_id
            WHERE {$w} AND t.status = 'verified' AND o.status IN ('confirmed', 'processing', 'ready_for_fulfillment', 'partially_fulfilled')
            GROUP BY o.id, o.order_number, t.warehouse_id, w.code HAVING SUM(pi.picked_quantity) > (SELECT COALESCE(SUM(k.quantity), 0) FROM sales_packing_items k JOIN sales_packing_records pk ON pk.id = k.package_id
                WHERE pk.order_id = o.id AND pk.warehouse_id = t.warehouse_id AND pk.status <> 'cancelled') ORDER BY o.id LIMIT 50", $p);
    }

    /** @param array<string, mixed> $order @param array<string, mixed>|null $package */
    private function packageForm(array $order, ?array $package, int $wh): Response
    {
        $avail = $this->svc->packable((int) $order['id'], $wh, $package !== null ? (int) $package['id'] : null);
        $current = [];
        if ($package !== null) {
            foreach ($this->svc->packageItems((int) $package['id']) as $k) {
                $current[(int) $k['picking_item_id']] = $k;
            }
        }
        return $this->view('sales/fulfillment/package_form', ['title' => $package === null ? 'New package for ' . $order['order_number'] : 'Edit ' . $package['package_ref'],
            'breadcrumbs' => self::CRUMB + ['Fulfillment' => route('sales.fulfillment.dashboard'), 'Packing' => route('sales.packing.index'), ($package === null ? 'New package' : $package['package_ref']) => null],
            'order' => $order, 'package' => $package, 'avail' => $avail, 'current' => $current, 'wh' => $wh, 'warehouse' => App::db()->first('SELECT id, code, name FROM warehouses WHERE id = ?', [$wh])]);
    }

    /** @return array<string, mixed> */
    private function packageInput(Request $request): array
    {
        $items = [];
        foreach ((array) $request->input('items', []) as $k => $raw) {
            if (is_array($raw)) {
                $items[(int) $k] = array_intersect_key($raw, array_flip(['quantity', 'serial_numbers']));
            }
        }
        $in = ['items' => $items];
        foreach (['package_type', 'weight_kg', 'length_cm', 'width_cm', 'height_cm', 'notes'] as $k) {
            $in[$k] = $request->string($k);
        }
        return $in;
    }

    /** @param array<string, string> $types */
    public function storeDocument(string $ownerType, int $ownerId, int $orderId, Request $request, array $types): int
    {
        $file = $request->file('file') ?? throw ValidationException::withMessage('file', 'Choose a file.');
        $type = $request->string('document_type');
        if (!isset($types[$type])) {
            throw ValidationException::withMessage('document_type', 'Choose the document type.');
        }
        $title = trim($request->string('title')) ?: $types[$type];
        $store = SalesDocumentService::fulfillmentStore();
        $info = $store->validate($file, true, 'file');
        $saved = $store->save($file, $info['ext'], true);
        $id = App::db()->insert('sales_fulfillment_documents', ['owner_type' => $ownerType, 'owner_id' => $ownerId, 'order_id' => $orderId, 'document_type' => $type, 'title' => mb_substr($title, 0, 150),
            'stored_name' => $saved['stored'], 'original_name' => $info['original'], 'mime_type' => $info['mime'], 'size_bytes' => $info['size'], 'sha256' => $saved['sha256'], 'status' => 'active',
            'uploaded_by' => (int) $this->user()['id'], 'created_at' => now(), 'updated_at' => now()]);
        $this->svc->history($orderId, $ownerType, $ownerId, 'document_uploaded', $types[$type] . ' uploaded: ' . $info['original'], $this->user());
        App::activity()->log('sales.fulfillment_document_uploaded', 'Uploaded ' . $info['original'], 'sales_fulfillment_document', $id, module: FulfillmentService::MODULE);
        return $id;
    }

    /** @return list<array<string, mixed>> */
    private function reportRows(string $from, string $to): array
    {
        $out = [];
        foreach ($this->warehouses() as $w) {
            $id = (int) $w['id'];
            $q = static fn (string $sql, array $p): mixed => App::db()->scalar($sql, $p);
            $out[] = [
                'warehouse' => $w['code'] . ' · ' . $w['name'],
                'picked' => Qty::format(Qty::fromDb($q("SELECT COALESCE(SUM(pi.picked_quantity), 0) FROM sales_picking_items pi JOIN sales_picking_tasks t ON t.id = pi.task_id WHERE t.warehouse_id = ? AND t.status <> 'cancelled' AND t.picking_date BETWEEN ? AND ?", [$id, $from, $to]))),
                'packed' => Qty::format(Qty::fromDb($q("SELECT COALESCE(SUM(k.quantity), 0) FROM sales_packing_items k JOIN sales_packing_records p ON p.id = k.package_id WHERE p.warehouse_id = ? AND p.status IN ('packed', 'dispatched') AND p.packing_date BETWEEN ? AND ?", [$id, $from, $to]))),
                'packages' => (int) $q("SELECT COUNT(*) FROM sales_packing_records p WHERE p.warehouse_id = ? AND p.status IN ('packed', 'dispatched') AND p.packing_date BETWEEN ? AND ?", [$id, $from, $to]),
                'dispatches' => (int) $q("SELECT COUNT(*) FROM sales_dispatches d WHERE d.warehouse_id = ? AND d.status IN ('dispatched', 'delivered', 'failed') AND d.dispatch_date BETWEEN ? AND ?", [$id, $from, $to]),
                'dispatched' => Qty::format(Qty::fromDb($q("SELECT COALESCE(SUM(di.quantity), 0) FROM sales_dispatch_items di JOIN sales_dispatches d ON d.id = di.dispatch_id WHERE d.warehouse_id = ? AND d.status IN ('dispatched', 'delivered', 'failed') AND d.dispatch_date BETWEEN ? AND ?", [$id, $from, $to]))),
                'delivered' => (int) $q("SELECT COUNT(*) FROM sales_dispatches d WHERE d.warehouse_id = ? AND d.status = 'delivered' AND d.dispatch_date BETWEEN ? AND ?", [$id, $from, $to]),
                'failed' => (int) $q("SELECT COUNT(*) FROM sales_dispatches d WHERE d.warehouse_id = ? AND d.status = 'failed' AND d.dispatch_date BETWEEN ? AND ?", [$id, $from, $to]),
                'short' => (int) $q("SELECT COUNT(*) FROM sales_picking_tasks t WHERE t.warehouse_id = ? AND t.has_discrepancy = 1 AND t.status <> 'cancelled' AND t.picking_date BETWEEN ? AND ?", [$id, $from, $to]),
            ];
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function daily(string $from, string $to): array
    {
        [$w, $p] = FulfillmentService::scopeSql($this->user(), 'd.warehouse_id', DispatchService::MODULE);
        return App::db()->select("SELECT d.dispatch_date AS day, COUNT(*) AS dispatches, SUM(CASE WHEN d.status = 'delivered' THEN 1 ELSE 0 END) AS delivered
            FROM sales_dispatches d WHERE {$w} AND d.status IN ('dispatched', 'delivered', 'failed') AND d.dispatch_date BETWEEN ? AND ? GROUP BY d.dispatch_date ORDER BY d.dispatch_date", array_merge($p, [$from, $to]));
    }
}
