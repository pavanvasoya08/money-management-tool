<?php

declare(strict_types=1);

namespace App\Services\Ecommerce;

use App\Core\App;
use App\Exceptions\HttpException;

/**
 * Which seller accounts a user may see: the Phase 2 record scope of the "ecommerce_seller_accounts" module
 * (all, own, assigned accounts, or by platform / GST registration / warehouse). null = all accounts.
 */
final class SellerAccountScope
{
    public const MODULE = 'ecommerce_seller_accounts';

    /** @var array<int, list<int>|null> */
    private static array $cache = [];

    /** @param array<string, mixed> $user @return list<int>|null */
    public static function ids(array $user): ?array
    {
        $uid = (int) ($user['id'] ?? 0);
        if (array_key_exists($uid, self::$cache)) {
            return self::$cache[$uid];
        }
        if (!App::gate()->allows($user, self::MODULE . '.view') && !App::gate()->allows($user, self::MODULE . '.view_dashboard')) {
            return self::$cache[$uid] = [];
        }
        [$w, $p] = App::dataAccess()->constrain($user, self::MODULE, 'sa');
        if ($w === '1 = 1') {
            return self::$cache[$uid] = null;
        }
        return self::$cache[$uid] = array_map('intval', array_column(App::db()->select("SELECT sa.id FROM ecommerce_seller_accounts sa WHERE {$w}", $p), 'id'));
    }

    /** @param array<string, mixed> $user @return array{0: string, 1: list<int>} */
    public static function sql(array $user, string $column): array
    {
        $ids = self::ids($user);
        if ($ids === null) {
            return ['1 = 1', []];
        }
        return $ids === [] ? ['1 = 0', []] : [$column . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids];
    }

    /** @param array<string, mixed> $user */
    public static function allows(array $user, int $accountId): bool
    {
        $ids = self::ids($user);
        return $ids === null || in_array($accountId, $ids, true);
    }

    /** 404 so an account outside the scope is not revealed. @param array<string, mixed> $user */
    public static function assert(array $user, int $accountId): void
    {
        if (!self::allows($user, $accountId)) {
            throw new HttpException(404, 'Seller account not found.');
        }
    }

    public static function flush(): void
    {
        self::$cache = [];
        SellerAccountAccess::flush();
    }
}
