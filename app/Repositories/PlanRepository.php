<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use PDO;

final class PlanRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function listAll(): array
    {
        $rows = $this->db->pdo()->query(
            'SELECT * FROM plans ORDER BY price_monthly_usd ASC, created_at ASC'
        )->fetchAll(PDO::FETCH_ASSOC);
        return array_map([$this, 'mapRow'], $rows);
    }

    public function listActive(): array
    {
        $rows = $this->db->pdo()->query(
            'SELECT * FROM plans WHERE is_active = ' . ($this->db->isPostgres() ? 'TRUE' : '1') . ' ORDER BY price_monthly_usd ASC'
        )->fetchAll(PDO::FETCH_ASSOC);
        return array_map([$this, 'mapRow'], $rows);
    }

    public function findById(string $id): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM plans WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->mapRow($row) : null;
    }

    public function codeExists(string $code): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT 1 FROM plans WHERE LOWER(code) = LOWER(:code) LIMIT 1');
        $stmt->execute([':code' => $code]);
        return (bool) $stmt->fetchColumn();
    }

    public function create(array $plan): array
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO plans (
                id, code, name, description, is_active, duration_days, price_monthly_usd,
                max_projects, max_chatbots, max_messages_per_period, max_ai_tokens_per_period, max_knowledge_docs,
                ai_mode, allowed_ai_providers, allowed_ai_models, features_json, created_at, updated_at
             ) VALUES (
                :id, :code, :name, :description, :is_active, :duration_days, :price_monthly_usd,
                :max_projects, :max_chatbots, :max_messages_per_period, :max_ai_tokens_per_period, :max_knowledge_docs,
                :ai_mode, :allowed_ai_providers, :allowed_ai_models, :features_json, :created_at, :updated_at
             )'
        );
        $stmt->execute([
            ':id' => $plan['id'],
            ':code' => $plan['code'],
            ':name' => $plan['name'],
            ':description' => $plan['description'] ?? '',
            ':is_active' => $this->db->boolParam((bool) ($plan['isActive'] ?? true)),
            ':duration_days' => (int) ($plan['durationDays'] ?? 30),
            ':price_monthly_usd' => (float) ($plan['priceMonthlyUsd'] ?? 0.0),
            ':max_projects' => (int) ($plan['maxProjects'] ?? 1),
            ':max_chatbots' => (int) ($plan['maxChatbots'] ?? 1),
            ':max_messages_per_period' => (int) ($plan['maxMessagesPerPeriod'] ?? 1000),
            ':max_ai_tokens_per_period' => (int) ($plan['maxAiTokensPerPeriod'] ?? 100000),
            ':max_knowledge_docs' => (int) ($plan['maxKnowledgeDocs'] ?? 10),
            ':ai_mode' => $plan['aiMode'] ?? 'byok',
            ':allowed_ai_providers' => json_encode($plan['allowedAiProviders'] ?? ['gemini'], JSON_UNESCAPED_UNICODE),
            ':allowed_ai_models' => json_encode($plan['allowedAiModels'] ?? [], JSON_UNESCAPED_UNICODE),
            ':features_json' => json_encode($plan['features'] ?? [], JSON_UNESCAPED_UNICODE),
            ':created_at' => $plan['createdAt'],
            ':updated_at' => $plan['updatedAt'] ?? $plan['createdAt'],
        ]);
        return $this->findById($plan['id']) ?? $plan;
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
            'UPDATE plans SET
                name = :name,
                description = :description,
                is_active = :is_active,
                duration_days = :duration_days,
                price_monthly_usd = :price_monthly_usd,
                max_projects = :max_projects,
                max_chatbots = :max_chatbots,
                max_messages_per_period = :max_messages_per_period,
                max_ai_tokens_per_period = :max_ai_tokens_per_period,
                max_knowledge_docs = :max_knowledge_docs,
                ai_mode = :ai_mode,
                allowed_ai_providers = :allowed_ai_providers,
                allowed_ai_models = :allowed_ai_models,
                features_json = :features_json,
                updated_at = :updated_at
             WHERE id = :id'
        );
        $stmt->execute([
            ':name' => $merged['name'],
            ':description' => $merged['description'],
            ':is_active' => $this->db->boolParam((bool) $merged['isActive']),
            ':duration_days' => (int) $merged['durationDays'],
            ':price_monthly_usd' => (float) $merged['priceMonthlyUsd'],
            ':max_projects' => (int) $merged['maxProjects'],
            ':max_chatbots' => (int) $merged['maxChatbots'],
            ':max_messages_per_period' => (int) $merged['maxMessagesPerPeriod'],
            ':max_ai_tokens_per_period' => (int) $merged['maxAiTokensPerPeriod'],
            ':max_knowledge_docs' => (int) $merged['maxKnowledgeDocs'],
            ':ai_mode' => $merged['aiMode'],
            ':allowed_ai_providers' => json_encode($merged['allowedAiProviders'], JSON_UNESCAPED_UNICODE),
            ':allowed_ai_models' => json_encode($merged['allowedAiModels'], JSON_UNESCAPED_UNICODE),
            ':features_json' => json_encode($merged['features'], JSON_UNESCAPED_UNICODE),
            ':updated_at' => $now,
            ':id' => $id,
        ]);

        return $this->findById($id);
    }

    private function mapRow(array $r): array
    {
        return [
            'id' => $r['id'],
            'code' => $r['code'],
            'name' => $r['name'],
            'description' => $r['description'],
            'isActive' => Database::toBool($r['is_active']),
            'durationDays' => (int) $r['duration_days'],
            'priceMonthlyUsd' => (float) $r['price_monthly_usd'],
            'maxProjects' => (int) $r['max_projects'],
            'maxChatbots' => (int) $r['max_chatbots'],
            'maxMessagesPerPeriod' => (int) $r['max_messages_per_period'],
            'maxAiTokensPerPeriod' => (int) $r['max_ai_tokens_per_period'],
            'maxKnowledgeDocs' => (int) $r['max_knowledge_docs'],
            'aiMode' => $r['ai_mode'],
            'allowedAiProviders' => Database::decodeJson($r['allowed_ai_providers'], []),
            'allowedAiModels' => Database::decodeJson($r['allowed_ai_models'], []),
            'features' => Database::decodeJson($r['features_json'], []),
            'createdAt' => $r['created_at'],
            'updatedAt' => $r['updated_at'],
        ];
    }
}
