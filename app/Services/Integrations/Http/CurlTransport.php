<?php

declare(strict_types=1);

namespace App\Services\Integrations\Http;

use App\Core\Env;
use App\Services\Integrations\IntegrationException;

/**
 * The real network transport (cURL). HTTPS only: the protocol is restricted to HTTPS for the request AND for
 * redirects, which are not followed at all; certificates and host names are always verified. An optional CA
 * bundle can be set with INTEGRATION_CA_BUNDLE.
 */
final class CurlTransport implements Transport
{
    public function send(HttpRequest $request, int $timeoutSeconds, int $connectTimeoutSeconds): HttpResponse
    {
        $url = $request->fullUrl();
        if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') {
            throw new IntegrationException('Only HTTPS connections to marketplaces are allowed.', 'configuration', false, 'https_required');
        }
        if (!function_exists('curl_init')) {
            throw new IntegrationException('The PHP cURL extension is required for marketplace connections.', 'configuration', false, 'curl_missing');
        }
        $headers = [];
        foreach ($request->headers as $k => $v) {
            $headers[] = $k . ': ' . $v;
        }
        $responseHeaders = [];
        $ch = curl_init();
        $opts = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => strtoupper($request->method),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_TIMEOUT => max(1, $timeoutSeconds),
            CURLOPT_CONNECTTIMEOUT => max(1, $connectTimeoutSeconds),
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ];
        if (defined('CURLOPT_REDIR_PROTOCOLS')) {
            $opts[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS;
        }
        $ca = (string) Env::get('INTEGRATION_CA_BUNDLE', '');
        if ($ca !== '' && is_file($ca)) {
            $opts[CURLOPT_CAINFO] = $ca;
        }
        if ($request->body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $request->body;
        }
        curl_setopt_array($ch, $opts);
        $start = hrtime(true);
        $body = curl_exec($ch);
        $ms = (int) ((hrtime(true) - $start) / 1_000_000);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($errno !== 0 || !is_string($body)) {
            $timeout = $errno === CURLE_OPERATION_TIMEDOUT;
            // The cURL message can contain the URL (with query); keep only the error class.
            throw new IntegrationException($timeout ? 'The marketplace did not answer in time.' : 'Could not reach the marketplace (network error ' . $errno . ').',
                $timeout ? 'timeout' : 'network', true, 'curl_' . $errno);
        }
        return new HttpResponse($status, $responseHeaders, $body, $ms);
    }

    public function isFixture(): bool
    {
        return false;
    }
}
