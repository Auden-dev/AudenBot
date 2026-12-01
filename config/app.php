<?php
declare(strict_types=1);

return [
    'name' => $_ENV['APP_NAME'] ?? getenv('APP_NAME') ?: 'NexoBot',
    'env' => $_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: 'production',
    'url' => $_ENV['APP_URL'] ?? getenv('APP_URL') ?: 'http://localhost:3000',
    'encryption_key' => $_ENV['APP_ENCRYPTION_KEY'] ?? getenv('APP_ENCRYPTION_KEY') ?: '',
    'session_ttl_seconds' => 43200, // 12 horas
    'faq_cache_ttl_seconds' => 120,
];
