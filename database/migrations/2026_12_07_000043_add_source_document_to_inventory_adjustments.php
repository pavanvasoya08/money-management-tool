<?php

declare(strict_types=1);

use App\Core\Database;
use App\Core\Migration;
use App\Core\Schema\Blueprint;
use App\Core\Schema\Schema;

/**
 * Phase 10A: a stock adjustment can be linked to the source record that caused it (a sales-return restock), the
 * same way inventory_entries are linked to dispatches and returns. Unique, so one source record can never post two
 * adjustments.
 */
return new class extends Migration {
    public function up(Schema $schema, Database $db): void
    {
        $schema->table('inventory_adjustments', static function (Blueprint $t): void {
            $t->string('source_document_type', 40)->nullable()->comment('e.g. sales_return_restock (Phase 10A)');
            $t->unsignedBigInteger('source_document_id')->nullable();
        });
        $schema->table('inventory_adjustments', static function (Blueprint $t): void {
            $t->unique(['source_document_type', 'source_document_id'], 'uq_inventory_adjustments_source_document');
        });
    }

    public function down(Schema $schema, Database $db): void
    {
        $schema->dropColumns('inventory_adjustments', ['source_document_type', 'source_document_id'], [], ['uq_inventory_adjustments_source_document']);
    }
};
