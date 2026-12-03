<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Exceptions\DomainRuleException;
use App\Exceptions\HttpException;
use App\Exceptions\ValidationException;
use App\Services\Admin\WorkflowService;
use App\Services\Gst\GstinValidator;
use App\Services\Inventory\EntryService;
use App\Services\Inventory\InventoryLedger;
use App\Services\Inventory\ProductInventoryService;
use App\Services\Inventory\WarehouseService;
use App\Services\Product\PricingService;
use App\Services\Product\ProductService;
use App\Services\Product\TaxConfigService;
use App\Services\Sales\CustomerService;
use App\Services\Sales\DispatchService;
use App\Services\Sales\FulfillmentService;
use App\Services\Sales\InvoiceSeriesService;
use App\Services\Sales\InvoiceService;
use App\Services\Sales\SalesOrderService;
use App\Support\AmountInWords;
use App\Support\BusinessDate;
use App\Support\Money;
use App\Support\Qty;
use Tests\TestCase;

/** Phase 9B: invoices, numbering, tax, PDF, picking, packing, dispatch with stock deduction, tracking, delivery and warehouse scope. */
final class InvoicingFulfillmentTest extends TestCase
{
    private array $root;
    private array $boss;
    private int $wh;
    private int $wh2;
    private int $gst;
    private int $gst2;
    private int $series;
    private int $customer;
    private SalesOrderService $orders;
    private InvoiceService $invoices;
    private FulfillmentService $ful;
    private DispatchService $dsp;

    public function setUp(): void
    {
        $this->freshDatabase();
        $this->root = $this->makeUser('root@example.com', ['super-admin'], name: 'Root');
        $this->boss = $this->makeUser('boss@example.com', ['super-admin'], name: 'Boss');
        $ws = new WarehouseService(App::db());
        $type = (int) App::db()->scalar("SELECT id FROM warehouse_types WHERE code = 'main'");
        $this->wh = $ws->create(['name' => 'Main Warehouse', 'warehouse_type_id' => $type, 'city' => 'Ahmedabad', 'state_id' => $this->state('24')], $this->root);
        $this->wh2 = $ws->create(['name' => 'Surat Store', 'warehouse_type_id' => $type, 'city' => 'Surat', 'state_id' => $this->state('24')], $this->root);
        $this->gst = $this->gstReg('24AAACM1234M1Z', '24');
        $this->gst2 = $this->gstReg('27AAACM1234M1Z', '27');
        $ss = new InvoiceSeriesService(App::db());
        $this->series = $ss->create(['gst_registration_id' => $this->gst, 'name' => 'Gujarat invoices', 'prefix' => 'INV/{FY}/', 'number_padding' => 4, 'is_default' => 1], $this->root);
        $this->customer = (new CustomerService(App::db()))->create(['name' => 'Asha Patel', 'customer_type' => 'individual', 'mobile' => '9825012345', 'confirm_not_duplicate' => '1',
            'shipping' => ['line1' => '12 MG Road', 'city' => 'Ahmedabad', 'state_id' => $this->state('24'), 'pin_code' => '380009']], $this->root);
        $this->orders = new SalesOrderService(App::db());
        $this->invoices = new InvoiceService(App::db());
        $this->ful = new FulfillmentService(App::db());
        $this->dsp = new DispatchService(App::db());
    }

    // ---------------------------------------------------------------- helpers

    private function state(string $code): int
    {
        return (int) App::db()->scalar('SELECT id FROM gst_states WHERE code = ?', [$code]);
    }

    private function gstReg(string $first14, string $state): int
    {
        return (new \App\Services\Gst\GstRegistrationService(App::db()))->create(['gstin' => $first14 . GstinValidator::checksum($first14), 'legal_name' => 'Mehta Traders',
            'registration_type_id' => (int) App::db()->scalar("SELECT id FROM gst_registration_types WHERE code = 'regular'"), 'status' => 'active', 'addr_line1' => '1 Ring Road',
            'addr_city' => 'Ahmedabad', 'addr_state_id' => $this->state($state), 'addr_pin_code' => '380001'], $this->root)[0];
    }

    private function product(string $name, string $price = '1000', ?string $rate = 'GST18', array $settings = []): array
    {
        $type = (int) App::db()->scalar("SELECT id FROM product_types WHERE code = 'physical'");
        [$id] = (new ProductService(App::db()))->create(['name' => $name, 'product_type_id' => $type, 'unit' => 'pcs', 'sku' => strtoupper(substr(preg_replace('/\W/', '', $name), 0, 6)) . '-1'], $this->root, true);
        $p = (new ProductService(App::db()))->find($id);
        (new PricingService(App::db()))->add($p, ['price_type' => 'standard_selling', 'amount' => $price, 'effective_from' => '2020-01-01'], $this->root);
        if ($rate !== null) {
            (new TaxConfigService(App::db()))->add($p, ['tax_category_id' => (int) App::db()->scalar("SELECT id FROM product_tax_categories WHERE code = 'goods'"),
                'gst_rate_id' => (int) App::db()->scalar('SELECT id FROM gst_tax_rates WHERE code = ?', [$rate]), 'hsn_code' => '9503', 'effective_from' => '2020-01-01'], $this->root);
        }
        if ($settings !== []) {
            (new ProductInventoryService(App::db()))->save($id, $settings, $this->root);
        }
        return (new ProductService(App::db()))->find($id);
    }

    /** @param list<array<string, mixed>> $lines */
    private function stock(int $wh, array $lines): void
    {
        $svc = new EntryService(App::db());
        $id = $svc->save('inward', ['entry_type' => 'other_receipt', 'warehouse_id' => $wh, 'entry_date' => BusinessDate::today(), 'reason' => 'Stock', 'lines' => $lines], null, $this->root);
        $svc->submit($svc->find($id), $this->root);
    }

