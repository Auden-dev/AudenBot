<?php
declare(strict_types=1);

return [
    'connection' => $_ENV['DB_CONNECTION'] ?? getenv('DB_CONNECTION') ?: 'auto',
    'url' => $_ENV['DATABASE_URL'] ?? getenv('DATABASE_URL') ?: '',
    'host' => $_ENV['DB_HOST'] ?? getenv('DB_HOST') ?: '',
    'port' => (int) ($_ENV['DB_PORT'] ?? getenv('DB_PORT') ?: 5432),
    'database' => $_ENV['DB_DATABASE'] ?? getenv('DB_DATABASE') ?: 'nexobot',
    'username' => $_ENV['DB_USERNAME'] ?? getenv('DB_USERNAME') ?: 'postgres',
    'password' => $_ENV['DB_PASSWORD'] ?? getenv('DB_PASSWORD') ?: '',
    'sslmode' => $_ENV['DB_SSLMODE'] ?? getenv('DB_SSLMODE') ?: 'prefer',
    'sqlite_path' => dirname(__DIR__) . '/storage/nexobot.sqlite',
];
