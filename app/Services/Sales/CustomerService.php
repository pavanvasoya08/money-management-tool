<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\DomainRuleException;
use App\Exceptions\ValidationException;
use App\Services\Gst\GstinValidator;
use App\Support\Uuid;

/**
 * Customers of sales orders: individuals, businesses, marketplace buyers, guests and others, each with any number of
 * billing and shipping addresses. Only what orders need is stored.
 *
 * Duplicates: a new or changed customer is checked against the configured rule (mobile, e-mail, GSTIN). A possible
 * duplicate is reported and saved only when the user confirms it is a different customer. Records are never merged
 * automatically — merging is a separate, confirmed action that moves orders and addresses and marks the source merged.
 *
 * Personal data (mobile, e-mail, address, GSTIN) is shown only with the view_customer_* permissions and the field
 * rules of the sales_orders module (SalesView::customer()).
 */
final class CustomerService
{
    public const TYPES = ['individual' => 'Individual', 'business' => 'Business', 'marketplace' => 'Marketplace customer', 'guest' => 'Guest', 'other' => 'Other'];
    public const STATUSES = ['active' => 'Active', 'inactive' => 'Inactive', 'merged' => 'Merged'];
    public const RULES = ['mobile_or_email' => 'Same mobile or e-mail', 'mobile' => 'Same mobile', 'email' => 'Same e-mail', 'gstin_mobile_email' => 'Same GSTIN, mobile or e-mail', 'none' => 'Do not check'];