    /** A confirmed order (stock reserved). */
    private function order(array $items, array $extra = []): array
    {
        $id = $this->orders->create($extra + ['customer_id' => $this->customer, 'gst_registration_id' => $this->gst, 'warehouse_id' => $this->wh, 'shipping_charges' => '50', 'items' => $items], $this->root);
        return $this->orders->confirm($this->orders->find($id), $this->root);
    }

    private function workflow(string $key, string $min = '0'): void
    {
        $wf = (int) App::db()->scalar('SELECT id FROM approval_workflows WHERE workflow_key = ?', [$key]);
        (new WorkflowService(App::db()))->saveSteps($wf, [['name' => 'Review', 'approver_type' => 'permission', 'min_amount' => $min]], $this->root);
        (new WorkflowService(App::db()))->update($wf, true, null, $this->root);
    }

    private function pending(string $subject, int $id): int
    {
        return (int) App::db()->scalar("SELECT id FROM approval_requests WHERE subject_type = ? AND subject_id = ? AND status = 'pending' ORDER BY id DESC", [$subject, $id]);
    }

    /** Invoice → approve (inactive workflow) → post. */
    private function postInvoice(array $order, array $data = []): array
    {
        $id = $this->invoices->create($order, $data, $this->root);
        $this->invoices->submit($this->invoices->find($id), $this->root);
        return $this->invoices->post($this->invoices->find($id), $this->root);
    }

    private function onHand(int $wh, int $product): string
    {
        $item = App::db()->first('SELECT id FROM inventory_stock_items WHERE item_key = ?', [$wh . ':' . $product . ':0']);
        return $item === null ? '0' : Qty::format((new InventoryLedger(App::db()))->stateQty((int) $item['id'], 'sellable'));
    }

    private function reserved(int $product): string
    {
        return Qty::format((new \App\Services\Inventory\StockQueryService(App::db()))->availableFor($product, null, [$this->wh])['reserved']);
    }

    private function m(mixed $v): string
    {
        return Money::toDb(Money::fromDb($v));
    }

    /** Pick everything on a new list, verify, pack in one package and return the package. */
    private function pickAndPack(array $order, array $pickOverrides = []): array
    {
        $tid = $this->ful->createPicking($order, $this->wh, null, $this->root);
        $lines = [];
        foreach ($this->ful->taskItems($tid) as $it) {
            $lines[$it['id']] = ($pickOverrides[(int) $it['order_item_id']] ?? []) + ['picked_quantity' => Qty::toInput(Qty::fromDb($it['required_quantity']))];
        }
        $this->ful->recordPick($this->ful->task($tid), $lines, $this->root);
        $this->ful->verify($this->ful->task($tid), $this->root);
        $items = [];
        foreach ($this->ful->packable((int) $order['id'], $this->wh) as $r) {
            $items[$r['id']] = ['quantity' => Qty::toInput($r['left'])];
        }
        $pid = $this->ful->savePackage($order, null, ['warehouse_id' => $this->wh, 'package_type' => 'box', 'weight_kg' => '1.250', 'items' => $items], $this->root);
        $this->ful->confirmPackage($this->ful->package($pid), $this->root);
        return $this->ful->package($pid);
    }

    // ---------------------------------------------------------------- invoices

    public function testInvoiceFromEligibleOrderUsesSnapshotsTaxAndReconciles(): void
    {
        $p = $this->product('Gift Hamper', '1000');
        $this->stock($this->wh, [['product_id' => $p['id'], 'quantity' => '10', 'unit_cost' => '400']]);
        $draftId = $this->orders->create(['customer_id' => $this->customer, 'gst_registration_id' => $this->gst, 'warehouse_id' => $this->wh, 'items' => [['product_id' => $p['id'], 'quantity' => '2']]], $this->root);
        $this->assertThrows(DomainRuleException::class, fn () => $this->invoices->create($this->orders->find($draftId), [], $this->root), 'confirmed');
        $o = $this->order([['product_id' => $p['id'], 'quantity' => '3', 'discount_type' => 'percent', 'discount_value' => '10']], ['order_discount_type' => 'amount', 'order_discount_value' => '100']);
        $inv = $this->invoices->find($this->invoices->create($o, [], $this->root));
        $this->assertSame(['draft', null, 'verified', 'intra_state', '2026-27'], [$inv['status'], $inv['invoice_number'], $inv['tax_status'], $inv['supply_type'], InvoiceSeriesService::financialYear('2027-01-15')]);
        $this->assertSame($this->m($o['grand_total']), $this->m($inv['grand_total']), 'a full invoice equals the order total');
        $items = $this->invoices->items((int) $inv['id']);
        $this->assertSame(['Gift Hamper', '9503', '3000.00', '400.00'], [$items[0]['product_name'], (string) $items[0]['hsn_code'], $this->m($items[0]['gross_value']), $this->m($items[0]['discount_amount'])]);
        $this->assertSame(['cgst', 'sgst'], array_column($this->invoices->itemTaxes((int) $inv['id'])[(int) $items[0]['id']], 'tax_type'));
        $sum = 0;
        foreach ($items as $i) {
            $sum += Money::fromDb($i['line_total']);
        }
        $this->assertSame(Money::fromDb($inv['grand_total']), $sum + Money::fromDb($inv['shipping_charges']) + Money::fromDb($inv['round_off']), 'header reconciles with lines');
        $sup = json_decode($inv['supplier_snapshot'], true);
        $this->assertSame(['Mehta Traders', '24AAACM1234M1Z' . GstinValidator::checksum('24AAACM1234M1Z')], [$sup['legal_name'], $sup['gstin']]);
        // snapshot survives a product rename
        (new ProductService(App::db()))->update((new ProductService(App::db()))->find((int) $p['id']), ['name' => 'Renamed', 'product_type_id' => $p['product_type_id'], 'unit' => 'pcs'], $this->root, 'Rename');
        $this->assertSame('Gift Hamper', $this->invoices->items((int) $inv['id'])[0]['product_name']);
        $this->assertSame('Rupees Two Thousand Six Hundred Ninety-Six Only', AmountInWords::inr(269600));
    }

