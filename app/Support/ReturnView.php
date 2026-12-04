<?php

declare(strict_types=1);

namespace App\Support;

use App\Core\App;
use App\Services\Sales\Returns\SalesReturnService;

/** Presentation helpers for sales returns (Phase 10A): status pills, outcome labels and the customer-name and value rules. */
final class ReturnView
{
    private const TONES = ['draft' => 'secondary', 'requested' => 'warning', 'pending_approval' => 'warning', 'approved' => 'info', 'rejected' => 'danger', 'pickup_scheduled' => 'info',
        'in_transit' => 'primary', 'received' => 'primary', 'under_inspection' => 'warning', 'accepted' => 'success', 'partially_accepted' => 'success', 'rejected_after_inspection' => 'danger',
        'completed' => 'success', 'cancelled' => 'secondary',
        'sellable' => 'success', 'damaged' => 'danger', 'defective' => 'danger', 'missing_parts' => 'danger', 'needs_repair' => 'warning', 'further_inspection' => 'warning',
        'non_resellable' => 'danger', 'none' => 'secondary', 'restocked' => 'success', 'reversed' => 'secondary', 'scheduled' => 'info', 'delivered' => 'success'];

    public static function pill(string $key, ?string $label = null): string
    {
        return '<span class="badge rounded-pill badge-soft-' . (self::TONES[$key] ?? 'secondary') . '">' . e($label ?? ucfirst(str_replace('_', ' ', $key))) . '</span>';
    }

    public static function status(string $s): string
    {
        return self::pill($s, SalesReturnService::STATUSES[$s] ?? null);
    }

    public static function outcome(string $o): string
    {
        return self::pill($o, SalesReturnService::OUTCOMES[$o][0] ?? null);
    }

    /** Customer name under the sales_returns.customer_name field rule (hidden / masked / visible). @param array<string, mixed> $user */
    public static function customer(array $user, mixed $name): string
    {
        $name = (string) ($name ?? '');
        if ($name === '') {
            return '—';
        }
        $a = App::fields()->access($user, SalesReturnService::MODULE, 'customer_name');
        if (!$a->canView()) {
            return 'Customer (hidden)';
        }
        return $a->showsRealValue() ? $name : \App\Services\Authorization\FieldPolicy::mask($name, App::fields()->maskType(SalesReturnService::MODULE, 'customer_name'));
    }

    /** A return value, or a dash without view_values / when the return_value field is hidden. @param array<string, mixed> $user */
    public static function value(array $user, mixed $paise): string
    {
        if (!App::gate()->allows($user, SalesReturnService::MODULE . '.view_values')) {
            return '—';
        }
        $a = App::fields()->access($user, SalesReturnService::MODULE, 'return_value');
        if (!$a->canView()) {
            return '—';
        }
        $v = is_int($paise) ? $paise : Money::fromDb($paise);
        return $a->showsRealValue() ? e(Money::format($v)) : '₹ ••••';
    }

    public static function qty(mixed $v): string
    {
        return Qty::format(Qty::fromDb($v ?? 0));
    }
}
