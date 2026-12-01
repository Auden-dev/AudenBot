<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use PDO;

final class IntentRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function listByProjectIds(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($projectIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT * FROM intents WHERE project_id IN ({$placeholders}) ORDER BY priority DESC, created_at DESC"
        );
        $stmt->execute(array_values($projectIds));
        return array_map([$this, 'mapIntent'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function listResponsesByProjectIds(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($projectIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT * FROM responses WHERE project_id IN ({$placeholders}) ORDER BY updated_at DESC"
        );
        $stmt->execute(array_values($projectIds));
        return array_map([$this, 'mapResponse'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function listScoped(string $projectId, string $chatbotId): array
    {
        $iStmt = $this->db->pdo()->prepare(
            'SELECT * FROM intents WHERE project_id = :pid AND chatbot_id = :bid ORDER BY priority DESC'
        );
        $iStmt->execute([':pid' => $projectId, ':bid' => $chatbotId]);
        $intents = array_map([$this, 'mapIntent'], $iStmt->fetchAll(PDO::FETCH_ASSOC));

        $rStmt = $this->db->pdo()->prepare(
            'SELECT * FROM responses WHERE project_id = :pid AND chatbot_id = :bid'
        );
        $rStmt->execute([':pid' => $projectId, ':bid' => $chatbotId]);
        $responses = array_map([$this, 'mapResponse'], $rStmt->fetchAll(PDO::FETCH_ASSOC));

        return ['intents' => $intents, 'responses' => $responses];
    }

    public function findById(string $id): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM intents WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->mapIntent($row) : null;
    }

    public function createWithResponse(array $intent, array $response): array
    {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $iStmt = $pdo->prepare(
                'INSERT INTO intents (id, tenant_id, project_id, chatbot_id, code, name, description, keywords, synonyms, conditions_json, action_type, action_payload_json, min_confidence, priority, is_active, created_at)
                 VALUES (:id, :tenant_id, :project_id, :chatbot_id, :code, :name, :description, :keywords, :synonyms, :conditions_json, :action_type, :action_payload_json, :min_confidence, :priority, :is_active, :created_at)'
            );
            $iStmt->execute([
                ':id' => $intent['id'],
                ':tenant_id' => $intent['tenantId'] ?? null,
                ':project_id' => $intent['projectId'],
                ':chatbot_id' => $intent['chatbotId'],
                ':code' => $intent['code'],
                ':name' => $intent['name'],
                ':description' => $intent['description'] ?? '',
                ':keywords' => json_encode($intent['keywords'] ?? [], JSON_UNESCAPED_UNICODE),
                ':synonyms' => json_encode($intent['synonyms'] ?? [], JSON_UNESCAPED_UNICODE),
                ':conditions_json' => json_encode($intent['conditions'] ?? [], JSON_UNESCAPED_UNICODE),
                ':action_type' => $intent['actionType'] ?? 'reply',
                ':action_payload_json' => json_encode($intent['actionPayload'] ?? [], JSON_UNESCAPED_UNICODE),
                ':min_confidence' => (float) ($intent['minConfidence'] ?? 0.45),
                ':priority' => (int) ($intent['priority'] ?? 8),
                ':is_active' => $this->db->boolParam((bool) ($intent['isActive'] ?? true)),
                ':created_at' => $intent['createdAt'],
            ]);

            $rStmt = $pdo->prepare(
                'INSERT INTO responses (id, tenant_id, project_id, chatbot_id, intent_id, title, template_text, structured_data, follow_up_suggestions, updated_at)
                 VALUES (:id, :tenant_id, :project_id, :chatbot_id, :intent_id, :title, :template_text, :structured_data, :follow_up_suggestions, :updated_at)'
            );
            $rStmt->execute([
                ':id' => $response['id'],
                ':tenant_id' => $response['tenantId'] ?? ($intent['tenantId'] ?? null),
                ':project_id' => $response['projectId'],
                ':chatbot_id' => $response['chatbotId'],
                ':intent_id' => $response['intentId'],
                ':title' => $response['title'] ?? $intent['name'],
                ':template_text' => $response['templateText'],
                ':structured_data' => json_encode($response['structuredData'] ?? [], JSON_UNESCAPED_UNICODE),
                ':follow_up_suggestions' => json_encode($response['followUpSuggestions'] ?? [], JSON_UNESCAPED_UNICODE),
                ':updated_at' => $response['updatedAt'],
            ]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return ['intent' => $intent, 'response' => $response];
    }

    public function delete(string $intentId): bool
    {
        $stmt = $this->db->pdo()->prepare('DELETE FROM intents WHERE id = :id');
        $stmt->execute([':id' => $intentId]);
        return $stmt->rowCount() > 0;
    }

    private function mapIntent(array $r): array
    {
        return [
            'id' => $r['id'],
            'tenantId' => $r['tenant_id'] ?? null,
            'projectId' => $r['project_id'],
            'chatbotId' => $r['chatbot_id'],
            'code' => $r['code'],
            'name' => $r['name'],
            'description' => $r['description'],
            'keywords' => Database::decodeJson($r['keywords'], []),
            'synonyms' => Database::decodeJson($r['synonyms'], []),
            'conditions' => Database::decodeJson($r['conditions_json'] ?? '{}', []),
            'actionType' => $r['action_type'] ?? 'reply',
            'actionPayload' => Database::decodeJson($r['action_payload_json'] ?? '{}', []),
            'minConfidence' => (float) $r['min_confidence'],
            'priority' => (int) $r['priority'],
            'isActive' => Database::toBool($r['is_active']),
            'createdAt' => $r['created_at'],
        ];
    }

    private function mapResponse(array $r): array
    {
        return [
            'id' => $r['id'],
            'tenantId' => $r['tenant_id'] ?? null,
            'projectId' => $r['project_id'],
            'chatbotId' => $r['chatbot_id'],
            'intentId' => $r['intent_id'],
            'title' => $r['title'],
            'templateText' => $r['template_text'],
            'structuredData' => Database::decodeJson($r['structured_data'], []),
            'followUpSuggestions' => Database::decodeJson($r['follow_up_suggestions'], []),
            'updatedAt' => $r['updated_at'],
        ];
    }
}
