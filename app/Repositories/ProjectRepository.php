<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use PDO;

final class ProjectRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function listByIds(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($projectIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT id, tenant_id, slug, name, description, industry, logo_url, authorized_domains, created_at
             FROM projects WHERE id IN ({$placeholders}) ORDER BY created_at ASC"
        );
        $stmt->execute(array_values($projectIds));
        return array_map([$this, 'mapRow'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function listByTenant(string $tenantId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, tenant_id, slug, name, description, industry, logo_url, authorized_domains, created_at
             FROM projects WHERE tenant_id = :tid ORDER BY created_at ASC'
        );
        $stmt->execute([':tid' => $tenantId]);
        return array_map([$this, 'mapRow'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function countByTenant(string $tenantId): int
    {
        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM projects WHERE tenant_id = :tid');
        $stmt->execute([':tid' => $tenantId]);
        return (int) $stmt->fetchColumn();
    }

    public function findById(string $id): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, tenant_id, slug, name, description, industry, logo_url, authorized_domains, created_at
             FROM projects WHERE id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->mapRow($row) : null;
    }

    public function findByIdAndTenant(string $id, string $tenantId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, tenant_id, slug, name, description, industry, logo_url, authorized_domains, created_at
             FROM projects WHERE id = :id AND tenant_id = :tid LIMIT 1'
        );
        $stmt->execute([':id' => $id, ':tid' => $tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->mapRow($row) : null;
    }

    public function slugExists(string $slug): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT 1 FROM projects WHERE slug = :slug LIMIT 1');
        $stmt->execute([':slug' => $slug]);
        return (bool) $stmt->fetchColumn();
    }

    public function create(array $project, string $ownerUserId): array
    {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO projects (id, tenant_id, slug, name, description, industry, logo_url, authorized_domains, created_at)
                 VALUES (:id, :tenant_id, :slug, :name, :description, :industry, :logo_url, :authorized_domains, :created_at)'
            );
            $stmt->execute([
                ':id' => $project['id'],
                ':tenant_id' => $project['tenantId'] ?? null,
                ':slug' => $project['slug'],
                ':name' => $project['name'],
                ':description' => $project['description'],
                ':industry' => $project['industry'],
                ':logo_url' => $project['logoUrl'],
                ':authorized_domains' => json_encode($project['authorizedDomains'], JSON_UNESCAPED_UNICODE),
                ':created_at' => $project['createdAt'],
            ]);

            $puStmt = $pdo->prepare(
                'INSERT INTO project_users (id, project_id, user_id, role, assigned_at)
                 VALUES (:id, :project_id, :user_id, :role, :assigned_at)'
            );
            $puStmt->execute([
                ':id' => 'pu_' . bin2hex(random_bytes(4)),
                ':project_id' => $project['id'],
                ':user_id' => $ownerUserId,
                ':role' => 'client_admin',
                ':assigned_at' => $project['createdAt'],
            ]);

            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $this->findById($project['id']) ?? $project;
    }

    public function update(string $id, array $fields): ?array
    {
        $current = $this->findById($id);
        if (!$current) {
            return null;
        }

        $name = $fields['name'] ?? $current['name'];
        $description = $fields['description'] ?? $current['description'];
        $industry = $fields['industry'] ?? $current['industry'];
        $domains = $fields['authorizedDomains'] ?? $current['authorizedDomains'];

        $stmt = $this->db->pdo()->prepare(
            'UPDATE projects SET name = :name, description = :description, industry = :industry, authorized_domains = :domains WHERE id = :id'
        );
        $stmt->execute([
            ':name' => $name,
            ':description' => $description,
            ':industry' => $industry,
            ':domains' => json_encode($domains, JSON_UNESCAPED_UNICODE),
            ':id' => $id,
        ]);

        return $this->findById($id);
    }

    public function delete(string $id): bool
    {
        $stmt = $this->db->pdo()->prepare('DELETE FROM projects WHERE id = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    }

    private function mapRow(array $row): array
    {
        return [
            'id' => $row['id'],
            'tenantId' => $row['tenant_id'] ?? null,
            'slug' => $row['slug'],
            'name' => $row['name'],
            'description' => $row['description'],
            'industry' => $row['industry'],
            'logoUrl' => $row['logo_url'],
            'authorizedDomains' => Database::decodeJson($row['authorized_domains'], []),
            'createdAt' => $row['created_at'],
        ];
    }
}
