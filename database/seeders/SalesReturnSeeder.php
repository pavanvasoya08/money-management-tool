<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Core\Seeder;

/**
 * Phase 10A: starter return reasons. Inserted only when the code does not exist yet, so reasons renamed,
 * reordered or deactivated by a Super Admin are never overwritten. They are ordinary master records afterwards.
 */
final class SalesReturnSeeder extends Seeder
{
    public const REASONS = [
        'DAMAGED' => ['Damaged product', 'Arrived damaged (broken, dented, torn).', 'logistics', false],
        'DEFECTIVE' => ['Defective product', 'Does not work or has a manufacturing fault.', 'seller', false],
        'WRONG_ITEM' => ['Wrong product delivered', 'A different product was delivered.', 'seller', false],
        'MISSING_ITEM' => ['Missing item', 'An item or part of the order was missing.', 'seller', false],
        'WRONG_VARIANT' => ['Incorrect size or variant', 'Wrong size, colour or variant.', 'seller', false],
        'CHANGED_MIND' => ['Customer changed mind', 'No fault — the customer no longer wants it.', 'customer', false],
        'NOT_AS_DESCRIBED' => ['Product not as described', 'Differs from the description or images.', 'seller', false],
        'DELIVERY_ISSUE' => ['Delivery issue', 'Late delivery, refused or undelivered shipment.', 'logistics', false],
        'OTHER' => ['Other', 'Any other reason — explain in the comments.', 'other', true],
    ];

    public function run(): void
    {
        $now = now();
        $n = 0;
        foreach (self::REASONS as $code => [$name, $description, $responsibility, $comment]) {
            $n += 10;
            if ($this->db->scalar('SELECT 1 FROM sales_return_reasons WHERE code = ?', [$code])) {
                continue;
            }
            $this->db->insert('sales_return_reasons', ['code' => $code, 'name' => $name, 'description' => $description, 'responsibility' => $responsibility,
                'requires_comment' => $comment ? 1 : 0, 'sort_order' => $n, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        }
    }
}
