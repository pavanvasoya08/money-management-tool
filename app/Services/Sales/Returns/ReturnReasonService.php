<?php

declare(strict_types=1);

namespace App\Services\Sales\Returns;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\ValidationException;

/** Phase 10A: the return reason master — added, edited, activated and deactivated in the application, never hardcoded. */
final class ReturnReasonService
{
    public const RESPONSIBILITY = ['seller' => 'Seller / product', 'customer' => 'Customer', 'logistics' => 'Delivery / logistics', 'other' => 'Other'];

    public function __construct(private readonly Database $db)
    {
    }

    /** @return list<array<string, mixed>> */
    public function list(bool $activeOnly = false): array
    {
        return $this->db->select('SELECT rr.*, (SELECT COUNT(*) FROM sales_returns r WHERE r.reason_id = rr.id) AS used FROM sales_return_reasons rr'
            . ($activeOnly ? " WHERE rr.status = 'active'" : '') . ' ORDER BY rr.sort_order, rr.name');
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->first('SELECT * FROM sales_return_reasons WHERE id = ?', [$id]);
    }

    /** @param array<string, mixed>|null $reason @param array<string, mixed> $data @param array<string, mixed> $user */
    public function save(?array $reason, array $data, array $user): int
    {
        $code = strtoupper(trim((string) ($data['code'] ?? '')));
        if (!preg_match('/^[A-Z][A-Z0-9_]{1,29}$/', $code)) {
            throw ValidationException::withMessage('code', 'Use 2–30 capital letters, digits or _ , starting with a letter.');
        }
        if ($this->db->scalar('SELECT 1 FROM sales_return_reasons WHERE code = ? AND id <> ?', [$code, (int) ($reason['id'] ?? 0)])) {
            throw ValidationException::withMessage('code', 'This code is already used.');
        }
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            throw ValidationException::withMessage('name', 'Enter a name (up to 100 characters).');
        }
        $resp = (string) ($data['responsibility'] ?? 'other');
        if (!isset(self::RESPONSIBILITY[$resp])) {
            throw ValidationException::withMessage('responsibility', 'Choose who is responsible.');
        }
        $sort = (int) ($data['sort_order'] ?? 0);
        if ($sort < 0 || $sort > 10000) {
            throw ValidationException::withMessage('sort_order', 'Enter a number from 0 to 10000.');
        }
        $row = ['code' => $code, 'name' => $name, 'description' => mb_substr(trim((string) ($data['description'] ?? '')), 0, 255) ?: null, 'responsibility' => $resp,
            'requires_comment' => !empty($data['requires_comment']) ? 1 : 0, 'sort_order' => $sort, 'updated_by' => (int) $user['id'], 'updated_at' => now()];
        if ($reason === null) {
            $id = $this->db->insert('sales_return_reasons', $row + ['status' => 'active', 'created_by' => (int) $user['id'], 'created_at' => now()]);
            App::activity()->log('sales.return_reason_created', "Created return reason {$name}", 'sales_return_reason', $id, module: SalesReturnService::MODULE, newValues: $row, userId: (int) $user['id']);
            return $id;
        }
        $this->db->update('sales_return_reasons', $row, ['id' => $reason['id']]);
        App::activity()->log('sales.return_reason_updated', "Updated return reason {$name}", 'sales_return_reason', (int) $reason['id'], module: SalesReturnService::MODULE,
            oldValues: array_intersect_key($reason, $row), newValues: $row, userId: (int) $user['id']);
        return (int) $reason['id'];
    }

    /** @param array<string, mixed> $reason @param array<string, mixed> $user */
    public function setStatus(array $reason, bool $active, array $user): void
    {
        $to = $active ? 'active' : 'inactive';
        if ($reason['status'] === $to) {
            return;
        }
        if (!$active && (int) $this->db->scalar("SELECT COUNT(*) FROM sales_return_reasons WHERE status = 'active'") <= 1) {
            throw ValidationException::withMessage('status', 'Keep at least one active reason.');
        }
        $this->db->update('sales_return_reasons', ['status' => $to, 'updated_by' => (int) $user['id'], 'updated_at' => now()], ['id' => $reason['id']]);
        App::activity()->log('sales.return_reason_' . ($active ? 'activated' : 'deactivated'), ($active ? 'Activated' : 'Deactivated') . " return reason {$reason['name']}", 'sales_return_reason',
            (int) $reason['id'], module: SalesReturnService::MODULE, oldValues: ['status' => $reason['status']], newValues: ['status' => $to], userId: (int) $user['id']);
    }
}
