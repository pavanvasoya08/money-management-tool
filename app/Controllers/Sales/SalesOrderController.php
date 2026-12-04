<?php

declare(strict_types=1);

namespace App\Controllers\Sales;

use App\Core\App;
use App\Core\Paginator;
use App\Core\Request;
use App\Core\Response;
use App\Exceptions\AuthorizationException;
use App\Exceptions\HttpException;
use App\Exceptions\ValidationException;
use App\Services\Export\TableExport;
use App\Services\Sales\CustomerService;
use App\Services\Sales\DispatchService;
use App\Services\Sales\FulfillmentService;
use App\Services\Sales\InvoiceService;
use App\Services\Sales\SalesDashboardService;
use App\Services\Sales\SalesDocumentService;
use App\Services\Sales\SalesOrderImportService;
use App\Services\Sales\SalesOrderService;
use App\Support\Money;
use App\Support\Percent;
use App\Support\Qty;
use App\Support\SalesView;

/**
 * Sales orders (Phase 9A): dashboard, list and export, manual order form, the order page with its tabs and every
 * order action. Orders are loaded through the record scope (404 outside it); every action checks its permission.
 * Totals are always recalculated by the server — nothing the browser sends as a total is used.
 */
final class SalesOrderController extends SalesBaseController
{
    public const TABS = ['overview' => 'Overview', 'customer' => 'Customer', 'items' => 'Order items', 'pricing' => 'Pricing & taxes', 'inventory' => 'Inventory reservation',
        'invoices' => 'Invoices', 'picking' => 'Picking', 'packing' => 'Packing', 'dispatch' => 'Dispatch', 'tracking' => 'Shipment tracking', 'returns' => 'Returns', 'refunds' => 'Refunds', 'documents' => 'Documents', 'notes' => 'Notes',
        'history' => 'Activity history'];
    /** Phase 9B tabs and the permission each needs. */
    public const TAB_PERMISSIONS = ['invoices' => 'sales_invoices.view', 'picking' => 'sales_fulfillment.view', 'packing' => 'sales_fulfillment.view', 'dispatch' => 'sales_dispatch.view',
        'tracking' => 'sales_dispatch.view', 'returns' => 'sales_returns.view', 'refunds' => 'sales_refunds.view', 'history' => 'sales_orders.view_history'];

    private SalesOrderService $orders;

    public function __construct()
    {
        $this->orders = new SalesOrderService(App::db());
    }

    public function dashboard(Request $request): Response
    {
        $f = $this->filters($request);
        return $this->view('sales/dashboard', ['title' => 'Sales dashboard', 'breadcrumbs' => self::CRUMB + ['Dashboard' => null], 'f' => $f,
            's' => (new SalesDashboardService(App::db()))->summary($this->user(), $f), 'imports' => can(self::M . '.view_import_errors') ? (new SalesOrderImportService(App::db()))->counts() : null,
            'opt' => $this->options(), 'customers' => can(self::M . '.view_customer_details') ? $this->customerOptions() : []]);
    }

    public function index(Request $request): Response
    {
        $f = $this->filters($request);
        $page = $this->page($request);
        $per = $this->perPage() * 2;
        $r = $this->orders->list($this->user(), $f, $page, $per);
        return $this->view('sales/orders/index', ['title' => 'Sales orders', 'breadcrumbs' => self::CRUMB + ['Orders' => null], 'f' => $f,
            'rows' => new Paginator($r['rows'], $r['total'], $page, $per), 'opt' => $this->options(), 'customers' => can(self::M . '.view_customer_details') ? $this->customerOptions() : []]);
    }

