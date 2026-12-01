<?php
declare(strict_types=1);

namespace App\Core;

final class Logger
{
    public static function info(string $message, array $context = []): void
    {
        self::write('INFO', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::write('ERROR', $message, $context);
    }

    private static function write(string $level, string $message, array $context): void
    {
        $entry = sprintf(
            "[%s] %s: %s %s\n",
            gmdate('Y-m-d\TH:i:s\Z'),
            $level,
            $message,
            $context === [] ? '' : json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );

        // En entornos serverless (Vercel) php://stderr es el canal seguro de logs
        if (getenv('VERCEL') || getenv('VERCEL_ENV')) {
            @file_put_contents('php://stderr', $entry);
            return;
        }

        $logDir = dirname(__DIR__, 2) . '/storage/logs';
        if (is_dir($logDir) && is_writable($logDir)) {
            @file_put_contents($logDir . '/app.log', $entry, FILE_APPEND | LOCK_EX);
        } else {
            @file_put_contents('php://stderr', $entry);
        }
    }
}
