<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use PDO;

final class UsageLogRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function listByProjectIds(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($projectIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT * FROM usage_logs WHERE project_id IN ({$placeholders}) ORDER BY created_at DESC LIMIT 250"
        );
        $stmt->execute(array_values($projectIds));
        return array_map([$this, 'mapRow'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function getPeriodUsageForTenant(string $tenantId, string $sinceIso): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT
                COUNT(*) AS message_count,
                COALESCE(SUM(total_tokens), 0) AS total_tokens,
                COALESCE(SUM(CASE WHEN billing_mode = \'byok\' THEN total_tokens ELSE 0 END), 0) AS byok_tokens,
                COALESCE(SUM(CASE WHEN billing_mode = \'included\' THEN total_tokens ELSE 0 END), 0) AS included_tokens,
                COALESCE(SUM(estimated_cost_usd), 0) AS estimated_cost_usd
             FROM usage_logs
             WHERE tenant_id = :tid AND created_at >= :since'
        );
        $stmt->execute([':tid' => $tenantId, ':since' => $sinceIso]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'messagesCount' => (int) ($row['message_count'] ?? 0),
            'totalTokens' => (int) ($row['total_tokens'] ?? 0),
            'byokTokens' => (int) ($row['byok_tokens'] ?? 0),
            'includedTokens' => (int) ($row['included_tokens'] ?? 0),
            'estimatedCostUsd' => round((float) ($row['estimated_cost_usd'] ?? 0), 5),
        ];
    }

    /**
     * Analítica estrictamente agregada para Superadmin (sin contenido de mensajes ni datos de conversaciones).
     */
    public function getPlatformAggregateStats(): array
    {
        $summaryRow = $this->db->pdo()->query(
            'SELECT
                COUNT(*) AS total_interactions,
                COALESCE(SUM(CASE WHEN engine = \'ai\' THEN 1 ELSE 0 END), 0) AS ai_interactions,
                COALESCE(SUM(CASE WHEN engine IN (\'logic\', \'cache\') THEN 1 ELSE 0 END), 0) AS logic_interactions,
                COALESCE(SUM(CASE WHEN status = \'error\' THEN 1 ELSE 0 END), 0) AS error_count,
                COALESCE(SUM(CASE WHEN billing_mode = \'byok\' THEN total_tokens ELSE 0 END), 0) AS byok_tokens,
                COALESCE(SUM(CASE WHEN billing_mode = \'included\' THEN total_tokens ELSE 0 END), 0) AS included_tokens,
                COALESCE(SUM(total_tokens), 0) AS total_tokens,
                COALESCE(SUM(estimated_cost_usd), 0) AS estimated_cost_usd
             FROM usage_logs'
        )->fetch(PDO::FETCH_ASSOC) ?: [];

        $byTenantRows = $this->db->pdo()->query(
            'SELECT
                tenant_id,
                COUNT(*) AS interactions,
                COALESCE(SUM(total_tokens), 0) AS total_tokens,
                COALESCE(SUM(CASE WHEN billing_mode = \'byok\' THEN total_tokens ELSE 0 END), 0) AS byok_tokens,
                COALESCE(SUM(CASE WHEN billing_mode = \'included\' THEN total_tokens ELSE 0 END), 0) AS included_tokens,
                COALESCE(SUM(CASE WHEN status = \'error\' THEN 1 ELSE 0 END), 0) AS errors,
                COALESCE(SUM(estimated_cost_usd), 0) AS estimated_cost_usd
             FROM usage_logs
             WHERE tenant_id IS NOT NULL
             GROUP BY tenant_id'
        )->fetchAll(PDO::FETCH_ASSOC);

        $byProviderRows = $this->db->pdo()->query(
            'SELECT
                provider,
                billing_mode,
                COUNT(*) AS requests,
                COALESCE(SUM(total_tokens), 0) AS total_tokens,
                COALESCE(SUM(CASE WHEN status = \'error\' THEN 1 ELSE 0 END), 0) AS errors,
                COALESCE(AVG(latency_ms), 0) AS avg_latency_ms
             FROM usage_logs
             WHERE engine = \'ai\'
             GROUP BY provider, billing_mode'
        )->fetchAll(PDO::FETCH_ASSOC);

        return [
            'summary' => [
                'totalInteractions' => (int) ($summaryRow['total_interactions'] ?? 0),
                'aiInteractions' => (int) ($summaryRow['ai_interactions'] ?? 0),
                'logicInteractions' => (int) ($summaryRow['logic_interactions'] ?? 0),
                'errorCount' => (int) ($summaryRow['error_count'] ?? 0),
                'byokTokens' => (int) ($summaryRow['byok_tokens'] ?? 0),
                'includedTokens' => (int) ($summaryRow['included_tokens'] ?? 0),
                'totalTokens' => (int) ($summaryRow['total_tokens'] ?? 0),
                'estimatedCostUsd' => round((float) ($summaryRow['estimated_cost_usd'] ?? 0), 5),
            ],
            'byTenant' => array_map(static fn (array $r): array => [
                'tenantId' => $r['tenant_id'],
                'interactions' => (int) $r['interactions'],
                'totalTokens' => (int) $r['total_tokens'],
                'byokTokens' => (int) $r['byok_tokens'],
                'includedTokens' => (int) $r['included_tokens'],
                'errors' => (int) $r['errors'],
                'estimatedCostUsd' => round((float) $r['estimated_cost_usd'], 5),
            ], $byTenantRows),
            'byProvider' => array_map(static fn (array $r): array => [
                'provider' => $r['provider'],
                'billingMode' => $r['billing_mode'],
                'requests' => (int) $r['requests'],
                'totalTokens' => (int) $r['total_tokens'],
                'errors' => (int) $r['errors'],
                'avgLatencyMs' => (int) round((float) $r['avg_latency_ms']),
            ], $byProviderRows),
        ];
    }

    public function insert(array $log): void
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO usage_logs (id, tenant_id, project_id, chatbot_id, conversation_id, engine, billing_mode, provider, model, prompt_tokens, completion_tokens, total_tokens, estimated_cost_usd, reported_cost_usd, latency_ms, status, error_message, created_at)
             VALUES (:id, :tenant_id, :project_id, :chatbot_id, :conversation_id, :engine, :billing_mode, :provider, :model, :prompt_tokens, :completion_tokens, :total_tokens, :estimated_cost_usd, :reported_cost_usd, :latency_ms, :status, :error_message, :created_at)'
        );
        $stmt->execute([
            ':id' => $log['id'],
            ':tenant_id' => $log['tenantId'] ?? null,
            ':project_id' => $log['projectId'],
            ':chatbot_id' => $log['chatbotId'],
            ':conversation_id' => $log['conversationId'],
            ':engine' => $log['engine'],
            ':billing_mode' => $log['billingMode'] ?? 'none',
            ':provider' => $log['provider'],
            ':model' => $log['model'],
            ':prompt_tokens' => (int) $log['promptTokens'],
            ':completion_tokens' => (int) $log['completionTokens'],
            ':total_tokens' => (int) $log['totalTokens'],
            ':estimated_cost_usd' => (float) $log['estimatedCostUsd'],
            ':reported_cost_usd' => $log['reportedCostUsd'],
            ':latency_ms' => (int) $log['latencyMs'],
            ':status' => $log['status'],
            ':error_message' => $log['errorMessage'],
            ':created_at' => $log['createdAt'],
        ]);
    }

    private function mapRow(array $r): array
    {
        return [
            'id' => $r['id'],
            'tenantId' => $r['tenant_id'] ?? null,
            'projectId' => $r['project_id'],
            'chatbotId' => $r['chatbot_id'],
            'conversationId' => $r['conversation_id'],
            'engine' => $r['engine'],
            'billingMode' => $r['billing_mode'] ?? 'none',
            'provider' => $r['provider'],
            'model' => $r['model'],
            'promptTokens' => (int) $r['prompt_tokens'],
            'completionTokens' => (int) $r['completion_tokens'],
            'totalTokens' => (int) $r['total_tokens'],
            'estimatedCostUsd' => (float) $r['estimated_cost_usd'],
            'reportedCostUsd' => $r['reported_cost_usd'] !== null ? (float) $r['reported_cost_usd'] : null,
            'latencyMs' => (int) $r['latency_ms'],
            'status' => $r['status'],
            'errorMessage' => $r['error_message'],
            'createdAt' => $r['created_at'],
        ];
    }
}
