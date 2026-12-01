<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\Ecommerce\SellerAccountService;

/** Presentation helpers for seller account pages. */
final class SellerView
{
    private const TONES = [
        'under_setup' => 'info', 'pending_approval' => 'warning', 'active' => 'success', 'inactive' => 'warning', 'archived' => 'secondary',
        'not_configured' => 'secondary', 'configuration_required' => 'warning', 'ready_for_integration' => 'info', 'connected' => 'success', 'disconnected' => 'warning',
        'authentication_failed' => 'danger', 'credentials_expired' => 'danger', 'suspended' => 'danger', 'disabled' => 'secondary',
        'rotated' => 'secondary', 'revoked' => 'secondary',
    ];

    public static function status(string $s): string
    {
        return self::pill($s, SellerAccountService::STATUSES[$s] ?? ucfirst(str_replace('_', ' ', $s)));
    }

    public static function connection(string $s): string
    {
        return self::pill($s, SellerAccountService::CONNECTION[$s] ?? ucfirst(str_replace('_', ' ', $s)));
    }

    public static function pill(string $key, string $label): string
    {
        return '<span class="badge rounded-pill badge-soft-' . (self::TONES[$key] ?? 'secondary') . '">' . e($label) . '</span>';
    }

    /** Expiry date with a warning tone when close or past. */
    public static function expiry(?string $date): string
    {
        if ($date === null || $date === '') {
            return '<span class="text-secondary">No expiry</span>';
        }
        $today = BusinessDate::today();
        $tone = $date < $today ? 'text-danger fw-semibold' : ($date <= BusinessDate::addDays($today, SellerAccountService::warningDays()) ? 'text-warning-emphasis fw-semibold' : '');
        return '<span class="' . $tone . '">' . e(BusinessDate::format($date)) . ($date < $today ? ' · expired' : '') . '</span>';
    }

    /** "60 %" setup progress. @param array{percent: int, complete: bool} $r */
    public static function readiness(array $r): string
    {
        return EcommerceView::readiness($r);
    }
}
