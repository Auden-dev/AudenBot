<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use PDO;

final class CacheRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function get(string $cacheKey): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT response_text, intent_code, suggestions, expires_at FROM faq_cache WHERE cache_key = :key LIMIT 1'
        );
        $stmt->execute([':key' => $cacheKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $expTs = strtotime((string) $row['expires_at']);
        if ($expTs !== false && $expTs < time()) {
            $del = $this->db->pdo()->prepare('DELETE FROM faq_cache WHERE cache_key = :key');
            $del->execute([':key' => $cacheKey]);
            return null;
        }
        return [
            'text' => $row['response_text'],
            'intentCode' => $row['intent_code'],
            'suggestions' => Database::decodeJson($row['suggestions'], []),
        ];
    }

    public function set(
        string $cacheKey,
        string $projectId,
        string $chatbotId,
        string $responseText,
        ?string $intentCode,
        array $suggestions,
        int $ttlSeconds
    ): void {
        $expiresAt = gmdate('Y-m-d\TH:i:s\Z', time() + $ttlSeconds);
        $sql = 'INSERT INTO faq_cache (cache_key, project_id, chatbot_id, response_text, intent_code, suggestions, expires_at)
                VALUES (:cache_key, :project_id, :chatbot_id, :response_text, :intent_code, :suggestions, :expires_at)
                ON CONFLICT (cache_key) DO UPDATE SET
                    response_text = EXCLUDED.response_text,
                    intent_code = EXCLUDED.intent_code,
                    suggestions = EXCLUDED.suggestions,
                    expires_at = EXCLUDED.expires_at';

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            ':cache_key' => $cacheKey,
            ':project_id' => $projectId,
            ':chatbot_id' => $chatbotId,
            ':response_text' => $responseText,
            ':intent_code' => $intentCode,
            ':suggestions' => json_encode($suggestions, JSON_UNESCAPED_UNICODE),
            ':expires_at' => $expiresAt,
        ]);
    }

    public function deleteByChatbot(string $chatbotId): void
    {
        $stmt = $this->db->pdo()->prepare('DELETE FROM faq_cache WHERE chatbot_id = :bid');
        $stmt->execute([':bid' => $chatbotId]);
    }
}
