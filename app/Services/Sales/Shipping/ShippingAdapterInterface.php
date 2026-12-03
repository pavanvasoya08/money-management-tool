<?php

declare(strict_types=1);

namespace App\Services\Sales\Shipping;

/**
 * Contract for future courier integrations (Shiprocket, Delhivery, Blue Dart …). An adapter may book a shipment and
 * return tracking events from the courier's official API. Phase 9B ships only the manual adapter: no courier API is
 * implemented or claimed, and no tracking event is ever invented.
 */
interface ShippingAdapterInterface
{
    public function key(): string;

    public function label(): string;

    /** Whether this adapter talks to a courier API (false for manual entry). */
    public function isLive(): bool;

    /**
     * Book a shipment with the courier. Manual entry returns null (the user types the AWB).
     * @param array<string, mixed> $dispatch @param array<string, mixed> $provider @return array{awb: string, tracking_url: ?string}|null
     */
    public function book(array $dispatch, array $provider): ?array;

    /**
     * Tracking events from the courier since the last one. Manual entry returns [] (events are entered by people).
     * @param array<string, mixed> $shipment @return list<array{status: string, event_at: string, location: ?string, notes: ?string}>
     */
    public function track(array $shipment): array;
}
