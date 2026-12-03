<?php

declare(strict_types=1);

namespace App\Services\Sales\Shipping;

/** Manual shipment entry: AWB, tracking number and tracking events are entered by authorised users. */
final class ManualShippingAdapter implements ShippingAdapterInterface
{
    public function key(): string
    {
        return 'manual';
    }

    public function label(): string
    {
        return 'Manual entry (no courier connection)';
    }

    public function isLive(): bool
    {
        return false;
    }

    public function book(array $dispatch, array $provider): ?array
    {
        return null;
    }

    public function track(array $shipment): array
    {
        return [];
    }
}
