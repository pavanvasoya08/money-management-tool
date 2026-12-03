<?php

declare(strict_types=1);

namespace App\Support;

use App\Core\App;
use App\Services\Authorization\FieldPolicy;
use App\Services\Sales\SalesOrderService;

/**
 * Presentation helpers for sales orders, including the customer-data rules:
 *  - names need sales_orders.view_customer_details;
 *  - phone, e-mail and address need sales_orders.view_customer_sensitive_fields AND a field rule that shows the
 *    real value; otherwise they are masked (or hidden when the field rule hides them).
 */
final class SalesView
{
    private const TONES = ['draft' => 'secondary', 'pending_confirmation' => 'warning', 'confirmed' => 'primary', 'on_hold' => 'warning', 'processing' => 'info',
        'ready_for_fulfillment' => 'info', 'partially_fulfilled' => 'info', 'fulfilled' => 'success', 'cancelled' => 'secondary', 'rejected' => 'danger',
        'unpaid' => 'secondary', 'partially_paid' => 'warning', 'paid' => 'success', 'payment_pending' => 'warning', 'failed' => 'danger', 'refunded' => 'secondary', 'partially_refunded' => 'secondary',
        'not_started' => 'secondary', 'pending' => 'warning', 'reserved' => 'success', 'planned' => 'info', 'released' => 'secondary', 'not_reserved' => 'secondary',
        'calculated' => 'success', 'review_required' => 'danger', 'overridden' => 'warning', 'open' => 'danger', 'resolved' => 'success', 'ignored' => 'secondary',
        'created' => 'success', 'already_imported' => 'secondary', 'update_recorded' => 'info', 'exception' => 'warning', 'active' => 'success', 'inactive' => 'secondary', 'merged' => 'secondary',
        // Phase 9B
        'pending_approval' => 'warning', 'approved' => 'info', 'posted' => 'success', 'reversed' => 'secondary', 'verified' => 'success', 'open' => 'info', 'picking' => 'info', 'partially_picked' => 'warning',
        'picked' => 'primary', 'packing' => 'info', 'packed' => 'primary', 'ready_for_dispatch' => 'primary', 'partially_dispatched' => 'warning', 'dispatched' => 'success', 'delivered' => 'success',
        'label_created' => 'secondary', 'ready_for_pickup' => 'info', 'picked_up' => 'primary', 'in_transit' => 'primary', 'out_for_delivery' => 'info', 'delivery_failed' => 'danger', 'rto_initiated' => 'danger',
        'returned_to_origin' => 'danger', 'lost' => 'danger', 'expired_pending' => 'warning', 'expired_approved' => 'warning', 'review_required_invoice' => 'danger'];

    public static function pill(string $key, ?string $label = null): string
    {
        return '<span class="badge rounded-pill badge-soft-' . (self::TONES[$key] ?? 'secondary') . '">' . e($label ?? ucfirst(str_replace('_', ' ', $key))) . '</span>';
    }

    public static function status(string $s): string
    {
        return self::pill($s, SalesOrderService::STATUSES[$s] ?? null);
    }

    public static function payment(string $s): string
    {
        return self::pill($s, SalesOrderService::PAYMENT[$s] ?? null);
    }

    public static function fulfillment(string $s): string
    {
        return self::pill($s, SalesOrderService::FULFILLMENT[$s] ?? null);
    }

    public static function money(mixed $v, string $currency = 'INR'): string
    {
        return e(Money::format(Money::fromDb($v), $currency === 'INR' ? '₹' : $currency . ' '));
    }

    public static function qty(mixed $v): string
    {
        return e(Qty::format(Qty::fromDb($v)));
    }

    public static function rate(mixed $v): string
    {
        return e(Percent::format(Percent::fromDb($v)));
    }

    /** An amount that follows another module's amount field rule (e.g. sales_invoices.invoice_amount). @param array<string, mixed> $user */
    public static function amountFor(array $user, string $module, string $field, mixed $v, string $currency = 'INR'): string
    {
        $a = App::fields()->access($user, $module, $field);
        return $a->showsRealValue() ? self::money($v, $currency) : ($a->canView() ? '₹ ••••••' : '');
    }

    /** @param array<string, mixed> $user */
    public static function canSeeSensitive(array $user, string $field): bool
    {
        return App::gate()->allows($user, SalesOrderService::MODULE . '.view_customer_sensitive_fields')
            && App::fields()->access($user, SalesOrderService::MODULE, $field)->showsRealValue();
    }

    /** A customer value as the user may see it: real, masked, or '' (hidden). @param array<string, mixed> $user */
    public static function customer(array $user, string $field, mixed $value): string
    {
        $value = (string) ($value ?? '');
        if ($value === '') {
            return '';
        }
        if ($field === 'customer_name') {
            return App::gate()->allows($user, SalesOrderService::MODULE . '.view_customer_details') && App::fields()->access($user, SalesOrderService::MODULE, 'customer_name')->canView()
                ? $value : 'Customer (hidden)';
        }
        if ($field === 'customer_gstin') {
            return App::gate()->allows($user, SalesOrderService::MODULE . '.view_customer_details') && App::fields()->access($user, SalesOrderService::MODULE, 'customer_gstin')->canView() ? $value : '••••••••';
        }
        if (self::canSeeSensitive($user, $field)) {
            return $value;
        }
        if (!App::fields()->access($user, SalesOrderService::MODULE, $field)->canView()) {
            return '';
        }
        return FieldPolicy::mask($value, match ($field) { 'customer_phone' => 'phone', 'customer_email' => 'email', default => 'full' });
    }

    /** Address snapshot (JSON) as text, subject to the address rule. @param array<string, mixed> $user */
    public static function address(array $user, ?string $json): string
    {
        $a = (array) json_decode((string) $json, true);
        if ($a === []) {
            return '';
        }
        $city = trim(implode(', ', array_filter([$a['city'] ?? null, $a['state_name'] ?? null, $a['pin_code'] ?? null])));
        if (!self::canSeeSensitive($user, 'customer_address')) {
            return App::fields()->access($user, SalesOrderService::MODULE, 'customer_address')->canView() ? ($a['state_name'] ?? '') . ' (address masked)' : '';
        }
        return trim(implode(', ', array_filter([$a['contact_name'] ?? null, $a['line1'] ?? null, $a['line2'] ?? null, $city, ($a['country'] ?? 'IN') !== 'IN' ? $a['country'] : null])));
    }

    /** The order amount follows the order_amount field rule. @param array<string, mixed> $user */
    public static function amount(array $user, mixed $v, string $currency = 'INR'): string
    {
        $a = App::fields()->access($user, SalesOrderService::MODULE, 'order_amount');
        return $a->showsRealValue() ? self::money($v, $currency) : ($a->canView() ? '₹ ••••••' : '');
    }
}
