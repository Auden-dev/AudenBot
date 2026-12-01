<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use PDO;

final class SubscriptionRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function listAll(): array
    {
        $rows = $this->db->pdo()->query(
            'SELECT * FROM subscriptions ORDER BY created_at DESC'
        )->fetchAll(PDO::FETCH_ASSOC);
        return array_map([$this, 'mapRow'], $rows);
    }

    public function findById(string $id): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM subscriptions WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->mapRow($row) : null;
    }

    public function findLatestByTenant(string $tenantId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM subscriptions WHERE tenant_id = :tid ORDER BY created_at DESC LIMIT 1'
        );
        $stmt->execute([':tid' => $tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->mapRow($row) : null;
    }

    public function create(array $sub): array
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO subscriptions (
                id, tenant_id, plan_id, status, starts_at, expires_at, trial_ends_at,
                limits_json, features_json, ai_mode, allowed_ai_providers, allowed_ai_models,
                renewal_terms, auto_renew, last_validated_at, validation_cache_until, cache_invalidated_at,
                created_at, updated_at
             ) VALUES (
                :id, :tenant_id, :plan_id, :status, :starts_at, :expires_at, :trial_ends_at,
                :limits_json, :features_json, :ai_mode, :allowed_ai_providers, :allowed_ai_models,
                :renewal_terms, :auto_renew, :last_validated_at, :validation_cache_until, :cache_invalidated_at,
                :created_at, :updated_at
             )'
        );
        $stmt->execute([
            ':id' => $sub['id'],
            ':tenant_id' => $sub['tenantId'],
            ':plan_id' => $sub['planId'],
            ':status' => $sub['status'],
            ':starts_at' => $sub['startsAt'],
            ':expires_at' => $sub['expiresAt'] ?? null,
            ':trial_ends_at' => $sub['trialEndsAt'] ?? null,
            ':limits_json' => json_encode($sub['limits'] ?? [], JSON_UNESCAPED_UNICODE),
            ':features_json' => json_encode($sub['features'] ?? [], JSON_UNESCAPED_UNICODE),
            ':ai_mode' => $sub['aiMode'] ?? 'byok',
            ':allowed_ai_providers' => json_encode($sub['allowedAiProviders'] ?? [], JSON_UNESCAPED_UNICODE),
            ':allowed_ai_models' => json_encode($sub['allowedAiModels'] ?? [], JSON_UNESCAPED_UNICODE),
            ':renewal_terms' => $sub['renewalTerms'] ?? 'Mensual',
            ':auto_renew' => $this->db->boolParam((bool) ($sub['autoRenew'] ?? false)),
            ':last_validated_at' => $sub['lastValidatedAt'] ?? null,
            ':validation_cache_until' => $sub['validationCacheUntil'] ?? null,
            ':cache_invalidated_at' => $sub['cacheInvalidatedAt'] ?? null,
            ':created_at' => $sub['createdAt'],
            ':updated_at' => $sub['updatedAt'] ?? $sub['createdAt'],
        ]);
        return $this->findById($sub['id']) ?? $sub;
    }

    public function update(string $id, array $fields): ?array
    {
        $current = $this->findById($id);
        if ($current === null) {
            return null;
        }
        $merged = array_merge($current, $fields);
        $now = gmdate('Y-m-d\TH:i:s\Z');

        $stmt = $this->db->pdo()->prepare(
            'UPDATE subscriptions SET
                plan_id = :plan_id,
                status = :status,
                starts_at = :starts_at,
                expires_at = :expires_at,
                trial_ends_at = :trial_ends_at,
                limits_json = :limits_json,
                features_json = :features_json,
                ai_mode = :ai_mode,
                allowed_ai_providers = :allowed_ai_providers,
                allowed_ai_models = :allowed_ai_models,
                renewal_terms = :renewal_terms,
                auto_renew = :auto_renew,
                last_validated_at = :last_validated_at,
                validation_cache_until = :validation_cache_until,
                cache_invalidated_at = :cache_invalidated_at,
                updated_at = :updated_at
             WHERE id = :id'
        );
        $stmt->execute([
            ':plan_id' => $merged['planId'],
            ':status' => $merged['status'],
            ':starts_at' => $merged['startsAt'],
            ':expires_at' => $merged['expiresAt'],
            ':trial_ends_at' => $merged['trialEndsAt'],
            ':limits_json' => json_encode($merged['limits'], JSON_UNESCAPED_UNICODE),
            ':features_json' => json_encode($merged['features'], JSON_UNESCAPED_UNICODE),
            ':ai_mode' => $merged['aiMode'],
            ':allowed_ai_providers' => json_encode($merged['allowedAiProviders'], JSON_UNESCAPED_UNICODE),
            ':allowed_ai_models' => json_encode($merged['allowedAiModels'], JSON_UNESCAPED_UNICODE),
            ':renewal_terms' => $merged['renewalTerms'],
            ':auto_renew' => $this->db->boolParam((bool) $merged['autoRenew']),
            ':last_validated_at' => $merged['lastValidatedAt'],
            ':validation_cache_until' => $merged['validationCacheUntil'],
            ':cache_invalidated_at' => $merged['cacheInvalidatedAt'],
            ':updated_at' => $now,
            ':id' => $id,
        ]);

        return $this->findById($id);
    }

    public function updateValidationTimestamps(string $id, string $validatedAt, string $cacheUntil): void
    {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE subscriptions SET last_validated_at = :val_at, validation_cache_until = :cache_until WHERE id = :id'
        );
        $stmt->execute([
            ':val_at' => $validatedAt,
            ':cache_until' => $cacheUntil,
            ':id' => $id,
        ]);
    }

    public function invalidateTenantCache(string $tenantId): void
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $stmt = $this->db->pdo()->prepare(
            'UPDATE subscriptions SET validation_cache_until = NULL, cache_invalidated_at = :inv_at WHERE tenant_id = :tid'
        );
        $stmt->execute([':inv_at' => $now, ':tid' => $tenantId]);
    }

    public function addAuditLog(array $log): void
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO subscription_audit_logs (id, subscription_id, tenant_id, actor_user_id, action, previous_state_json, new_state_json, reason, created_at)
             VALUES (:id, :subscription_id, :tenant_id, :actor_user_id, :action, :prev, :next, :reason, :created_at)'
        );
        $stmt->execute([
            ':id' => $log['id'],
            ':subscription_id' => $log['subscriptionId'],
            ':tenant_id' => $log['tenantId'],
            ':actor_user_id' => $log['actorUserId'],
            ':action' => $log['action'],
            ':prev' => json_encode($log['previousState'] ?? [], JSON_UNESCAPED_UNICODE),
            ':next' => json_encode($log['newState'] ?? [], JSON_UNESCAPED_UNICODE),
            ':reason' => $log['reason'] ?? '',
            ':created_at' => $log['createdAt'],
        ]);
    }

    public function listAuditLogs(?string $tenantId = null, int $limit = 120): array
    {
        if ($tenantId !== null && $tenantId !== '') {
            $stmt = $this->db->pdo()->prepare(
                'SELECT * FROM subscription_audit_logs WHERE tenant_id = :tid ORDER BY created_at DESC LIMIT :lim'
            );
            $stmt->bindValue(':tid', $tenantId);
            $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
            $stmt->execute();
        } else {
            $stmt = $this->db->pdo()->prepare(
                'SELECT * FROM subscription_audit_logs ORDER BY created_at DESC LIMIT :lim'
            );
            $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
            $stmt->execute();
        }
        return array_map(static fn (array $r): array => [
            'id' => $r['id'],
            'subscriptionId' => $r['subscription_id'],
            'tenantId' => $r['tenant_id'],
            'actorUserId' => $r['actor_user_id'],
            'action' => $r['action'],
            'previousState' => Database::decodeJson($r['previous_state_json'], []),
            'newState' => Database::decodeJson($r['new_state_json'], []),
            'reason' => $r['reason'],
            'createdAt' => $r['created_at'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private function mapRow(array $r): array
    {
        return [
            'id' => $r['id'],
            'tenantId' => $r['tenant_id'],
            'planId' => $r['plan_id'],
            'status' => $r['status'],
            'startsAt' => $r['starts_at'],
            'expiresAt' => $r['expires_at'],
            'trialEndsAt' => $r['trial_ends_at'],
            'limits' => Database::decodeJson($r['limits_json'], []),
            'features' => Database::decodeJson($r['features_json'], []),
            'aiMode' => $r['ai_mode'],
            'allowedAiProviders' => Database::decodeJson($r['allowed_ai_providers'], []),
            'allowedAiModels' => Database::decodeJson($r['allowed_ai_models'], []),
            'renewalTerms' => $r['renewal_terms'],
            'autoRenew' => Database::toBool($r['auto_renew']),
            'lastValidatedAt' => $r['last_validated_at'],
            'validationCacheUntil' => $r['validation_cache_until'],
            'cacheInvalidatedAt' => $r['cache_invalidated_at'],
            'createdAt' => $r['created_at'],
            'updatedAt' => $r['updated_at'],
        ];
    }
}