    /** CSV / Excel export of the filtered list; customer contact data follows the field rules (masked or left out). */
    public function export(Request $request): Response
    {
        $f = $this->filters($request);
        $me = $this->user();
        $rows = $this->orders->list($me, $f, 1, 5000)['rows'];
        $amount = App::fields()->access($me, self::M, 'order_amount');
        $phone = App::fields()->access($me, self::M, 'customer_phone');
        $email = App::fields()->access($me, self::M, 'customer_email');
        $cols = ['order_number' => ['label' => 'Order'], 'order_date' => ['label' => 'Date', 'type' => 'date'], 'source' => ['label' => 'Source'], 'platform' => ['label' => 'Platform'],
            'account' => ['label' => 'Seller account'], 'external' => ['label' => 'External order ID'], 'customer' => ['label' => 'Customer']];
        if ($phone->canView()) {
            $cols['phone'] = ['label' => 'Mobile'];
        }
        if ($email->canView()) {
            $cols['email'] = ['label' => 'E-mail'];
        }
        $cols += ['gstin' => ['label' => 'GSTIN (seller)'], 'warehouse' => ['label' => 'Warehouse'], 'items' => ['label' => 'Items', 'type' => 'number'], 'quantity' => ['label' => 'Quantity'],
            'status' => ['label' => 'Order status'], 'payment' => ['label' => 'Payment'], 'fulfillment' => ['label' => 'Fulfillment']];
        if ($amount->canView()) {
            $cols['total'] = ['label' => 'Order value', 'type' => 'money'];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['order_number' => $r['order_number'], 'order_date' => $r['order_date'], 'source' => SalesOrderService::SOURCES[$r['order_source']] ?? $r['order_source'],
                'platform' => $r['platform_name'] ?? '', 'account' => $r['account_name'] ?? '', 'external' => $r['external_order_id'] ?? '',
                'customer' => SalesView::customer($me, 'customer_name', $r['customer_name']), 'phone' => SalesView::customer($me, 'customer_phone', $r['customer_phone']),
                'email' => SalesView::customer($me, 'customer_email', $r['customer_email']), 'gstin' => $r['gstin'] ?? '', 'warehouse' => $r['warehouse_code'] ?? '', 'items' => (int) $r['item_count'],
                'quantity' => Qty::format(Qty::fromDb($r['total_quantity'])), 'status' => SalesOrderService::STATUSES[$r['status']], 'payment' => SalesOrderService::PAYMENT[$r['payment_status']],
                'fulfillment' => SalesOrderService::FULFILLMENT[$r['fulfillment_status']], 'total' => $amount->showsRealValue() ? Money::fromDb($r['grand_total']) : '₹ ••••••'];
        }
        App::activity()->log('sales.orders_exported', 'Exported ' . count($out) . ' sales orders', module: self::M, newValues: ['filters' => array_filter($f), 'columns' => array_keys($cols)]);
        $format = $request->string('format', 'csv') === 'xlsx' ? 'xlsx' : 'csv';
        return (new TableExport('Sales orders', $cols, $out, ['Order value is not revenue: see sales invoices for invoiced amounts.']))->response($format, 'sales-orders');
    }

    public function create(Request $request): Response
    {
        $o = ['order_source' => 'manual', 'currency' => 'INR', 'order_date' => \App\Support\BusinessDate::today()];
        if (($c = (int) $request->input('customer', 0)) > 0) {
            $o['customer_id'] = $c;
        }
        return $this->form(null, $o, [], 'create');
    }

    public function store(Request $request): Response
    {
        $id = $this->orders->create($this->input($request), $this->user());
        $o = $this->orders->find($id);
        return $this->redirectRoute('sales.orders.show', ['id' => $id])->with('success', "Draft order {$o['order_number']} saved. Totals were calculated by the server"
            . ($o['tax_status'] === 'review_required' ? ' — the tax needs review before the order can be confirmed.' : '.'));
    }

    public function edit(Request $request, string $id): Response
    {
        $o = $this->find($id);
        if ($o['status'] !== 'draft') {
            return $this->back(route('sales.orders.show', ['id' => $o['id']]), 'Only draft orders are edited here. Use "Request change" on confirmed orders.', 'error');
        }
        return $this->form($o, $o, $this->orders->items((int) $o['id']), 'edit');
    }

    public function update(Request $request, string $id): Response
    {
        $o = $this->find($id);
        $this->orders->updateDraft($o, $this->input($request) + ['version' => $request->input('version')], $this->user());
        return $this->redirectRoute('sales.orders.show', ['id' => $o['id']])->with('success', 'Draft updated and recalculated.');
    }

    public function changeForm(Request $request, string $id): Response
    {
        $o = $this->find($id);
        return $this->form($o, $o, $this->orders->items((int) $o['id']), 'change');
    }

    public function change(Request $request, string $id): Response
    {
        $o = $this->find($id);
        $r = $this->orders->requestChange($o, $this->input($request) + ['change_reason' => $request->string('change_reason')], $this->user());
        return $this->redirectRoute('sales.orders.show', ['id' => $o['id']])->with('success', $r === 'pending' ? 'Change sent for approval. The order stays as it is until it is approved.'
            : 'Change applied and stock re-reserved.');
    }

