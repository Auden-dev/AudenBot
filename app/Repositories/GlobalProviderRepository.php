<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Config;
use App\Core\Database;
use App\Services\CryptoService;
use PDO;

final class GlobalProviderRepository
{
    public function __construct(
        private readonly Database $db,
        private readonly CryptoService $crypto,
    ) {
    }

    public function listSanitized(): array
    {
        $rows = $this->db->pdo()->query(
            'SELECT * FROM global_ai_providers ORDER BY provider ASC'
        )->fetchAll(PDO::FETCH_ASSOC);
        return array_map([$this, 'mapSanitized'], $rows);
    }

    public function findRaw(string $provider): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM global_ai_providers WHERE provider = :provider LIMIT 1');
        $stmt->execute([':provider' => strtolower(trim($provider))]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findSanitized(string $provider): ?array
    {
        $row = $this->findRaw($provider);
        return $row ? $this->mapSanitized($row) : null;
    }

    public function getDecryptedKey(string $provider): ?string
    {
        $p = strtolower(trim($provider));
        $row = $this->findRaw($p);
        if (!$row || !Database::toBool($row['is_enabled'] ?? false)) {
            return null;
        }
        if (!empty($row['encrypted_api_key'])) {
            $plain = $this->crypto->decrypt((string) $row['encrypted_api_key']);
            if ($plain !== '') {
                return $plain;
            }
        }
        if ($p === 'ollama') {
            $baseUrl = Config::get('providers.providers.ollama.base_url', '');
            return is_string($baseUrl) && $baseUrl !== '' ? $baseUrl : null;
        }
        $envKey = Config::get("providers.providers.{$p}.api_key", '');
        return is_string($envKey) && trim($envKey) !== '' ? trim($envKey) : null;
    }

    public function upsert(string $provider, array $input): array
    {
        $p = strtolower(trim($provider));
        $existing = $this->findRaw($p);
        $now = gmdate('Y-m-d\TH:i:s\Z');

        $encKey = $existing['encrypted_api_key'] ?? null;
        $hint = (string) ($existing['api_key_hint'] ?? '');
        if (($input['clearApiKey'] ?? false) === true) {
            $encKey = null;
            $hint = '';
        } elseif (!empty($input['apiKey']) && is_string($input['apiKey'])) {
            $raw = trim($input['apiKey']);
            $encKey = $this->crypto->encrypt($raw);
            $hint = CryptoService::maskSecret($raw);
        }

        $displayName = $input['displayName'] ?? ($existing['display_name'] ?? ucfirst($p));
        $isEnabled = array_key_exists('isEnabled', $input)
            ? (bool) $input['isEnabled']
            : Database::toBool($existing['is_enabled'] ?? true);
        $defaultModel = $input['defaultModel'] ?? ($existing['default_model'] ?? '');
        $availableModels = array_key_exists('availableModels', $input)
            ? $input['availableModels']
            : Database::decodeJson($existing['available_models'] ?? '[]', []);
        $maxTokensLimit = array_key_exists('maxTokensLimit', $input)
            ? max(64, min(8192, (int) $input['maxTokensLimit']))
            : (int) ($existing['max_tokens_limit'] ?? 2048);
        $allowedPlanIds = array_key_exists('allowedPlanIds', $input)
            ? $input['allowedPlanIds']
            : Database::decodeJson($existing['allowed_plan_ids'] ?? '[]', []);

        if ($existing) {
            $stmt = $this->db->pdo()->prepare(
                'UPDATE global_ai_providers SET
                    display_name = :display_name,
                    is_enabled = :is_enabled,
                    encrypted_api_key = :encrypted_api_key,
                    api_key_hint = :api_key_hint,
                    default_model = :default_model,
                    available_models = :available_models,
                    max_tokens_limit = :max_tokens_limit,
                    allowed_plan_ids = :allowed_plan_ids,
                    updated_at = :updated_at
                 WHERE provider = :provider'
            );
            $stmt->execute([
                ':display_name' => $displayName,
                ':is_enabled' => $this->db->boolParam($isEnabled),
                ':encrypted_api_key' => $encKey,
                ':api_key_hint' => $hint,
                ':default_model' => $defaultModel,
                ':available_models' => json_encode($availableModels, JSON_UNESCAPED_UNICODE),
                ':max_tokens_limit' => $maxTokensLimit,
                ':allowed_plan_ids' => json_encode($allowedPlanIds, JSON_UNESCAPED_UNICODE),
                ':updated_at' => $now,
                ':provider' => $p,
            ]);
        } else {
            $stmt = $this->db->pdo()->prepare(
                'INSERT INTO global_ai_providers (
                    provider, display_name, is_enabled, encrypted_api_key, api_key_hint,
                    default_model, available_models, max_tokens_limit, allowed_plan_ids, updated_at
                 ) VALUES (
                    :provider, :display_name, :is_enabled, :encrypted_api_key, :api_key_hint,
                    :default_model, :available_models, :max_tokens_limit, :allowed_plan_ids, :updated_at
                 )'
            );
            $stmt->execute([
                ':provider' => $p,
                ':display_name' => $displayName,
                ':is_enabled' => $this->db->boolParam($isEnabled),
                ':encrypted_api_key' => $encKey,
                ':api_key_hint' => $hint,
                ':default_model' => $defaultModel,
                ':available_models' => json_encode($availableModels, JSON_UNESCAPED_UNICODE),
                ':max_tokens_limit' => $maxTokensLimit,
                ':allowed_plan_ids' => json_encode($allowedPlanIds, JSON_UNESCAPED_UNICODE),
                ':updated_at' => $now,
            ]);
        }

        return $this->findSanitized($p) ?? [];
    }

    public function recordCheckResult(string $provider, bool $ok, ?string $errorMessage): void
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $stmt = $this->db->pdo()->prepare(
            'UPDATE global_ai_providers SET last_checked_at = :checked, last_error = :err WHERE provider = :provider'
        );
        $stmt->execute([
            ':checked' => $now,
            ':err' => $ok ? null : $errorMessage,
            ':provider' => strtolower(trim($provider)),
        ]);
    }

    private function mapSanitized(array $r): array
    {
        $p = (string) $r['provider'];
        $hasDbKey = !empty($r['encrypted_api_key']);
        $envKey = $p === 'ollama'
            ? (string) Config::get('providers.providers.ollama.base_url', '')
            : (string) Config::get("providers.providers.{$p}.api_key", '');
        $hasEnvKey = trim($envKey) !== '';

        return [
            'provider' => $p,
            'displayName' => $r['display_name'],
            'isEnabled' => Database::toBool($r['is_enabled']),
            'hasGlobalKey' => $hasDbKey || $hasEnvKey,
            'keySource' => $hasDbKey ? 'database' : ($hasEnvKey ? 'environment' : 'none'),
            'maskedHint' => $hasDbKey ? ((string) $r['api_key_hint'] ?: '••••••••') : ($hasEnvKey ? '••••••••entorno' : ''),
            'defaultModel' => $r['default_model'],
            'availableModels' => Database::decodeJson($r['available_models'], []),
            'maxTokensLimit' => (int) $r['max_tokens_limit'],
            'allowedPlanIds' => Database::decodeJson($r['allowed_plan_ids'], []),
            'lastError' => $r['last_error'],
            'lastCheckedAt' => $r['last_checked_at'],
            'updatedAt' => $r['updated_at'],
        ];
    }
}
