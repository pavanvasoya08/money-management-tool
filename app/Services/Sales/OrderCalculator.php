<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Exceptions\ValidationException;
use App\Support\Money;
use App\Support\Percent;
use App\Support\Qty;

/**
 * Pure, exact order arithmetic. Money is in paise, quantities are Qty-scaled, rates are Percent units (1 % = 10 000).
 * Every product of two numbers is rounded once, half away from zero (Qty::mulDiv) — no floating point.
 *
 * Per line:  gross = qty × unit price; line discount (percent of gross or fixed, ≤ gross); share of the order discount
 *            (allocated by net value, remainder on the last line); then tax:
 *            - prices exclusive of GST: taxable = net, GST = taxable × rate, cess = taxable × cess rate;
 *            - prices inclusive of GST: taxable = net × 100 / (100 + rate + cess), the rest is GST + cess.
 *            Intra-state GST is split into CGST and SGST (CGST takes an odd paisa), inter-state is IGST.
 * Header:    totals of the lines + shipping + other charges, then the configured round-off.
 * The result always reconciles: Σ line totals + charges + round-off = grand total (checked before returning).
 *
 * Shipping and other charges are added without tax in Phase 9A; tax on charges belongs to the Phase 13 tax engine.
 */
final class OrderCalculator
{
    /**
     * @param list<array{quantity: int, unit_price: int, discount_type: string, discount_percent: ?int, discount_amount: int,
     *                   applicability: string, rate: int, cess: int, inclusion: string}> $lines
     * @param array{discount_type: string, discount_percent: ?int, discount_amount: int, shipping: int, other: int, supply: string, rounding: string} $order
     * @return array{lines: list<array<string, mixed>>, totals: array<string, int>, details: array<string, mixed>}
     */
    public static function calculate(array $lines, array $order): array
    {
        $out = [];
        $netSum = 0;
        foreach ($lines as $i => $l) {
            $n = $i + 1;
            if ($l['quantity'] <= 0) {
                throw ValidationException::withMessage("items.{$n}.quantity", "Line {$n}: the quantity must be greater than 0.");
            }
            if ($l['unit_price'] < 0) {
                throw ValidationException::withMessage("items.{$n}.unit_price", "Line {$n}: the price cannot be negative.");
            }
            $gross = Qty::mulDiv($l['quantity'], $l['unit_price'], Qty::SCALE);
            $disc = match ($l['discount_type']) {
                'percent' => Qty::mulDiv($gross, (int) $l['discount_percent'], Percent::HUNDRED),
                'amount' => $l['discount_amount'],
                default => 0,
            };
            if ($l['discount_type'] === 'percent' && ((int) $l['discount_percent'] < 0 || (int) $l['discount_percent'] > Percent::HUNDRED)) {
                throw ValidationException::withMessage("items.{$n}.discount", "Line {$n}: a percentage discount must be between 0 and 100.");
            }
            if ($disc < 0 || $disc > $gross) {
                throw ValidationException::withMessage("items.{$n}.discount", "Line {$n}: the discount cannot be negative or larger than the line value (" . Money::format($gross) . ').');
            }
            $out[] = ['gross' => $gross, 'discount' => $disc, 'net' => $gross - $disc] + $l;
            $netSum += $gross - $disc;
        }
        $orderDisc = match ($order['discount_type']) {
            'percent' => Qty::mulDiv($netSum, (int) $order['discount_percent'], Percent::HUNDRED),
            'amount' => $order['discount_amount'],
            default => 0,
        };
        if ($order['discount_type'] === 'percent' && ((int) $order['discount_percent'] < 0 || (int) $order['discount_percent'] > Percent::HUNDRED)) {
            throw ValidationException::withMessage('order_discount_value', 'An order discount percentage must be between 0 and 100.');
        }
        if ($orderDisc < 0 || $orderDisc > $netSum) {
            throw ValidationException::withMessage('order_discount_value', 'The order discount cannot be negative or larger than the items after their discounts (' . Money::format($netSum) . ').');
        }
        if ($order['shipping'] < 0 || $order['other'] < 0) {
            throw ValidationException::withMessage('shipping_charges', 'Charges cannot be negative.');
        }
        // Allocate the order discount by net value; the last line takes the remainder so the shares add up exactly.
        $left = $orderDisc;
        $last = count($out) - 1;
        foreach ($out as $i => &$l) {
            $share = $i === $last ? $left : ($netSum === 0 ? 0 : Qty::mulDiv($orderDisc, $l['net'], $netSum));
            $share = min($share, $l['net'], $left);
            $l['order_share'] = $share;
            $left -= $share;
        }
        unset($l);
        if ($left !== 0) { // only possible when rounding pushed shares above a line's value: put the rest where it fits
            foreach ($out as &$l) {
                $room = $l['net'] - $l['order_share'];
                $take = min($room, $left);
                $l['order_share'] += $take;
                $left -= $take;
            }
            unset($l);
        }
        $t = ['total_quantity' => 0, 'items_gross' => 0, 'item_discount_total' => 0, 'order_discount_amount' => $orderDisc, 'taxable_total' => 0, 'cgst_total' => 0, 'sgst_total' => 0,
            'igst_total' => 0, 'cess_total' => 0, 'tax_total' => 0, 'lines_total' => 0, 'shipping_charges' => $order['shipping'], 'other_charges' => $order['other']];
        foreach ($out as &$l) {
            $value = $l['net'] - $l['order_share'];
            $taxed = $l['applicability'] === 'taxable';
            $rate = $taxed ? $l['rate'] : 0;
            $cessRate = $taxed ? $l['cess'] : 0;
            if ($l['inclusion'] === 'inclusive' && $rate + $cessRate > 0) {
                $taxable = Qty::mulDiv($value, Percent::HUNDRED, Percent::HUNDRED + $rate + $cessRate);
                $allTax = $value - $taxable;
                $gst = $cessRate === 0 ? $allTax : min($allTax, Qty::mulDiv($taxable, $rate, Percent::HUNDRED));
                $cess = $allTax - $gst;
            } else {
                $taxable = $value;
                $gst = Qty::mulDiv($taxable, $rate, Percent::HUNDRED);
                $cess = Qty::mulDiv($taxable, $cessRate, Percent::HUNDRED);
            }
            $split = [];
            if ($gst > 0 || $rate > 0) {
                if ($order['supply'] === 'intra_state') {
                    $cgst = intdiv($gst, 2) + $gst % 2;
                    $split['cgst'] = ['rate' => intdiv($rate, 2), 'amount' => $cgst];
                    $split['sgst'] = ['rate' => $rate - intdiv($rate, 2), 'amount' => $gst - $cgst];
                } else {
                    $split['igst'] = ['rate' => $rate, 'amount' => $gst];
                }
            }
            if ($cess > 0 || $cessRate > 0) {
                $split['cess'] = ['rate' => $cessRate, 'amount' => $cess];
            }
            $l += ['value' => $value, 'taxable' => $taxable, 'gst' => $gst, 'cess_amount' => $cess, 'tax' => $gst + $cess, 'total' => $taxable + $gst + $cess, 'split' => $split];
            $t['total_quantity'] += $l['quantity'];
            $t['items_gross'] += $l['gross'];
            $t['item_discount_total'] += $l['discount'];
            $t['taxable_total'] += $taxable;
            foreach ($split as $type => $s) {
                $t[$type . '_total'] += $s['amount'];
            }
            $t['tax_total'] += $gst + $cess;
            $t['lines_total'] += $l['total'];
        }
        unset($l);
        $sub = $t['lines_total'] + $order['shipping'] + $order['other'];
        $round = $order['rounding'] === 'nearest_rupee' ? Qty::mulDiv($sub, 1, 100) * 100 - $sub : 0;
        $t['round_off'] = $round;
        $t['grand_total'] = $sub + $round;
        // Reconciliation: header = items.
        if ($t['items_gross'] - $t['item_discount_total'] - $orderDisc !== array_sum(array_column($out, 'value'))
            || $t['taxable_total'] + $t['tax_total'] !== $t['lines_total']
            || $t['cgst_total'] + $t['sgst_total'] + $t['igst_total'] + $t['cess_total'] !== $t['tax_total']) {
            throw new \LogicException('Order totals do not reconcile.');
        }
        return ['lines' => $out, 'totals' => $t, 'details' => [
            'method' => 'Exact integer arithmetic in paise; each product rounded once, half away from zero.',
            'supply' => $order['supply'], 'rounding' => $order['rounding'], 'order_discount' => ['type' => $order['discount_type'], 'amount' => $orderDisc, 'allocation' => 'by net line value'],
            'charges_tax' => 'Shipping and other charges are not taxed in Phase 9A.',
        ]];
    }
}