    public function show(Request $request, string $id): Response
    {
        $o = $this->find($id);
        $tab = $request->string('tab', 'overview');
        $tab = $tab === 'fulfillment' ? 'picking' : $tab;
        $tab = isset(self::TABS[$tab]) && (!isset(self::TAB_PERMISSIONS[$tab]) || $tab === 'history' || can(self::TAB_PERMISSIONS[$tab])) ? $tab : 'overview';
        $me = $this->user();
        $data = ['title' => $o['order_number'], 'breadcrumbs' => self::CRUMB + ['Orders' => route('sales.orders.index'), $o['order_number'] => null], 'o' => $o, 'tab' => $tab,
            'items' => $this->orders->items((int) $o['id']), 'calc' => (array) json_decode((string) $o['calculation'], true), 'warehouses' => $this->options()['warehouses'],
            'approval' => $o['approval_request_id'] !== null ? App::db()->first('SELECT id, status FROM approval_requests WHERE id = ?', [$o['approval_request_id']]) : null,
            'pendingRequest' => App::db()->first("SELECT id, subject_type FROM approval_requests WHERE subject_type IN ('sales_order', 'sales_order_change', 'sales_order_cancel') AND subject_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 1", [$o['id']])];
        if ($tab === 'pricing') {
            $data['taxes'] = $this->orders->itemTaxes((int) $o['id']);
        }
        if ($tab === 'inventory') {
            $data['allocations'] = $this->orders->allocations((int) $o['id']);
            $data['stock'] = $this->orders->stock($o);
        }
        $data['uninvoiced'] = (bool) App::db()->scalar("SELECT 1 FROM sales_order_items oi WHERE oi.order_id = ? AND oi.quantity > (SELECT COALESCE(SUM(ii.quantity), 0) FROM sales_invoice_items ii
            JOIN sales_invoices v ON v.id = ii.invoice_id WHERE ii.order_item_id = oi.id AND v.status IN ('draft', 'pending_approval', 'approved', 'posted')) LIMIT 1", [$o['id']]);
        if ($tab === 'overview') {
            $data['quantities'] = (new FulfillmentService(App::db()))->quantities((int) $o['id']);
        }
        if ($tab === 'returns') {
            $rs = new \App\Services\Sales\Returns\SalesReturnService(App::db());
            $data['returns'] = $rs->returnsOfOrder((int) $o['id'], $me);
            $data['returnLines'] = $rs->eligibleLines($o);
        }
        if ($tab === 'refunds') {
            $data['refunds'] = (new \App\Services\Sales\Refunds\SalesRefundService(App::db()))->forOrder((int) $o['id'], $me);
        }
        if ($tab === 'invoices') {
            $inv = new InvoiceService(App::db());
            $data['invoices'] = $inv->forOrder((int) $o['id'], $me);
            $data['invoiceable'] = $inv->invoiceable((int) $o['id']);
            $data['ineligible'] = $inv->ineligibility($o);
        }
        if (in_array($tab, ['picking', 'packing'], true)) {
            $fs = new FulfillmentService(App::db());
            $data['quantities'] = $fs->quantities((int) $o['id']);
            $data['tasks'] = $fs->tasks($me, ['order' => (int) $o['id']]);
            $data['packages'] = $fs->packages($me, ['order' => (int) $o['id']]);
            $whs = [];
            [$w, $p] = FulfillmentService::scopeSql($me, 'w.id');
            foreach (App::db()->select("SELECT DISTINCT w.id, w.code, w.name FROM sales_order_warehouse_allocations a JOIN warehouses w ON w.id = a.warehouse_id WHERE a.order_id = ? AND {$w} ORDER BY w.code", array_merge([$o['id']], $p)) as $wh) {
                $wh['pickable'] = $fs->pickable($o, (int) $wh['id']);
                $wh['packable'] = $fs->packable((int) $o['id'], (int) $wh['id']);
                $whs[] = $wh;
            }
            $data['fwarehouses'] = $whs;
            $data['pickers'] = can('sales_fulfillment.assign_picking') && $whs !== [] ? $fs->pickers((int) $whs[0]['id']) : [];
        }
        if (in_array($tab, ['dispatch', 'tracking'], true)) {
            $ds = new DispatchService(App::db());
            $data['dispatches'] = $ds->list($me, ['order' => (int) $o['id']]);
            $data['dispatchable'] = $ds->dispatchablePackages((int) $o['id']);
            if ($tab === 'tracking') {
                $data['events'] = [];
                foreach ($data['dispatches'] as $d) {
                    $sid = App::db()->scalar('SELECT id FROM sales_shipments WHERE dispatch_id = ?', [$d['id']]);
                    $data['events'][(int) $d['id']] = $sid !== null ? $ds->tracking((int) $sid) : [];
                }
            }
        }
        if ($tab === 'customer') {
            $data['customer'] = $o['customer_id'] !== null ? (new CustomerService(App::db()))->find((int) $o['customer_id']) : null;
        }
        if ($tab === 'documents') {
            $data['documents'] = (new SalesDocumentService(App::db()))->list((int) $o['id']);
        }
        if ($tab === 'notes') {
            $data['notes'] = $this->orders->notes((int) $o['id']);
        }
        if ($tab === 'history') {
            if (!can(self::M . '.view_history')) {
                throw new AuthorizationException('You do not have permission to view the order history.');
            }
            $data['statusHistory'] = $this->orders->statusHistory((int) $o['id']);
            $data['activity'] = $this->orders->activity((int) $o['id']);
            $data['imports'] = App::db()->select('SELECT h.*, u.name AS user_name FROM sales_order_imports h LEFT JOIN users u ON u.id = h.user_id WHERE h.sales_order_id = ? ORDER BY h.id', [$o['id']]);
        }
        unset($me);
        return $this->view('sales/orders/show', $data);
    }

