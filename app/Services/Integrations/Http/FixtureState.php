<?php

declare(strict_types=1);

namespace App\Services\Integrations\Http;

use App\Core\App;
use App\Core\Config;
use RuntimeException;

/**
 * TEST FIXTURES ONLY — remembers what a fixture "marketplace" was told (e.g. a quantity set by inventory sync) so
 * the next fixture response is consistent across requests. Stored in storage/cache; refused in production.
 */
final class FixtureState
{
    public static function get(string $adapter, string $key, mixed $default = null): mixed
    {
        return self::load()[$adapter][$key] ?? $default;
    }

    public static function set(string $adapter, string $key, mixed $value): void
    {
        $all = self::load();
        $all[$adapter][$key] = $value;
        file_put_contents(self::file(), (string) json_encode($all), LOCK_EX);
    }

    public static function reset(): void
    {
        if (is_file(self::file())) {
            unlink(self::file());
        }
    }

    /** @return array<string, array<string, mixed>> */
    private static function load(): array
    {
        $f = self::file();
        return is_file($f) ? (array) json_decode((string) file_get_contents($f), true) : [];
    }

    private static function file(): string
    {
        if (Config::get('app.env') === 'production') {
            throw new RuntimeException('Fixture state is disabled in production.');
        }
        return App::basePath('storage/cache/integration-fixtures.json');
    }
}
