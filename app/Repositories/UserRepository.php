<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use PDO;

final class UserRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function findById(string $id): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, tenant_id, name, email, password_hash, global_role, status, permissions_json, created_at
             FROM users WHERE id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->mapUser($row) : null;
    }

    public function findByEmail(string $email): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, tenant_id, name, email, password_hash, global_role, status, permissions_json, created_at
             FROM users WHERE LOWER(email) = LOWER(:email) LIMIT 1'
        );
        $stmt->execute([':email' => trim($email)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->mapUser($row) : null;
    }

    public function emailExists(string $email): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT 1 FROM users WHERE LOWER(email) = LOWER(:email) LIMIT 1');
        $stmt->execute([':email' => trim($email)]);
        return (bool) $stmt->fetchColumn();
    }

    public function create(array $user): array
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO users (id, tenant_id, name, email, password_hash, global_role, status, permissions_json, created_at)
             VALUES (:id, :tenant_id, :name, :email, :password_hash, :global_role, :status, :permissions_json, :created_at)'
        );
        $stmt->execute([
            ':id' => $user['id'],
            ':tenant_id' => $user['tenantId'] ?? null,
            ':name' => $user['name'],
            ':email' => $user['email'],
            ':password_hash' => $user['passwordHash'],
            ':global_role' => $user['role'],
            ':status' => $user['status'] ?? 'active',
            ':permissions_json' => json_encode($user['permissions'] ?? [], JSON_UNESCAPED_UNICODE),
            ':created_at' => $user['createdAt'],
        ]);
        return $this->findById($user['id']) ?? $user;
    }

    public function listByTenant(string $tenantId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, tenant_id, name, email, global_role, status, permissions_json, created_at
             FROM users WHERE tenant_id = :tid ORDER BY created_at ASC'
        );
        $stmt->execute([':tid' => $tenantId]);
        return array_map([$this, 'mapSafeUser'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function listAllClientAdmins(): array
    {
        $rows = $this->db->pdo()->query(
            "SELECT id, tenant_id, name, email, global_role, status, permissions_json, created_at
             FROM users WHERE global_role IN ('client_admin', 'client_operator') ORDER BY created_at DESC"
        )->fetchAll(PDO::FETCH_ASSOC);
        return array_map([$this, 'mapSafeUser'], $rows);
    }

    public function updateStatusForTenantUser(string $userId, string $tenantId, string $status): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE users SET status = :status WHERE id = :id AND tenant_id = :tid'
        );
        $stmt->execute([':status' => $status, ':id' => $userId, ':tid' => $tenantId]);
        $row = $this->findById($userId);
        if (!$row || $row['tenantId'] !== $tenantId) {
            return null;
        }
        unset($row['passwordHash']);
        return $row;
    }

    public function createSession(string $tokenHash, string $userId, int $ttlSeconds): void
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $exp = gmdate('Y-m-d\TH:i:s\Z', time() + $ttlSeconds);
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO auth_sessions (token_hash, user_id, expires_at, created_at) VALUES (:token_hash, :user_id, :expires_at, :created_at)'
        );
        $stmt->execute([
            ':token_hash' => $tokenHash,
            ':user_id' => $userId,
            ':expires_at' => $exp,
            ':created_at' => $now,
        ]);
    }

    public function findUserBySessionTokenHash(string $tokenHash): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT u.id, u.tenant_id, u.name, u.email, u.global_role, u.status, u.permissions_json, u.created_at, s.expires_at
             FROM auth_sessions s
             INNER JOIN users u ON u.id = s.user_id
             WHERE s.token_hash = :token_hash
             LIMIT 1'
        );
        $stmt->execute([':token_hash' => $tokenHash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $expTs = strtotime((string) $row['expires_at']);
        if ($expTs !== false && $expTs < time()) {
            $this->deleteSession($tokenHash);
            return null;
        }
        return $this->mapSafeUser($row);
    }

    public function deleteSession(string $tokenHash): void
    {
        $stmt = $this->db->pdo()->prepare('DELETE FROM auth_sessions WHERE token_hash = :token_hash');
        $stmt->execute([':token_hash' => $tokenHash]);
    }

    /**
     * @return string[]
     */
    public function getAuthorizedProjectIds(string $userId, string $globalRole = '', ?string $tenantId = null): array
    {
        // El superadmin nunca accede a proyectos/conversaciones privadas de los clientes
        if ($globalRole === 'superadmin') {
            return [];
        }
        if ($tenantId === null || $tenantId === '') {
            return [];
        }
        if (in_array($globalRole, ['client_admin', 'owner', 'admin'], true)) {
            $stmt = $this->db->pdo()->prepare(
                'SELECT id FROM projects WHERE tenant_id = :tid ORDER BY created_at ASC'
            );
            $stmt->execute([':tid' => $tenantId]);
            return array_map(static fn (array $r): string => (string) $r['id'], $stmt->fetchAll(PDO::FETCH_ASSOC));
        }

        $stmt = $this->db->pdo()->prepare(
            'SELECT pu.project_id
             FROM project_users pu
             INNER JOIN projects p ON p.id = pu.project_id
             WHERE pu.user_id = :user_id AND p.tenant_id = :tid'
        );
        $stmt->execute([':user_id' => $userId, ':tid' => $tenantId]);
        $ids = array_map(static fn (array $r): string => (string) $r['project_id'], $stmt->fetchAll(PDO::FETCH_ASSOC));
        if ($ids !== []) {
            return $ids;
        }

        // Si es client_operator sin asignación específica aún, permite proyectos del mismo tenant solo lectura/atención
        if ($globalRole === 'client_operator') {
            $stmtAll = $this->db->pdo()->prepare('SELECT id FROM projects WHERE tenant_id = :tid ORDER BY created_at ASC');
            $stmtAll->execute([':tid' => $tenantId]);
            return array_map(static fn (array $r): string => (string) $r['id'], $stmtAll->fetchAll(PDO::FETCH_ASSOC));
        }
        return [];
    }

    public function getProjectRole(string $userId, string $projectId, string $globalRole = '', ?string $tenantId = null): ?string
    {
        if ($globalRole === 'superadmin') {
            return null;
        }
        if ($tenantId === null || $tenantId === '') {
            return null;
        }

        $stmtProj = $this->db->pdo()->prepare('SELECT tenant_id FROM projects WHERE id = :pid LIMIT 1');
        $stmtProj->execute([':pid' => $projectId]);
        $projTenant = $stmtProj->fetchColumn();
        if (!is_string($projTenant) || $projTenant !== $tenantId) {
            return null;
        }

        if ($globalRole === 'client_admin' || $globalRole === 'owner') {
            return 'client_admin';
        }

        $stmt = $this->db->pdo()->prepare(
            'SELECT role FROM project_users WHERE user_id = :user_id AND project_id = :project_id LIMIT 1'
        );
        $stmt->execute([':user_id' => $userId, ':project_id' => $projectId]);
        $role = $stmt->fetchColumn();
        if (is_string($role) && $role !== '') {
            return $role;
        }

        return $globalRole === 'client_operator' ? 'client_operator' : null;
    }

    public function listProjectUsers(array $allowedProjectIds): array
    {
        if ($allowedProjectIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($allowedProjectIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT id, project_id, user_id, role, assigned_at FROM project_users WHERE project_id IN ({$placeholders}) ORDER BY assigned_at ASC"
        );
        $stmt->execute(array_values($allowedProjectIds));
        return array_map(static fn (array $r): array => [
            'id' => $r['id'],
            'projectId' => $r['project_id'],
            'userId' => $r['user_id'],
            'role' => $r['role'],
            'assignedAt' => $r['assigned_at'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private function mapUser(array $row): array
    {
        $safe = $this->mapSafeUser($row);
        $safe['passwordHash'] = $row['password_hash'];
        return $safe;
    }

    private function mapSafeUser(array $row): array
    {
        return [
            'id' => $row['id'],
            'tenantId' => $row['tenant_id'] ?: null,
            'name' => $row['name'],
            'email' => $row['email'],
            'role' => $row['global_role'],
            'status' => $row['status'] ?? 'active',
            'permissions' => Database::decodeJson($row['permissions_json'] ?? '{}', []),
            'createdAt' => $row['created_at'],
        ];
    }
}
