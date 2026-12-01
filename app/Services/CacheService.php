<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Repositories\CacheRepository;

final class CacheService
{
    public function __construct(private readonly CacheRepository $repo)
    {
    }

    public function getCachedFaq(string $projectId, string $chatbotId, string $normalizedQuestion): ?array
    {
        if ($normalizedQuestion === '') {
            return null;
        }
        $key = $this->buildKey($projectId, $chatbotId, $normalizedQuestion);
        return $this->repo->get($key);
    }

    public function setCachedFaq(
        string $projectId,
        string $chatbotId,
        string $normalizedQuestion,
        string $responseText,
        ?string $intentCode,
        array $suggestions
    ): void {
        if ($normalizedQuestion === '') {
            return;
        }
        $ttl = (int) Config::get('app.faq_cache_ttl_seconds', 120);
        $key = $this->buildKey($projectId, $chatbotId, $normalizedQuestion);
        $this->repo->set($key, $projectId, $chatbotId, $responseText, $intentCode, $suggestions, $ttl);
    }

    public function invalidateChatbot(string $chatbotId): void
    {
        $this->repo->deleteByChatbot($chatbotId);
    }

    private function buildKey(string $projectId, string $chatbotId, string $normalizedQuestion): string
    {
        return $projectId . ':' . $chatbotId . ':' . sha1($normalizedQuestion);
    }
}
