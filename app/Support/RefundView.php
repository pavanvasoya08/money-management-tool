<?php

declare(strict_types=1);

namespace App\Support;

use App\Core\App;
use App\Services\Authorization\FieldPolicy;
use App\Services\Sales\Notes\AdjustmentNoteService;
use App\Services\Sales\Refunds\RefundPaymentService;
use App\Services\Sales\Refunds\SalesRefundService;

/** Presentation helpers for refunds and credit / debit notes (Phase 10B): status pills and the customer-name / payment-reference field rules. */
final class RefundView
{
    private const TONES = ['draft' => 'secondary', 'requested' => 'warning', 'pending_approval' => 'warning', 'approved' => 'info', 'rejected' => 'danger', 'processing' => 'primary',
        'partially_refunded' => 'info', 'refunded' => 'success', 'failed' => 'danger', 'cancelled' => 'secondary', 'reversed' => 'secondary',
        'recorded' => 'warning', 'confirmed' => 'success', 'posted' => 'success', 'credit' => 'info', 'debit' => 'warning'];

    public static function pill(string $key, ?string $label = null): string
    {
        return '<span class="badge rounded-pill badge-soft-' . (self::TONES[$key] ?? 'secondary') . '">' . e($label ?? ucfirst(str_replace('_', ' ', $key))) . '</span>';
    }

    public static function status(string $s): string
    {
        return self::pill($s, SalesRefundService::STATUSES[$s] ?? null);
    }

    public static function payment(string $s): string
    {
        return self::pill($s, ['recorded' => 'Awaiting confirmation'] [$s] ?? RefundPaymentService::STATUSES[$s] ?? null);
    }

    public static function note(string $s): string
    {
        return self::pill($s, AdjustmentNoteService::STATUSES[$s] ?? null);
    }

    /** A computed amount in paise. */
    public static function money(int $paise): string
    {
        return e(Money::format($paise));
    }

    /** A stored DECIMAL amount (string, or int / float as SQLite returns whole and fractional values). */
    public static function amount(mixed $stored): string
    {
        return e(Money::format(Money::fromDb($stored)));
    }

    /** Customer name under the module's customer_name field rule. @param array<string, mixed> $user */
    public static function customer(array $user, mixed $name, string $module = SalesRefundService::MODULE): string
    {
        $name = (string) ($name ?? '');
        if ($name === '') {
            return '—';
        }
        $a = App::fields()->access($user, $module, 'customer_name');
        if (!$a->canView()) {
            return 'Customer (hidden)';
        }
        return $a->showsRealValue() ? $name : FieldPolicy::mask($name, App::fields()->maskType($module, 'customer_name'));
    }

    /** A payment reference (UTR, refund id) under the payment_reference field rule. @param array<string, mixed> $user */
    public static function reference(array $user, mixed $ref): string
    {
        $ref = (string) ($ref ?? '');
        if ($ref === '') {
            return '—';
        }
        $a = App::fields()->access($user, SalesRefundService::MODULE, 'payment_reference');
        if (!$a->canView()) {
            return '(hidden)';
        }
        return $a->showsRealValue() ? $ref : FieldPolicy::mask($ref, App::fields()->maskType(SalesRefundService::MODULE, 'payment_reference'));
    }
}
