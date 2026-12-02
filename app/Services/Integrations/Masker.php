<?php

declare(strict_types=1);

namespace App\Services\Integrations;

/**
 * Removes secrets and personal data before anything reaches a log, an error message or the screen:
 * authorization headers, access / refresh tokens, API keys and secrets, signatures, OAuth codes, and buyer
 * contact data (names, e-mail, phone, addresses). Query strings are dropped from logged endpoints.
 */
final class Masker
{
    private const SECRET_KEYS = '/(token|secret|passw|signature|hmac|authorization|api[_-]?key|consumer[_-]?(key|secret)|client[_-]?secret|^code$|spapi_oauth_code|cookie|credential|private)/i';
    private const PII_KEYS = '/^(email|e-mail|phone|mobile|buyer|buyer[_-]?.*|recipient|customer|first[_-]?name|last[_-]?name|full[_-]?name|address\d?|address[_-]?line.*|street.*|delivery[_-]?address|shipping[_-]?address|billing[_-]?address|billing|shipping|company|name)$/i';
    private const TOKEN_PATTERNS = [
        '/Bearer\s+[A-Za-z0-9._~+\/=-]+/i' => 'Bearer ***',
        '/\b(shpat|shpua|shpca|shppa|shpss)_[A-Za-z0-9]+/' => '$1_***',
        '/\bAtz[ar]\|[A-Za-z0-9|_\-]+/' => 'Atz*|***',
        '/\bck_[A-Fa-f0-9]{20,}/' => 'ck_***',
        '/\bcs_[A-Fa-f0-9]{20,}/' => 'cs_***',
    ];

    /** @param array<string, string> $headers @return array<string, string> */
    public static function headers(array $headers): array
    {
        $out = [];
        foreach ($headers as $k => $v) {
            $out[(string) $k] = preg_match(self::SECRET_KEYS, (string) $k) || preg_match('/^x-amz-access-token$/i', (string) $k) ? '***' : self::text((string) $v);
        }
        return $out;
    }

    /** Recursively mask an array (request / response bodies). */
    public static function data(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 12) {
            return '…';
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                if (is_string($k) && preg_match(self::SECRET_KEYS, $k)) {
                    $out[$k] = '***';
                } elseif (is_string($k) && preg_match(self::PII_KEYS, $k)) {
                    $out[$k] = $v === null || $v === '' ? $v : '[redacted]';
                } else {
                    $out[$k] = self::data($v, $depth + 1);
                }
            }
            return $out;
        }
        return is_string($value) ? self::text($value) : $value;
    }

    public static function text(string $value): string
    {
        foreach (self::TOKEN_PATTERNS as $re => $rep) {
            $value = (string) preg_replace($re, $rep, $value);
        }
        return mb_substr($value, 0, 2000);
    }

    /** Host + path only. Query strings may carry codes, tokens or HMACs. */
    public static function endpoint(string $url): string
    {
        $p = parse_url($url);
        return mb_substr(($p['host'] ?? '') . ($p['path'] ?? ''), 0, 255);
    }
}
