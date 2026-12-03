<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Core\App;
use App\Core\Database;
use App\Core\Response;
use App\Exceptions\DomainRuleException;
use App\Exceptions\ValidationException;
use App\Services\Files\SecureFileStore;

/**
 * Order documents (customer purchase orders, marketplace documents, supporting and internal files): stored
 * outside the web root with random names, checked by content and size, served only after the permission and
 * record-scope checks; uploads, views, downloads and archiving are written to the order history and audit log.
 */
final class SalesDocumentService
{
    public const TYPES = ['customer_po' => 'Customer purchase order', 'marketplace' => 'Marketplace order document', 'supporting' => 'Supporting document', 'internal' => 'Internal attachment'];

    public function __construct(private readonly Database $db)
    {
    }

    public static function store(): SecureFileStore
    {
        return new SecureFileStore(App::basePath('storage/uploads/sales-order-documents'));
    }

    /** Posted invoice PDFs (Phase 9B): generated once at posting, served only after the permission checks. */
    public static function invoiceStore(): SecureFileStore
    {
        return new SecureFileStore(App::basePath('storage/uploads/sales-invoices'));
    }

    /** Package images and delivery documents (Phase 9B). */
    public static function fulfillmentStore(): SecureFileStore
    {
        return new SecureFileStore(App::basePath('storage/uploads/sales-fulfillment'));
    }

    /** @return list<array<string, mixed>> */
    public function list(int $orderId, bool $withArchived = false): array
    {
        return $this->db->select('SELECT d.*, u.name AS uploaded_by_name FROM sales_order_documents d LEFT JOIN users u ON u.id = d.uploaded_by WHERE d.order_id = ?'
            . ($withArchived ? '' : " AND d.status = 'active'") . ' ORDER BY d.id DESC', [$orderId]);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->first('SELECT * FROM sales_order_documents WHERE id = ?', [$id]);
    }

    /** @param array<string, mixed> $order @param array<string, mixed> $file @param array<string, mixed> $data @param array<string, mixed> $actor */
    public function upload(array $order, array $file, array $data, array $actor, bool $httpUpload = true): int
    {
        $type = (string) ($data['document_type'] ?? 'supporting');
        if (!isset(self::TYPES[$type])) {
            throw ValidationException::withMessage('document_type', 'Choose a document type.');
        }
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            throw ValidationException::withMessage('title', 'Enter a document title.');
        }
        $desc = trim((string) ($data['description'] ?? ''));
        $store = self::store();
        $info = $store->validate($file, $httpUpload, 'file');
        $saved = $store->save($file, $info['ext'], $httpUpload);
        $id = $this->db->insert('sales_order_documents', ['order_id' => (int) $order['id'], 'document_type' => $type, 'title' => mb_substr($title, 0, 150),
            'description' => $desc !== '' ? mb_substr($desc, 0, 500) : null, 'stored_name' => $saved['stored'], 'original_name' => $info['original'], 'mime_type' => $info['mime'],
            'size_bytes' => $info['size'], 'sha256' => $saved['sha256'], 'status' => 'active', 'uploaded_by' => (int) $actor['id'], 'created_at' => now(), 'updated_at' => now()]);
        (new SalesOrderService($this->db))->activityLog((int) $order['id'], 'document_uploaded', 'Document uploaded: ' . $title . ' (' . self::TYPES[$type] . ')', $actor);
        App::activity()->log('sales.document_uploaded', "Uploaded \"{$info['original']}\" to sales order {$order['order_number']}", 'sales_order', (int) $order['id'],
            module: SalesOrderService::MODULE, newValues: ['document_id' => $id, 'type' => $type, 'size' => $info['size']]);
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
        $this->db->update('sales_order_documents', ['status' => 'archived', 'archive_reason' => mb_substr($reason, 0, 255), 'archived_by' => (int) $actor['id'],
            'archived_at' => now(), 'updated_at' => now()], ['id' => $doc['id']]);
        (new SalesOrderService($this->db))->activityLog((int) $doc['order_id'], 'document_archived', 'Document archived: ' . $doc['title'] . ' — ' . $reason, $actor);
        App::activity()->log('sales.document_archived', "Archived sales order document \"{$doc['original_name']}\"", 'sales_order', (int) $doc['order_id'],
            module: SalesOrderService::MODULE, newValues: ['document_id' => (int) $doc['id'], 'reason' => $reason]);
    }

    /** @param array<string, mixed> $doc @param array<string, mixed> $actor */
    public function response(array $doc, bool $inline, array $actor): Response
    {
        $event = $inline ? 'document_viewed' : 'document_downloaded';
        (new SalesOrderService($this->db))->activityLog((int) $doc['order_id'], $event, ($inline ? 'Viewed' : 'Downloaded') . ' document: ' . $doc['title'], $actor);
        App::activity()->log('sales.' . $event, ($inline ? 'Viewed' : 'Downloaded') . " sales order document \"{$doc['original_name']}\"", 'sales_order', (int) $doc['order_id'],
            module: SalesOrderService::MODULE, newValues: ['document_id' => (int) $doc['id']]);
        return self::store()->response((string) $doc['stored_name'], (string) $doc['mime_type'], (string) $doc['original_name'], $inline && in_array($doc['mime_type'], SecureFileStore::PREVIEWABLE, true));
    }
}
