<?php

declare(strict_types=1);

namespace App\Services\Integrations\Http;

use App\Core\Database;
use App\Services\Integrations\IntegrationException;
use App\Services\Integrations\IntegrationLogger;
use App\Services\Integrations\Masker;
use Closure;

/**
 * The single way the ERP talks to a marketplace.
 *
 * - HTTPS only (checked here and again by the transport); fixed timeouts; a clear user agent.
 * - Respects rate limits: honours Retry-After on 429, stores a "throttled until" time on the connection and
 *   refuses to call again before it — the job is rescheduled instead (never bypass API restrictions).
 * - Retries transient failures (network errors, timeouts, 5xx, short 429 waits) with exponential backoff and
 *   jitter, at most MAX_ATTEMPTS times inside one call. Longer waits are left to the job scheduler.
 * - Logs every call (method, host + path, status, duration) with secrets and buyer data masked, and keeps the
 *   connection health (last success / failure, latency, consecutive failures).
 *
 * Responses with 4xx statuses are returned to the adapter, which turns them into normalized errors.
 */
final class HttpClient
{
    public const TIMEOUT = 30;
    public const CONNECT_TIMEOUT = 10;
    public const MAX_ATTEMPTS = 3;
    /** Longest Retry-After the client waits for inside a call; longer ones reschedule the job. */
    public const MAX_INLINE_WAIT = 5;
    public const USER_AGENT = 'BusinessERP-Integrations/1.0 (Language=PHP/' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . ')';

    /** Replaced in automated tests so backoff does not slow them down. */
    public static ?Closure $sleeper = null;

    /** @param array<string, mixed> $integration @param (Closure(HttpResponse): ?string)|null $rateState reads the platform's rate-limit headers */
    public function __construct(
        private readonly Transport $transport,
        private readonly Database $db,
        private readonly array $integration,
        private readonly IntegrationLogger $log,
        private readonly ?Closure $rateState = null,
    ) {
    }

    public function isFixture(): bool
    {
        return $this->transport->isFixture();
    }

    public function send(HttpRequest $request, string $purpose): HttpResponse
    {
        if (strtolower((string) parse_url($request->url, PHP_URL_SCHEME)) !== 'https') {
            throw new IntegrationException('Only HTTPS connections to marketplaces are allowed.', 'configuration', false, 'https_required');
        }
        $this->assertNotThrottled();
        if ($request->header('User-Agent') === null) {
            $request = $request->withHeader('User-Agent', self::USER_AGENT);
        }
        $attempt = 0;
        while (true) {
            $attempt++;
            try {
                $response = $this->transport->send($request, self::TIMEOUT, self::CONNECT_TIMEOUT);
            } catch (IntegrationException $e) {
                $this->health(false, 0, $e->category);
                $this->log->request($request->method, $request->url, null, 0, 'error', "{$purpose}: " . $e->getMessage() . " (attempt {$attempt})", [], $e->category);
                if ($e->retryable && $attempt < self::MAX_ATTEMPTS) {
                    $this->backoff($attempt, null, $purpose);
                    continue;
                }
                throw $e;
            }
            $state = $this->rateState !== null ? ($this->rateState)($response) : null;
            if ($response->status === 429) {
                $wait = $this->retryAfter($response);
                $this->throttle($request, $response, $wait, $state);
                if ($wait <= self::MAX_INLINE_WAIT && $attempt < self::MAX_ATTEMPTS) {
                    $this->backoff($attempt, $wait, $purpose);
                    continue;
                }
                $this->health(false, $response->durationMs, 'rate_limit');
                throw new IntegrationException('The marketplace rate limit was reached; the sync will continue after ' . $wait . ' s.', 'rate_limit', true, 'http_429', 429, $wait);
            }
            $ok = $response->status < 500;
            $reachable = $response->status < 400 || in_array($response->status, [404, 409, 422], true);
            $this->health($reachable, $response->durationMs, $reachable ? null : ($ok ? ($response->status === 401 ? 'authentication' : 'validation') : 'server'), $state);
            $this->log->request($request->method, $request->url, $response->status, $response->durationMs, $response->ok() ? 'info' : ($ok ? 'warning' : 'error'),
                $purpose . ($response->ok() ? '' : ' — HTTP ' . $response->status), $response->ok() ? [] : ['response' => $this->snippet($response)], $response->ok() ? null : ($ok ? 'validation' : 'server'));
            if (!$ok && in_array($response->status, [500, 502, 503, 504], true) && $attempt < self::MAX_ATTEMPTS) {
                $this->backoff($attempt, $this->retryAfter($response, 0), $purpose);
                continue;
            }
            return $response;
        }
    }

