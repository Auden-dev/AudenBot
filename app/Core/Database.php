<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;

final class Database
{
    private static ?self $instance = null;

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $driver,
    ) {
    }

    public static function getInstance(): self
    {
        if (self::$instance !== null) {
            return self::$instance;
        }

        $cfg = Config::get('database');
        $connection = strtolower((string) ($cfg['connection'] ?? 'auto'));
        $url = trim((string) ($cfg['url'] ?? ''));
        $host = trim((string) ($cfg['host'] ?? ''));

        $usePgsql = $connection === 'pgsql'
            || ($connection === 'auto' && ($url !== '' || $host !== ''));

        if ($usePgsql) {
            $pdo = self::connectPostgres($cfg);
            $db = new self($pdo, 'pgsql');
            $db->ensureSchema();
            self::$instance = $db;
            return $db;
        }

        $sqlitePath = (string) ($cfg['sqlite_path'] ?? dirname(__DIR__, 2) . '/storage/nexobot.sqlite');
        $dir = dirname($sqlitePath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $pdo = new PDO('sqlite:' . $sqlitePath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON;');
        $pdo->exec('PRAGMA journal_mode = WAL;');

        $db = new self($pdo, 'sqlite');
        $db->ensureSchema();
        self::$instance = $db;
        return $db;
    }

    public static function fromPdo(PDO $pdo, string $driver = 'sqlite'): self
    {
        $db = new self($pdo, $driver);
        $db->ensureSchema();
        return $db;
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function driver(): string
    {
        return $this->driver;
    }

    public function isPostgres(): bool
    {
        return $this->driver === 'pgsql';
    }

    private static function connectPostgres(array $cfg): PDO
    {
        $url = trim((string) ($cfg['url'] ?? ''));
        if ($url !== '') {
            $parts = parse_url($url);
            if ($parts === false) {
                throw new PDOException('DATABASE_URL tiene un formato inválido.');
            }
            $host = $parts['host'] ?? '127.0.0.1';
            $port = $parts['port'] ?? 5432;
            $dbName = ltrim($parts['path'] ?? '/nexobot', '/');
            $user = isset($parts['user']) ? urldecode($parts['user']) : '';
            $pass = isset($parts['pass']) ? urldecode($parts['pass']) : '';
            parse_str($parts['query'] ?? '', $queryParams);
            $sslmode = $queryParams['sslmode'] ?? ($cfg['sslmode'] ?? 'require');
        } else {
            $host = (string) ($cfg['host'] ?? '127.0.0.1');
            $port = (int) ($cfg['port'] ?? 5432);
            $dbName = (string) ($cfg['database'] ?? 'nexobot');
            $user = (string) ($cfg['username'] ?? 'postgres');
            $pass = (string) ($cfg['password'] ?? '');
            $sslmode = (string) ($cfg['sslmode'] ?? 'prefer');
        }

        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s;sslmode=%s', $host, $port, $dbName, $sslmode);
        return new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    public function ensureSchema(): void
    {
        $migrationFile = $this->isPostgres()
            ? dirname(__DIR__, 2) . '/database/migrations/001_initial_schema.sql'
            : dirname(__DIR__, 2) . '/database/migrations/sqlite_schema.sql';

        $sql = file_get_contents($migrationFile);
        if ($sql !== false) {
            if ($this->isPostgres()) {
                $exists = $this->pdo->query("SELECT to_regclass('public.tenants')")->fetchColumn();
                if ($exists === null || $exists === false) {
                    $this->pdo->exec($sql);
                }
            } else {
                $this->pdo->exec($sql);
            }
        }

        $this->ensureCatalogDefaults();
    }

    /**
     * Inserta únicamente catálogo base de planes y proveedores globales si las tablas están vacías.
     * No crea clientes, usuarios ni proyectos de prueba.
     */
    private function ensureCatalogDefaults(): void
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $planCount = (int) $this->pdo->query('SELECT COUNT(*) FROM plans')->fetchColumn();
        if ($planCount === 0) {
            $plans = [
                [
                    'id' => 'plan_byok',
                    'code' => 'byok-starter',
                    'name' => 'Plan Independiente (BYOK)',
                    'description' => 'Para negocios que conectan su propia API key de IA o trabajan con motor lógico.',
                    'is_active' => true,
                    'duration_days' => 30,
                    'price_monthly_usd' => 19.00,
                    'max_projects' => 2,
                    'max_chatbots' => 3,
                    'max_messages_per_period' => 5000,
                    'max_ai_tokens_per_period' => 500000,
                    'max_knowledge_docs' => 25,
                    'ai_mode' => 'byok',
                    'allowed_ai_providers' => ['gemini', 'openai', 'anthropic', 'ollama'],
                    'allowed_ai_models' => [],
                    'features_json' => [
                        'custom_branding' => true,
                        'knowledge_rag' => true,
                        'integrations' => true,
                        'webhooks' => true,
                        'flows' => true,
                        'business_hours' => true,
                        'handoff' => true,
                    ],
                ],
                [
                    'id' => 'plan_pro',
                    'code' => 'pro-included',
                    'name' => 'Plan Profesional (IA Incluida)',
                    'description' => 'Incluye inteligencia artificial gestionada lista para usar sin configurar llaves propias.',
                    'is_active' => true,
                    'duration_days' => 30,
                    'price_monthly_usd' => 49.00,
                    'max_projects' => 5,
                    'max_chatbots' => 10,
                    'max_messages_per_period' => 20000,
                    'max_ai_tokens_per_period' => 1500000,
                    'max_knowledge_docs' => 100,
                    'ai_mode' => 'included',
                    'allowed_ai_providers' => ['gemini', 'openai', 'anthropic'],
                    'allowed_ai_models' => [],
                    'features_json' => [
                        'custom_branding' => true,
                        'knowledge_rag' => true,
                        'integrations' => true,
                        'webhooks' => true,
                        'flows' => true,
                        'business_hours' => true,
                        'handoff' => true,
                    ],
                ],
                [
                    'id' => 'plan_enterprise',
                    'code' => 'enterprise-hybrid',
                    'name' => 'Plan Empresarial (Híbrido)',
                    'description' => 'Permite elegir entre IA incluida de la plataforma o API key propia por proyecto.',
                    'is_active' => true,
                    'duration_days' => 30,
                    'price_monthly_usd' => 129.00,
                    'max_projects' => 25,
                    'max_chatbots' => 50,
                    'max_messages_per_period' => 100000,
                    'max_ai_tokens_per_period' => 10000000,
                    'max_knowledge_docs' => 500,
                    'ai_mode' => 'both',
                    'allowed_ai_providers' => ['gemini', 'openai', 'anthropic', 'ollama'],
                    'allowed_ai_models' => [],
                    'features_json' => [
                        'custom_branding' => true,
                        'knowledge_rag' => true,
                        'integrations' => true,
                        'webhooks' => true,
                        'flows' => true,
                        'business_hours' => true,
                        'handoff' => true,
                    ],
                ],
            ];

            $stmt = $this->pdo->prepare(
                'INSERT INTO plans (
                    id, code, name, description, is_active, duration_days, price_monthly_usd,
                    max_projects, max_chatbots, max_messages_per_period, max_ai_tokens_per_period, max_knowledge_docs,
                    ai_mode, allowed_ai_providers, allowed_ai_models, features_json, created_at, updated_at
                 ) VALUES (
                    :id, :code, :name, :description, :is_active, :duration_days, :price_monthly_usd,
                    :max_projects, :max_chatbots, :max_messages_per_period, :max_ai_tokens_per_period, :max_knowledge_docs,
                    :ai_mode, :allowed_ai_providers, :allowed_ai_models, :features_json, :created_at, :updated_at
                 )'
            );
            foreach ($plans as $p) {
                $stmt->execute([
                    ':id' => $p['id'],
                    ':code' => $p['code'],
                    ':name' => $p['name'],
                    ':description' => $p['description'],
                    ':is_active' => $this->boolParam((bool) $p['is_active']),
                    ':duration_days' => (int) $p['duration_days'],
                    ':price_monthly_usd' => (float) $p['price_monthly_usd'],
                    ':max_projects' => (int) $p['max_projects'],
                    ':max_chatbots' => (int) $p['max_chatbots'],
                    ':max_messages_per_period' => (int) $p['max_messages_per_period'],
                    ':max_ai_tokens_per_period' => (int) $p['max_ai_tokens_per_period'],
                    ':max_knowledge_docs' => (int) $p['max_knowledge_docs'],
                    ':ai_mode' => $p['ai_mode'],
                    ':allowed_ai_providers' => json_encode($p['allowed_ai_providers'], JSON_UNESCAPED_UNICODE),
                    ':allowed_ai_models' => json_encode($p['allowed_ai_models'], JSON_UNESCAPED_UNICODE),
                    ':features_json' => json_encode($p['features_json'], JSON_UNESCAPED_UNICODE),
                    ':created_at' => $now,
                    ':updated_at' => $now,
                ]);
            }
        }

        $provCount = (int) $this->pdo->query('SELECT COUNT(*) FROM global_ai_providers')->fetchColumn();
        if ($provCount === 0) {
            $catalog = Config::get('providers.providers', []);
            $stmt = $this->pdo->prepare(
                'INSERT INTO global_ai_providers (
                    provider, display_name, is_enabled, encrypted_api_key, api_key_hint,
                    default_model, available_models, max_tokens_limit, allowed_plan_ids, updated_at
                 ) VALUES (
                    :provider, :display_name, :is_enabled, :encrypted_api_key, :api_key_hint,
                    :default_model, :available_models, :max_tokens_limit, :allowed_plan_ids, :updated_at
                 )'
            );
            foreach (['gemini', 'openai', 'anthropic', 'ollama'] as $key) {
                $meta = $catalog[$key] ?? [];
                $stmt->execute([
                    ':provider' => $key,
                    ':display_name' => (string) ($meta['label'] ?? ucfirst($key)),
                    ':is_enabled' => $this->boolParam(true),
                    ':encrypted_api_key' => null,
                    ':api_key_hint' => '',
                    ':default_model' => (string) ($meta['default_model'] ?? ($meta['models'][0] ?? '')),
                    ':available_models' => json_encode($meta['models'] ?? [], JSON_UNESCAPED_UNICODE),
                    ':max_tokens_limit' => 2048,
                    ':allowed_plan_ids' => json_encode([], JSON_UNESCAPED_UNICODE),
                    ':updated_at' => $now,
                ]);
            }
        }
    }

    public function boolParam(bool $value): int|string
    {
        if ($this->isPostgres()) {
            return $value ? 'true' : 'false';
        }
        return $value ? 1 : 0;
    }

    public static function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value === 1;
        }
        return in_array(strtolower((string) $value), ['1', 'true', 't', 'yes'], true);
    }

    public static function decodeJson(mixed $value, array $fallback = []): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (!is_string($value) || trim($value) === '') {
            return $fallback;
        }
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : $fallback;
    }
}
