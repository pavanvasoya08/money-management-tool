<?php

declare(strict_types=1);

namespace App\Services\Sales\Shipping;

/** Registry of shipping adapters. Only the manual adapter is registered in Phase 9B; courier adapters register here when built and tested. */
final class ShippingAdapters
{
    /** @var array<string, ShippingAdapterInterface> */
    private static array $adapters = [];

    public static function register(ShippingAdapterInterface $adapter): void
    {
        self::$adapters[$adapter->key()] = $adapter;
    }

    /** @return array<string, ShippingAdapterInterface> */
    public static function all(): array
    {
        return ['manual' => new ManualShippingAdapter()] + self::$adapters;
    }

    public static function for(string $key): ShippingAdapterInterface
    {
        return self::all()[$key] ?? new ManualShippingAdapter();
    }
}