    public function testNumberingPerGstinAndFinancialYearIsSequentialAndNeverReused(): void
    {
        $p = $this->product('Mug', '200');
        $this->stock($this->wh, [['product_id' => $p['id'], 'quantity' => '50', 'unit_cost' => '50']]);
        $a = $this->postInvoice($this->order([['product_id' => $p['id'], 'quantity' => '1']]));
        $b = $this->postInvoice($this->order([['product_id' => $p['id'], 'quantity' => '1']]));
        $fy = InvoiceSeriesService::financialYear(BusinessDate::today());
        $this->assertSame(["INV/{$fy}/0001", "INV/{$fy}/0002"], [$a['invoice_number'], $b['invoice_number']]);
        $this->assertThrows(DomainRuleException::class, fn () => $this->invoices->post($this->invoices->find((int) $a['id']), $this->root), 'already posted');
        // cancelled numbers are never reused
        $this->invoices->cancel($this->invoices->find((int) $b['id']), 'Wrong customer', $this->root);
        $c = $this->postInvoice($this->order([['product_id' => $p['id'], 'quantity' => '1']]));
        $this->assertSame("INV/{$fy}/0003", $c['invoice_number']);
        $this->assertSame('cancelled', $this->invoices->find((int) $b['id'])['status']);
        // another GSTIN has its own sequence
        $ss = new InvoiceSeriesService(App::db());
        $mh = $ss->create(['gst_registration_id' => $this->gst2, 'name' => 'Maharashtra', 'prefix' => 'MH/{FY2}/', 'number_padding' => 3, 'start_number' => 5], $this->root);
        $this->assertSame('MH/' . substr($fy, 2, 2) . substr($fy, 5, 2) . '/005', $ss->preview($ss->find($mh), BusinessDate::today()));
        // numbers are drawn only inside the posting transaction; a duplicate number is refused
        $this->assertThrows(\LogicException::class, fn () => $ss->next($ss->find($this->series), BusinessDate::today()));
        App::db()->execute('UPDATE sales_invoice_series_counters SET last_number = 1 WHERE series_id = ?', [$this->series]);
        $d = $this->invoices->create($this->order([['product_id' => $p['id'], 'quantity' => '1']]), [], $this->root);
        $this->invoices->submit($this->invoices->find($d), $this->root);
        $this->assertThrows(DomainRuleException::class, fn () => $this->invoices->post($this->invoices->find($d), $this->root), 'already exists');
        $this->assertSame('approved', $this->invoices->find($d)['status'], 'nothing half-posted');
        // GST rule: at most 16 characters
        $this->assertThrows(ValidationException::class, fn () => $ss->create(['gst_registration_id' => $this->gst, 'name' => 'Long', 'prefix' => 'INVOICE/{FY}/', 'number_padding' => 5], $this->root), '16 characters');
        // changing the numbering of a used series needs a reason and the numbering approval
        $this->workflow('sales_invoice_numbering');
        $s = $ss->find($this->series);
        $this->assertThrows(ValidationException::class, fn () => $ss->update($s, ['name' => $s['name'], 'prefix' => 'GJ/{FY}/', 'number_padding' => 4], $this->root), 'why');
        $this->assertSame('pending', $ss->update($s, ['name' => $s['name'], 'prefix' => 'GJ/{FY}/', 'number_padding' => 4, 'change_reason' => 'New branding'], $this->root));
        $this->assertSame('INV/{FY}/', $ss->find($this->series)['prefix']);
        App::approvals()->approve($this->pending(InvoiceSeriesService::SUBJECT, $this->series), $this->boss, 'OK');
        $this->assertSame('GJ/{FY}/', $ss->find($this->series)['prefix']);
        $this->assertTrue(count($ss->history($this->series)) >= 3);
    }

    public function testDuplicateAndPartialInvoicingRules(): void
    {
        $p = $this->product('Lamp', '500');
        $q = $this->product('Shade', '100');
        $this->stock($this->wh, [['product_id' => $p['id'], 'quantity' => '20', 'unit_cost' => '200'], ['product_id' => $q['id'], 'quantity' => '20', 'unit_cost' => '20']]);
        $o = $this->order([['product_id' => $p['id'], 'quantity' => '4'], ['product_id' => $q['id'], 'quantity' => '2']]);
        $items = $this->orders->items((int) $o['id']);
        // partial invoicing is off by default
        $this->assertThrows(ValidationException::class, fn () => $this->invoices->create($o, ['items' => [$items[0]['id'] => ['quantity' => '2']]], $this->root), 'Partial invoicing is turned off');
        $full = $this->invoices->create($o, [], $this->root);
        $this->assertThrows(ValidationException::class, fn () => $this->invoices->create($o, [], $this->root), 'Nothing is left');
        $this->invoices->cancel($this->invoices->find($full), 'Re-issue in parts', $this->root);
        App::settings()->update(['sales_invoice_allow_partial' => '1'], (int) $this->root['id'], ['sales_invoicing']);
        $one = $this->invoices->find($this->invoices->create($o, ['items' => [$items[0]['id'] => ['quantity' => '3'], $items[1]['id'] => ['quantity' => '0']]], $this->root));
        $this->assertSame('50.00', $this->m($one['shipping_charges']), 'charges go on the first invoice');
        $this->assertThrows(ValidationException::class, fn () => $this->invoices->create($o, ['items' => [$items[0]['id'] => ['quantity' => '2']]], $this->root), 'only 1 is left');
        $two = $this->invoices->find($this->invoices->create($o, [], $this->root));
        $this->assertSame('0.00', $this->m($two['shipping_charges']));
        $this->assertSame(Money::fromDb($o['grand_total']), Money::fromDb($one['grand_total']) + Money::fromDb($two['grand_total']) - Money::fromDb($one['round_off']) - Money::fromDb($two['round_off']) + Money::fromDb($o['round_off']),
            'partial invoices add up to the order');
        $left = $this->invoices->invoiceable((int) $o['id']);
        $this->assertSame([0, 0], array_values(array_map(static fn ($a) => $a['remaining'], $left)));
    }

