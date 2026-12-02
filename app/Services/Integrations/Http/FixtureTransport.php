<?php

declare(strict_types=1);

namespace App\Services\Integrations\Http;

use App\Core\App;
use App\Core\Config;
use App\Services\Integrations\IntegrationException;
use Closure;
use RuntimeException;

/**
 * TEST FIXTURES ONLY — answers requests from recorded example responses instead of a marketplace.
 *
 * Used by the automated tests and by integrations whose environment is "fixture" (demo / training data).
 * It refuses to exist when APP_ENV is production, and every record produced through it is labelled as fixture
 * data in the UI. It is never a real marketplace connection and nothing it returns may be presented as one.
 *
 * Routes: [METHOD, regex on the full URL, responder]. A responder is an array
 * ['status' => int, 'headers' => [...], 'body' => string|array] or a Closure(HttpRequest, int $call): array.
 */
final class FixtureTransport implements Transport
{
    /** @var list<array{0: string, 1: string, 2: array<string, mixed>|Closure}> */
    private array $routes = [];
    /** @var list<HttpRequest> */
    public array $sent = [];
    /** @var array<string, int> */
    private array $calls = [];

    public function __construct()
    {
        if (Config::get('app.env') === 'production') {
            throw new RuntimeException('Fixture (test) marketplace responses are disabled in production.');
        }
    }

    /** Load the recorded fixture set for an adapter (tests/Fixtures/marketplaces/{adapter}.php). */
    public static function forAdapter(string $adapter): self
    {
        $t = new self();
        $file = App::basePath('tests/Fixtures/marketplaces/' . basename($adapter) . '.php');
        if (is_file($file)) {
            foreach ((array) require $file as $route) {
                $t->on($route[0], $route[1], $route[2]);
            }
        }
        return $t;
    }

    /** @param array<string, mixed>|Closure $responder */
    public function on(string $method, string $pattern, array|Closure $responder): self
    {
        array_unshift($this->routes, [strtoupper($method), $pattern, $responder]); // later definitions win
        return $this;
    }

    public function send(HttpRequest $request, int $timeoutSeconds, int $connectTimeoutSeconds): HttpResponse
    {
        if (strtolower((string) parse_url($request->url, PHP_URL_SCHEME)) !== 'https') {
            throw new IntegrationException('Only HTTPS connections to marketplaces are allowed.', 'configuration', false, 'https_required');
        }
        $this->sent[] = $request;
        $url = $request->fullUrl();
        foreach ($this->routes as [$method, $pattern, $responder]) {
            if ($method !== strtoupper($request->method) || !preg_match($pattern, $url)) {
                continue;
            }
            $key = $method . ' ' . $pattern;
            $n = $this->calls[$key] = ($this->calls[$key] ?? 0) + 1;
            $r = $responder instanceof Closure ? $responder($request, $n) : $responder;
            if (isset($r['throw'])) {
                throw new IntegrationException((string) $r['throw'], (string) ($r['category'] ?? 'network'), true, 'fixture_' . ($r['category'] ?? 'network'));
            }
            $body = $r['body'] ?? '';
            return new HttpResponse((int) ($r['status'] ?? 200), (array) ($r['headers'] ?? ['content-type' => 'application/json']),
                is_array($body) ? (string) json_encode($body) : (string) $body, 5);
        }
        return new HttpResponse(404, ['content-type' => 'application/json'], (string) json_encode(['errors' => 'No fixture for ' . $request->method . ' ' . parse_url($url, PHP_URL_PATH)]), 1);
    }

    public function isFixture(): bool
    {
        return true;
    }
}
