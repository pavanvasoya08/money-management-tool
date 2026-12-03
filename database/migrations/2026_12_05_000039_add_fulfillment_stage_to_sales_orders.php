<?php

declare(strict_types=1);

use App\Core\Database;
use App\Core\Migration;
use App\Core\Schema\Blueprint;
use App\Core\Schema\Schema;

/**
 * Phase 9B: the detailed fulfillment stage of a sales order. The Phase 9A fulfillment_status (not_started, pending,
 * partially_fulfilled, fulfilled, cancelled) is unchanged; this column adds the warehouse detail.
 */
return new class extends Migration {
    public function up(Schema $schema, Database $db): void
    {
        $schema->table('sales_orders', static function (Blueprint $t): void {
            $t->string('fulfillment_stage', 30)->default('not_started')
                ->comment('not_started, pending, picking, partially_picked, picked, packing, packed, ready_for_dispatch, partially_dispatched, dispatched, delivered, failed, cancelled');
        });
    }

    public function down(Schema $schema, Database $db): void
    {
        $schema->dropColumns('sales_orders', ['fulfillment_stage']);
    }
};
