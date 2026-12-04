<?php

declare(strict_types=1);

namespace App\Services\Sales\Refunds;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\DomainRuleException;
use App\Exceptions\ValidationException;
use App\Services\Files\SecureFileStore;

/**
 * Refund documents (payment proof, gateway / marketplace reports, customer requests): stored outside the web root with
 * random names, checked by content type and size, served only through the authorised download route after the
 * permission and record-scope checks. Archived, never deleted. A document is evidence for a person to check — it does
 * not confirm a payment by itself.
 */
final class RefundDocumentService
{
    public const TYPES = ['payment_proof' => 'Payment proof', 'gateway_report' => 'Gateway refund report', 'marketplace_report' => 'Marketplace refund / settlement report',
        'customer_request' => 'Customer request', 'supporting' => 'Supporting document'];

    public function __construct(private readonly Database $db)
    {
    }

    public static function store(): SecureFileStore
    {
        return new SecureFileStore(App::basePath('storage/uploads/sales-refunds'));
    }

    /** @return list<array<string, mixed>> */
    public function list(int $refundId): array
    {
        return $this->db->select("SELECT d.*, u.name AS uploaded_by_name, t.transaction_no FROM sales_refund_documents d LEFT JOIN users u ON u.id = d.uploaded_by
            LEFT JOIN sales_refund_transactions t ON t.id = d.transaction_id WHERE d.refund_id = ? AND d.status = 'active' ORDER BY d.id DESC", [$refundId]);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->first('SELECT * FROM sales_refund_documents WHERE id = ?', [$id]);
    }

    /** @param array<string, mixed> $refund @param array<string, mixed> $file @param array<string, mixed> $data @param array<string, mixed> $actor */
    public function upload(array $refund, array $file, array $data, array $actor, bool $httpUpload = true): int
    {
        $type = (string) ($data['document_type'] ?? 'supporting');
        if (!isset(self::TYPES[$type])) {
            throw ValidationException::withMessage('document_type', 'Choose a document type.');
        }
        $txnId = (int) ($data['transaction_id'] ?? 0) ?: null;
        if ($txnId !== null && !$this->db->scalar('SELECT 1 FROM sales_refund_transactions WHERE id = ? AND refund_id = ?', [$txnId, $refund['id']])) {
            throw ValidationException::withMessage('transaction_id', 'The payment must belong to this refund.');
        }
        $title = trim((string) ($data['title'] ?? '')) ?: self::TYPES[$type];
        $store = self::store();
        $info = $store->validate($file, $httpUpload, 'file');
        $saved = $store->save($file, $info['ext'], $httpUpload);
        $id = $this->db->insert('sales_refund_documents', ['refund_id' => (int) $refund['id'], 'transaction_id' => $txnId, 'document_type' => $type, 'title' => mb_substr($title, 0, 150),
            'stored_name' => $saved['stored'], 'original_name' => $info['original'], 'mime_type' => $info['mime'], 'size_bytes' => $info['size'], 'sha256' => $saved['sha256'],
            'status' => 'active', 'uploaded_by' => (int) $actor['id'], 'created_at' => now(), 'updated_at' => now()]);
        App::activity()->log('sales.refund_document_uploaded', "Uploaded \"{$info['original']}\" to refund {$refund['refund_no']}", SalesRefundService::SUBJECT, (int) $refund['id'],
            module: SalesRefundService::MODULE, newValues: ['document_id' => $id, 'type' => $type, 'size' => $info['size']], userId: (int) $actor['id']);
        return $id;
    }

    /** @param array<string, mixed> $doc @param array<string, mixed> $refund @param array<string, mixed> $actor */
    public function archive(array $doc, array $refund, array $actor): void
    {
        if ((int) $doc['refund_id'] !== (int) $refund['id'] || $doc['status'] !== 'active') {
            throw new DomainRuleException('Document not found.');
        }
        $this->db->update('sales_refund_documents', ['status' => 'archived', 'updated_at' => now()], ['id' => $doc['id']]);
        App::activity()->log('sales.refund_document_archived', "Archived \"{$doc['original_name']}\" on refund {$refund['refund_no']}", SalesRefundService::SUBJECT, (int) $refund['id'],
            module: SalesRefundService::MODULE, userId: (int) $actor['id']);
    }

    /** @param array<string, mixed> $doc */
    public function read(array $doc): string
    {
        $bytes = self::store()->read((string) $doc['stored_name']);
        if (hash('sha256', $bytes) !== $doc['sha256']) {
            throw new DomainRuleException('The stored file does not match its checksum.');
        }
        App::activity()->log('sales.refund_document_downloaded', "Downloaded \"{$doc['original_name']}\"", SalesRefundService::SUBJECT, (int) $doc['refund_id'], module: SalesRefundService::MODULE);
        return $bytes;
    }
}
