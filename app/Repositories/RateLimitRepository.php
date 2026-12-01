<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use PDO;

final class RateLimitRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Evalúa e incrementa el contador de solicitudes por clave en base de datos (apto para Vercel serverless).
     *
     * @return array{allowed: bool, remaining: int, resetAfterSec: int}
     */
    public function hit(string $bucketKey, int $maxRequests, int $windowSeconds = 60, ?int $now = null): array
    {
        $now ??= time();
        $pdo = $this->db->pdo();

        $stmt = $pdo->prepare('SELECT window_start, request_count, expires_at FROM rate_limits WHERE bucket_key = :key LIMIT 1');
        $stmt->execute([':key' => $bucketKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || (int) $row['expires_at'] <= $now) {
            $expiresAt = $now + $windowSeconds;
            $up = $pdo->prepare(
                'INSERT INTO rate_limits (bucket_key, window_start, request_count, expires_at)
                 VALUES (:key, :ws, 1, :exp)
                 ON CONFLICT (bucket_key) DO UPDATE SET window_start = EXCLUDED.window_start, request_count = 1, expires_at = EXCLUDED.expires_at'
            );
            $up->execute([':key' => $bucketKey, ':ws' => $now, ':exp' => $expiresAt]);
            return [
                'allowed' => true,
                'remaining' => max(0, $maxRequests - 1),
                'resetAfterSec' => $windowSeconds,
            ];
        }

        $count = (int) $row['request_count'];
        $expiresAt = (int) $row['expires_at'];
        if ($count >= $maxRequests) {
            return [
                'allowed' => false,
                'remaining' => 0,
                'resetAfterSec' => max(1, $expiresAt - $now),
            ];
        }

        $upd = $pdo->prepare('UPDATE rate_limits SET request_count = request_count + 1 WHERE bucket_key = :key');
        $upd->execute([':key' => $bucketKey]);

        return [
            'allowed' => true,
            'remaining' => max(0, $maxRequests - ($count + 1)),
            'resetAfterSec' => max(1, $expiresAt - $now),
        ];
    }
}