    public function testMissingTaxBlocksPostingAndOverridesNeedApproval(): void
    {
        $p = $this->product('Scented Candle', '300', 'GST18');
        $this->stock($this->wh, [['product_id' => $p['id'], 'quantity' => '5', 'unit_cost' => '100']]);
        $o = $this->order([['product_id' => $p['id'], 'quantity' => '2']]);
        // the tax configuration ends before the invoice date → review
        App::db()->execute('UPDATE product_tax_configs SET effective_until = ? WHERE product_id = ?', [BusinessDate::addDays(BusinessDate::today(), -1), $p['id']]);
        $inv = $this->invoices->find($this->invoices->create($o, [], $this->root));
        $this->assertSame('review_required', $inv['tax_status']);
        $this->assertThrows(DomainRuleException::class, fn () => $this->invoices->submit($inv, $this->root), 'tax');
        $item = $this->orders->items((int) $o['id'])[0];
        $this->assertThrows(ValidationException::class, fn () => $this->invoices->updateDraft($inv, ['items' => [$item['id'] => ['quantity' => '2', 'tax_rate_override' => '12']]], $this->root), 'reason');
        $this->invoices->updateDraft($inv, ['items' => [$item['id'] => ['quantity' => '2', 'tax_rate_override' => '12', 'tax_override_reason' => 'Rate confirmed by the CA']]], $this->root);
        $inv = $this->invoices->find((int) $inv['id']);
        $this->assertSame(['overridden', '72.00'], [$inv['tax_status'], $this->m($inv['tax_total'])]);
        $this->workflow('sales_invoice_tax_override');
        $after = $this->invoices->submit($inv, $this->root);
        $this->assertSame(['pending_approval', 'tax_override'], [$after['status'], $after['approval_stage']]);
        $this->assertThrows(\Throwable::class, fn () => App::approvals()->approve((int) $after['approval_request_id'], $this->root, 'self'), 'own');
        App::approvals()->approve((int) $after['approval_request_id'], $this->boss, 'OK');
        $this->assertSame('approved', $this->invoices->find((int) $inv['id'])['status'], 'invoice approval workflow inactive → approved after the override');
    }

    public function testApprovalPostingImmutabilityCancellationAndReversal(): void
    {
        $p = $this->product('Clock', '700');
        $this->stock($this->wh, [['product_id' => $p['id'], 'quantity' => '10', 'unit_cost' => '300']]);
        $this->workflow('sales_invoice_approval');
        $o = $this->order([['product_id' => $p['id'], 'quantity' => '1']]);
        $id = $this->invoices->create($o, [], $this->root);
        $this->assertSame('pending_approval', $this->invoices->submit($this->invoices->find($id), $this->root)['status']);
        $this->assertThrows(DomainRuleException::class, fn () => $this->invoices->post($this->invoices->find($id), $this->root), 'approved');
        App::approvals()->approve($this->pending(InvoiceService::SUBJECT, $id), $this->boss, 'OK');
        $posted = $this->invoices->post($this->invoices->find($id), $this->root);
        $this->assertSame('posted', $posted['status']);
        $this->assertThrows(DomainRuleException::class, fn () => $this->invoices->updateDraft($posted, [], $this->root), 'never changed');
        $this->assertThrows(DomainRuleException::class, fn () => $this->orders->cancel($this->orders->find((int) $o['id']), 'x', $this->root), 'invoice');
        // cancellation of a posted invoice through approval; the record and number stay
        $this->workflow('sales_invoice_cancellation');
        $this->assertSame('pending', $this->invoices->cancel($posted, 'Customer cancelled before dispatch', $this->root));
        App::approvals()->approve($this->pending(InvoiceService::SUBJECT_CANCEL, $id), $this->boss, 'OK');
        $c = $this->invoices->find($id);
        $this->assertSame(['cancelled', $posted['invoice_number']], [$c['status'], $c['invoice_number']]);
        $this->assertSame(1, (int) App::db()->scalar('SELECT COUNT(*) FROM sales_invoices WHERE id = ?', [$id]), 'never deleted');
        // reversal prepares the Phase 10 credit note reference
        $o2 = $this->order([['product_id' => $p['id'], 'quantity' => '1']]);
        $id2 = $this->invoices->create($o2, [], $this->root);
        $this->invoices->submit($this->invoices->find($id2), $this->root);
        App::approvals()->approve($this->pending(InvoiceService::SUBJECT, $id2), $this->boss, 'OK');
        $p2 = $this->invoices->post($this->invoices->find($id2), $this->root);
        $this->assertSame('reversed', $this->invoices->reverse($p2, 'Price correction', $this->root));
        $r = $this->invoices->find($id2);
        $this->assertSame(['reversed', 'CN-PENDING/' . $p2['invoice_number']], [$r['status'], $r['credit_note_reference']]);
        $this->assertTrue(count($this->invoices->history($id2)) >= 4);
    }

