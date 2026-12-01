<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Services\CryptoService;
use PDO;

final class IntegrationRepository
{
    public function __construct(
        private readonly Database $db,
        private readonly CryptoService $crypto,
    ) {
    }

    public function listByProjectIds(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($projectIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT * FROM integrations WHERE project_id IN ({$placeholders})"
        );
        $stmt->execute(array_values($projectIds));
        return array_map([$this, 'mapSanitized'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function findRawByProject(string $projectId): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM integrations WHERE project_id = :pid LIMIT 1');
        $stmt->execute([':pid' => $projectId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findSanitizedByProject(string $projectId): ?array
    {
        $row = $this->findRawByProject($projectId);
        return $row ? $this->mapSanitized($row) : null;
    }

    /**
     * Devuelve únicamente la API key propia del cliente (BYOK) descifrada.
     * Nunca expone credenciales globales de plataforma.
     */
    public function getDecryptedApiKey(string $projectId): ?string
    {
        $row = $this->findRawByProject($projectId);
        if (!$row || empty($row['encrypted_api_key'])) {
            return null;
        }
        $plain = $this->crypto->decrypt((string) $row['encrypted_api_key']);
        return $plain !== '' ? $plain : null;
    }

    public function getDecryptedWebhookSecret(string $projectId): ?string
    {
        $row = $this->findRawByProject($projectId);
        if (!$row || empty($row['encrypted_webhook_secret'])) {
            return null;
        }
        $plain = $this->crypto->decrypt((string) $row['encrypted_webhook_secret']);
        return $plain !== '' ? $plain : null;
    }

    public function upsert(string $projectId, array $input): array
    {
        $existing = $this->findRawByProject($projectId);
        $now = gmdate('Y-m-d\TH:i:s\Z');

        $tenantId = $input['tenantId'] ?? ($existing['tenant_id'] ?? null);
        $provider = $input['provider'] ?? ($existing['provider'] ?? 'gemini');
        $aiBillingMode = $input['aiBillingMode'] ?? ($existing['ai_billing_mode'] ?? 'auto');
        $temperature = array_key_exists('temperature', $input)
            ? max(0.0, min(1.5, (float) $input['temperature']))
            : (float) ($existing['temperature'] ?? 0.40);
        $maxTokens = array_key_exists('maxTokens', $input)
            ? max(64, min(4096, (int) $input['maxTokens']))
            : (int) ($existing['max_tokens'] ?? 800);

        $encApiKey = $existing['encrypted_api_key'] ?? null;
        $apiKeyHint = (string) ($existing['api_key_hint'] ?? '');

        if (($input['clearApiKey'] ?? false) === true) {
            $encApiKey = null;
            $apiKeyHint = '';
        } elseif (!empty($input['apiKey']) && is_string($input['apiKey'])) {
            $rawKey = trim($input['apiKey']);
            $encApiKey = $this->crypto->encrypt($rawKey);
            $apiKeyHint = CryptoService::maskSecret($rawKey);
        }

        $encWebhookSecret = $existing['encrypted_webhook_secret'] ?? null;
        if (!empty($input['webhookSecret']) && is_string($input['webhookSecret'])) {
            $encWebhookSecret = $this->crypto->encrypt(trim($input['webhookSecret']));
        }

        $webhookUrl = array_key_exists('webhookUrl', $input) ? (string) $input['webhookUrl'] : (string) ($existing['webhook_url'] ?? '');
        $webhookEnabled = array_key_exists('webhookEnabled', $input)
            ? (bool) $input['webhookEnabled']
            : Database::toBool($existing['webhook_enabled'] ?? false);
        $webhookEvents = array_key_exists('webhookEvents', $input)
            ? $input['webhookEvents']
            : Database::decodeJson($existing['webhook_events'] ?? '[]', []);
        $sseEnabled = array_key_exists('sseEnabled', $input)
            ? (bool) $input['sseEnabled']
            : Database::toBool($existing['sse_enabled'] ?? true);
        $cacheFaqEnabled = array_key_exists('cacheFaqEnabled', $input)
            ? (bool) $input['cacheFaqEnabled']
            : Database::toBool($existing['cache_faq_enabled'] ?? true);

        if ($existing) {
            $stmt = $this->db->pdo()->prepare(
                'UPDATE integrations SET
                    tenant_id = :tenant_id,
                    provider = :provider,
                    ai_billing_mode = :ai_billing_mode,
                    temperature = :temperature,
                    max_tokens = :max_tokens,
                    encrypted_api_key = :encrypted_api_key,
                    api_key_hint = :api_key_hint,
                    webhook_url = :webhook_url,
                    webhook_enabled = :webhook_enabled,
                    webhook_events = :webhook_events,
                    encrypted_webhook_secret = :encrypted_webhook_secret,
                    sse_enabled = :sse_enabled,
                    cache_faq_enabled = :cache_faq_enabled,
                    updated_at = :updated_at
                 WHERE project_id = :project_id'
            );
            $stmt->execute([
                ':tenant_id' => $tenantId,
                ':provider' => $provider,
                ':ai_billing_mode' => $aiBillingMode,
                ':temperature' => $temperature,
                ':max_tokens' => $maxTokens,
                ':encrypted_api_key' => $encApiKey,
                ':api_key_hint' => $apiKeyHint,
                ':webhook_url' => $webhookUrl,
                ':webhook_enabled' => $this->db->boolParam($webhookEnabled),
                ':webhook_events' => json_encode($webhookEvents),
                ':encrypted_webhook_secret' => $encWebhookSecret,
                ':sse_enabled' => $this->db->boolParam($sseEnabled),
                ':cache_faq_enabled' => $this->db->boolParam($cacheFaqEnabled),
                ':updated_at' => $now,
                ':project_id' => $projectId,
            ]);
        } else {
            $stmt = $this->db->pdo()->prepare(
                'INSERT INTO integrations (id, tenant_id, project_id, provider, ai_billing_mode, temperature, max_tokens, encrypted_api_key, api_key_hint, webhook_url, webhook_enabled, webhook_events, encrypted_webhook_secret, sse_enabled, cache_faq_enabled, updated_at)
                 VALUES (:id, :tenant_id, :project_id, :provider, :ai_billing_mode, :temperature, :max_tokens, :encrypted_api_key, :api_key_hint, :webhook_url, :webhook_enabled, :webhook_events, :encrypted_webhook_secret, :sse_enabled, :cache_faq_enabled, :updated_at)'
            );
            $stmt->execute([
                ':id' => CryptoService::randomId('intg', 4),
                ':tenant_id' => $tenantId,
                ':project_id' => $projectId,
                ':provider' => $provider,
                ':ai_billing_mode' => $aiBillingMode,
                ':temperature' => $temperature,
                ':max_tokens' => $maxTokens,
                ':encrypted_api_key' => $encApiKey,
                ':api_key_hint' => $apiKeyHint,
                ':webhook_url' => $webhookUrl,
                ':webhook_enabled' => $this->db->boolParam($webhookEnabled),
                ':webhook_events' => json_encode($webhookEvents),
                ':encrypted_webhook_secret' => $encWebhookSecret,
                ':sse_enabled' => $this->db->boolParam($sseEnabled),
                ':cache_faq_enabled' => $this->db->boolParam($cacheFaqEnabled),
                ':updated_at' => $now,
            ]);
        }

        return $this->findSanitizedByProject($projectId) ?? [];
    }

    public function recordValidationResult(string $projectId, bool $ok, ?string $errorMessage): void
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $stmt = $this->db->pdo()->prepare(
            'UPDATE integrations SET last_validated_at = :val_at, last_error = :err WHERE project_id = :pid'
        );
        $stmt->execute([
            ':val_at' => $now,
            ':err' => $ok ? null : $errorMessage,
            ':pid' => $projectId,
        ]);
    }

    private function mapSanitized(array $r): array
    {
        $hasCustomKey = !empty($r['encrypted_api_key']);
        $hint = $hasCustomKey ? ((string) $r['api_key_hint'] ?: '••••••••') : '';

        return [
            'id' => $r['id'],
            'tenantId' => $r['tenant_id'] ?? null,
            'projectId' => $r['project_id'],
            'provider' => $r['provider'],
            'aiBillingMode' => $r['ai_billing_mode'] ?? 'auto',
            'temperature' => (float) ($r['temperature'] ?? 0.40),
            'maxTokens' => (int) ($r['max_tokens'] ?? 800),
            'hasApiKey' => $hasCustomKey,
            'maskedHint' => $hint,
            'webhookUrl' => $r['webhook_url'],
            'webhookEnabled' => Database::toBool($r['webhook_enabled']),
            'webhookEvents' => Database::decodeJson($r['webhook_events'], []),
            'webhookSecretSet' => !empty($r['encrypted_webhook_secret']),
            'sseEnabled' => Database::toBool($r['sse_enabled']),
            'cacheFaqEnabled' => Database::toBool($r['cache_faq_enabled']),
            'lastValidatedAt' => $r['last_validated_at'] ?? null,
            'lastError' => $r['last_error'] ?? null,
            'updatedAt' => $r['updated_at'],
        ];
    }
}
