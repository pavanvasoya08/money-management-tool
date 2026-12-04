<?php

declare(strict_types=1);

namespace App\Services\Sales\Refunds;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\DomainRuleException;
use App\Exceptions\ValidationException;

/**
 * Phase 10B — refund methods (configurable master). The kind decides the controls: bank transfer / UPI pay from a
 * bank account through a Phase 5 bank withdrawal; payment gateway and marketplace refunds never create a bank entry
 * and need the external refund id; cash needs its own permission; "original payment method" is a request choice
 * only. Methods in use are deactivated, never deleted.
 */
final class RefundMethodService
{
    public const KINDS = ['original' => 'Original payment method (request only)', 'bank_transfer' => 'Bank transfer (NEFT / RTGS / IMPS)', 'upi' => 'UPI',
        'payment_gateway' => 'Payment gateway', 'marketplace' => 'Marketplace-managed', 'cash' => 'Cash', 'other' => 'Other'];
    /** Default methods [code, name, kind, needs bank account, requires reference]. */
    public const DEFAULTS = [
        ['ORIGINAL', 'Original payment method', 'original', 0, 0],
        ['NEFT', 'Bank transfer (NEFT / IMPS / RTGS)', 'bank_transfer', 1, 1],
        ['UPI', 'UPI', 'upi', 1, 1],
        ['GATEWAY', 'Payment gateway refund', 'payment_gateway', 0, 1],
        ['MARKETPLACE', 'Marketplace-managed refund', 'marketplace', 0, 1],
        ['CASH', 'Cash', 'cash', 0, 0],
    ];

    public function __construct(private readonly Database $db)
    {
    }

    /** @return list<array<string, mixed>> */
    public function list(bool $activeOnly = false): array
    {
        return $this->db->select('SELECT m.*, (SELECT COUNT(*) FROM sales_refund_transactions t WHERE t.method_id = m.id) + (SELECT COUNT(*) FROM sales_refunds r WHERE r.requested_method_id = m.id) AS used
            FROM sales_refund_methods m' . ($activeOnly ? " WHERE m.status = 'active'" : '') . ' ORDER BY m.sort_order, m.name');
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->first('SELECT * FROM sales_refund_methods WHERE id = ?', [$id]);
    }

    /** Insert missing default methods (idempotent). */
    public function seedDefaults(): void
    {
        foreach (self::DEFAULTS as $i => [$code, $name, $kind, $bank, $ref]) {
            if (!$this->db->scalar('SELECT 1 FROM sales_refund_methods WHERE code = ?', [$code])) {
                $this->db->insert('sales_refund_methods', ['code' => $code, 'name' => $name, 'kind' => $kind, 'needs_bank_account' => $bank, 'requires_reference' => $ref,
                    'sort_order' => ($i + 1) * 10, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    /** @param array<string, mixed> $data @param array<string, mixed> $actor */
    public function save(?array $method, array $data, array $actor): int
    {
        $code = strtoupper(trim((string) ($data['code'] ?? $method['code'] ?? '')));
        $name = trim((string) ($data['name'] ?? ''));
        $kind = (string) ($data['kind'] ?? $method['kind'] ?? '');
        $errors = [];
        if (!preg_match('/^[A-Z][A-Z0-9_]{1,29}$/', $code)) {
            $errors['code'] = ['Use 2–30 capital letters, digits or "_".'];
        } elseif ($this->db->scalar('SELECT 1 FROM sales_refund_methods WHERE code = ? AND id <> ?', [$code, $method['id'] ?? 0])) {
            $errors['code'] = ['This code is already used.'];
        }
        if ($name === '') {
            $errors['name'] = ['Name the method.'];
        }
        if (!isset(self::KINDS[$kind])) {
            $errors['kind'] = ['Choose the kind of method.'];
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        if ($method !== null && $method['kind'] !== $kind && (int) $this->db->scalar('SELECT COUNT(*) FROM sales_refund_transactions WHERE method_id = ?', [$method['id']]) > 0) {
            throw new DomainRuleException('This method has payments, so its kind cannot change. Add a new method instead.');
        }
        $row = ['code' => $code, 'name' => mb_substr($name, 0, 100), 'kind' => $kind,
            'needs_bank_account' => in_array($kind, RefundPaymentService::BANK_KINDS, true) ? 1 : (!empty($data['needs_bank_account']) && in_array($kind, ['other'], true) ? 1 : 0),
            'requires_reference' => in_array($kind, ['bank_transfer', 'upi', 'payment_gateway', 'marketplace'], true) ? 1 : (!empty($data['requires_reference']) ? 1 : 0),
            'sort_order' => max(0, (int) ($data['sort_order'] ?? $method['sort_order'] ?? 100)),
            'status' => ($data['status'] ?? $method['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active', 'updated_by' => $actor['id'], 'updated_at' => now()];
        if ($method === null) {
            $id = $this->db->insert('sales_refund_methods', $row + ['created_by' => $actor['id'], 'created_at' => now()]);
            App::activity()->log('sales.refund_method_created', "Refund method {$code} created", 'sales_refund_method', $id, module: SalesRefundService::MODULE, newValues: $row);
            return $id;
        }
        $this->db->update('sales_refund_methods', $row, ['id' => $method['id']]);
        App::activity()->log('sales.refund_method_updated', "Refund method {$code} updated", 'sales_refund_method', (int) $method['id'], module: SalesRefundService::MODULE,
            oldValues: array_intersect_key($method, $row), newValues: $row);
        return (int) $method['id'];
    }
}