    public function testPdfIsBuiltFromSnapshotsAndStoredWhenPosted(): void
    {
        $p = $this->product('Brass Diya', '450');
        $this->stock($this->wh, [['product_id' => $p['id'], 'quantity' => '5', 'unit_cost' => '200']]);
        $o = $this->order([['product_id' => $p['id'], 'quantity' => '2']]);
        $id = $this->invoices->create($o, [], $this->root);
        $draft = $this->invoices->pdf($this->invoices->find($id));
        $this->assertTrue(str_starts_with($draft, '%PDF-1.4'));
        $this->assertContains('DRAFT', $draft);
        $this->invoices->submit($this->invoices->find($id), $this->root);
        $inv = $this->invoices->post($this->invoices->find($id), $this->root);
        $this->assertTrue($inv['pdf_stored_name'] !== null && strlen((string) $inv['pdf_sha256']) === 64);
        $pdf = $this->invoices->pdf($inv);
        $this->assertSame($inv['pdf_sha256'], hash('sha256', $pdf));
        $this->assertContains($inv['invoice_number'], $pdf);
        $this->assertContains('Brass Diya', $pdf);
        $this->assertNotContains('DRAFT', $pdf);
        (new ProductService(App::db()))->update((new ProductService(App::db()))->find((int) $p['id']), ['name' => 'Something else', 'product_type_id' => $p['product_type_id'], 'unit' => 'pcs'], $this->root, 'Rename');
        $this->assertSame($pdf, $this->invoices->pdf($this->invoices->find($id)), 'stored PDF never changes');
    }

    // ---------------------------------------------------------------- picking, packing, dispatch

    public function testFullFulfillmentDeductsStockOnceAndFulfilsTheReservation(): void
    {
        $p = $this->product('Water Bottle', '250');
        $this->stock($this->wh, [['product_id' => $p['id'], 'quantity' => '10', 'unit_cost' => '80']]);
        $o = $this->order([['product_id' => $p['id'], 'quantity' => '4']]);
        $this->assertSame(['4', '10'], [$this->reserved((int) $p['id']), $this->onHand($this->wh, (int) $p['id'])]);
        $pkg = $this->pickAndPack($o);
        $this->assertSame(['packed', 'packed'], [$pkg['status'], $this->orders->find((int) $o['id'])['fulfillment_stage']]);
        $this->assertSame('10', $this->onHand($this->wh, (int) $p['id']), 'picking and packing move no stock');
        $dId = $this->dsp->create($this->orders->find((int) $o['id']), ['package_ids' => [$pkg['id']], 'shipping_mode' => 'hand_delivery', 'dispatch_date' => BusinessDate::today()], $this->root);
        $this->assertSame('ready_for_dispatch', $this->orders->find((int) $o['id'])['fulfillment_stage']);
        $this->assertSame('dispatched', $this->dsp->confirm($this->dsp->find($dId), $this->root));
        $d = $this->dsp->find($dId);
        $this->assertSame(['6', '0'], [$this->onHand($this->wh, (int) $p['id']), $this->reserved((int) $p['id'])]);
        $this->assertTrue($d['inventory_entry_id'] !== null);
        $entry = App::db()->first('SELECT * FROM inventory_entries WHERE id = ?', [$d['inventory_entry_id']]);
        $this->assertSame(['sales_dispatch', 'posted', 'sales_dispatch', (int) $dId], [$entry['entry_type'], $entry['status'], $entry['source_document_type'], (int) $entry['source_document_id']]);
        $order = $this->orders->find((int) $o['id']);
        $this->assertSame(['fulfilled', 'fulfilled', 'dispatched'], [$order['status'], $order['fulfillment_status'], $order['fulfillment_stage']]);
        // idempotent: posting again changes nothing
        $this->assertThrows(DomainRuleException::class, fn () => $this->dsp->post($this->dsp->find($dId), $this->root), 'already been dispatched');
        App::db()->update('sales_dispatches', ['status' => 'approved'], ['id' => $dId]);
        $this->assertThrows(DomainRuleException::class, fn () => $this->dsp->post($this->dsp->find($dId), $this->root), 'already been dispatched');
        App::db()->update('sales_dispatches', ['status' => 'dispatched'], ['id' => $dId]);
        $this->assertSame('6', $this->onHand($this->wh, (int) $p['id']));
        $this->assertSame(1, (int) App::db()->scalar("SELECT COUNT(*) FROM inventory_stock_movements WHERE source_type = 'outward'"));
        $q = $this->ful->quantities((int) $o['id']);
        $line = array_values($q)[0];
        $this->assertSame([Qty::parse('4', 0), Qty::parse('4', 0), Qty::parse('4', 0), 0, 0], [$line['picked'], $line['packed'], $line['dispatched'], $line['delivered'], $line['pending']]);
    }

