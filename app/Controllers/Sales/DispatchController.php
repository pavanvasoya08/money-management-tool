<?php

declare(strict_types=1);

namespace App\Controllers\Sales;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Exceptions\HttpException;
use App\Services\Export\TableExport;
use App\Services\Sales\DispatchService;
use App\Services\Sales\FulfillmentService;
use App\Services\Sales\SalesOrderService;
use App\Services\Sales\Shipping\ShippingAdapters;
use App\Support\BusinessDate;
use App\Support\Money;
use App\Support\Qty;

/**
 * Dispatch and shipments (Phase 9B): dashboard, list, create from packed packages, shipment page, confirmation
 * (approvals → stock deduction), tracking updates, delivery confirmation, cancellation and shipping providers.
 * Every record is limited to the user's warehouses (sales_dispatch record scope).
 */
final class DispatchController extends SalesBaseController
{
    private DispatchService $svc;

    public function __construct()
    {
        $this->svc = new DispatchService(App::db());
    }

    public function dashboard(Request $request): Response
    {
        $me = $this->user();
        [$w, $p] = FulfillmentService::scopeSql($me, 'd.warehouse_id', DispatchService::MODULE);
        $db = App::db();
        $byStatus = array_fill_keys(array_keys(DispatchService::STATUSES), 0);
        foreach ($db->select("SELECT d.status, COUNT(*) AS n FROM sales_dispatches d WHERE {$w} GROUP BY d.status", $p) as $r) {
            $byStatus[$r['status']] = (int) $r['n'];
        }
        $byProvider = $db->select("SELECT COALESCE(sp.name, 'Hand delivery / pickup') AS name, COUNT(*) AS n, SUM(CASE WHEN d.status = 'delivered' THEN 1 ELSE 0 END) AS delivered,
                SUM(CASE WHEN d.status = 'failed' THEN 1 ELSE 0 END) AS failed FROM sales_dispatches d LEFT JOIN sales_shipping_providers sp ON sp.id = d.provider_id
            WHERE {$w} AND d.status IN ('dispatched', 'delivered', 'failed') GROUP BY sp.name ORDER BY n DESC", $p);
        $overdue = $db->select("SELECT d.id, d.dispatch_no, d.expected_delivery_date, o.order_number, s.tracking_status FROM sales_dispatches d JOIN sales_orders o ON o.id = d.order_id
            LEFT JOIN sales_shipments s ON s.dispatch_id = d.id WHERE {$w} AND d.status IN ('dispatched', 'failed') AND d.expected_delivery_date IS NOT NULL AND d.expected_delivery_date < ? ORDER BY d.expected_delivery_date LIMIT 20",
            array_merge($p, [BusinessDate::today()]));
        $ready = [];
        if (can('sales_dispatch.create_dispatch')) {
            [$pw, $pp] = FulfillmentService::scopeSql($me, 'p.warehouse_id', DispatchService::MODULE);
            $ready = $db->select("SELECT o.id, o.order_number, p.warehouse_id, w.code AS warehouse_code, COUNT(*) AS packages FROM sales_packing_records p JOIN sales_orders o ON o.id = p.order_id
                JOIN warehouses w ON w.id = p.warehouse_id WHERE {$pw} AND p.status = 'packed' AND NOT EXISTS (SELECT 1 FROM sales_dispatch_packages dp WHERE dp.package_id = p.id AND dp.active_key IS NOT NULL)
                GROUP BY o.id, o.order_number, p.warehouse_id, w.code ORDER BY o.id LIMIT 25", $pp);
        }
        return $this->view('sales/dispatch/dashboard', ['title' => 'Dispatch', 'breadcrumbs' => self::CRUMB + ['Dispatch' => null], 'byStatus' => $byStatus, 'byProvider' => $byProvider,
            'overdue' => $overdue, 'ready' => $ready, 'recent' => $this->svc->list($me, [], 12)]);
    }

    public function index(Request $request): Response
    {
        $f = $this->filters2($request);
        $rows = $this->svc->list($this->user(), $f);
        if ($request->string('export') !== '' && can('sales_dispatch.export')) {
            $charges = App::fields()->access($this->user(), DispatchService::MODULE, 'shipping_charges');
            $out = array_map(static fn ($d) => ['no' => $d['dispatch_no'], 'date' => $d['dispatch_date'], 'order' => $d['order_number'], 'warehouse' => $d['warehouse_code'], 'provider' => $d['provider_name'] ?? '',
                'awb' => $d['awb_number'] ?? '', 'status' => DispatchService::STATUSES[$d['status']], 'tracking' => DispatchService::TRACKING[$d['tracking_status']] ?? '',
                'packages' => (int) $d['package_count'], 'qty' => Qty::format(Qty::fromDb($d['quantity'])), 'charges' => $charges->showsRealValue() ? Money::fromDb($d['shipping_charges']) : '•••',
                'expected' => $d['expected_delivery_date'] ?? '', 'delivered' => $d['actual_delivery_date'] ?? ''], $rows);
            $cols = ['no' => ['label' => 'Dispatch'], 'date' => ['label' => 'Dispatch date', 'type' => 'date'], 'order' => ['label' => 'Order'], 'warehouse' => ['label' => 'Warehouse'],
                'provider' => ['label' => 'Provider'], 'awb' => ['label' => 'AWB'], 'status' => ['label' => 'Status'], 'tracking' => ['label' => 'Tracking'], 'packages' => ['label' => 'Packages', 'type' => 'number'],
                'qty' => ['label' => 'Quantity'], 'expected' => ['label' => 'Expected delivery'], 'delivered' => ['label' => 'Delivered on']];
            if ($charges->canView()) {
                $cols['charges'] = ['label' => 'Shipping charges', 'type' => 'money'];
            }
            App::activity()->log('sales.dispatches_exported', 'Exported ' . count($out) . ' dispatches', module: DispatchService::MODULE);
            return (new TableExport('Dispatches', $cols, $out))->response($request->string('export') === 'xlsx' ? 'xlsx' : 'csv', 'dispatches');
        }
        $view = $request->string('view');
        return $this->view('sales/dispatch/index', ['title' => $view === 'delivery' ? 'Delivery confirmation' : ($view === 'tracking' ? 'Shipment tracking' : 'Dispatches'),
            'breadcrumbs' => self::CRUMB + ['Dispatch' => route('sales.dispatch.dashboard'), ($view === 'delivery' ? 'Delivery confirmation' : ($view === 'tracking' ? 'Shipment tracking' : 'All dispatches')) => null],
            'f' => $f, 'rows' => $rows, 'mode' => $view, 'providers' => $this->svc->providers(), 'warehouses' => $this->warehouses()]);
    }

    public function create(Request $request): Response
    {
        $order = (new SalesOrderService(App::db()))->findFor($this->intParam((string) $request->input('order', '0')), $this->user());
        $packages = array_values(array_filter($this->svc->dispatchablePackages((int) $order['id']), fn ($p) => $this->inScope((int) $p['warehouse_id'])));
        return $this->view('sales/dispatch/form', ['title' => 'New dispatch for ' . $order['order_number'], 'breadcrumbs' => self::CRUMB + ['Dispatch' => route('sales.dispatch.dashboard'), 'New dispatch' => null],
            'order' => $order, 'd' => null, 'packages' => $packages, 'providers' => $this->svc->providers(true), 'invoices' => $this->invoicesOf((int) $order['id'])]);
    }

    public function store(Request $request): Response
    {
        $order = (new SalesOrderService(App::db()))->findFor($this->intParam((string) $request->input('order_id', '0')), $this->user());
        $id = $this->svc->create($order, $this->input($request) + ['package_ids' => (array) $request->input('package_ids', [])], $this->user());
        return $this->redirectRoute('sales.dispatches.show', ['id' => $id])->with('success', 'Dispatch created. Confirm it when the goods leave — that deducts the stock.');
    }

    public function show(Request $request, string $id): Response
    {
        $d = $this->find($id);
        return $this->view('sales/dispatch/show', ['title' => $d['dispatch_no'], 'breadcrumbs' => self::CRUMB + ['Dispatch' => route('sales.dispatch.dashboard'), 'All dispatches' => route('sales.dispatches.index'), $d['dispatch_no'] => null],
            'd' => $d, 'items' => $this->svc->items((int) $d['id']), 'packages' => $this->svc->packagesOf((int) $d['id']), 'tracking' => $d['shipment_id'] !== null ? $this->svc->tracking((int) $d['shipment_id']) : [],
            'history' => (new FulfillmentService(App::db()))->orderHistory((int) $d['order_id'], 'dispatch', (int) $d['id']), 'providers' => $this->svc->providers(true), 'invoices' => $this->invoicesOf((int) $d['order_id']),
            'documents' => App::db()->select("SELECT d.*, u.name AS uploaded_by_name FROM sales_fulfillment_documents d LEFT JOIN users u ON u.id = d.uploaded_by WHERE d.owner_type = 'dispatch' AND d.owner_id = ? AND d.status = 'active' ORDER BY d.id DESC", [$d['id']]),
            'pending' => App::db()->first("SELECT id FROM approval_requests WHERE subject_type = 'sales_dispatch' AND subject_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 1", [$d['id']]),
            'adapter' => ShippingAdapters::for((string) ($d['adapter'] ?? 'manual'))]);
    }

    public function update(Request $request, string $id): Response
    {
        $d = $this->find($id);
        $this->svc->update($d, $this->input($request, $d), $this->user());
        return $this->back(route('sales.dispatches.show', ['id' => $id]), 'Shipping details saved.');
    }

    public function confirm(Request $request, string $id): Response
    {
        $r = $this->svc->confirm($this->find($id), $this->user());
        return $this->back(route('sales.dispatches.show', ['id' => $id]), $r === 'dispatched' ? 'Dispatched. Stock was deducted and the reservation fulfilled for these quantities.' : 'Sent for approval. Stock is deducted once it is approved.');
    }

    public function cancel(Request $request, string $id): Response
    {
        $d = $this->find($id);
        $this->svc->cancel($d, $request->string('reason'), $this->user());
        return $this->back(route('sales.dispatches.show', ['id' => $id]), $d['posting_key'] !== null ? 'Dispatch cancelled — the stock document was reversed and the reservation restored.' : 'Dispatch cancelled; the packages can be dispatched again.');
    }

    public function tracking(Request $request, string $id): Response
    {
        $this->svc->addTracking($this->find($id), $request->all(), $this->user());
        return $this->back(route('sales.dispatches.show', ['id' => $id]), 'Tracking updated.');
    }

    public function deliver(Request $request, string $id): Response
    {
        $d = $this->find($id);
        $this->svc->confirmDelivery($d, $request->all(), $this->user());
        if ($request->file('file') !== null && ($request->file('file')['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            (new FulfillmentController())->storeDocument('dispatch', (int) $d['id'], (int) $d['order_id'], $request, ['proof_of_delivery' => 'Proof of delivery', 'delivery_document' => 'Delivery document']);
        }
        return $this->back(route('sales.dispatches.show', ['id' => $id]), 'Delivery confirmed.');
    }

    public function upload(Request $request, string $id): Response
    {
        $d = $this->find($id);
        (new FulfillmentController())->storeDocument('dispatch', (int) $d['id'], (int) $d['order_id'], $request, ['proof_of_delivery' => 'Proof of delivery', 'delivery_document' => 'Delivery document',
            'courier_receipt' => 'Courier receipt / manifest', 'supporting' => 'Supporting document']);
        return $this->back(route('sales.dispatches.show', ['id' => $id]), 'Document uploaded.');
    }

    /** Printable package / shipping label sheet. */
    public function label(Request $request, string $id): Response
    {
        $d = $this->find($id);
        $o = (new SalesOrderService(App::db()))->find((int) $d['order_id']);
        return $this->view('sales/dispatch/label', ['title' => 'Labels ' . $d['dispatch_no'], 'd' => $d, 'o' => $o, 'packages' => $this->svc->packagesOf((int) $d['id']),
            'from' => App::db()->first('SELECT w.*, s.name AS state_name FROM warehouses w LEFT JOIN gst_states s ON s.id = w.state_id WHERE w.id = ?', [$d['warehouse_id']])], 200, 'layouts/print');
    }

    // ---------------------------------------------------------------- providers

    public function providers(Request $request): Response
    {
        $edit = $request->input('edit') !== null ? App::db()->first('SELECT * FROM sales_shipping_providers WHERE id = ?', [$this->intParam((string) $request->input('edit'))]) : null;
        return $this->view('sales/dispatch/providers', ['title' => 'Shipping providers', 'breadcrumbs' => self::CRUMB + ['Dispatch' => route('sales.dispatch.dashboard'), 'Shipping providers' => null],
            'providers' => $this->svc->providers(), 'edit' => $edit, 'new' => $request->string('new') === '1', 'adapters' => ShippingAdapters::all()]);
    }

    public function saveProvider(Request $request): Response
    {
        $id = (int) $request->input('id', 0);
        $p = $id > 0 ? (App::db()->first('SELECT * FROM sales_shipping_providers WHERE id = ?', [$id]) ?? throw new HttpException(404, 'Provider not found.')) : null;
        $this->svc->saveProvider($p, $request->all(), $this->user());
        return $this->back(route('sales.providers.index'), 'Shipping provider saved.');
    }

    // ---------------------------------------------------------------- internals

    /** @return array<string, mixed> */
    private function find(string $id): array
    {
        return $this->svc->findFor($this->intParam($id), $this->user());
    }

    private function inScope(int $warehouseId): bool
    {
        $ids = FulfillmentService::warehouseIds($this->user(), DispatchService::MODULE);
        return $ids === null || in_array($warehouseId, $ids, true);
    }

    /** @return list<array<string, mixed>> */
    private function warehouses(): array
    {
        [$w, $p] = FulfillmentService::scopeSql($this->user(), 'w.id', DispatchService::MODULE);
        return App::db()->select("SELECT w.id, w.code, w.name FROM warehouses w WHERE {$w} AND w.status = 'active' ORDER BY w.code", $p);
    }

    /** @return list<array<string, mixed>> */
    private function invoicesOf(int $orderId): array
    {
        return App::db()->select("SELECT id, invoice_number, status FROM sales_invoices WHERE order_id = ? AND status IN ('approved', 'posted') ORDER BY id", [$orderId]);
    }

    /** @return array<string, mixed> */
    private function filters2(Request $request): array
    {
        $f = ['q' => mb_substr($request->string('q'), 0, 100), 'status' => $request->string('status'), 'tracking' => $request->string('tracking'),
            'warehouse' => max(0, (int) $request->input('warehouse', 0)) ?: '', 'provider' => max(0, (int) $request->input('provider', 0)) ?: '', 'from' => $request->string('from'), 'to' => $request->string('to')];
        $f['status'] = isset(DispatchService::STATUSES[$f['status']]) ? $f['status'] : '';
        $f['tracking'] = isset(DispatchService::TRACKING[$f['tracking']]) ? $f['tracking'] : '';
        foreach (['from', 'to'] as $k) {
            $f[$k] = BusinessDate::isValid($f[$k]) ? $f[$k] : '';
        }
        if ($request->string('view') === 'delivery') {
            $f['awaiting_delivery'] = true;
        }
        return $f;
    }

    /** @param array<string, mixed>|null $dispatch @return array<string, mixed> */
    private function input(Request $request, ?array $dispatch = null): array
    {
        $in = [];
        foreach (['provider_id', 'shipping_mode', 'tracking_number', 'awb_number', 'dispatch_date', 'expected_delivery_date', 'shipping_charges', 'invoice_id', 'notes'] as $k) {
            $in[$k] = $request->input($k);
        }
        // Users who may not edit the shipping charge keep the stored value (the field is not shown to them).
        if (!App::fields()->access($this->user(), DispatchService::MODULE, 'shipping_charges')->canEdit()) {
            $in['shipping_charges'] = $dispatch !== null ? (string) $dispatch['shipping_charges'] : '';
        }
        return $in;
    }
}
