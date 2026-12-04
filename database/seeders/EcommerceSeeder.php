<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Core\Seeder;

/**
 * Phase 8A: the editable list of platform categories. Creates no platforms, seller accounts,
 * credentials or transactions. Role defaults are released once (a Super Admin's later changes are kept).
 */
final class EcommerceSeeder extends Seeder
{
    /** code => [name, description] */
    public const CATEGORIES = [
        'marketplace' => ['Marketplace', 'Third-party marketplaces where many sellers list products (e.g. Amazon, Flipkart, Meesho)'],
        'online_store' => ['E-commerce store', 'Hosted store builders and online shops (e.g. Shopify, WooCommerce)'],
        'social_commerce' => ['Social commerce', 'Selling through social networks and messaging (e.g. Instagram, WhatsApp)'],
        'b2b' => ['B2B platform', 'Business-to-business portals and wholesale marketplaces'],
        'own_website' => ['Own website', 'The business\'s own web shop'],
        'offline' => ['Offline channel', 'Retail counters, exhibitions, distributors and other offline sales channels'],
        'other' => ['Other', 'Any other sales channel'],
    ];

    public function run(): void
    {
        $now = now();
        $order = 0;
        foreach (self::CATEGORIES as $code => [$name, $desc]) {
            $order += 10;
            if (!$this->db->scalar('SELECT 1 FROM ecommerce_platform_categories WHERE code = ?', [$code])) {
                $this->db->insert('ecommerce_platform_categories', ['code' => $code, 'name' => $name, 'description' => $desc, 'is_active' => 1, 'is_system' => 1,
                    'sort_order' => $order, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
        $this->releaseOnce('ecommerce_defaults_released', 'platforms.');
        $this->releaseOnce('seller_accounts_defaults_released', 'ecommerce_seller_accounts.');
        $this->releaseOnce('integrations_defaults_released', 'marketplace_integrations.');
        $this->releaseOnce('sales_orders_defaults_released', 'sales_orders.');
        $this->releaseOnce('sales_invoices_defaults_released', 'sales_invoices.');
        $this->releaseOnce('sales_fulfillment_defaults_released', 'sales_fulfillment.');
        $this->releaseOnce('sales_dispatch_defaults_released', 'sales_dispatch.');
        $this->releaseOnce('sales_analytics_defaults_released', 'sales_analytics.');
        $this->releaseOnce('sales_returns_defaults_released', 'sales_returns.');
    }

    /** Grant the role defaults of one module once; later changes by a Super Admin are kept. */
    private function releaseOnce(string $flag, string $prefix): void
    {
        if ($this->db->scalar('SELECT 1 FROM system_settings WHERE setting_key = ?', [$flag])) {
            return;
        }
        $now = now();
        $roles = require dirname(__DIR__, 2) . '/config/permissions.php';
        foreach (['accountant', 'manager'] as $slug) {
            $role = $this->db->scalar('SELECT id FROM roles WHERE slug = ?', [$slug]);
            if ($role === null) {
                continue;
            }
            foreach ($roles['roles'][$slug]['grants'] ?? [] as $perm) {
                if (!str_starts_with($perm, $prefix)) {
                    continue;
                }
                $pid = $this->db->scalar('SELECT id FROM permissions WHERE slug = ?', [$perm]);
                if ($pid !== null && !$this->db->scalar('SELECT 1 FROM role_permissions WHERE role_id = ? AND permission_id = ?', [$role, $pid])) {
                    $this->db->insert('role_permissions', ['role_id' => $role, 'permission_id' => $pid, 'data_scope' => 'all', 'created_at' => $now, 'updated_at' => $now]);
                }
            }
        }
        $this->db->insert('system_settings', ['setting_key' => $flag, 'value' => '1', 'type' => 'boolean', 'group_name' => 'internal', 'created_at' => $now, 'updated_at' => $now]);
    }
}