    public function testPartialPickPackAndDispatchKeepTheRestReserved(): void
    {
        $p = $this->product('Cushion', '600');
        $this->stock($this->wh, [['product_id' => $p['id'], 'quantity' => '10', 'unit_cost' => '150']]);
        $o = $this->order([['product_id' => $p['id'], 'quantity' => '5']]);
        $tid = $this->ful->createPicking($o, $this->wh, null, $this->root);
        $it = $this->ful->taskItems($tid)[0];
        $this->assertThrows(ValidationException::class, fn () => $this->ful->recordPick($this->ful->task($tid), [$it['id'] => ['picked_quantity' => '3']], $this->root), 'say why');
        $this->assertThrows(ValidationException::class, fn () => $this->ful->recordPick($this->ful->task($tid), [$it['id'] => ['picked_quantity' => '6']], $this->root), '0 to 5');
        $this->assertThrows(ValidationException::class, fn () => $this->ful->recordPick($this->ful->task($tid), [$it['id'] => ['picked_quantity' => '3', 'discrepancy_reason' => 'x', 'verify_sku' => 'WRONG']], $this->root), 'not this product');
        $this->ful->recordPick($this->ful->task($tid), [$it['id'] => ['picked_quantity' => '3', 'discrepancy_reason' => 'Two damaged on the shelf', 'verify_sku' => $p['sku']]], $this->root);
        $this->assertSame(['partially_picked', '1'], [$this->ful->task($tid)['status'], (string) $this->ful->task($tid)['has_discrepancy']]);
        $this->workflow('sales_fulfillment_discrepancy');
        $this->assertSame('pending', $this->ful->verify($this->ful->task($tid), $this->root));
        App::approvals()->approve($this->pending(FulfillmentService::SUBJECT, $tid), $this->boss, 'OK');
        $this->assertSame('verified', $this->ful->task($tid)['status']);
        // the short quantity can be picked on a new list
        $this->assertSame(Qty::parse('2', 0), $this->ful->pickable($this->orders->find((int) $o['id']), $this->wh)[0]['need']);
        // two packages from the 3 picked
        $r = $this->ful->packable((int) $o['id'], $this->wh)[0];
        $p1 = $this->ful->savePackage($o, null, ['warehouse_id' => $this->wh, 'package_type' => 'box', 'items' => [$r['id'] => ['quantity' => '2']]], $this->root);
        $this->assertThrows(ValidationException::class, fn () => $this->ful->savePackage($o, null, ['warehouse_id' => $this->wh, 'items' => [$r['id'] => ['quantity' => '2']]], $this->root), 'pack 0 to 1');
        $p2 = $this->ful->savePackage($o, null, ['warehouse_id' => $this->wh, 'package_type' => 'pouch', 'items' => [$r['id'] => ['quantity' => '1']]], $this->root);
        $this->assertSame([1, 2], [(int) $this->ful->package($p1)['package_no'], (int) $this->ful->package($p2)['package_no']]);
        $this->ful->confirmPackage($this->ful->package($p1), $this->root);
        $this->ful->confirmPackage($this->ful->package($p2), $this->root);
        $this->assertThrows(ValidationException::class, fn () => $this->dsp->create($this->orders->find((int) $o['id']), ['package_ids' => [$p1, 999], 'shipping_mode' => 'hand_delivery'], $this->root), 'packed packages');
        $d = $this->dsp->create($this->orders->find((int) $o['id']), ['package_ids' => [$p1], 'shipping_mode' => 'hand_delivery'], $this->root);
        $this->assertThrows(ValidationException::class, fn () => $this->dsp->create($this->orders->find((int) $o['id']), ['package_ids' => [$p1], 'shipping_mode' => 'hand_delivery'], $this->root), 'another dispatch');
        $this->dsp->confirm($this->dsp->find($d), $this->root);
        $order = $this->orders->find((int) $o['id']);
        $this->assertSame(['partially_fulfilled', 'partially_fulfilled', 'partially_dispatched'], [$order['status'], $order['fulfillment_status'], $order['fulfillment_stage']]);
        $this->assertSame(['8', '3'], [$this->onHand($this->wh, (int) $p['id']), $this->reserved((int) $p['id'])], 'only the dispatched 2 are deducted; 3 stay reserved');
        $this->assertSame('reserved', App::db()->scalar('SELECT status FROM sales_order_warehouse_allocations WHERE order_id = ?', [$o['id']]));
    }

    public function testBatchFefoExpiredOverrideAndSerialNumbers(): void
    {
        $today = BusinessDate::today();
        $soap = $this->product('Herbal Soap', '80', 'GST18', ['batch_tracking' => 1, 'expiry_tracking' => 1]);
        $this->stock($this->wh, [['product_id' => $soap['id'], 'quantity' => '4', 'batch_no' => 'OLD', 'expiry_date' => BusinessDate::addDays($today, -2), 'unit_cost' => '20'],
            ['product_id' => $soap['id'], 'quantity' => '5', 'batch_no' => 'B-LATE', 'expiry_date' => BusinessDate::addDays($today, 90), 'unit_cost' => '20'],
            ['product_id' => $soap['id'], 'quantity' => '5', 'batch_no' => 'B-SOON', 'expiry_date' => BusinessDate::addDays($today, 20), 'unit_cost' => '20']]);
        $o = $this->order([['product_id' => $soap['id'], 'quantity' => '6']]);
        $tid = $this->ful->createPicking($o, $this->wh, null, $this->root);
        $items = $this->ful->taskItems($tid);
        $this->assertSame([['B-SOON', '5'], ['B-LATE', '1']], array_map(static fn ($i) => [$i['batch_no'], Qty::format(Qty::fromDb($i['required_quantity']))], $items), 'FEFO, expired batch skipped');
        $old = (int) App::db()->scalar("SELECT id FROM inventory_batches WHERE batch_no = 'OLD'");
        $lines = [$items[0]['id'] => ['picked_quantity' => '5'], $items[1]['id'] => ['picked_quantity' => '1', 'batch_id' => $old]];
        $this->assertThrows(ValidationException::class, fn () => $this->ful->recordPick($this->ful->task($tid), $lines, $this->root), 'expired');
        $this->workflow('sales_expired_dispatch_override');
        $lines[$items[1]['id']]['expired_override'] = '1';
        $this->ful->recordPick($this->ful->task($tid), $lines, $this->root);
        $this->assertSame('expired_override', $this->ful->task($tid)['approval_stage']);
        $this->assertThrows(DomainRuleException::class, fn () => $this->ful->verify($this->ful->task($tid), $this->root), 'waiting');
        App::approvals()->approve($this->pending(FulfillmentService::SUBJECT, $tid), $this->boss, 'OK');
        $this->assertSame('verified', $this->ful->verify($this->ful->task($tid), $this->root));
        $r = $this->ful->packable((int) $o['id'], $this->wh);
        $pkg = $this->ful->savePackage($o, null, ['warehouse_id' => $this->wh, 'items' => array_combine(array_column($r, 'id'), array_map(static fn ($x) => ['quantity' => Qty::toInput($x['left'])], $r))], $this->root);
        $this->ful->confirmPackage($this->ful->package($pkg), $this->root);
        $d = $this->dsp->create($this->orders->find((int) $o['id']), ['package_ids' => [$pkg], 'shipping_mode' => 'hand_delivery'], $this->root);
        $this->dsp->confirm($this->dsp->find($d), $this->root);
        $bal = static fn (string $b): string => Qty::format(Qty::fromDb(App::db()->scalar('SELECT COALESCE(SUM(s.quantity), 0) FROM inventory_stock_balances s JOIN inventory_batches b ON b.id = s.batch_id WHERE b.batch_no = ?', [$b])));
        $this->assertSame(['0', '3', '5'], [$bal('B-SOON'), $bal('OLD'), $bal('B-LATE')], 'exactly the picked batches are deducted');

        // serial numbers: the exact units
        $spk = $this->product('Smart Speaker', '4000', 'GST18', ['serial_tracking' => 1]);
        $this->stock($this->wh, [['product_id' => $spk['id'], 'quantity' => '3', 'serial_numbers' => "SN-001\nSN-002\nSN-003", 'unit_cost' => '2500']]);
        $o2 = $this->order([['product_id' => $spk['id'], 'quantity' => '2']]);
        $t2 = $this->ful->createPicking($o2, $this->wh, null, $this->root);
        $it = $this->ful->taskItems($t2)[0];
        $this->assertThrows(ValidationException::class, fn () => $this->ful->recordPick($this->ful->task($t2), [$it['id'] => ['picked_quantity' => '2', 'serial_numbers' => 'SN-001']], $this->root), 'exactly 2');
        $this->assertThrows(ValidationException::class, fn () => $this->ful->recordPick($this->ful->task($t2), [$it['id'] => ['picked_quantity' => '2', 'serial_numbers' => "SN-001\nSN-999"]], $this->root), 'SN-999');
        $this->ful->recordPick($this->ful->task($t2), [$it['id'] => ['picked_quantity' => '2', 'serial_numbers' => "SN-001\nSN-003"]], $this->root);
        $this->ful->verify($this->ful->task($t2), $this->root);
        $r2 = $this->ful->packable((int) $o2['id'], $this->wh)[0];
        $pk2 = $this->ful->savePackage($o2, null, ['warehouse_id' => $this->wh, 'items' => [$r2['id'] => ['quantity' => '2']]], $this->root);
        $this->ful->confirmPackage($this->ful->package($pk2), $this->root);
        $d2 = $this->dsp->create($this->orders->find((int) $o2['id']), ['package_ids' => [$pk2], 'shipping_mode' => 'hand_delivery'], $this->root);
        $this->dsp->confirm($this->dsp->find($d2), $this->root);
        $st = static fn (string $s): string => (string) App::db()->scalar('SELECT status FROM inventory_serial_numbers WHERE serial_no = ?', [$s]);
        $this->assertSame(['dispatched', 'in_stock', 'dispatched'], [$st('SN-001'), $st('SN-002'), $st('SN-003')]);
    }

