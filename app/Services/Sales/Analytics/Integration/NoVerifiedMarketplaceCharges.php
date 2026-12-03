<?php

declare(strict_types=1);

namespace App\Services\Sales\Analytics\Integration;

/** The only charges source before Phase 10: there are no verified marketplace charges, so nothing is deducted. */
final class NoVerifiedMarketplaceCharges implements MarketplaceChargesSource
{
    public function verifiedCharges(array $user, array $filters, string $group): ?array
    {
        return null;
    }
}