    /** Remember a throttle reported in a successful response (e.g. Shopify cost budget nearly used). */
    public function throttleFor(int $seconds, string $state): void
    {
        if ($seconds <= 0) {
            return;
        }
        $until = now('+' . $seconds . ' seconds');
        $this->db->execute('UPDATE ecommerce_api_connections SET throttled_until = ?, rate_limit_state = ?, updated_at = ? WHERE integration_id = ?', [$until, mb_substr($state, 0, 100), now(), $this->integration['id']]);
        $this->db->insert('ecommerce_api_rate_limit_logs', ['integration_id' => $this->integration['id'], 'endpoint' => null, 'http_status' => 200, 'limit_state' => mb_substr($state, 0, 120),
            'retry_after_seconds' => $seconds, 'throttled_until' => $until, 'created_at' => now()]);
        $this->log->log('rate_limit', 'warning', "Slowing down for {$seconds} s to stay within the marketplace rate limit ({$state}).");
    }

    private function assertNotThrottled(): void
    {
        $until = $this->db->scalar('SELECT throttled_until FROM ecommerce_api_connections WHERE integration_id = ?', [$this->integration['id']]);
        if (!is_string($until) || $until <= now()) {
            return;
        }
        $wait = max(1, strtotime($until . ' UTC') - time());
        if ($wait <= self::MAX_INLINE_WAIT) {
            $this->sleep($wait);
            return;
        }
        throw new IntegrationException('Waiting for the marketplace rate limit to reset (' . $wait . ' s).', 'rate_limit', true, 'throttled', null, $wait);
    }

    private function throttle(HttpRequest $request, HttpResponse $response, int $wait, ?string $state): void
    {
        $until = now('+' . $wait . ' seconds');
        $this->db->execute('UPDATE ecommerce_api_connections SET throttled_until = ?, rate_limit_state = ?, updated_at = ? WHERE integration_id = ?',
            [$until, $state !== null ? mb_substr($state, 0, 100) : null, now(), $this->integration['id']]);
        $this->db->insert('ecommerce_api_rate_limit_logs', ['integration_id' => $this->integration['id'], 'endpoint' => Masker::endpoint($request->url), 'http_status' => 429,
            'limit_state' => $state !== null ? mb_substr($state, 0, 120) : null, 'retry_after_seconds' => $wait, 'throttled_until' => $until, 'created_at' => now()]);
        $this->log->request($request->method, $request->url, 429, $response->durationMs, 'warning', "Rate limited — waiting {$wait} s before the next call", ['rate_limit' => $state], 'rate_limit');
    }

    private function retryAfter(HttpResponse $response, int $default = 2): int
    {
        $h = $response->header('retry-after');
        if ($h === null || $h === '') {
            return $default;
        }
        if (is_numeric($h)) {
            return max(0, (int) ceil((float) $h));
        }
        $t = strtotime($h);
        return $t === false ? $default : max(0, $t - time());
    }

    private function backoff(int $attempt, ?int $atLeast, string $purpose): void
    {
        $delay = max($atLeast ?? 0, min(8, 2 ** ($attempt - 1)) + random_int(0, 250) / 1000);
        $this->log->log('retry', 'info', sprintf('%s: retrying in %.1f s (attempt %d of %d).', $purpose, $delay, $attempt + 1, self::MAX_ATTEMPTS));
        $this->sleep($delay);
    }

    private function sleep(float $seconds): void
    {
        if (self::$sleeper !== null) {
            (self::$sleeper)($seconds);
            return;
        }
        usleep((int) ($seconds * 1_000_000));
    }

    private function health(bool $ok, int $ms, ?string $category, ?string $state = null): void
    {
        $now = now();
        if ($ok) {
            $this->db->execute("UPDATE ecommerce_api_connections SET health = 'healthy', last_success_at = ?, consecutive_failures = 0, last_latency_ms = ?, rate_limit_state = COALESCE(?, rate_limit_state), updated_at = ?
                WHERE integration_id = ?", [$now, $ms, $state !== null ? mb_substr($state, 0, 100) : null, $now, $this->integration['id']]);
            return;
        }
        $this->db->execute("UPDATE ecommerce_api_connections SET last_failure_at = ?, last_error_category = ?, consecutive_failures = consecutive_failures + 1,
            health = CASE WHEN consecutive_failures + 1 >= 3 THEN 'down' ELSE 'degraded' END, updated_at = ? WHERE integration_id = ?", [$now, $category, $now, $this->integration['id']]);
    }

    /** @return array<mixed>|string */
    private function snippet(HttpResponse $response): array|string
    {
        $data = json_decode($response->body, true);
        return is_array($data) ? Masker::data($data) : Masker::text(mb_substr($response->body, 0, 500));
    }
}
