<?php

declare(strict_types=1);

namespace App\Support;

/** Rupee amounts in words with the Indian system (thousand, lakh, crore): 123456.50 → "Rupees One Lakh Twenty-Three Thousand Four Hundred Fifty-Six and Fifty Paise Only". */
final class AmountInWords
{
    private const ONES = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen',
        'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
    private const TENS = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

    public static function inr(int $paise): string
    {
        $neg = $paise < 0;
        $paise = abs($paise);
        $rupees = intdiv($paise, 100);
        $p = $paise % 100;
        $words = $rupees === 0 ? 'Zero' : self::indian($rupees);
        return ($neg ? 'Minus ' : '') . 'Rupees ' . $words . ($p > 0 ? ' and ' . self::below100($p) . ' Paise' : '') . ' Only';
    }

    private static function indian(int $n): string
    {
        $parts = [];
        foreach ([[10000000, 'Crore'], [100000, 'Lakh'], [1000, 'Thousand'], [100, 'Hundred']] as [$unit, $name]) {
            if ($n >= $unit) {
                $q = intdiv($n, $unit);
                $parts[] = ($unit === 10000000 && $q >= 100 ? self::indian($q) : self::below100($q)) . ' ' . $name;
                $n %= $unit;
            }
        }
        if ($n > 0) {
            $parts[] = self::below100($n);
        }
        return implode(' ', $parts);
    }

    private static function below100(int $n): string
    {
        if ($n < 20) {
            return self::ONES[$n];
        }
        return self::TENS[intdiv($n, 10)] . ($n % 10 > 0 ? '-' . self::ONES[$n % 10] : '');
    }
}
