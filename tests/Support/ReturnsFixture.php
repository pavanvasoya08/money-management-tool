<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\App;
use App\Services\Gst\GstinValidator;
use App\Services\Inventory\EntryService;
use App\Services\Inventory\WarehouseService;
use App\Services\Product\PricingService;
use App\Services\Product\ProductService;
use App\Services\Product\TaxConfigService;
use App\Services\Sales\CustomerService;
use App\Services\Sales\DispatchService;
use App\Services\Sales\FulfillmentService;
use App\Services\Sales\InvoiceService;
use App\Services\Sales\SalesOrderService;
use App\Support\Qty;

/**
 * Phase 10A fixture: one warehouse with a quarantine area, a damaged area and a defective area, two products
 * (Lamp ₹1,000 @ 18 %, Gift box ₹500 @ 5 %; 50 in stock at ₹100 each), a marketplace seller account and an order
 * O1 (Lamp ×3 + Gift box ×4) that is invoiced, dispatched and delivered — plus helpers to read stock by condition.
 */
trait ReturnsFixture
{
    protected array $root;
    protected int $wh;
    protected int $gst;
    protected int $p1;
    protected int $p2;
    protected int $platform;
    protected int $account;
    protected int $customer;
    protected int $order;
    protected array $loc = [];

    protected function buildReturnsFixture(): void
    {
        $db = App::db();
        $this->root = $this->makeUser('root@example.com', ['super-admin'], name: 'Root');
        $state = (int) $db->scalar("SELECT id FROM gst_states WHERE code = '24'");
        $this->wh = (new WarehouseService($db))->create(['name' => 'Main', 'warehouse_type_id' => (int) $db->scalar("SELECT id FROM warehouse_types WHERE code = 'main'"), 'city' => 'Ahmedabad', 'state_id' => $state], $this->root);
        foreach (['QUAR' => 'Returns quarantine', 'DMG' => 'Damaged goods', 'DEF' => 'Defective goods'] as $code => $name) {
            $this->loc[$code] = $db->insert('warehouse_locations', ['warehouse_id' => $this->wh, 'code' => $code, 'name' => $name, 'location_type' => 'zone', 'status' => 'active',
                'created_at' => now(), 'updated_at' => now()]);
        }
        $first = '24AAACM1234M1Z';
        $this->gst = (new \App\Services\Gst\GstRegistrationService($db))->create(['gstin' => $first . GstinValidator::checksum($first), 'legal_name' => 'Mehta Traders',
            'registration_type_id' => (int) $db->scalar("SELECT id FROM gst_registration_types WHERE code = 'regular'"), 'status' => 'active', 'addr_line1' => '1 Road', 'addr_city' => 'Ahmedabad',
            'addr_state_id' => $state, 'addr_pin_code' => '380001'], $this->root)[0];
        (new \App\Services\Sales\InvoiceSeriesService($db))->create(['gst_registration_id' => $this->gst, 'name' => 'GJ', 'prefix' => 'MT/{FY2}/', 'number_padding' => 4, 'is_default' => 1], $this->root);
        $this->p1 = $this->returnsProduct('Lamp', 'LAMP-1', '1000', 'GST18');
        $this->p2 = $this->returnsProduct('Gift box', 'GIFT-1', '500', 'GST5');
        $cat = (int) $db->scalar('SELECT id FROM ecommerce_platform_categories ORDER BY id LIMIT 1');
        $this->platform = $db->insert('ecommerce_platforms', ['uuid' => 'p-amz', 'platform_code' => 'AMZ', 'name' => 'Amazon', 'category_id' => $cat, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->account = $db->insert('ecommerce_seller_accounts', ['uuid' => 'a1', 'account_code' => 'SA-1', 'platform_id' => $this->platform, 'name' => 'Amazon Main', 'account_status' => 'active',
            'default_gst_registration_id' => $this->gst, 'default_warehouse_id' => $this->wh, 'created_at' => now(), 'updated_at' => now()]);
        $this->customer = (new CustomerService($db))->create(['name' => 'Asha Patel', 'customer_type' => 'individual', 'mobile' => '9825012345', 'email' => 'asha@example.com',
            'shipping' => ['line1' => '1 Road', 'city' => 'Ahmedabad', 'state_id' => $state, 'pin_code' => '380001'], 'confirm_not_duplicate' => '1'], $this->root);
        $this->order = $this->returnsOrder([[$this->p1, '3'], [$this->p2, '4']], true);
    }

    protected function returnsProduct(string $name, string $sku, string $price, string $rate): int
    {
        $db = App::db();
        [$id] = (new ProductService($db))->create(['name' => $name, 'sku' => $sku, 'product_type_id' => (int) $db->scalar("SELECT id FROM product_types WHERE code = 'physical'"), 'unit' => 'pcs'], $this->root, true);
        $p = (new ProductService($db))->find($id);
        (new PricingService($db))->add($p, ['price_type' => 'standard_selling', 'amount' => $price, 'effective_from' => '2020-01-01'], $this->root);
        (new TaxConfigService($db))->add($p, ['tax_category_id' => (int) $db->scalar("SELECT id FROM product_tax_categories WHERE code = 'goods'"),
            'gst_rate_id' => (int) $db->scalar('SELECT id FROM gst_tax_rates WHERE code = ?', [$rate]), 'hsn_code' => '9405', 'effective_from' => '2020-01-01'], $this->root);
        $es = new EntryService($db);
        $eid = $es->save('opening', ['entry_type' => 'opening', 'warehouse_id' => $this->wh, 'entry_date' => '2026-01-01', 'reason' => 'Opening', 'lines' => [['product_id' => $id, 'quantity' => '50', 'unit_cost' => '100']]], null, $this->root);
        $es->submit($es->find($eid), $this->root);
        return $id;
    }

    /** @param list<array{0: int, 1: string}> $lines */
    protected function returnsOrder(array $lines, bool $dispatch): int
    {
        $db = App::db();
        $so = new SalesOrderService($db);
        $id = $so->create(['order_date' => '2026-11-10', 'customer_id' => $this->customer, 'gst_registration_id' => $this->gst, 'warehouse_id' => $this->wh, 'order_source' => 'other',
            'platform_id' => $this->platform, 'seller_account_id' => $this->account, 'external_order_id' => 'AMZ-' . random_int(1000, 999999),
            'items' => array_map(static fn (array $l): array => ['product_id' => $l[0], 'quantity' => $l[1]], $lines)], $this->root);
        // Marketplace orders normally arrive through the Phase 9A import queue; the fixture marks the source directly.
        $db->update('sales_orders', ['order_source' => 'marketplace'], ['id' => $id]);
        $so->confirm($so->find($id), $this->root);
        if (!$dispatch) {
            return $id;
        }
        $inv = new InvoiceService($db);
        $iid = $inv->create($so->find($id), ['invoice_date' => '2026-11-11'], $this->root);
        $inv->submit($inv->find($iid), $this->root);
        $inv->post($inv->find($iid), $this->root);
        $ful = new FulfillmentService($db);
        $t = $ful->createPicking($so->find($id), $this->wh, null, $this->root);
        $pick = [];
        foreach ($ful->taskItems($t) as $it) {
            $pick[$it['id']] = ['picked_quantity' => Qty::toInput(Qty::fromDb($it['required_quantity']))];
        }
        $ful->recordPick($ful->task($t), $pick, $this->root);
        $ful->verify($ful->task($t), $this->root);
        $items = [];
        foreach ($ful->packable($id, $this->wh) as $r) {
            $items[$r['id']] = ['quantity' => Qty::toInput($r['left'])];
        }
        $pk = $ful->savePackage($so->find($id), null, ['warehouse_id' => $this->wh, 'package_type' => 'box', 'items' => $items], $this->root);
        $ful->confirmPackage($ful->package($pk), $this->root);
        $ds = new DispatchService($db);
        $did = $ds->create($so->find($id), ['package_ids' => [$pk], 'shipping_mode' => 'hand_delivery', 'dispatch_date' => '2026-11-12', 'expected_delivery_date' => '2026-11-15', 'invoice_id' => $iid], $this->root);
        $ds->confirm($ds->find($did), $this->root);
        $ds->confirmDelivery($ds->find($did), ['delivered_date' => '2026-11-14', 'receiver_name' => 'Asha'], $this->root);
        return $id;
    }

    /** Stock of a product in the fixture warehouse by condition (and optionally location), in whole units. */
    protected function stock(int $productId, string $state, ?int $locationId = null): string
    {
        $sql = 'SELECT COALESCE(SUM(b.quantity), 0) FROM inventory_stock_balances b JOIN inventory_stock_items i ON i.id = b.stock_item_id WHERE i.product_id = ? AND i.warehouse_id = ? AND b.stock_state = ?';
        $p = [$productId, $this->wh, $state];
        if ($locationId !== null) {
            $sql .= ' AND b.location_id = ?';
            $p[] = $locationId;
        }
        return Qty::format(Qty::fromDb(App::db()->scalar($sql, $p)));
    }

    protected function orderItem(int $orderId, int $productId): int
    {
        return (int) App::db()->scalar('SELECT id FROM sales_order_items WHERE order_id = ? AND product_id = ?', [$orderId, $productId]);
    }

    protected function reasonId(string $code = 'DAMAGED'): int
    {
        return (int) App::db()->scalar('SELECT id FROM sales_return_reasons WHERE code = ?', [$code]);
    }
}
