<?php

declare(strict_types=1);

namespace App\Services\Ecommerce;

use App\Core\App;

/**
 * Record-level access to one seller account, on top of the Phase 2 permission (the permission is always
 * required as well):
 *
 * - Super Admins, users who see all accounts (view_all) and the account's creator act with their permissions.
 * - Users who see the account only through an assignment act within the access levels of that assignment
 *   (edit, configuration, credentials, documents, export). An assignment made in the Control Center without
 *   access levels gives view access only.
 * - Credentials are stricter for everybody except Super Admins: the user needs the credential permission AND
 *   an assignment on this account with credential access — seeing all accounts is not enough.
 */
final class SellerAccountAccess
{
    public const LEVELS = ['edit' => 'can_edit', 'configure' => 'can_configure', 'credentials' => 'can_manage_credentials', 'documents' => 'can_manage_documents', 'export' => 'can_export'];

    /** @var array<string, array<string, mixed>|null|false> */
    private static array $cache = [];

    /** @param array<string, mixed> $user @param array<string, mixed> $account */
    public static function can(array $user, array $account, string $level): bool
    {
        if (App::gate()->isSuperAdmin($user)) {
            return true;
        }
        if (!SellerAccountScope::allows($user, (int) $account['id'])) {
            return false;
        }
        $assignment = self::assignment((int) $user['id'], (int) $account['id']);
        if ($level === 'credentials') {
            return $assignment !== null && (int) $assignment['can_manage_credentials'] === 1;
        }
        if ($level === 'view') {
            return true;
        }
        $broad = SellerAccountScope::ids($user) === null || (int) ($account['created_by'] ?? 0) === (int) $user['id'];
        if ($broad) {
            return true;
        }
        return $assignment !== null && (int) $assignment[self::LEVELS[$level]] === 1;
    }

    /** Permission + record-level access. @param array<string, mixed> $user @param array<string, mixed> $account */
    public static function allows(array $user, array $account, string $permission, string $level): bool
    {
        return App::gate()->allows($user, SellerAccountScope::MODULE . '.' . $permission) && self::can($user, $account, $level);
    }

    /** @return array<string, mixed>|null */
    public static function assignment(int $userId, int $accountId): ?array
    {
        $key = $userId . '|' . $accountId;
        if (!array_key_exists($key, self::$cache)) {
            self::$cache[$key] = App::db()->first('SELECT * FROM ecommerce_seller_account_user_assignments WHERE user_id = ? AND seller_account_id = ?', [$userId, $accountId]);
        }
        return self::$cache[$key];
    }

    public static function flush(): void
    {
        self::$cache = [];
    }
}
