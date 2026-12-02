<?php

declare(strict_types=1);

namespace App\Services\Integrations;

/**
 * Registry for the Phase 9 ingestion service. Nothing is registered in Phase 8C, so imported orders stay in the
 * pending-import queue — the ERP does not invent a sales-order module.
 */
final class OrderIngestion
{
    private static ?OrderIngestionInterface $service = null;

    public static function register(?OrderIngestionInterface $service): void
    {
        self::$service = $service;
    }

    public static function service(): ?OrderIngestionInterface
    {
        return self::$service;
    }

    public static function available(): bool
    {
        return self::$service !== null;
    }
}
