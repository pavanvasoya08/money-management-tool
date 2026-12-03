<?php

declare(strict_types=1);

use App\Core\Database;
use App\Core\Migration;
use App\Core\Schema\Blueprint;
use App\Core\Schema\Schema;

/**
 * Phase 9C — Sales Analytics, Reports & Integration.
 *
 * Analytics read the existing Phase 9A / 9B records (orders, items, invoices, dispatches, shipments) and the Phase 7
 * stock movements; no order, invoice, customer or sales figure is copied. These tables only hold report settings
 * and logs: saved filters per user, report schedules and their recipients, report execution history (including
 * the files produced for each recipient) and internal data-consistency check runs.
 */
return new class extends Migration {
    private const TABLES = ['sales_data_reconciliation_logs', 'sales_report_execution_logs', 'sales_report_schedule_recipients', 'sales_report_schedules', 'sales_report_saved_filters'];

    public function up(Schema $schema, Database $db): void
    {
        $schema->create('sales_report_saved_filters', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('user_id', 'users', 'id', 'CASCADE');
            $t->string('report_key', 40)->comment('dashboard, trends, a report key …');
            $t->string('name', 100);
            $t->text('filters')->comment('JSON of the allowed filter keys only');
            $t->boolean('is_default')->default(false)->comment('Applied when the report is opened without filters');
            $t->timestamps();
            $t->unique(['user_id', 'report_key', 'name'], 'ux_sales_saved_filter');
            $t->index(['user_id', 'report_key'], 'ix_sales_saved_filter_user');
        });
        $schema->create('sales_report_schedules', static function (Blueprint $t): void {
            $t->id();
            $t->string('name', 100);
            $t->string('report_key', 40);
            $t->enum('period', ['previous_day', 'previous_week', 'previous_month', 'previous_quarter', 'previous_fy', 'last_7_days', 'last_30_days', 'month_to_date']);
            $t->enum('frequency', ['daily', 'weekly', 'monthly', 'quarterly']);
            $t->unsignedInteger('run_day')->nullable()->comment('Weekly: 1 (Mon) – 7 (Sun); monthly / quarterly: day 1 – 28');
            $t->unsignedInteger('run_hour')->default(7)->comment('Business-time hour 0 – 23');
            $t->enum('format', ['csv', 'xlsx', 'pdf'])->default('pdf');
            $t->text('filters')->nullable()->comment('JSON business filters (the period sets the dates)');
            $t->boolean('email_notice')->default(false)->comment('Send a notice e-mail (no data) when a real mail service is configured');
            $t->enum('status', ['active', 'inactive'])->default('active');
            $t->dateTime('next_run_at')->nullable()->comment('UTC');
            $t->dateTime('last_run_at')->nullable();
            $t->string('last_status', 20)->nullable();
            $t->foreignId('created_by', 'users', 'id', 'SET NULL')->nullable();
            $t->foreignId('updated_by', 'users', 'id', 'SET NULL')->nullable();
            $t->timestamps();
            $t->index(['status', 'next_run_at'], 'ix_sales_schedule_due');
        });
        $schema->create('sales_report_schedule_recipients', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('schedule_id', 'sales_report_schedules', 'id', 'CASCADE');
            $t->foreignId('user_id', 'users', 'id', 'CASCADE');
            $t->dateTime('created_at')->nullable();
            $t->unique(['schedule_id', 'user_id'], 'ux_sales_schedule_recipient');
        });
        $schema->create('sales_report_execution_logs', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('schedule_id', 'sales_report_schedules', 'id', 'SET NULL')->nullable();
            $t->string('report_key', 40);
            $t->enum('trigger_type', ['export', 'print', 'scheduled', 'run_now']);
            $t->foreignId('user_id', 'users', 'id', 'SET NULL')->nullable()->comment('Who ran it / the recipient it was produced for');
            $t->string('format', 10);
            $t->date('period_from')->nullable();
            $t->date('period_to')->nullable();
            $t->text('filters')->nullable();
            $t->unsignedInteger('row_count')->default(0);
            $t->enum('status', ['success', 'failed', 'skipped']);
            $t->string('message', 500)->nullable();
            $t->string('stored_name', 120)->nullable()->comment('File in the secure store, readable only by user_id');
            $t->unsignedInteger('size_bytes')->nullable();
            $t->string('sha256', 64)->nullable();
            $t->boolean('email_sent')->default(false);
            $t->dateTime('created_at')->nullable();
            $t->index(['user_id', 'created_at'], 'ix_sales_report_log_user');
            $t->index(['schedule_id', 'created_at'], 'ix_sales_report_log_schedule');
        });
        $schema->create('sales_data_reconciliation_logs', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('run_by', 'users', 'id', 'SET NULL')->nullable();
            $t->date('period_from')->nullable();
            $t->date('period_to')->nullable();
            $t->text('results')->comment('JSON: check key → issue count');
            $t->unsignedInteger('issue_count')->default(0);
            $t->enum('status', ['clean', 'issues']);
            $t->dateTime('created_at')->nullable();
            $t->index(['created_at'], 'ix_sales_recon_created');
        });
    }

    public function down(Schema $schema, Database $db): void
    {
        foreach (self::TABLES as $t) {
            $schema->drop($t);
        }
    }
};
