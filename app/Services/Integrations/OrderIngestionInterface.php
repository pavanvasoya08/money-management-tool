<?php

declare(strict_types=1);

namespace App\Services\Integrations;

/**
 * Contract for the Phase 9 order ingestion service (sales orders). NOT implemented in Phase 8C.
 *
 * Phase 8C imports marketplace orders into ecommerce_order_imports (validated, deduplicated, buyer data and raw
 * payload encrypted) and leaves them "pending ingestion". When Phase 9 exists it registers an implementation with
 * OrderIngestion::register(); the queue is then drained by `php bin/console integrations:ingest`.
 *
 * An implementation must be idempotent on $import['idempotency_key'] (the same import may be offered again after
 * a revision) and return its own reference for the created / updated sales order.
 */
interface OrderIngestionInterface
{
    /**
     * @param array<string, mixed> $import ecommerce_order_imports row (decrypted buyer data under 'customer')
     * @param list<array<string, mixed>> $items ecommerce_order_import_items rows (product_id / variant_id from approved mappings)
     * @return string the Phase 9 reference
     */
    public function ingest(array $import, array $items): string;
}