    public function __construct(private readonly Database $db)
    {
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->first('SELECT c.*, p.name AS platform_name, cu.name AS created_by_name, m.name AS merged_into_name, m.customer_code AS merged_into_code,
                (SELECT COUNT(*) FROM sales_orders o WHERE o.customer_id = c.id) AS order_count
            FROM sales_customers c LEFT JOIN ecommerce_platforms p ON p.id = c.platform_id LEFT JOIN users cu ON cu.id = c.created_by LEFT JOIN sales_customers m ON m.id = c.merged_into_id WHERE c.id = ?', [$id]);
    }

    /** @param array<string, mixed> $f @return array{rows: list<array<string, mixed>>, total: int} */
    public function list(array $f = [], int $page = 1, int $per = 25): array
    {
        $w = '1 = 1';
        $p = [];
        foreach (['type' => 'c.customer_type', 'status' => 'c.status'] as $k => $col) {
            if (($f[$k] ?? '') !== '') {
                $w .= " AND {$col} = ?";
                $p[] = $f[$k];
            }
        }
        if (($f['status'] ?? '') === '') {
            $w .= " AND c.status <> 'merged'";
        }
        if (($f['q'] ?? '') !== '') {
            $q = trim((string) $f['q']);
            $w .= ' AND (c.name LIKE ? OR c.business_name LIKE ? OR c.customer_code LIKE ?' . (!empty($f['sensitive']) ? ' OR c.mobile_key LIKE ? OR c.email_key LIKE ? OR c.gstin LIKE ?' : '') . ')';
            array_push($p, '%' . $q . '%', '%' . $q . '%', '%' . $q . '%');
            if (!empty($f['sensitive'])) {
                array_push($p, '%' . self::mobileKey($q) . '%', '%' . mb_strtolower($q) . '%', '%' . strtoupper($q) . '%');
            }
        }
        $total = (int) $this->db->scalar("SELECT COUNT(*) FROM sales_customers c WHERE {$w}", $p);
        $rows = $this->db->select("SELECT c.*, (SELECT COUNT(*) FROM sales_orders o WHERE o.customer_id = c.id) AS order_count,
                (SELECT a.city FROM sales_customer_addresses a WHERE a.customer_id = c.id AND a.status = 'active' ORDER BY a.is_default DESC, a.id LIMIT 1) AS city
            FROM sales_customers c WHERE {$w} ORDER BY c.name, c.id LIMIT " . max(1, $per) . ' OFFSET ' . max(0, ($page - 1) * $per), $p);
        return ['rows' => $rows, 'total' => $total];
    }

    /** @return list<array<string, mixed>> */
    public function addresses(int $customerId, bool $withInactive = false): array
    {
        return $this->db->select('SELECT a.*, s.name AS state_name, s.code AS state_code FROM sales_customer_addresses a LEFT JOIN gst_states s ON s.id = a.state_id
            WHERE a.customer_id = ?' . ($withInactive ? '' : " AND a.status = 'active'") . ' ORDER BY a.address_type, a.is_default DESC, a.id', [$customerId]);
    }

    /** @return array<int, string> active customers for order forms */
    public function options(): array
    {
        $out = [];
        foreach ($this->db->select("SELECT id, name, customer_code, business_name FROM sales_customers WHERE status = 'active' ORDER BY name LIMIT 5000") as $r) {
            $out[(int) $r['id']] = $r['name'] . ($r['business_name'] ? ' — ' . $r['business_name'] : '') . ' (' . $r['customer_code'] . ')';
        }
        return $out;
    }

    /**
     * Create a customer (with optional first billing / shipping address). Throws a ValidationException listing possible
     * duplicates unless $data['confirm_not_duplicate'] is set.
     * @param array<string, mixed> $data @param array<string, mixed> $actor
     */
    public function create(array $data, array $actor): int
    {
        $row = $this->validate($data);
        $this->assertNotDuplicate($row, null, !empty($data['confirm_not_duplicate']));
        $id = $this->db->transaction(function () use ($row, $data, $actor): int {
            $id = $this->db->insert('sales_customers', $row + ['uuid' => Uuid::v4(), 'customer_code' => $this->nextCode(), 'status' => 'active',
                'created_by' => $actor['id'] ?? null, 'updated_by' => $actor['id'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
            foreach (['billing', 'shipping'] as $type) {
                if (is_array($data[$type] ?? null) && trim((string) ($data[$type]['line1'] ?? '') . (string) ($data[$type]['city'] ?? '')) !== '') {
                    $this->addAddress($id, $data[$type] + ['address_type' => $type, 'is_default' => '1'], $actor, false);
                }
            }
            return $id;
        });
        App::activity()->log('sales.customer_created', 'Created customer ' . $row['name'], 'sales_customer', $id, module: 'sales_orders',
            newValues: ['type' => $row['customer_type']]);
        return $id;
    }

    /** @param array<string, mixed> $c @param array<string, mixed> $data @param array<string, mixed> $actor */
    public function update(array $c, array $data, array $actor): void
    {
        if ($c['status'] === 'merged') {
            throw new DomainRuleException('This customer was merged into another one and is read-only.');
        }
        $row = $this->validate($data + ['customer_type' => $c['customer_type']]);
        $this->assertNotDuplicate($row, (int) $c['id'], !empty($data['confirm_not_duplicate']));
        $status = (string) ($data['status'] ?? $c['status']);
        if (!in_array($status, ['active', 'inactive'], true)) {
            throw ValidationException::withMessage('status', 'Choose active or inactive.');
        }
        $this->db->update('sales_customers', $row + ['status' => $status, 'updated_by' => $actor['id'], 'updated_at' => now()], ['id' => $c['id']]);
        App::activity()->log('sales.customer_updated', 'Updated customer ' . $row['name'], 'sales_customer', (int) $c['id'], module: 'sales_orders',
            oldValues: ['name' => $c['name'], 'type' => $c['customer_type'], 'status' => $c['status']], newValues: ['name' => $row['name'], 'type' => $row['customer_type'], 'status' => $status]);
    }

    /** @param array<string, mixed> $data @param array<string, mixed> $actor */
    public function addAddress(int $customerId, array $data, array $actor, bool $log = true): int
    {
        $row = $this->validateAddress($data);
        return $this->db->transaction(function () use ($customerId, $row, $actor, $log): int {
            if ($row['is_default'] || !$this->db->scalar("SELECT 1 FROM sales_customer_addresses WHERE customer_id = ? AND address_type = ? AND status = 'active'", [$customerId, $row['address_type']])) {
                $this->db->execute('UPDATE sales_customer_addresses SET is_default = 0 WHERE customer_id = ? AND address_type = ?', [$customerId, $row['address_type']]);
                $row['is_default'] = 1;
            }
            $id = $this->db->insert('sales_customer_addresses', $row + ['customer_id' => $customerId, 'status' => 'active', 'created_by' => $actor['id'] ?? null,
                'updated_by' => $actor['id'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
            if ($log) {
                App::activity()->log('sales.customer_address_added', 'Added a ' . $row['address_type'] . ' address', 'sales_customer', $customerId, module: 'sales_orders');
            }
            return $id;
        });
    }

    /** @param array<string, mixed> $a @param array<string, mixed> $data @param array<string, mixed> $actor */
    public function updateAddress(array $a, array $data, array $actor): void
    {
        $row = $this->validateAddress($data + ['address_type' => $a['address_type']]);
        $status = (string) ($data['status'] ?? $a['status']);
        $this->db->transaction(function () use ($a, $row, $status, $actor): void {
            if ($row['is_default']) {
                $this->db->execute('UPDATE sales_customer_addresses SET is_default = 0 WHERE customer_id = ? AND address_type = ?', [$a['customer_id'], $row['address_type']]);
            }
            $this->db->update('sales_customer_addresses', $row + ['status' => $status === 'inactive' ? 'inactive' : 'active', 'updated_by' => $actor['id'], 'updated_at' => now()], ['id' => $a['id']]);
        });
        App::activity()->log('sales.customer_address_updated', 'Updated a customer address', 'sales_customer', (int) $a['customer_id'], module: 'sales_orders');
    }

    /** Possible duplicates of a record by the configured rule. @param array<string, mixed> $row @return list<array<string, mixed>> */
    public function duplicates(array $row, ?int $exceptId = null): array
    {
        $rule = (string) App::settings()->get('sales_customer_duplicate_rule', 'mobile_or_email');
        $parts = [];
        $p = [];
        if (in_array($rule, ['mobile_or_email', 'mobile', 'gstin_mobile_email'], true) && ($row['mobile_key'] ?? null)) {
            $parts[] = 'mobile_key = ?';
            $p[] = $row['mobile_key'];
        }
        if (in_array($rule, ['mobile_or_email', 'email', 'gstin_mobile_email'], true) && ($row['email_key'] ?? null)) {
            $parts[] = 'email_key = ?';
            $p[] = $row['email_key'];
        }
        if ($rule === 'gstin_mobile_email' && ($row['gstin'] ?? null)) {
            $parts[] = 'gstin = ?';
            $p[] = $row['gstin'];
        }
        if ($parts === []) {
            return [];
        }
        $sql = "SELECT id, customer_code, name FROM sales_customers WHERE status <> 'merged' AND (" . implode(' OR ', $parts) . ')';
        if ($exceptId !== null) {
            $sql .= ' AND id <> ?';
            $p[] = $exceptId;
        }
        return $this->db->select($sql . ' ORDER BY id LIMIT 5', $p);
    }

    /**
     * Merge $source into $target after explicit confirmation: orders and addresses move, the source becomes "merged".
     * @param array<string, mixed> $source @param array<string, mixed> $target @param array<string, mixed> $actor
     */
    public function merge(array $source, array $target, bool $confirmed, array $actor): void
    {
        if (!$confirmed) {
            throw ValidationException::withMessage('confirm', 'Tick the confirmation: merging cannot be undone automatically.');
        }
        if ((int) $source['id'] === (int) $target['id'] || $source['status'] === 'merged' || $target['status'] === 'merged') {
            throw new DomainRuleException('Choose two different customers that are not merged already.');
        }
        $this->db->transaction(function () use ($source, $target, $actor): void {
            $this->db->execute('UPDATE sales_orders SET customer_id = ? WHERE customer_id = ?', [$target['id'], $source['id']]);
            $this->db->execute('UPDATE sales_customer_addresses SET customer_id = ?, is_default = 0 WHERE customer_id = ?', [$target['id'], $source['id']]);
            $this->db->update('sales_customers', ['status' => 'merged', 'merged_into_id' => $target['id'], 'updated_by' => $actor['id'], 'updated_at' => now()], ['id' => $source['id']]);
        });
        App::activity()->log('sales.customer_merged', "Merged customer {$source['customer_code']} into {$target['customer_code']}", 'sales_customer', (int) $target['id'], module: 'sales_orders',
            newValues: ['merged' => $source['customer_code']]);
    }

    /**
     * Find or create the customer of an imported marketplace order (name only — marketplaces share little buyer data).
     * @param array<string, mixed> $info ['name', 'city', 'state', 'pin', 'country'] @return array{0: int, 1: ?int} customer id, shipping address id
     */
    public function forMarketplace(int $platformId, string $externalRef, array $info, ?array $actor): array
    {
        $name = trim((string) ($info['name'] ?? '')) ?: 'Marketplace customer';
        $id = $this->db->insert('sales_customers', ['uuid' => Uuid::v4(), 'customer_code' => $this->nextCode(), 'customer_type' => 'marketplace', 'name' => mb_substr($name, 0, 150),
            'platform_id' => $platformId, 'notes' => mb_substr('Created from marketplace order ' . $externalRef, 0, 500), 'status' => 'active',
            'created_by' => $actor['id'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
        $state = null;
        if (($info['state'] ?? '') !== '') {
            $s = trim((string) $info['state']);
            $state = $this->db->scalar('SELECT id FROM gst_states WHERE UPPER(name) = UPPER(?) OR UPPER(abbreviation) = UPPER(?) OR code = ? ORDER BY is_active DESC LIMIT 1', [$s, $s, $s]);
        }
        $addr = null;
        if (($info['city'] ?? '') !== '' || ($info['pin'] ?? '') !== '' || $state) {
            $addr = $this->db->insert('sales_customer_addresses', ['customer_id' => $id, 'address_type' => 'shipping', 'label' => 'Marketplace ship-to', 'city' => self::cut($info['city'] ?? null, 100),
                'state_id' => $state ? (int) $state : null, 'pin_code' => self::cut($info['pin'] ?? null, 10), 'country' => strtoupper(substr((string) ($info['country'] ?? 'IN') ?: 'IN', 0, 2)),
                'is_default' => 1, 'status' => 'active', 'created_by' => $actor['id'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
        }
        return [$id, $addr];
    }

    public static function mobileKey(?string $mobile): ?string
    {
        $d = preg_replace('/\D/', '', (string) $mobile) ?? '';
        return $d === '' ? null : substr($d, -10);
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function validate(array $data): array
    {
        $type = (string) ($data['customer_type'] ?? 'individual');
        if (!isset(self::TYPES[$type])) {
            throw ValidationException::withMessage('customer_type', 'Choose a customer type.');
        }
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 150) {
            throw ValidationException::withMessage('name', 'Enter the customer name (up to 150 characters).');
        }
        $email = trim((string) ($data['email'] ?? ''));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw ValidationException::withMessage('email', 'Enter a valid e-mail address.');
        }
        $mobile = trim((string) ($data['mobile'] ?? ''));
        if ($mobile !== '' && !preg_match('/^\+?[0-9 \-]{8,20}$/', $mobile)) {
            throw ValidationException::withMessage('mobile', 'Enter a valid mobile number.');
        }
        $gstin = strtoupper(trim((string) ($data['gstin'] ?? '')));
        if ($gstin !== '' && (!preg_match('/^[0-9]{2}[A-Z0-9]{13}$/', $gstin) || GstinValidator::checksum(substr($gstin, 0, 14)) !== substr($gstin, 14, 1))) {
            throw ValidationException::withMessage('gstin', 'Enter a valid 15-character GSTIN (checksum checked).');
        }
        $business = trim((string) ($data['business_name'] ?? ''));
        if ($type === 'business' && $business === '') {
            throw ValidationException::withMessage('business_name', 'Enter the business name.');
        }
        return ['customer_type' => $type, 'name' => $name, 'business_name' => $business !== '' ? mb_substr($business, 0, 200) : null, 'email' => $email !== '' ? mb_substr($email, 0, 190) : null,
            'mobile' => $mobile !== '' ? $mobile : null, 'gstin' => $gstin !== '' ? $gstin : null, 'email_key' => $email !== '' ? mb_strtolower($email) : null, 'mobile_key' => self::mobileKey($mobile),
            'notes' => trim((string) ($data['notes'] ?? '')) !== '' ? mb_substr(trim((string) $data['notes']), 0, 2000) : null];
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function validateAddress(array $data): array
    {
        $type = (string) ($data['address_type'] ?? 'shipping');
        if (!in_array($type, ['billing', 'shipping'], true)) {
            throw ValidationException::withMessage('address_type', 'Choose billing or shipping.');
        }
        $state = (int) ($data['state_id'] ?? 0);
        if ($state > 0 && !$this->db->scalar('SELECT 1 FROM gst_states WHERE id = ?', [$state])) {
            throw ValidationException::withMessage('state_id', 'Choose a state.');
        }
        $pin = trim((string) ($data['pin_code'] ?? ''));
        $country = strtoupper(trim((string) ($data['country'] ?? 'IN')) ?: 'IN');
        if ($pin !== '' && $country === 'IN' && !preg_match('/^[1-9][0-9]{5}$/', $pin)) {
            throw ValidationException::withMessage('pin_code', 'Enter a 6-digit PIN code.');
        }
        if (trim((string) ($data['line1'] ?? '')) === '' && trim((string) ($data['city'] ?? '')) === '') {
            throw ValidationException::withMessage('line1', 'Enter at least the address line or the city.');
        }
        return ['address_type' => $type, 'label' => self::cut($data['label'] ?? null, 60), 'contact_name' => self::cut($data['contact_name'] ?? null, 150), 'phone' => self::cut($data['phone'] ?? null, 20),
            'line1' => self::cut($data['line1'] ?? null, 200), 'line2' => self::cut($data['line2'] ?? null, 200), 'city' => self::cut($data['city'] ?? null, 100),
            'state_id' => $state > 0 ? $state : null, 'pin_code' => $pin !== '' ? $pin : null, 'country' => substr($country, 0, 2), 'is_default' => !empty($data['is_default']) ? 1 : 0];
    }

    /** @param array<string, mixed> $row */
    private function assertNotDuplicate(array $row, ?int $exceptId, bool $confirmed): void
    {
        if ($confirmed) {
            return;
        }
        $d = $this->duplicates($row, $exceptId);
        if ($d !== []) {
            throw ValidationException::withMessage('confirm_not_duplicate', 'Possible duplicate of ' . implode(', ', array_map(static fn ($r) => $r['name'] . ' (' . $r['customer_code'] . ')', $d))
                . '. Use the existing customer, or tick "This is a different customer" to save anyway.');
        }
    }

    private function nextCode(): string
    {
        $max = 0;
        foreach ($this->db->select("SELECT customer_code FROM sales_customers WHERE customer_code LIKE 'CUS-%' ORDER BY id DESC LIMIT 50") as $r) {
            $max = max($max, (int) substr((string) $r['customer_code'], 4));
        }
        return 'CUS-' . str_pad((string) ($max + 1), 6, '0', STR_PAD_LEFT);
    }

    private static function cut(mixed $v, int $len): ?string
    {
        $v = trim((string) ($v ?? ''));
        return $v === '' ? null : mb_substr($v, 0, $len);
    }
}