    public function confirm(Request $request, string $id): Response
    {
        $o = $this->find($id);
        $after = $this->orders->confirm($o, $this->user());
        return $this->back(route('sales.orders.show', ['id' => $o['id']]), $after['status'] === 'confirmed' ? 'Order confirmed and stock reserved.' : 'Order sent for approval. It is confirmed (and stock reserved) once approved.');
    }

    public function status(Request $request, string $id): Response
    {
        $o = $this->find($id);
        $this->orders->advance($o, $request->string('to'), $this->user());
        return $this->back(route('sales.orders.show', ['id' => $o['id']]), 'Status updated.');
    }

    public function hold(Request $request, string $id): Response
    {
        $o = $this->find($id);
        $this->orders->hold($o, $request->string('reason'), $this->user());
        return $this->back(route('sales.orders.show', ['id' => $o['id']]), 'Order put on hold. Its stock stays reserved.');
    }

    public function releaseHold(Request $request, string $id): Response
    {
        $o = $this->find($id);
        $this->orders->releaseHold($o, $request->string('note'), $this->user());
        return $this->back(route('sales.orders.show', ['id' => $o['id']]), 'Hold released.');
    }

    public function cancel(Request $request, string $id): Response
    {
        $o = $this->find($id);
        $r = $this->orders->cancel($o, $request->string('reason'), $this->user());
        return $this->back(route('sales.orders.show', ['id' => $o['id']]), $r === 'pending' ? 'Cancellation sent for approval. The order and its reservations stay until it is approved.'
            : 'Order cancelled. Reservations were released; no refund was created and nothing was deleted.');
    }

    public function reopen(Request $request, string $id): Response
    {
        $o = $this->find($id);
        $this->orders->reopen($o, $this->user());
        return $this->back(route('sales.orders.show', ['id' => $o['id']]), 'The order is a draft again — correct it and confirm.');
    }

    public function payment(Request $request, string $id): Response
    {
        $o = $this->find($id);
        $this->orders->setPaymentStatus($o, $request->string('payment_status'), $request->string('note'), $this->user());
        return $this->back(route('sales.orders.show', ['id' => $o['id']]), 'Payment status updated.');
    }

    public function allocate(Request $request, string $id, string $item): Response
    {
        $o = $this->find($id);
        $split = [];
        foreach ((array) $request->input('split', []) as $wh => $q) {
            $split[(int) $wh] = (string) $q;
        }
        $this->orders->setAllocations($o, $this->intParam($item), $split, $this->user());
        return $this->back(route('sales.orders.show', ['id' => $o['id'], 'tab' => 'inventory']), 'Warehouse allocation saved.');
    }

    public function reserve(Request $request, string $id): Response
    {
        $o = $this->find($id);
        $n = $this->orders->reserve($o, $this->user());
        return $this->back(route('sales.orders.show', ['id' => $o['id'], 'tab' => 'inventory']), $n > 0 ? "{$n} allocation(s) reserved." : 'Everything was already reserved.');
    }

    public function release(Request $request, string $id): Response
    {
        $o = $this->find($id);
        $n = $this->orders->releaseReservations($o, $request->string('reason'), $this->user());
        return $this->back(route('sales.orders.show', ['id' => $o['id'], 'tab' => 'inventory']), "{$n} reservation(s) released — the stock is free again.");
    }

    public function note(Request $request, string $id): Response
    {
        $o = $this->find($id);
        $this->orders->addNote($o, $request->string('note_type', 'comment'), $request->string('body'), $this->user());
        return $this->back(route('sales.orders.show', ['id' => $o['id'], 'tab' => 'notes']), 'Note added.');
    }

