<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use PDO;

final class TenantRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function listAll(): array
    {
        $rows = $this->db->pdo()->query(
            'SELECT * FROM tenants ORDER BY created_at DESC'
        )->fetchAll(PDO::FETCH_ASSOC);
        return array_map([$this, 'mapRow'], $rows);
    }

    public function findById(string $id): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM tenants WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->mapRow($row) : null;
    }

    public function slugExists(string $slug): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT 1 FROM tenants WHERE slug = :slug LIMIT 1');
        $stmt->execute([':slug' => $slug]);
        return (bool) $stmt->fetchColumn();
    }

    public function create(array $tenant): array
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO tenants (id, name, slug, contact_email, status, notes, created_at, updated_at)
             VALUES (:id, :name, :slug, :contact_email, :status, :notes, :created_at, :updated_at)'
        );
        $stmt->execute([
            ':id' => $tenant['id'],
            ':name' => $tenant['name'],
            ':slug' => $tenant['slug'],
            ':contact_email' => $tenant['contactEmail'] ?? '',
            ':status' => $tenant['status'] ?? 'active',
            ':notes' => $tenant['notes'] ?? '',
            ':created_at' => $tenant['createdAt'],
            ':updated_at' => $tenant['updatedAt'] ?? $tenant['createdAt'],
        ]);
        return $this->findById($tenant['id']) ?? $tenant;
    }

    public function update(string $id, array $fields): ?array
    {
        $current = $this->findById($id);
        if ($current === null) {
            return null;
        }
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $stmt = $this->db->pdo()->prepare(
            'UPDATE tenants SET name = :name, contact_email = :contact_email, status = :status, notes = :notes, updated_at = :updated_at WHERE id = :id'
        );
        $stmt->execute([
            ':name' => $fields['name'] ?? $current['name'],
            ':contact_email' => $fields['contactEmail'] ?? $current['contactEmail'],
            ':status' => $fields['status'] ?? $current['status'],
            ':notes' => $fields['notes'] ?? $current['notes'],
            ':updated_at' => $now,
            ':id' => $id,
        ]);
        return $this->findById($id);
    }

    private function mapRow(array $r): array
    {
        return [
            'id' => $r['id'],
            'name' => $r['name'],
            'slug' => $r['slug'],
            'contactEmail' => $r['contact_email'],
            'status' => $r['status'],
            'notes' => $r['notes'],
            'createdAt' => $r['created_at'],
            'updatedAt' => $r['updated_at'],
        ];
    }
}
