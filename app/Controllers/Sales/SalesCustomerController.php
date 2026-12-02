<?php

declare(strict_types=1);

namespace App\Controllers\Sales;

use App\Core\App;
use App\Core\Paginator;
use App\Core\Request;
use App\Core\Response;
use App\Exceptions\HttpException;
use App\Services\Sales\CustomerService;
use App\Support\SalesView;

/**
 * Sales customers: list, add / edit, addresses, merge (explicit confirmation). Names need
 * sales_orders.view_customer_details; contact data follows the sensitive-field rules (masked otherwise).
 */
final class SalesCustomerController extends SalesBaseController
{
    private CustomerService $svc;

    public function __construct()
    {
        $this->svc = new CustomerService(App::db());
    }

    public function index(Request $request): Response
    {
        $f = ['q' => mb_substr($request->string('q'), 0, 100), 'type' => $request->string('type'), 'status' => $request->string('status')];
        $f['type'] = isset(CustomerService::TYPES[$f['type']]) ? $f['type'] : '';
        $f['status'] = isset(CustomerService::STATUSES[$f['status']]) ? $f['status'] : '';
        $f['sensitive'] = SalesView::canSeeSensitive($this->user(), 'customer_phone');
        $page = $this->page($request);
        $per = $this->perPage() * 2;
        $r = $this->svc->list($f, $page, $per);
        return $this->view('sales/customers/index', ['title' => 'Customers', 'breadcrumbs' => self::CRUMB + ['Customers' => null], 'f' => $f,
            'rows' => new Paginator($r['rows'], $r['total'], $page, $per)]);
    }

    public function create(Request $request): Response
    {
        return $this->view('sales/customers/form', ['title' => 'New customer', 'breadcrumbs' => self::CRUMB + ['Customers' => route('sales.customers.index'), 'New' => null],
            'c' => null, 'states' => $this->states(), 'duplicates' => []]);
    }

    public function store(Request $request): Response
    {
        $id = $this->svc->create($request->all(), $this->user());
        return $this->redirectRoute('sales.customers.show', ['id' => $id])->with('success', 'Customer added.');
    }

    public function show(Request $request, string $id): Response
    {
        $c = $this->find($id);
        $orders = App::db()->select('SELECT id, order_number, order_date, status, grand_total, currency FROM sales_orders WHERE customer_id = ? ORDER BY id DESC LIMIT 20', [$c['id']]);
        $allowed = array_column((new \App\Services\Sales\SalesOrderService(App::db()))->list($this->user(), ['customer' => (int) $c['id']], 1, 100)['rows'], 'id');
        return $this->view('sales/customers/show', ['title' => $c['customer_code'], 'breadcrumbs' => self::CRUMB + ['Customers' => route('sales.customers.index'), $c['customer_code'] => null],
            'c' => $c, 'addresses' => $this->svc->addresses((int) $c['id'], true), 'orders' => array_values(array_filter($orders, static fn ($o) => in_array($o['id'], $allowed, false))),
            'states' => $this->states(), 'duplicates' => $c['status'] !== 'merged' ? $this->svc->duplicates($c, (int) $c['id']) : [],
            'mergeTargets' => can(self::M . '.manage_customers') ? array_filter($this->svc->options(), static fn ($k) => $k !== (int) $c['id'], ARRAY_FILTER_USE_KEY) : []]);
    }

    public function edit(Request $request, string $id): Response
    {
        $c = $this->find($id);
        return $this->view('sales/customers/form', ['title' => 'Edit ' . $c['customer_code'], 'breadcrumbs' => self::CRUMB + ['Customers' => route('sales.customers.index'), $c['customer_code'] => route('sales.customers.show', ['id' => $c['id']]), 'Edit' => null],
            'c' => $c, 'states' => $this->states(), 'duplicates' => []]);
    }

    public function update(Request $request, string $id): Response
    {
        $c = $this->find($id);
        $this->svc->update($c, $request->all(), $this->user());
        return $this->redirectRoute('sales.customers.show', ['id' => $c['id']])->with('success', 'Customer updated.');
    }

    public function address(Request $request, string $id): Response
    {
        $c = $this->find($id);
        $aid = (int) $request->input('address_id', 0);
        if ($aid > 0) {
            $a = App::db()->first('SELECT * FROM sales_customer_addresses WHERE id = ? AND customer_id = ?', [$aid, $c['id']]) ?? throw new HttpException(404, 'Address not found.');
            $this->svc->updateAddress($a, $request->all(), $this->user());
        } else {
            $this->svc->addAddress((int) $c['id'], $request->all(), $this->user());
        }
        return $this->back(route('sales.customers.show', ['id' => $c['id']]), 'Address saved. Existing orders keep the address they were placed with.');
    }

    public function merge(Request $request, string $id): Response
    {
        $source = $this->find($id);
        $target = $this->svc->find((int) $request->input('target_id', 0)) ?? throw new HttpException(404, 'Customer not found.');
        $this->svc->merge($source, $target, $request->input('confirm') === '1', $this->user());
        return $this->redirectRoute('sales.customers.show', ['id' => $target['id']])->with('success', "{$source['customer_code']} was merged into {$target['customer_code']}.");
    }

    /** JSON list of a customer's addresses for the order form (labels only as the user may see them). */
    public function addresses(Request $request, string $id): Response
    {
        $c = $this->find($id);
        $out = [];
        foreach ($this->svc->addresses((int) $c['id']) as $a) {
            $out[] = ['id' => (int) $a['id'], 'type' => $a['address_type'], 'label' => SalesView::address($this->user(), (string) json_encode($a))];
        }
        return new Response((string) json_encode($out), 200, ['Content-Type' => 'application/json', 'Cache-Control' => 'private, no-store']);
    }

    /** @return array<string, mixed> */
    private function find(string $id): array
    {
        return $this->svc->find($this->intParam($id)) ?? throw new HttpException(404, 'Customer not found.');
    }

    /** @return list<array<string, mixed>> */
    private function states(): array
    {
        return App::db()->select('SELECT id, code, name FROM gst_states ORDER BY name');
    }
}