    public function upload(Request $request, string $id): Response
    {
        $o = $this->find($id);
        $file = $request->file('file') ?? throw ValidationException::withMessage('file', 'Choose a file to upload.');
        (new SalesDocumentService(App::db()))->upload($o, $file, $request->all(), $this->user());
        return $this->back(route('sales.orders.show', ['id' => $o['id'], 'tab' => 'documents']), 'Document uploaded.');
    }

    public function document(Request $request, string $doc): Response
    {
        $svc = new SalesDocumentService(App::db());
        $d = $svc->find($this->intParam($doc)) ?? throw new HttpException(404, 'Document not found.');
        $this->find((string) $d['order_id']);
        return $svc->response($d, $request->string('inline') === '1', $this->user());
    }

    public function archiveDocument(Request $request, string $doc): Response
    {
        $svc = new SalesDocumentService(App::db());
        $d = $svc->find($this->intParam($doc)) ?? throw new HttpException(404, 'Document not found.');
        $this->find((string) $d['order_id']);
        $svc->archive($d, $request->string('reason'), $this->user());
        return $this->back(route('sales.orders.show', ['id' => $d['order_id'], 'tab' => 'documents']), 'Document archived.');
    }

    // ---------------------------------------------------------------- internals

    /** @return array<string, mixed> */
    private function find(string $id): array
    {
        return $this->orders->findFor($this->intParam($id), $this->user());
    }

    /** Only header fields and lines are read; any posted total is ignored. @return array<string, mixed> */
    private function input(Request $request): array
    {
        $keys = ['order_source', 'platform_id', 'seller_account_id', 'external_order_id', 'customer_id', 'billing_address_id', 'shipping_address_id', 'gst_registration_id', 'business_activity_id',
            'warehouse_id', 'order_date', 'requested_delivery_date', 'currency', 'order_discount_type', 'order_discount_value', 'shipping_charges', 'other_charges', 'other_charges_label',
            'internal_notes', 'customer_notes'];
        $in = [];
        foreach ($keys as $k) {
            $in[$k] = $request->input($k);
        }
        $lines = [];
        foreach ((array) $request->input('items', []) as $raw) {
            if (is_array($raw)) {
                $lines[] = array_intersect_key($raw, array_flip(['item', 'quantity', 'unit_price', 'discount_type', 'discount_value', 'tax_rate_override', 'tax_override_reason', 'price_inclusion',
                    'warehouse_id', 'description']));
            }
        }
        $in['items'] = $lines;
        return $in;
    }

    /** @param array<string, mixed>|null $order @param array<string, mixed> $o @param list<array<string, mixed>> $items */
    private function form(?array $order, array $o, array $items, string $mode): Response
    {
        $lines = old('items', null);
        if (!is_array($lines)) {
            $lines = array_map(static fn (array $i): array => ['item' => $i['product_id'] . ':' . ($i['variant_id'] ?? '0'), 'quantity' => Qty::toInput(Qty::fromDb($i['quantity'])),
                'unit_price' => Money::toDb(Money::fromDb($i['unit_price'])), 'discount_type' => $i['discount_type'],
                'discount_value' => $i['discount_type'] === 'percent' ? Percent::format(Percent::fromDb($i['discount_percent'])) : ($i['discount_type'] === 'amount' ? Money::toDb(Money::fromDb($i['discount_amount'])) : ''),
                'tax_rate_override' => $i['tax_source'] === 'override' ? Percent::format(Percent::fromDb($i['tax_rate'])) : '', 'tax_override_reason' => $i['tax_override_reason'] ?? '',
                'warehouse_id' => $i['warehouse_id'], 'description' => $i['description']], $items);
        }
        $customerId = (int) (old('customer_id', $o['customer_id'] ?? 0) ?: 0);
        $titles = ['create' => 'New sales order', 'edit' => 'Edit draft ' . ($order['order_number'] ?? ''), 'change' => 'Request change to ' . ($order['order_number'] ?? '')];
        return $this->view('sales/orders/form', ['title' => $titles[$mode], 'breadcrumbs' => self::CRUMB + ['Orders' => route('sales.orders.index'), $titles[$mode] => null],
            'order' => $order, 'o' => $o, 'mode' => $mode, 'lines' => array_values(array_filter((array) $lines, 'is_array')), 'itemOptions' => $this->itemOptions(), 'opt' => $this->options(),
            'customers' => $this->customerOptions(), 'addresses' => $customerId > 0 ? (new CustomerService(App::db()))->addresses($customerId) : [],
            'maxDiscount' => (string) App::settings()->get('sales_max_discount_percent', '10')]);
    }
}
