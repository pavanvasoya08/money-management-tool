<?php

declare(strict_types=1);

namespace App\Controllers\Ecommerce;

use App\Core\App;
use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Services\Integrations\WebhookService;

/**
 * Public webhook endpoint for Shopify and WooCommerce: POST /integrations/webhooks/{adapter}/{token}.
 * No session and no CSRF token (machine to machine) — every delivery is authenticated by the platform's HMAC
 * signature over the raw body, deduplicated by its delivery id and only queued here.
 */
final class WebhookController extends Controller
{
    /** Raw body source; tests may replace it. */
    public static ?\Closure $bodyReader = null;

    public function receive(Request $request, string $adapter, string $token): Response
    {
        $body = self::$bodyReader !== null ? (string) (self::$bodyReader)() : (string) file_get_contents('php://input', false, null, 0, WebhookService::MAX_BODY + 1);
        $headers = [];
        foreach ($request->server as $k => $v) {
            if (is_string($v) && str_starts_with((string) $k, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr((string) $k, 5)))] = $v;
            }
        }
        if (isset($request->server['CONTENT_TYPE'])) {
            $headers['content-type'] = (string) $request->server['CONTENT_TYPE'];
        }
        [$status, $message] = (new WebhookService(App::db()))->receive(preg_replace('/[^a-z_]/', '', strtolower($adapter)) ?? '', $token, $headers, $body, $request->ip());
        return (new Response((string) json_encode(['status' => $message]), $status, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']));
    }
}
