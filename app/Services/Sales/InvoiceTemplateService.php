<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\ValidationException;

/**
 * Invoice templates: title, accent colour, header / footer notes, terms, signature area and — when chosen by a user
 * allowed to manage templates — an active company bank account printed for payment. Templates change only how
 * future invoices look: a posted invoice keeps the template and bank details it was posted with (snapshot).
 */
final class InvoiceTemplateService
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        return $this->db->select('SELECT t.*, b.display_name AS bank_name, b.account_number_last4, (SELECT COUNT(*) FROM sales_invoices i WHERE i.template_id = t.id) AS used
            FROM sales_invoice_templates t LEFT JOIN bank_accounts b ON b.id = t.bank_account_id ORDER BY t.is_default DESC, t.name');
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->first('SELECT * FROM sales_invoice_templates WHERE id = ?', [$id]);
    }

    /** @param array<string, mixed> $data @param array<string, mixed> $actor */
    public function save(?array $tpl, array $data, array $actor): int
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessage('name', 'Name the template.');
        }
        $title = trim((string) ($data['title'] ?? 'Tax Invoice')) ?: 'Tax Invoice';
        $color = strtolower(trim((string) ($data['accent_color'] ?? '#1d4ed8')));
        if (!preg_match('/^#[0-9a-f]{6}$/', $color)) {
            throw ValidationException::withMessage('accent_color', 'Use a colour like #1d4ed8.');
        }
        $bank = (int) ($data['bank_account_id'] ?? 0) ?: null;
        $showBank = !empty($data['show_bank_details']);
        if ($showBank && ($bank === null || !$this->db->scalar("SELECT 1 FROM bank_accounts WHERE id = ? AND status = 'active' AND is_archived = 0", [$bank]))) {
            throw ValidationException::withMessage('bank_account_id', 'Choose an active bank account to print.');
        }
        $row = ['name' => mb_substr($name, 0, 100), 'title' => mb_substr($title, 0, 60), 'accent_color' => $color,
            'header_note' => mb_substr(trim((string) ($data['header_note'] ?? '')), 0, 255) ?: null, 'terms' => mb_substr(trim((string) ($data['terms'] ?? '')), 0, 2000) ?: null,
            'footer_note' => mb_substr(trim((string) ($data['footer_note'] ?? '')), 0, 255) ?: null, 'bank_account_id' => $showBank ? $bank : null, 'show_bank_details' => $showBank ? 1 : 0,
            'show_signature' => !empty($data['show_signature']) ? 1 : 0, 'signature_label' => mb_substr(trim((string) ($data['signature_label'] ?? '')), 0, 100) ?: 'Authorised Signatory',
            'is_default' => !empty($data['is_default']) ? 1 : 0, 'status' => ($data['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active', 'updated_by' => $actor['id'] ?? null, 'updated_at' => now()];
        $id = $this->db->transaction(function () use ($tpl, $row, $actor): int {
            if ($row['is_default']) {
                $this->db->execute('UPDATE sales_invoice_templates SET is_default = 0');
            }
            if ($tpl === null) {
                return $this->db->insert('sales_invoice_templates', $row + ['created_by' => $actor['id'] ?? null, 'created_at' => now()]);
            }
            $this->db->update('sales_invoice_templates', $row, ['id' => $tpl['id']]);
            return (int) $tpl['id'];
        });
        App::activity()->log($tpl === null ? 'sales.invoice_template_created' : 'sales.invoice_template_updated', ($tpl === null ? 'Created' : 'Updated') . ' invoice template ' . $row['name'],
            'sales_invoice_template', $id, module: InvoiceService::MODULE, newValues: array_diff_key($row, ['updated_at' => 1, 'updated_by' => 1]));
        return $id;
    }
}