    public function testTrackingDeliveryAndCancellationOfAPostedDispatch(): void
    {
        $p = $this->product('Vase', '900');
        $this->stock($this->wh, [['product_id' => $p['id'], 'quantity' => '10', 'unit_cost' => '300']]);
        $prov = $this->dsp->saveProvider(null, ['code' => 'DLV', 'name' => 'Delhivery', 'provider_type' => 'courier', 'tracking_url_template' => 'https://www.delhivery.com/track/package/{awb}'], $this->root);
        $this->assertThrows(ValidationException::class, fn () => $this->dsp->saveProvider(null, ['code' => 'X1', 'name' => 'Bad', 'tracking_url_template' => 'http://x/{awb}'], $this->root), 'https');
        $o = $this->order([['product_id' => $p['id'], 'quantity' => '2']]);
        $pkg = $this->pickAndPack($o);
        $d = $this->dsp->create($this->orders->find((int) $o['id']), ['package_ids' => [$pkg['id']], 'provider_id' => $prov, 'awb_number' => '1234567890123', 'shipping_charges' => '120',
            'expected_delivery_date' => BusinessDate::addDays(BusinessDate::today(), 3)], $this->root);
        $this->assertSame(['label_created', 'https://www.delhivery.com/track/package/1234567890123'], [$this->dsp->find($d)['tracking_status'], $this->dsp->find($d)['tracking_url']]);
        // high shipping charges need approval
        $this->workflow('sales_shipping_adjustment', '100');
        $res = $this->dsp->confirm($this->dsp->find($d), $this->root);
        $this->assertSame('pending', $res);
        $this->assertSame(['pending_approval', 'shipping'], [$this->dsp->find($d)['status'], $this->dsp->find($d)['approval_stage']]);
        $this->assertSame('10', $this->onHand($this->wh, (int) $p['id']), 'no stock moves before approval');
        App::approvals()->approve($this->pending(DispatchService::SUBJECT, $d), $this->boss, 'OK');
        $this->assertSame(['dispatched', '8'], [$this->dsp->find($d)['status'], $this->onHand($this->wh, (int) $p['id'])]);
        // cancel while it is still at the warehouse dock: stock and reservation come back
        $this->dsp->cancel($this->dsp->find($d), 'Courier did not collect', $this->root);
        $this->assertSame(['10', '2'], [$this->onHand($this->wh, (int) $p['id']), $this->reserved((int) $p['id'])], 'restored');
        $this->assertSame('reversed', App::db()->scalar('SELECT status FROM inventory_entries WHERE id = ?', [$this->dsp->find($d)['inventory_entry_id']]));
        $this->assertSame(['processing', 'packed'], [$this->orders->find((int) $o['id'])['status'], $this->ful->package((int) $pkg['id'])['status']]);
        // dispatch again, track, deliver
        App::db()->update('approval_workflows', ['is_active' => 0], ['workflow_key' => 'sales_shipping_adjustment']);
        $d2 = $this->dsp->create($this->orders->find((int) $o['id']), ['package_ids' => [$pkg['id']], 'provider_id' => $prov, 'awb_number' => '1234567890124'], $this->root);
        $this->dsp->confirm($this->dsp->find($d2), $this->root);
        $this->assertThrows(ValidationException::class, fn () => $this->dsp->addTracking($this->dsp->find($d2), ['tracking_status' => 'delivered'], $this->root), 'Confirm delivery');
        $this->dsp->addTracking($this->dsp->find($d2), ['tracking_status' => 'in_transit', 'location' => 'Vadodara hub'], $this->root);
        // event times are entered in business time (Asia/Kolkata) and stored in UTC; future times are refused
        $yesterday = BusinessDate::addDays(BusinessDate::today(), -1);
        $this->dsp->addTracking($this->dsp->find($d2), ['tracking_status' => 'in_transit', 'event_at' => $yesterday . 'T10:00', 'location' => 'Anand'], $this->root);
        $this->assertSame($yesterday . ' 04:30:00', (string) App::db()->scalar("SELECT event_at FROM sales_shipment_tracking_history WHERE location = 'Anand'"));
        $this->assertThrows(ValidationException::class, fn () => $this->dsp->addTracking($this->dsp->find($d2), ['tracking_status' => 'in_transit', 'event_at' => BusinessDate::addDays(BusinessDate::today(), 2) . 'T10:00'], $this->root), 'not in the future');
        $this->assertThrows(ValidationException::class, fn () => $this->dsp->addTracking($this->dsp->find($d2), ['tracking_status' => 'in_transit', 'event_at' => '2026-02-30T10:00'], $this->root), 'not in the future');
        $this->dsp->addTracking($this->dsp->find($d2), ['tracking_status' => 'delivery_failed', 'notes' => 'Customer not at home'], $this->root);
        $this->assertSame(['failed', 'failed'], [$this->dsp->find($d2)['status'], $this->orders->find((int) $o['id'])['fulfillment_stage']]);
        $this->assertThrows(DomainRuleException::class, fn () => $this->dsp->cancel($this->dsp->find($d2), 'x', $this->root), 'returns');
        $this->assertThrows(ValidationException::class, fn () => $this->dsp->confirmDelivery($this->dsp->find($d2), ['delivered_date' => BusinessDate::addDays(BusinessDate::today(), 1)], $this->root), 'delivery date');
        $this->dsp->confirmDelivery($this->dsp->find($d2), ['delivered_date' => BusinessDate::today(), 'receiver_name' => 'Asha Patel'], $this->root);
        $order = $this->orders->find((int) $o['id']);
        $this->assertSame(['fulfilled', 'delivered'], [$order['status'], $order['fulfillment_stage']]);
        $this->assertSame(['delivered', 'delivered'], [$this->dsp->find($d2)['status'], $this->dsp->find($d2)['tracking_status']]);
        $this->assertTrue(count($this->dsp->tracking((int) $this->dsp->find($d2)['shipment_id'])) >= 5);
        $this->assertSame(Qty::parse('2', 0), array_values($this->ful->quantities((int) $o['id']))[0]['delivered']);
    }

