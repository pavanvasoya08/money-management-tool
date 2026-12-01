<?php

declare(strict_types=1);

namespace App\Services\Ecommerce;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\DomainRuleException;
use App\Exceptions\ValidationException;

/**
 * Users assigned to a seller account, with access levels (view is implied; edit, configuration, credentials,
 * documents, export). The Phase 2 resource assignment (user_resource_assignments, type seller_account) is kept in
 * sync so the existing "assigned records" scope decides visibility; the access levels here narrow what an assigned
 * user may do. Each user still needs the matching permission from their role — an assignment never grants one.
 */
final class SellerAssignmentService
{
    public const LEVEL_LABELS = ['can_edit' => 'Edit', 'can_configure' => 'Configuration', 'can_manage_credentials' => 'Credentials', 'can_manage_documents' => 'Documents', 'can_export' => 'Export'];

    public function __construct(private readonly Database $db)
    {
    }

    /** @return list<array<string, mixed>> */
    public function list(int $accountId): array
    {
        $rows = $this->db->select('SELECT s.*, u.name AS user_name, u.email, u.status AS user_status, ab.name AS assigned_by_name FROM ecommerce_seller_account_user_assignments s
            JOIN users u ON u.id = s.user_id LEFT JOIN users ab ON ab.id = s.created_by WHERE s.seller_account_id = ? ORDER BY u.name', [$accountId]);
        // Control Center assignments without access levels (view only).
        $plain = $this->db->select("SELECT r.user_id, u.name AS user_name, u.email, u.status AS user_status, r.created_at FROM user_resource_assignments r JOIN users u ON u.id = r.user_id
            WHERE r.resource_type = 'seller_account' AND r.resource_id = ? AND r.user_id NOT IN (SELECT user_id FROM ecommerce_seller_account_user_assignments WHERE seller_account_id = ?)", [$accountId, $accountId]);
        foreach ($plain as $p) {
            $rows[] = $p + ['id' => null, 'seller_account_id' => $accountId, 'can_edit' => 0, 'can_configure' => 0, 'can_manage_credentials' => 0, 'can_manage_documents' => 0,
                'can_export' => 0, 'notes' => 'Assigned in the Control Center (view only)', 'assigned_by_name' => null, 'from_control_center' => true];
        }
        return $rows;
    }

    /** Active users who can be assigned (they need seller account view permission to use it). @return list<array<string, mixed>> */
    public function candidates(int $accountId): array
    {
        $rows = $this->db->select("SELECT u.id, u.name, u.email FROM users u WHERE u.status = 'active' AND u.id NOT IN (SELECT user_id FROM ecommerce_seller_account_user_assignments WHERE seller_account_id = ?) ORDER BY u.name", [$accountId]);
        return array_values(array_filter($rows, static fn (array $u): bool => !App::gate()->isSuperAdmin($u)));
    }

    /** Add or update a user's access to the account. @param array<string, mixed> $a @param array<string, mixed> $data @param array<string, mixed> $actor */
    public function save(array $a, array $data, array $actor): void
    {
        if ($a['account_status'] === 'archived') {
            throw new DomainRuleException('This seller account is archived and read-only.');
        }
        $userId = (int) ($data['user_id'] ?? 0);
        $user = $this->db->first('SELECT * FROM users WHERE id = ?', [$userId]);
        if ($user === null || $user['status'] !== 'active') {
            throw ValidationException::withMessage('user_id', 'Choose an active user.');
        }
        if (App::gate()->isSuperAdmin($user)) {
            throw ValidationException::withMessage('user_id', 'Super Admins already have full access to every seller account.');
        }
        $levels = [];
        foreach (array_keys(self::LEVEL_LABELS) as $col) {
            $levels[$col] = !empty($data[$col]) ? 1 : 0;
        }
        $notes = mb_substr(trim((string) ($data['notes'] ?? '')), 0, 255);
        $existing = $this->db->first('SELECT * FROM ecommerce_seller_account_user_assignments WHERE seller_account_id = ? AND user_id = ?', [$a['id'], $userId]);
        $this->db->transaction(function () use ($a, $userId, $levels, $notes, $existing, $actor): void {
            if ($existing === null) {
                $this->db->insert('ecommerce_seller_account_user_assignments', ['seller_account_id' => (int) $a['id'], 'user_id' => $userId] + $levels
                    + ['notes' => $notes !== '' ? $notes : null, 'created_by' => (int) $actor['id'], 'updated_by' => (int) $actor['id'], 'created_at' => now(), 'updated_at' => now()]);
            } else {
                $this->db->update('ecommerce_seller_account_user_assignments', $levels + ['notes' => $notes !== '' ? $notes : null, 'updated_by' => (int) $actor['id'], 'updated_at' => now()], ['id' => $existing['id']]);
            }
            if (!$this->db->scalar("SELECT 1 FROM user_resource_assignments WHERE user_id = ? AND resource_type = 'seller_account' AND resource_id = ?", [$userId, $a['id']])) {
                $this->db->insert('user_resource_assignments', ['user_id' => $userId, 'resource_type' => 'seller_account', 'resource_id' => (int) $a['id'], 'assigned_by' => (int) $actor['id'], 'created_at' => now()]);
            }
        });
        $old = $existing === null ? null : array_intersect_key($existing, $levels);
        $event = $existing === null ? 'user_assigned' : 'user_access_changed';
        $name = (string) $user['name'];
        SellerAccountHistory::write($this->db, (int) $a['id'], $event, $old, ['user_id' => $userId, 'user' => $name] + $levels, null, $actor);
        App::activity()->log('seller_accounts.' . $event, ($existing === null ? 'Assigned ' : 'Changed the access of ') . "{$name} " . ($existing === null ? 'to' : 'on') . " seller account {$a['account_code']}",
            'seller_account', (int) $a['id'], module: SellerAccountScope::MODULE, oldValues: $old, newValues: ['user_id' => $userId] + $levels);
        App::flushAuthorization();
    }

    /** @param array<string, mixed> $a @param array<string, mixed> $actor */
    public function remove(array $a, int $userId, string $reason, array $actor): void
    {
        $row = $this->db->first('SELECT * FROM ecommerce_seller_account_user_assignments WHERE seller_account_id = ? AND user_id = ?', [$a['id'], $userId]);
        $plain = $this->db->scalar("SELECT 1 FROM user_resource_assignments WHERE user_id = ? AND resource_type = 'seller_account' AND resource_id = ?", [$userId, $a['id']]);
        if ($row === null && !$plain) {
            throw new DomainRuleException('This user is not assigned to the account.');
        }
        $this->db->transaction(function () use ($a, $userId, $row): void {
            if ($row !== null) {
                $this->db->delete('ecommerce_seller_account_user_assignments', ['id' => $row['id']]);
            }
            $this->db->delete('user_resource_assignments', ['user_id' => $userId, 'resource_type' => 'seller_account', 'resource_id' => (int) $a['id']]);
        });
        $name = (string) $this->db->scalar('SELECT name FROM users WHERE id = ?', [$userId]);
        $old = $row !== null ? array_intersect_key($row, self::LEVEL_LABELS) : null;
        SellerAccountHistory::write($this->db, (int) $a['id'], 'user_unassigned', $old, ['user_id' => $userId, 'user' => $name], trim($reason) !== '' ? $reason : null, $actor);
        App::activity()->log('seller_accounts.user_unassigned', "Removed {$name} from seller account {$a['account_code']}", 'seller_account', (int) $a['id'],
            module: SellerAccountScope::MODULE, oldValues: $old, newValues: ['user_id' => $userId, 'reason' => $reason]);
        App::flushAuthorization();
    }
}
