<?php

declare(strict_types=1);

namespace App\Services\Sales\Analytics\Integration;

/**
 * Phase 13 hook: output tax of posted invoices exactly as stored on them (never recalculated), per GST registration
 * and rate, and per HSN code. For review and later reconciliation — nothing here is filed or marked as filed.
 */
interface OutputTaxSource
{
    /** @param array<string, mixed> $user @return list<array<string, mixed>> */
    public function outputTax(array $user, string $from, string $to, ?int $gstRegistrationId = null): array;

    /** @param array<string, mixed> $user @return list<array<string, mixed>> */
    public function hsnSummary(array $user, string $from, string $to, ?int $gstRegistrationId = null): array;
}
