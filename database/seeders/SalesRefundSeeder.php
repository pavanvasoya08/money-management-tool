<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Core\Seeder;
use App\Services\Sales\Refunds\RefundMethodService;

/**
 * Phase 10B: starter refund methods (original method, bank transfer, UPI, payment gateway, marketplace-managed, cash).
 * Inserted only when the code does not exist yet; renamed or deactivated methods are never overwritten.
 * No note series is created here: numbering is set up per GST registration by an authorised user.
 */
final class SalesRefundSeeder extends Seeder
{
    public function run(): void
    {
        (new RefundMethodService($this->db))->seedDefaults();
    }
}
