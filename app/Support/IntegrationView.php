<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\Integrations\AuthManager;
use App\Services\Integrations\IntegrationErrorService;
use App\Services\Integrations\IntegrationException;
use App\Services\Integrations\IntegrationService;
use App\Services\Integrations\OrderImportService;
use App\Services\Integrations\ProductMappingService;
use App\Services\Integrations\SyncJobService;
use App\Services\Integrations\AdapterRegistry;

/** Presentation helpers for the marketplace integration pages. */
final class IntegrationView
{
    private const TONES = [
        'draft' => 'info', 'active' => 'success', 'paused' => 'warning', 'archived' => 'secondary',
        'not_connected' => 'secondary', 'connected' => 'success', 'disconnected' => 'warning', 'authentication_failed' => 'danger', 'error' => 'danger',
        'pending' => 'info', 'processing' => 'primary', 'completed' => 'success', 'partially_completed' => 'warning', 'failed' => 'danger', 'retry_scheduled' => 'warning', 'cancelled' => 'secondary',
        'succeeded' => 'success', 'skipped' => 'secondary', 'pushed' => 'success', 'unchanged' => 'secondary', 'conflict' => 'warning',
        'suggested' => 'info', 'pending_approval' => 'warning', 'approved' => 'success', 'rejected' => 'secondary', 'ended' => 'secondary',
        'pending_ingestion' => 'info', 'ingested' => 'success', 'needs_review' => 'warning', 'ignored' => 'secondary',
        'open' => 'danger', 'resolved' => 'success', 'permanent' => 'danger', 'resolved_erp' => 'success', 'resolved_marketplace' => 'success', 'dismissed' => 'secondary',
        'healthy' => 'success', 'degraded' => 'warning', 'down' => 'danger', 'unknown' => 'secondary',
        'not_authorized' => 'secondary', 'authorized' => 'success', 'refresh_required' => 'warning', 'expired' => 'danger', 'revoked' => 'secondary',
        'queued' => 'info', 'processed' => 'success', 'accepted' => 'success', 'duplicate' => 'secondary', 'invalid_signature' => 'danger', 'stale' => 'warning',
        'unknown_endpoint' => 'danger', 'disabled' => 'warning', 'unsupported' => 'secondary', 'malformed' => 'danger', 'ping' => 'info',
        'info' => 'secondary', 'warning' => 'warning',
    ];

    public static function pill(string $key, ?string $label = null): string
    {
        return '<span class="badge rounded-pill badge-soft-' . (self::TONES[$key] ?? 'secondary') . '">' . e($label ?? ucfirst(str_replace('_', ' ', $key))) . '</span>';
    }

    public static function status(string $s): string
    {
        return self::pill($s, IntegrationService::STATUSES[$s] ?? null);
    }

    public static function connection(string $s): string
    {
        return self::pill($s, IntegrationService::CONNECTION[$s] ?? null);
    }

    public static function job(string $s): string
    {
        return self::pill($s, SyncJobService::STATUSES[$s] ?? null);
    }

    public static function mapping(string $s): string
    {
        return self::pill($s, ProductMappingService::STATUSES[$s] ?? null);
    }

    public static function order(string $s): string
    {
        return self::pill($s, OrderImportService::STATUSES[$s] ?? null);
    }

    public static function error(string $s): string
    {
        return self::pill($s, IntegrationErrorService::STATUSES[$s] ?? null);
    }

    public static function auth(?string $s): string
    {
        return self::pill((string) $s, AuthManager::STATUSES[(string) $s] ?? 'Not authorized');
    }

    public static function category(?string $c): string
    {
        return $c === null || $c === '' ? '' : '<span class="badge text-bg-light border">' . e(IntegrationException::CATEGORIES[$c] ?? $c) . '</span>';
    }

    /** "Test fixture" badge — fixture data is never presented as a real marketplace. */
    public static function env(string $env): string
    {
        return match ($env) {
            'fixture' => '<span class="badge rounded-pill badge-soft-danger" title="Recorded test responses — not a real marketplace">Test fixture</span>',
            'sandbox' => '<span class="badge rounded-pill badge-soft-info">Sandbox</span>',
            default => '',
        };
    }

    public static function adapter(string $key): string
    {
        return AdapterRegistry::has($key) ? AdapterRegistry::get($key)->name() : $key;
    }

    public static function qty(mixed $v): string
    {
        return $v === null || $v === '' ? '—' : Qty::format(Qty::fromDb($v));
    }

    public static function money(mixed $v, ?string $currency): string
    {
        if ($v === null || $v === '') {
            return '—';
        }
        return e(Money::format(Money::fromDb($v), $currency === null || $currency === '' || $currency === 'INR' ? '₹' : $currency . ' '));
    }

    public static function when(?string $utc): string
    {
        return $utc === null || $utc === '' ? '<span class="text-secondary">—</span>' : e(format_datetime($utc));
    }
}