    public function testWarehouseScopeAndOperatorAssignment(): void
    {
        $p = $this->product('Plate', '150');
        $this->stock($this->wh, [['product_id' => $p['id'], 'quantity' => '10', 'unit_cost' => '50']]);
        $this->stock($this->wh2, [['product_id' => $p['id'], 'quantity' => '10', 'unit_cost' => '50']]);
        $op = $this->makeUser('picker@example.com', [], name: 'Picker');
        foreach (['sales_fulfillment.view', 'sales_fulfillment.view_assigned', 'sales_fulfillment.confirm_picking'] as $slug) {
            App::db()->insert('user_permission_overrides', ['user_id' => $op['id'], 'permission_id' => (int) App::db()->scalar('SELECT id FROM permissions WHERE slug = ?', [$slug]),
                'effect' => 'allow', 'created_at' => now(), 'updated_at' => now()]);
        }
        App::db()->insert('user_resource_assignments', ['user_id' => $op['id'], 'resource_type' => 'warehouse', 'resource_id' => $this->wh2, 'created_at' => now()]);
        App::flushAuthorization();
        FulfillmentService::flushScope();
        $this->assertSame([$this->wh2], FulfillmentService::warehouseIds($op));
        $o1 = $this->order([['product_id' => $p['id'], 'quantity' => '1']]);
        $o2 = $this->order([['product_id' => $p['id'], 'quantity' => '1']], ['warehouse_id' => $this->wh2]);
        $t1 = $this->ful->createPicking($o1, $this->wh, null, $this->root);
        $t2 = $this->ful->createPicking($o2, $this->wh2, (int) $op['id'], $this->root);
        $this->assertThrows(HttpException::class, fn () => $this->ful->taskFor($t1, $op));
        $this->assertSame([$t2], array_map('intval', array_column($this->ful->tasks($op), 'id')));
        $this->assertThrows(ValidationException::class, fn () => $this->ful->assign($this->ful->task($t1), (int) $op['id'], $this->root), 'may pick');
        // assigned lists are picked by their picker
        $other = $this->makeUser('other@example.com', [], name: 'Other');
        foreach (['sales_fulfillment.view', 'sales_fulfillment.view_all', 'sales_fulfillment.confirm_picking'] as $slug) {
            App::db()->insert('user_permission_overrides', ['user_id' => $other['id'], 'permission_id' => (int) App::db()->scalar('SELECT id FROM permissions WHERE slug = ?', [$slug]),
                'effect' => 'allow', 'created_at' => now(), 'updated_at' => now()]);
        }
        App::flushAuthorization();
        $it = $this->ful->taskItems($t2)[0];
        $this->assertThrows(DomainRuleException::class, fn () => $this->ful->recordPick($this->ful->task($t2), [$it['id'] => ['picked_quantity' => '1']], $other), 'assigned to Picker');
        $this->ful->recordPick($this->ful->task($t2), [$it['id'] => ['picked_quantity' => '1']], $op);
        $this->assertSame('picked', $this->ful->task($t2)['status']);
        // an order with picking started cannot be changed; cancelling it cancels its picking lists
        $this->assertThrows(DomainRuleException::class, fn () => $this->orders->requestChange($this->orders->find((int) $o1['id']), ['items' => []], $this->root), 'Picking has started');
        $this->orders->cancel($this->orders->find((int) $o1['id']), 'Customer withdrew', $this->root);
        $this->assertSame('cancelled', $this->ful->task($t1)['status']);
    }
}
