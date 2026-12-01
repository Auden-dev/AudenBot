<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use PDO;

final class ConversationRepository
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
            "SELECT * FROM conversations WHERE project_id IN ({$placeholders}) ORDER BY last_message_at DESC"
        );
        $stmt->execute(array_values($projectIds));
        return array_map([$this, 'mapConversation'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function listMessagesByProjectIds(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($projectIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT * FROM messages WHERE project_id IN ({$placeholders}) ORDER BY created_at ASC"
        );
        $stmt->execute(array_values($projectIds));
        return array_map([$this, 'mapMessage'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function findById(string $id): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM conversations WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->mapConversation($row) : null;
    }

    public function findScoped(string $id, string $projectId, string $chatbotId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM conversations WHERE id = :id AND project_id = :pid AND chatbot_id = :bid LIMIT 1'
        );
        $stmt->execute([':id' => $id, ':pid' => $projectId, ':bid' => $chatbotId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->mapConversation($row) : null;
    }

    public function listMessagesForConversation(string $conversationId, string $projectId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM messages WHERE conversation_id = :cid AND project_id = :pid ORDER BY created_at ASC'
        );
        $stmt->execute([':cid' => $conversationId, ':pid' => $projectId]);
        return array_map([$this, 'mapMessage'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function createConversation(array $conv): array
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO conversations (id, tenant_id, project_id, chatbot_id, visitor_id, visitor_origin, status, detected_intent, summary, message_count, resolved_by_logic_count, resolved_by_ai_count, needs_attention, started_at, last_message_at)
             VALUES (:id, :tenant_id, :project_id, :chatbot_id, :visitor_id, :visitor_origin, :status, :detected_intent, :summary, :message_count, :resolved_by_logic_count, :resolved_by_ai_count, :needs_attention, :started_at, :last_message_at)'
        );
        $stmt->execute([
            ':id' => $conv['id'],
            ':tenant_id' => $conv['tenantId'] ?? null,
            ':project_id' => $conv['projectId'],
            ':chatbot_id' => $conv['chatbotId'],
            ':visitor_id' => $conv['visitorId'],
            ':visitor_origin' => $conv['visitorOrigin'],
            ':status' => $conv['status'],
            ':detected_intent' => $conv['detectedIntent'],
            ':summary' => $conv['summary'],
            ':message_count' => (int) $conv['messageCount'],
            ':resolved_by_logic_count' => (int) $conv['resolvedByLogicCount'],
            ':resolved_by_ai_count' => (int) $conv['resolvedByAiCount'],
            ':needs_attention' => $this->db->boolParam((bool) $conv['needsAttention']),
            ':started_at' => $conv['startedAt'],
            ':last_message_at' => $conv['lastMessageAt'],
        ]);
        return $conv;
    }

    public function updateConversation(array $conv): void
    {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE conversations SET
                status = :status,
                detected_intent = :detected_intent,
                summary = :summary,
                message_count = :message_count,
                resolved_by_logic_count = :resolved_by_logic_count,
                resolved_by_ai_count = :resolved_by_ai_count,
                needs_attention = :needs_attention,
                last_message_at = :last_message_at
             WHERE id = :id AND project_id = :project_id'
        );
        $stmt->execute([
            ':status' => $conv['status'],
            ':detected_intent' => $conv['detectedIntent'],
            ':summary' => $conv['summary'],
            ':message_count' => (int) $conv['messageCount'],
            ':resolved_by_logic_count' => (int) $conv['resolvedByLogicCount'],
            ':resolved_by_ai_count' => (int) $conv['resolvedByAiCount'],
            ':needs_attention' => $this->db->boolParam((bool) $conv['needsAttention']),
            ':last_message_at' => $conv['lastMessageAt'],
            ':id' => $conv['id'],
            ':project_id' => $conv['projectId'],
        ]);
    }

    public function insertMessage(array $msg): array
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO messages (id, tenant_id, conversation_id, project_id, chatbot_id, sender, content, intent_code, confidence, rag_chunk_ids, tokens_used, latency_ms, created_at)
             VALUES (:id, :tenant_id, :conversation_id, :project_id, :chatbot_id, :sender, :content, :intent_code, :confidence, :rag_chunk_ids, :tokens_used, :latency_ms, :created_at)'
        );
        $stmt->execute([
            ':id' => $msg['id'],
            ':tenant_id' => $msg['tenantId'] ?? null,
            ':conversation_id' => $msg['conversationId'],
            ':project_id' => $msg['projectId'],
            ':chatbot_id' => $msg['chatbotId'],
            ':sender' => $msg['sender'],
            ':content' => $msg['content'],
            ':intent_code' => $msg['intentCode'],
            ':confidence' => $msg['confidence'],
            ':rag_chunk_ids' => json_encode($msg['ragChunkIds'] ?? []),
            ':tokens_used' => (int) $msg['tokensUsed'],
            ':latency_ms' => (int) $msg['latencyMs'],
            ':created_at' => $msg['createdAt'],
        ]);
        return $msg;
    }

    private function mapConversation(array $r): array
    {
        return [
            'id' => $r['id'],
            'tenantId' => $r['tenant_id'] ?? null,
            'projectId' => $r['project_id'],
            'chatbotId' => $r['chatbot_id'],
            'visitorId' => $r['visitor_id'],
            'visitorOrigin' => $r['visitor_origin'],
            'status' => $r['status'],
            'detectedIntent' => $r['detected_intent'],
            'summary' => $r['summary'],
            'messageCount' => (int) $r['message_count'],
            'resolvedByLogicCount' => (int) $r['resolved_by_logic_count'],
            'resolvedByAiCount' => (int) $r['resolved_by_ai_count'],
            'needsAttention' => Database::toBool($r['needs_attention']),
            'startedAt' => $r['started_at'],
            'lastMessageAt' => $r['last_message_at'],
        ];
    }

    private function mapMessage(array $r): array
    {
        return [
            'id' => $r['id'],
            'tenantId' => $r['tenant_id'] ?? null,
            'conversationId' => $r['conversation_id'],
            'projectId' => $r['project_id'],
            'chatbotId' => $r['chatbot_id'],
            'sender' => $r['sender'],
            'content' => $r['content'],
            'intentCode' => $r['intent_code'],
            'confidence' => $r['confidence'] !== null ? (float) $r['confidence'] : null,
            'ragChunkIds' => Database::decodeJson($r['rag_chunk_ids'], []),
            'tokensUsed' => (int) $r['tokens_used'],
            'latencyMs' => (int) $r['latency_ms'],
            'createdAt' => $r['created_at'],
        ];
    }
}
