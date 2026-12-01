<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\RateLimitRepository;

final class RateLimitMiddleware
{
    public static function check(
        Database $db,
        string $bucketKey,
        int $maxRequests,
        int $windowSeconds = 60,
        array $extraHeaders = []
    ): array {
        $repo = new RateLimitRepository($db);
        $result = $repo->hit($bucketKey, $maxRequests, $windowSeconds);

        header('X-RateLimit-Limit: ' . $maxRequests);
        header('X-RateLimit-Remaining: ' . $result['remaining']);

        if (!$result['allowed']) {
            $headers = array_merge($extraHeaders, [
                'Retry-After' => (string) $result['resetAfterSec'],
            ]);
            Response::json([
                'error' => 'Límite de solicitudes excedido. Intenta nuevamente en unos segundos.',
                'retryAfterSec' => $result['resetAfterSec'],
            ], 429, $headers);
        }

        return $result;
    }

    public static function forAuthAttempt(Database $db): callable
    {
        return static function (Request $request, array $context) use ($db): array {
            $bucket = 'auth:' . hash('sha256', $request->ip);
            self::check($db, $bucket, 20, 60);
            return $context;
        };
    }
}
