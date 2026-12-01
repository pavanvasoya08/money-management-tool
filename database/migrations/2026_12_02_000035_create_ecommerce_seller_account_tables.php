<?php

declare(strict_types=1);

use App\Core\Database;
use App\Core\Migration;
use App\Core\Schema\Blueprint;
use App\Core\Schema\Schema;

/**
 * Phase 8B — Seller Account Management.
 *
 * A seller account is one store / seller registration on a Phase 8A platform (Amazon account 1,
 * Amazon account 2, Flipkart account 1, own web store …). A platform can have any number of them.
 * Accounts are never deleted, only archived, so orders (9), returns and settlements (10) can always
 * point back to them.
 *
 * Mappings reuse Phase 4 GST registrations and business activities, Phase 3 partners and Phase 7
 * warehouses; they are effective-dated defaults / permitted scopes — never ownership or profit sharing.
 *
 * Credentials (API keys, secrets, tokens, client / merchant IDs) are stored only as AES-256-GCM
 * ciphertext encrypted with CREDENTIALS_KEY from the environment (never in the database). The table
 * holds a masked hint and metadata; revoked and rotated versions have their ciphertext erased.
 * Nothing here connects to a marketplace (Phase 8C).
 */
return new class extends Migration {
    public function up(Schema $schema, Database $db): void
    {
        $audit = static function (Blueprint $t): void {
            $t->foreignId('created_by', 'users', 'id', 'SET NULL')->nullable();
            $t->foreignId('updated_by', 'users', 'id', 'SET NULL')->nullable();
            $t->timestamps();
        };

        $schema->create('ecommerce_seller_accounts', static function (Blueprint $t) use ($audit): void {
            $t->id();
            $t->char('uuid', 36)->comment('Stable identifier for integrations, orders, returns and settlements');
            $t->string('account_code', 30);
            $t->string('name', 150);
            $t->string('display_name', 150)->nullable();
            $t->foreignId('platform_id', 'ecommerce_platforms', 'id', 'RESTRICT');
            $t->string('external_seller_id', 100)->nullable()->comment('Seller / merchant / store ID given by the platform');
            $t->boolean('external_id_shared')->default(false)->comment('1 = the platform reuses this ID across accounts (e.g. one merchant, several regions)');
            $t->string('store_name', 150)->nullable();
            $t->string('store_url', 255)->nullable();
            $t->char('country', 2)->default('IN');
            $t->string('region', 100)->nullable();
            $t->char('currency', 3)->default('INR');
            $t->char('business_currency', 3)->default('INR');
            $t->string('time_zone', 64)->default('Asia/Kolkata');
            $t->date('opening_date')->nullable();
            $t->text('internal_description')->nullable();
            $t->text('notes')->nullable();
            $t->foreignId('default_gst_registration_id', 'gst_registrations', 'id', 'RESTRICT')->nullable();
            $t->foreignId('default_warehouse_id', 'warehouses', 'id', 'RESTRICT')->nullable();
            $t->string('order_prefix', 12)->nullable();
            $t->string('invoice_prefix', 12)->nullable();
            $t->enum('account_status', ['under_setup', 'pending_approval', 'active', 'inactive', 'archived'])->default('under_setup');
            $t->string('status_reason', 255)->nullable();
            $t->enum('connection_status', ['not_configured', 'configuration_required', 'ready_for_integration', 'connected', 'disconnected',
                'authentication_failed', 'credentials_expired', 'suspended', 'disabled'])->default('not_configured')
                ->comment('Manual or derived from real data only; connected / authentication_failed need a verified integration (8C)');
            $t->string('connection_reason', 255)->nullable();
            $t->dateTime('connection_changed_at')->nullable();
            $t->foreignId('approval_request_id', 'approval_requests', 'id', 'SET NULL')->nullable();
            $t->dateTime('archived_at')->nullable();
            $t->foreignId('archived_by', 'users', 'id', 'SET NULL')->nullable();
            $audit($t);
            $t->unique('account_code', 'ux_seller_account_code');
            $t->unique('uuid', 'ux_seller_account_uuid');
            $t->index(['platform_id', 'account_status'], 'ix_seller_platform_status');
            $t->index(['platform_id', 'external_seller_id'], 'ix_seller_external_id');
            $t->index(['connection_status'], 'ix_seller_connection');
        });

        foreach ([
            'ecommerce_seller_account_gst_mappings' => ['gst_registration_id', 'gst_registrations'],
            'ecommerce_seller_account_business_mappings' => ['business_activity_id', 'gst_business_activities'],
            'ecommerce_seller_account_partner_mappings' => ['partner_id', 'partners'],
            'ecommerce_seller_account_warehouse_mappings' => ['warehouse_id', 'warehouses'],
        ] as $table => [$col, $on]) {
            $schema->create($table, static function (Blueprint $t) use ($audit, $col, $on): void {
                $t->id();
                $t->foreignId('seller_account_id', 'ecommerce_seller_accounts', 'id', 'RESTRICT');
                $t->foreignId($col, $on, 'id', 'RESTRICT');
                $t->date('effective_from');
                $t->date('effective_to')->nullable();
                $t->enum('status', ['active', 'ended'])->default('active');
                $t->string('notes', 255)->nullable();
                $t->string('end_reason', 255)->nullable();
                $audit($t);
                $t->index(['seller_account_id', 'status'], 'ix_selmap_' . $col . '_a');
                $t->index([$col, 'status'], 'ix_selmap_' . $col . '_s');
            });
        }

        $schema->create('ecommerce_seller_account_settings', static function (Blueprint $t) use ($audit): void {
            $t->id();
            $t->foreignId('seller_account_id', 'ecommerce_seller_accounts', 'id', 'RESTRICT');
            $t->string('setting_key', 60);
            $t->string('value', 255)->nullable();
            $audit($t);
            $t->unique(['seller_account_id', 'setting_key'], 'ux_seller_setting');
        });

        $schema->create('ecommerce_seller_account_credentials', static function (Blueprint $t) use ($audit): void {
            $t->id();
            $t->char('uuid', 36)->comment('Bound into the encryption (additional authenticated data), so ciphertext cannot be moved to another row');
            $t->foreignId('seller_account_id', 'ecommerce_seller_accounts', 'id', 'RESTRICT');
            $t->string('credential_type', 40);
            $t->string('label', 100);
            $t->text('secret_ciphertext')->nullable()->comment('AES-256-GCM, key from CREDENTIALS_KEY; erased (NULL) once rotated or revoked');
            $t->char('key_id', 16)->nullable()->comment('Fingerprint of the encryption key used (not the key)');
            $t->string('masked_hint', 24)->comment('e.g. ••••8F2A — the only part ever shown again');
            $t->unsignedInteger('secret_length');
            $t->char('fingerprint', 64)->nullable()->comment('Keyed HMAC to detect the same secret being saved twice; erased with the ciphertext');
            $t->unsignedInteger('version')->default(1);
            $t->foreignId('previous_id', 'ecommerce_seller_account_credentials', 'id', 'SET NULL')->nullable();
            $t->enum('status', ['active', 'rotated', 'revoked'])->default('active');
            $t->date('expires_at')->nullable();
            $t->dateTime('rotated_at')->nullable();
            $t->foreignId('rotated_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('revoked_at')->nullable();
            $t->foreignId('revoked_by', 'users', 'id', 'SET NULL')->nullable();
            $t->string('status_reason', 255)->nullable();
            $audit($t);
            $t->unique('uuid', 'ux_seller_credential_uuid');
            $t->index(['seller_account_id', 'status'], 'ix_seller_cred_account');
            $t->index(['status', 'expires_at'], 'ix_seller_cred_expiry');
        });

        $schema->create('ecommerce_seller_account_documents', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('seller_account_id', 'ecommerce_seller_accounts', 'id', 'RESTRICT');
            $t->string('document_type', 40)->default('other');
            $t->string('title', 150);
            $t->string('description', 500)->nullable();
            $t->string('stored_name', 100);
            $t->string('original_name', 255);
            $t->string('mime_type', 100);
            $t->unsignedBigInteger('size_bytes');
            $t->char('sha256', 64);
            $t->enum('status', ['active', 'archived'])->default('active');
            $t->string('archive_reason', 255)->nullable();
            $t->foreignId('uploaded_by', 'users', 'id', 'SET NULL')->nullable();
            $t->foreignId('archived_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('archived_at')->nullable();
            $t->timestamps();
            $t->index(['seller_account_id', 'status'], 'ix_seller_docs');
        });

        $schema->create('ecommerce_seller_account_user_assignments', static function (Blueprint $t) use ($audit): void {
            $t->id();
            $t->foreignId('seller_account_id', 'ecommerce_seller_accounts', 'id', 'RESTRICT');
            $t->foreignId('user_id', 'users', 'id', 'CASCADE');
            $t->boolean('can_edit')->default(false);
            $t->boolean('can_configure')->default(false);
            $t->boolean('can_manage_credentials')->default(false);
            $t->boolean('can_manage_documents')->default(false);
            $t->boolean('can_export')->default(false);
            $t->string('notes', 255)->nullable();
            $audit($t);
            $t->unique(['seller_account_id', 'user_id'], 'ux_seller_assignment');
            $t->index('user_id', 'ix_seller_assignment_user');
            $t->comment('Per-account access levels. Viewing comes from user_resource_assignments (resource_type seller_account), kept in sync.');
        });

        $schema->create('ecommerce_seller_account_history', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('seller_account_id', 'ecommerce_seller_accounts', 'id', 'RESTRICT');
            $t->string('event', 40);
            $t->string('from_status', 30)->nullable();
            $t->string('to_status', 30)->nullable();
            $t->json('old_values')->nullable();
            $t->json('new_values')->nullable();
            $t->string('reason', 500)->nullable();
            $t->date('effective_date')->nullable();
            $t->foreignId('actor_id', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('created_at')->nullable();
            $t->index(['seller_account_id', 'id'], 'ix_seller_history_account');
            $t->index(['event', 'id'], 'ix_seller_history_event');
        });
    }

    public function down(Schema $schema, Database $db): void
    {
        foreach (['ecommerce_seller_account_history', 'ecommerce_seller_account_user_assignments', 'ecommerce_seller_account_documents',
            'ecommerce_seller_account_credentials', 'ecommerce_seller_account_settings', 'ecommerce_seller_account_warehouse_mappings',
            'ecommerce_seller_account_partner_mappings', 'ecommerce_seller_account_business_mappings', 'ecommerce_seller_account_gst_mappings',
            'ecommerce_seller_accounts'] as $table) {
            $schema->drop($table);
        }
    }
};
