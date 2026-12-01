<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Services\RagService;
use PDO;

final class KnowledgeRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function countDocumentsByTenant(string $tenantId): int
    {
        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM knowledge_documents WHERE tenant_id = :tid');
        $stmt->execute([':tid' => $tenantId]);
        return (int) $stmt->fetchColumn();
    }

    public function listDocumentsByProjectIds(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($projectIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT * FROM knowledge_documents WHERE project_id IN ({$placeholders}) ORDER BY created_at DESC"
        );
        $stmt->execute(array_values($projectIds));
        return array_map([$this, 'mapDocument'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function listChunksSafeByProjectIds(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($projectIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT id, document_id, project_id, chatbot_id, chunk_index, content, token_estimate,
                    CASE WHEN embedding IS NULL THEN 0 ELSE 1 END AS has_vec
             FROM knowledge_chunks
             WHERE project_id IN ({$placeholders})
             ORDER BY chunk_index ASC"
        );
        $stmt->execute(array_values($projectIds));
        return array_map(static fn (array $r): array => [
            'id' => $r['id'],
            'documentId' => $r['document_id'],
            'projectId' => $r['project_id'],
            'chatbotId' => $r['chatbot_id'],
            'chunkIndex' => (int) $r['chunk_index'],
            'content' => $r['content'],
            'tokenEstimate' => (int) $r['token_estimate'],
            'hasEmbedding' => (int) $r['has_vec'] === 1,
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function listScopedChunksWithEmbeddings(string $projectId, string $chatbotId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, document_id, project_id, chatbot_id, chunk_index, content, token_estimate, embedding
             FROM knowledge_chunks
             WHERE project_id = :pid AND chatbot_id = :bid
             ORDER BY chunk_index ASC'
        );
        $stmt->execute([':pid' => $projectId, ':bid' => $chatbotId]);

        $chunks = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $emb = null;
            if (is_string($r['embedding']) && $r['embedding'] !== '') {
                $decoded = json_decode($r['embedding'], true);
                if (is_array($decoded)) {
                    $emb = array_map('floatval', $decoded);
                }
            }
            $chunks[] = [
                'id' => $r['id'],
                'documentId' => $r['document_id'],
                'projectId' => $r['project_id'],
                'chatbotId' => $r['chatbot_id'],
                'chunkIndex' => (int) $r['chunk_index'],
                'content' => $r['content'],
                'tokenEstimate' => (int) $r['token_estimate'],
                'embedding' => $emb,
            ];
        }
        return $chunks;
    }

    public function vectorSearchPgvector(string $projectId, string $chatbotId, array $queryEmbedding, int $topK = 3): array
    {
        if (!$this->db->isPostgres()) {
            return [];
        }
        $vecLiteral = RagService::toPgVectorLiteral($queryEmbedding);
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, document_id, project_id, chatbot_id, chunk_index, content, token_estimate,
                    1 - (embedding <=> :vec::vector) AS similarity
             FROM knowledge_chunks
             WHERE project_id = :pid AND chatbot_id = :bid AND embedding IS NOT NULL
             ORDER BY embedding <=> :vec2::vector ASC
             LIMIT :lim'
        );
        $stmt->bindValue(':vec', $vecLiteral);
        $stmt->bindValue(':vec2', $vecLiteral);
        $stmt->bindValue(':pid', $projectId);
        $stmt->bindValue(':bid', $chatbotId);
        $stmt->bindValue(':lim', $topK, PDO::PARAM_INT);
        $stmt->execute();

        $results = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $results[] = [
                'chunk' => [
                    'id' => $r['id'],
                    'documentId' => $r['document_id'],
                    'projectId' => $r['project_id'],
                    'chatbotId' => $r['chatbot_id'],
                    'chunkIndex' => (int) $r['chunk_index'],
                    'content' => $r['content'],
                    'tokenEstimate' => (int) $r['token_estimate'],
                ],
                'score' => round((float) $r['similarity'], 4),
                'method' => 'vector',
            ];
        }
        return $results;
    }

    public function hasScopedEmbeddings(string $projectId, string $chatbotId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1 FROM knowledge_chunks WHERE project_id = :pid AND chatbot_id = :bid AND embedding IS NOT NULL LIMIT 1'
        );
        $stmt->execute([':pid' => $projectId, ':bid' => $chatbotId]);
        return (bool) $stmt->fetchColumn();
    }

    public function findDocumentById(string $id): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM knowledge_documents WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->mapDocument($row) : null;
    }

    public function createDocumentWithChunks(array $doc, array $chunks): void
    {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $docStmt = $pdo->prepare(
                'INSERT INTO knowledge_documents (id, tenant_id, project_id, chatbot_id, title, category, content, chunk_count, has_embeddings, embedding_model, created_at, updated_at)
                 VALUES (:id, :tenant_id, :project_id, :chatbot_id, :title, :category, :content, :chunk_count, :has_embeddings, :embedding_model, :created_at, :updated_at)'
            );
            $docStmt->execute([
                ':id' => $doc['id'],
                ':tenant_id' => $doc['tenantId'] ?? null,
                ':project_id' => $doc['projectId'],
                ':chatbot_id' => $doc['chatbotId'],
                ':title' => $doc['title'],
                ':category' => $doc['category'],
                ':content' => $doc['content'],
                ':chunk_count' => (int) $doc['chunkCount'],
                ':has_embeddings' => $this->db->boolParam((bool) $doc['hasEmbeddings']),
                ':embedding_model' => $doc['embeddingModel'],
                ':created_at' => $doc['createdAt'],
                ':updated_at' => $doc['updatedAt'],
            ]);

            $chkSql = $this->db->isPostgres()
                ? 'INSERT INTO knowledge_chunks (id, tenant_id, document_id, project_id, chatbot_id, chunk_index, content, token_estimate, embedding, created_at)
                   VALUES (:id, :tenant_id, :document_id, :project_id, :chatbot_id, :chunk_index, :content, :token_estimate, :embedding::vector, :created_at)'
                : 'INSERT INTO knowledge_chunks (id, tenant_id, document_id, project_id, chatbot_id, chunk_index, content, token_estimate, embedding, created_at)
                   VALUES (:id, :tenant_id, :document_id, :project_id, :chatbot_id, :chunk_index, :content, :token_estimate, :embedding, :created_at)';

            $chkStmt = $pdo->prepare($chkSql);
            foreach ($chunks as $c) {
                $embVal = null;
                if (is_array($c['embedding'] ?? null) && $c['embedding'] !== []) {
                    $embVal = $this->db->isPostgres()
                        ? RagService::toPgVectorLiteral($c['embedding'])
                        : json_encode($c['embedding']);
                }
                $chkStmt->execute([
                    ':id' => $c['id'],
                    ':tenant_id' => $doc['tenantId'] ?? null,
                    ':document_id' => $c['documentId'],
                    ':project_id' => $c['projectId'],
                    ':chatbot_id' => $c['chatbotId'],
                    ':chunk_index' => (int) $c['chunkIndex'],
                    ':content' => $c['content'],
                    ':token_estimate' => (int) $c['tokenEstimate'],
                    ':embedding' => $embVal,
                    ':created_at' => $doc['createdAt'],
                ]);
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public function deleteDocument(string $docId): bool
    {
        $stmt = $this->db->pdo()->prepare('DELETE FROM knowledge_documents WHERE id = :id');
        $stmt->execute([':id' => $docId]);
        return $stmt->rowCount() > 0;
    }

    private function mapDocument(array $r): array
    {
        return [
            'id' => $r['id'],
            'tenantId' => $r['tenant_id'] ?? null,
            'projectId' => $r['project_id'],
            'chatbotId' => $r['chatbot_id'],
            'title' => $r['title'],
            'category' => $r['category'],
            'content' => $r['content'],
            'chunkCount' => (int) $r['chunk_count'],
            'hasEmbeddings' => Database::toBool($r['has_embeddings']),
            'embeddingModel' => $r['embedding_model'],
            'createdAt' => $r['created_at'],
            'updatedAt' => $r['updated_at'],
        ];
    }
}
