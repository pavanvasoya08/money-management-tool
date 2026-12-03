<?php

declare(strict_types=1);

namespace App\Services\Sales\Analytics\Integration;

/**
 * Phase 10 hook: verified marketplace commissions, fees and settlement deductions per group (product, platform,
 * seller account…). Until settlement records exist the only implementation is NoVerifiedMarketplaceCharges, which
 * returns null — and analytics must then show charges as "not deducted", never estimate them.
 */
interface MarketplaceChargesSource
{
    /**
     * @param array<string, mixed> $user @param array<string, mixed> $filters normalised AnalyticsFilter values
     * @return array<string, int>|null group key => verified charges in paise, or null when no verified records exist
     */
    public function verifiedCharges(array $user, array $filters, string $group): ?array;
}
