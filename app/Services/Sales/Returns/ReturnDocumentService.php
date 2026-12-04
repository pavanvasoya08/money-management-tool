<?php

declare(strict_types=1);

namespace App\Services\Sales\Returns;

use App\Core\App;
use App\Core\Database;
use App\Core\Response;
use App\Exceptions\DomainRuleException;
use App\Exceptions\ValidationException;
use App\Services\Files\SecureFileStore;

/**
 * Return documents (customer images, inspection images, courier and return receipts, supporting files): stored
 * outside the web root with random names, checked by content type and size, served only through the authorised
 * download route after the permission and record-scope checks. Uploads, downloads and archiving are audited.
 */
final class ReturnDocumentService
{
    public const TYPES = ['customer_images' => 'Customer return images', 'inspection_images' => 'Product inspection images', 'courier_receipt' => 'Courier receipt',
        'return_receipt' => 'Return receipt', 'supporting' => 'Supporting document'];
    public const OWNERS = ['return', 'pickup', 'receipt', 'inspection'];

    public function __construct(private readonly Database $db)
    {
    }

    public static function store(): SecureFileStore
    {
        return new SecureFileStore(App::basePath('storage/uploads/sales-returns'));
    }

    /** @return list<array<string, mixed>> */
    public function list(int $returnId): array
    {
        return $this->db->select("SELECT d.*, u.name AS uploaded_by_name FROM sales_return_documents d LEFT JOIN users u ON u.id = d.uploaded_by WHERE d.return_id = ? AND d.status = 'active' ORDER BY d.id DESC", [$returnId]);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->first('SELECT * FROM sales_return_documents WHERE id = ?', [$id]);
    }

    /** @param array<string, mixed> $ret @param array<string, mixed> $file @param array<string, mixed> $data @param array<string, mixed> $actor */
    public function upload(array $ret, array $file, array $data, array $actor, bool $httpUpload = true): int
    {
        $type = (string) ($data['document_type'] ?? 'supporting');
        if (!isset(self::TYPES[$type])) {
            throw ValidationException::withMessage('document_type', 'Choose a document type.');
        }
        $owner = (string) ($data['owner_type'] ?? 'return');
        $ownerId = (int) ($data['owner_id'] ?? 0) ?: null;
        if (!in_array($owner, self::OWNERS, true)) {
            $owner = 'return';
        }
        if ($owner !== 'return') {
            $table = ['pickup' => 'sales_return_pickups', 'receipt' => 'sales_return_receipts', 'inspection' => 'sales_return_inspections'][$owner];
            if ($ownerId === null || !$this->db->scalar("SELECT 1 FROM {$table} WHERE id = ? AND return_id = ?", [$ownerId, $ret['id']])) {
                throw ValidationException::withMessage('owner_id', 'The document must belong to this return.');
            }
        } else {
            $ownerId = (int) $ret['id'];
        }
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            $title = self::TYPES[$type];
        }
        $store = self::store();
        $info = $store->validate($file, $httpUpload, 'file');
        $saved = $store->save($file, $info['ext'], $httpUpload);
        $id = $this->db->insert('sales_return_documents', ['return_id' => (int) $ret['id'], 'owner_type' => $owner, 'owner_id' => $ownerId, 'document_type' => $type,
            'title' => mb_substr($title, 0, 150), 'stored_name' => $saved['stored'], 'original_name' => $info['original'], 'mime_type' => $info['mime'], 'size_bytes' => $info['size'],
            'sha256' => $saved['sha256'], 'status' => 'active', 'uploaded_by' => (int) $actor['id'], 'created_at' => now(), 'updated_at' => now()]);
        App::activity()->log('sales.return_document_uploaded', "Uploaded \"{$info['original']}\" to return {$ret['return_no']}", SalesReturnService::SUBJECT, (int) $ret['id'],
            module: SalesReturnService::MODULE, newValues: ['document_id' => $id, 'type' => $type, 'size' => $info['size'], 'owner' => $owner], userId: (int) $actor['id']);
        return $id;
    }

    /** @param array<string, mixed> $doc @param array<string, mixed> $actor */
    public function archive(array $doc, string $reason, array $actor): void
    {
        if ($doc['status'] !== 'active') {
            throw new DomainRuleException('Already archived.');
        }
        if (trim($reason) === '') {
            throw ValidationException::withMessage('reason', 'A reason is required.');
        }
        $this->db->update('sales_return_documents', ['status' => 'archived', 'updated_at' => now()], ['id' => $doc['id']]);
        App::activity()->log('sales.return_document_archived', "Archived return document \"{$doc['original_name']}\"", SalesReturnService::SUBJECT, (int) $doc['return_id'],
            module: SalesReturnService::MODULE, newValues: ['document_id' => (int) $doc['id'], 'reason' => $reason], userId: (int) $actor['id']);
    }

    /** @param array<string, mixed> $doc @param array<string, mixed> $actor */
    public function response(array $doc, bool $inline, array $actor): Response
    {
        App::activity()->log('sales.return_document_' . ($inline ? 'viewed' : 'downloaded'), ($inline ? 'Viewed' : 'Downloaded') . " return document \"{$doc['original_name']}\"", SalesReturnService::SUBJECT,
            (int) $doc['return_id'], module: SalesReturnService::MODULE, newValues: ['document_id' => (int) $doc['id']], userId: (int) $actor['id']);
        return self::store()->response((string) $doc['stored_name'], (string) $doc['mime_type'], (string) $doc['original_name'], $inline && in_array($doc['mime_type'], SecureFileStore::PREVIEWABLE, true));
    }
}
