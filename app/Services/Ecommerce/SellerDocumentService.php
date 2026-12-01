<?php

declare(strict_types=1);

namespace App\Services\Ecommerce;

use App\Core\App;
use App\Core\Database;
use App\Core\Response;
use App\Exceptions\DomainRuleException;
use App\Exceptions\ValidationException;
use App\Services\Files\SecureFileStore;

/**
 * Seller account documents (agreements, GST documents, marketplace verification, store and authorisation
 * documents): stored outside the web root with random names, checked by content and size, served only after
 * the permission, record-scope and assignment checks; uploads, views, downloads and archiving are logged.
 */
final class SellerDocumentService
{
    public const TYPES = ['seller_agreement' => 'Seller agreement', 'gst_document' => 'GST document', 'verification' => 'Marketplace verification',
        'store_document' => 'Store document', 'authorization' => 'Account authorisation', 'other' => 'Other attachment'];

    public function __construct(private readonly Database $db)
    {
    }

    public static function store(): SecureFileStore
    {
        return new SecureFileStore(App::basePath('storage/uploads/seller-account-documents'));
    }

    /** @return list<array<string, mixed>> */
    public function list(int $accountId, bool $withArchived = false): array
    {
        return $this->db->select('SELECT d.*, u.name AS uploaded_by_name FROM ecommerce_seller_account_documents d LEFT JOIN users u ON u.id = d.uploaded_by WHERE d.seller_account_id = ?'
            . ($withArchived ? '' : " AND d.status = 'active'") . ' ORDER BY d.id DESC', [$accountId]);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->first('SELECT * FROM ecommerce_seller_account_documents WHERE id = ?', [$id]);
    }

    /** @param array<string, mixed> $a @param array<string, mixed> $file @param array<string, mixed> $data @param array<string, mixed> $actor */
    public function upload(array $a, array $file, array $data, array $actor, bool $httpUpload = true): int
    {
        if ($a['account_status'] === 'archived') {
            throw new DomainRuleException('This seller account is archived and read-only.');
        }
        $type = (string) ($data['document_type'] ?? 'other');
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
        $id = $this->db->insert('ecommerce_seller_account_documents', ['seller_account_id' => (int) $a['id'], 'document_type' => $type, 'title' => mb_substr($title, 0, 150),
            'description' => $desc !== '' ? mb_substr($desc, 0, 500) : null, 'stored_name' => $saved['stored'], 'original_name' => $info['original'], 'mime_type' => $info['mime'],
            'size_bytes' => $info['size'], 'sha256' => $saved['sha256'], 'status' => 'active', 'uploaded_by' => (int) $actor['id'], 'created_at' => now(), 'updated_at' => now()]);
        SellerAccountHistory::write($this->db, (int) $a['id'], 'document_uploaded', null, ['document_id' => $id, 'title' => $title, 'type' => $type, 'file' => $info['original']], null, $actor);
        App::activity()->log('seller_accounts.document_uploaded', "Uploaded \"{$info['original']}\" to seller account {$a['account_code']}", 'seller_account', (int) $a['id'],
            module: SellerAccountScope::MODULE, newValues: ['document_id' => $id, 'type' => $type, 'size' => $info['size']]);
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
        $this->db->update('ecommerce_seller_account_documents', ['status' => 'archived', 'archive_reason' => mb_substr($reason, 0, 255), 'archived_by' => (int) $actor['id'],
            'archived_at' => now(), 'updated_at' => now()], ['id' => $doc['id']]);
        SellerAccountHistory::write($this->db, (int) $doc['seller_account_id'], 'document_archived', null, ['document_id' => (int) $doc['id'], 'title' => $doc['title']], $reason, $actor);
        App::activity()->log('seller_accounts.document_archived', "Archived seller account document \"{$doc['original_name']}\"", 'seller_account', (int) $doc['seller_account_id'],
            module: SellerAccountScope::MODULE, newValues: ['document_id' => (int) $doc['id'], 'reason' => $reason]);
    }

    /** @param array<string, mixed> $doc @param array<string, mixed> $actor */
    public function response(array $doc, bool $inline, array $actor): Response
    {
        $event = $inline ? 'document_viewed' : 'document_downloaded';
        SellerAccountHistory::write($this->db, (int) $doc['seller_account_id'], $event, null, ['document_id' => (int) $doc['id'], 'title' => $doc['title']], null, $actor);
        App::activity()->log('seller_accounts.' . $event, ($inline ? 'Viewed' : 'Downloaded') . " seller account document \"{$doc['original_name']}\"", 'seller_account', (int) $doc['seller_account_id'],
            module: SellerAccountScope::MODULE, newValues: ['document_id' => (int) $doc['id']]);
        return self::store()->response((string) $doc['stored_name'], (string) $doc['mime_type'], (string) $doc['original_name'], $inline && in_array($doc['mime_type'], SecureFileStore::PREVIEWABLE, true));
    }
}
