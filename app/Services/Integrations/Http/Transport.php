<?php

declare(strict_types=1);

namespace App\Services\Integrations\Http;

/** Sends one request. Throws IntegrationException (network / timeout) when no HTTP response was received. */
interface Transport
{
    public function send(HttpRequest $request, int $timeoutSeconds, int $connectTimeoutSeconds): HttpResponse;

    /** True when responses do NOT come from a real marketplace (automated tests / fixtures). */
    public function isFixture(): bool;
}
