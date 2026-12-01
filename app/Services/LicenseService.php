<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Repositories\ChatbotRepository;
use App\Repositories\GlobalProviderRepository;
use App\Repositories\IntegrationRepository;
use App\Repositories\KnowledgeRepository;
use App\Repositories\PlanRepository;
use App\Repositories\ProjectRepository;
use App\Repositories\SubscriptionRepository;
use App\Repositories\TenantRepository;
use App\Repositories\UsageLogRepository;

final class LicenseService
{
    public const VALIDATION_CACHE_TTL_SECONDS = 30;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Valida en backend la licencia del cliente: estado de cuenta, estado de suscripción,
     * vigencia/trial, y retorna cuotas y consumo actual.
     *
     * @return array{
     *   valid: bool,
     *   code: string,
     *   reason: string,
     *   tenant: ?array<string, mixed>,
     *   subscription: ?array<string, mixed>,
     *   plan: ?array<string, mixed>,
     *   usage: array<string, mixed>,
     *   fromCache: bool
     * }
     */
    public function validateTenantLicense(string $tenantId, bool $bypassCache = false): array
    {
        $tenants = new TenantRepository($this->db);
        $subs = new SubscriptionRepository($this->db);
        $plans = new PlanRepository($this->db);

        $tenant = $tenants->findById($tenantId);
        if ($tenant === null) {
            return $this->invalidResult('TENANT_NOT_FOUND', 'La cuenta de cliente no existe.', null, null, null);
        }

        if (($tenant['status'] ?? 'active') !== 'active') {
            $sub = $subs->findLatestByTenant($tenantId);
            $plan = $sub ? $plans->findById($sub['planId']) : null;
            return $this->invalidResult('TENANT_SUSPENDED', 'La cuenta del cliente se encuentra suspendida.', $tenant, $sub, $plan);
        }

        $sub = $subs->findLatestByTenant($tenantId);
        if ($sub === null) {
            return $this->invalidResult('NO_SUBSCRIPTION', 'El cliente no tiene una licencia asignada.', $tenant, null, null);
        }

        $plan = $plans->findById($sub['planId']);
        $nowTs = time();
        $nowIso = gmdate('Y-m-d\TH:i:s\Z', $nowTs);

        // Si existe caché vigente y no fue invalidada manualmente, verificar igualmente vencimiento por fecha
        $cacheUntilTs = !empty($sub['validationCacheUntil']) ? strtotime((string) $sub['validationCacheUntil']) : false;
        $invalidatedTs = !empty($sub['cacheInvalidatedAt']) ? strtotime((string) $sub['cacheInvalidatedAt']) : false;
        $lastValTs = !empty($sub['lastValidatedAt']) ? strtotime((string) $sub['lastValidatedAt']) : false;
        $cacheStillFresh = !$bypassCache
            && $cacheUntilTs !== false
            && $cacheUntilTs > $nowTs
            && ($invalidatedTs === false || ($lastValTs !== false && $lastValTs >= $invalidatedTs));

        // Evaluar estado y fechas reales siempre
        $status = (string) ($sub['status'] ?? 'suspended');
        if ($status === 'trial' && !empty($sub['trialEndsAt'])) {
            $trialEnd = strtotime((string) $sub['trialEndsAt']);
            if ($trialEnd !== false && $trialEnd <= $nowTs) {
                $sub = $subs->update($sub['id'], ['status' => 'expired']) ?? $sub;
                $status = 'expired';
            }
        }
        if (in_array($status, ['active', 'trial'], true) && !empty($sub['expiresAt'])) {
            $exp = strtotime((string) $sub['expiresAt']);
            if ($exp !== false && $exp <= $nowTs) {
                $sub = $subs->update($sub['id'], ['status' => 'expired']) ?? $sub;
                $status = 'expired';
            }
        }

        if (!in_array($status, ['active', 'trial'], true)) {
            $msgMap = [
                'pending_activation' => 'Tu licencia está pendiente de activación.',
                'suspended' => 'Tu licencia ha sido suspendida por el administrador de la plataforma.',
                'expired' => 'Tu licencia ha expirado. Solicita una renovación para continuar.',
                'canceled' => 'Tu suscripción fue cancelada.',
                'revoked' => 'Tu licencia fue revocada.',
            ];
            return $this->invalidResult(
                'LICENSE_' . strtoupper($status),
                $msgMap[$status] ?? 'Licencia inactiva.',
                $tenant,
                $sub,
                $plan
            );
        }

        if (!$cacheStillFresh) {
            $cacheUntil = gmdate('Y-m-d\TH:i:s\Z', $nowTs + self::VALIDATION_CACHE_TTL_SECONDS);
            $subs->updateValidationTimestamps($sub['id'], $nowIso, $cacheUntil);
            $sub['lastValidatedAt'] = $nowIso;
            $sub['validationCacheUntil'] = $cacheUntil;
        }

        $usage = $this->computeTenantUsage($tenantId, $sub);

        return [
            'valid' => true,
            'code' => 'OK',
            'reason' => 'Licencia válida',
            'tenant' => $tenant,
            'subscription' => $sub,
            'plan' => $plan,
            'usage' => $usage,
            'fromCache' => $cacheStillFresh,
        ];
    }

    public function computeTenantUsage(string $tenantId, ?array $subscription): array
    {
        $projectsCount = (new ProjectRepository($this->db))->countByTenant($tenantId);
        $chatbotsCount = (new ChatbotRepository($this->db))->countByTenant($tenantId);
        $docsCount = (new KnowledgeRepository($this->db))->countDocumentsByTenant($tenantId);

        $periodStart = $subscription && !empty($subscription['startsAt'])
            ? (string) $subscription['startsAt']
            : gmdate('Y-m-01\T00:00:00\Z');
        $periodUsage = (new UsageLogRepository($this->db))->getPeriodUsageForTenant($tenantId, $periodStart);

        return [
            'projectsCount' => $projectsCount,
            'chatbotsCount' => $chatbotsCount,
            'documentsCount' => $docsCount,
            'messagesCount' => $periodUsage['messagesCount'],
            'totalTokens' => $periodUsage['totalTokens'],
            'byokTokens' => $periodUsage['byokTokens'],
            'includedTokens' => $periodUsage['includedTokens'],
            'estimatedCostUsd' => $periodUsage['estimatedCostUsd'],
        ];
    }

    public function hasFeature(?array $subscription, string $feature): bool
    {
        if ($subscription === null) {
            return false;
        }
        $features = $subscription['features'] ?? [];
        if (!array_key_exists($feature, $features)) {
            return true;
        }
        return (bool) $features[$feature];
    }

    /**
     * @return array{allowed: bool, current: int, limit: int, message: string}
     */
    public function checkQuota(string $tenantId, array $subscription, string $quotaType): array
    {
        $limits = $subscription['limits'] ?? [];
        $usage = $this->computeTenantUsage($tenantId, $subscription);

        [$current, $limit, $label] = match ($quotaType) {
            'projects' => [$usage['projectsCount'], (int) ($limits['maxProjects'] ?? 1), 'proyectos'],
            'chatbots' => [$usage['chatbotsCount'], (int) ($limits['maxChatbots'] ?? 1), 'chatbots'],
            'documents' => [$usage['documentsCount'], (int) ($limits['maxKnowledgeDocs'] ?? 10), 'documentos'],
            'messages' => [$usage['messagesCount'], (int) ($limits['maxMessagesPerPeriod'] ?? 1000), 'mensajes del período'],
            'ai_tokens' => [$usage['totalTokens'], (int) ($limits['maxAiTokensPerPeriod'] ?? 100000), 'tokens de IA del período'],
            default => [0, PHP_INT_MAX, 'recurso'],
        };

        if ($limit > 0 && $current >= $limit) {
            return [
                'allowed' => false,
                'current' => $current,
                'limit' => $limit,
                'message' => "Se alcanzó el límite de {$label} permitido por tu plan ({$current}/{$limit}).",
            ];
        }

        return [
            'allowed' => true,
            'current' => $current,
            'limit' => $limit,
            'message' => 'Dentro del límite',
        ];
    }

    /**
     * Resuelve qué credencial de IA utilizar según plan, licencia, preferencia del proyecto/chatbot
     * y disponibilidad de llave BYOK vs llave global incluida.
     *
     * @return array{allowed: bool, billingMode: string, apiKey: ?string, reason: string, maxTokensCap: int}
     */
    public function resolveAiExecution(
        array $chatbot,
        ?array $integration,
        ?array $subscription,
        array $usage = []
    ): array {
        $provider = strtolower(trim((string) ($chatbot['aiProvider'] ?? 'none')));
        $model = trim((string) ($chatbot['aiModel'] ?? ''));

        if (empty($chatbot['aiEnabled']) || $provider === 'none' || $provider === '') {
            return ['allowed' => false, 'billingMode' => 'none', 'apiKey' => null, 'reason' => 'IA desactivada en el chatbot.', 'maxTokensCap' => 800];
        }
        if ($subscription === null) {
            return ['allowed' => false, 'billingMode' => 'none', 'apiKey' => null, 'reason' => 'Sin licencia activa.', 'maxTokensCap' => 800];
        }

        $aiMode = (string) ($subscription['aiMode'] ?? 'none');
        if ($aiMode === 'none') {
            return ['allowed' => false, 'billingMode' => 'none', 'apiKey' => null, 'reason' => 'El plan actual no incluye acceso a proveedores de IA.', 'maxTokensCap' => 800];
        }

        $allowedProviders = $subscription['allowedAiProviders'] ?? [];
        if ($allowedProviders !== [] && !in_array($provider, $allowedProviders, true)) {
            return ['allowed' => false, 'billingMode' => 'none', 'apiKey' => null, 'reason' => "El proveedor '{$provider}' no está habilitado en tu licencia.", 'maxTokensCap' => 800];
        }

        $allowedModels = $subscription['allowedAiModels'] ?? [];
        if ($allowedModels !== [] && $model !== '' && !in_array($model, $allowedModels, true)) {
            return ['allowed' => false, 'billingMode' => 'none', 'apiKey' => null, 'reason' => "El modelo '{$model}' no está habilitado en tu licencia.", 'maxTokensCap' => 800];
        }

        // Verificar cuota de tokens IA
        $tokenLimit = (int) ($subscription['limits']['maxAiTokensPerPeriod'] ?? 0);
        $currentTokens = (int) ($usage['totalTokens'] ?? 0);
        if ($tokenLimit > 0 && $currentTokens >= $tokenLimit) {
            return ['allowed' => false, 'billingMode' => 'none', 'apiKey' => null, 'reason' => 'Se alcanzó el límite mensual de consumo de IA de tu licencia.', 'maxTokensCap' => 800];
        }

        $crypto = new CryptoService();
        $intgRepo = new IntegrationRepository($this->db, $crypto);
        $globalRepo = new GlobalProviderRepository($this->db, $crypto);

        $byokKey = $intgRepo->getDecryptedApiKey((string) $chatbot['projectId']);
        $globalProv = $globalRepo->findSanitized($provider);
        $globalAllowedForPlan = $globalProv !== null
            && !empty($globalProv['isEnabled'])
            && (($globalProv['allowedPlanIds'] ?? []) === [] || in_array($subscription['planId'], $globalProv['allowedPlanIds'], true));
        $globalKey = $globalAllowedForPlan ? $globalRepo->getDecryptedKey($provider) : null;
        $globalMaxTokens = (int) ($globalProv['maxTokensLimit'] ?? 2048);

        $pref = (string) ($chatbot['aiBillingPreference'] ?? ($integration['aiBillingMode'] ?? 'auto'));
        $permitsByok = in_array($aiMode, ['byok', 'both'], true);
        $permitsIncluded = in_array($aiMode, ['included', 'both'], true);

        if ($pref === 'byok') {
            if ($permitsByok && $byokKey !== null) {
                return ['allowed' => true, 'billingMode' => 'byok', 'apiKey' => $byokKey, 'reason' => 'OK', 'maxTokensCap' => 4096];
            }
            return ['allowed' => false, 'billingMode' => 'none', 'apiKey' => null, 'reason' => 'Modo BYOK seleccionado, pero falta tu API key o tu plan no habilita BYOK.', 'maxTokensCap' => 800];
        }

        if ($pref === 'included') {
            if ($permitsIncluded && $globalKey !== null) {
                return ['allowed' => true, 'billingMode' => 'included', 'apiKey' => $globalKey, 'reason' => 'OK', 'maxTokensCap' => $globalMaxTokens];
            }
            return ['allowed' => false, 'billingMode' => 'none', 'apiKey' => null, 'reason' => 'La IA incluida no está disponible para este proveedor o plan.', 'maxTokensCap' => 800];
        }

        // Prioridad automática: 1) BYOK propio si permitido y configurado, 2) IA incluida si permitida y disponible
        if ($permitsByok && $byokKey !== null) {
            return ['allowed' => true, 'billingMode' => 'byok', 'apiKey' => $byokKey, 'reason' => 'OK', 'maxTokensCap' => 4096];
        }
        if ($permitsIncluded && $globalKey !== null) {
            return ['allowed' => true, 'billingMode' => 'included', 'apiKey' => $globalKey, 'reason' => 'OK', 'maxTokensCap' => $globalMaxTokens];
        }

        return [
            'allowed' => false,
            'billingMode' => 'none',
            'apiKey' => null,
            'reason' => $permitsByok
                ? 'Configura tu propia API key en IA e Integraciones para activar respuestas con IA.'
                : 'El proveedor de IA incluido no está disponible temporalmente.',
            'maxTokensCap' => 800,
        ];
    }

    public static function isWithinBusinessHours(array $businessHours, ?int $nowTimestamp = null): bool
    {
        if (empty($businessHours['enabled'])) {
            return true;
        }
        $tzName = (string) ($businessHours['timezone'] ?? 'UTC');
        try {
            $tz = new \DateTimeZone($tzName);
        } catch (\Throwable) {
            $tz = new \DateTimeZone('UTC');
        }
        $dt = new \DateTimeImmutable('@' . ($nowTimestamp ?? time()));
        $local = $dt->setTimezone($tz);
        $dayMap = [1 => 'mon', 2 => 'tue', 3 => 'wed', 4 => 'thu', 5 => 'fri', 6 => 'sat', 7 => 'sun'];
        $dayKey = $dayMap[(int) $local->format('N')] ?? 'mon';
        $schedule = $businessHours['schedule'] ?? [];
        $dayCfg = $schedule[$dayKey] ?? null;
        if (!is_array($dayCfg) || empty($dayCfg['enabled'])) {
            return false;
        }
        $hhmm = $local->format('H:i');
        $start = (string) ($dayCfg['start'] ?? '09:00');
        $end = (string) ($dayCfg['end'] ?? '18:00');
        return $hhmm >= $start && $hhmm <= $end;
    }

    private function invalidResult(string $code, string $reason, ?array $tenant, ?array $sub, ?array $plan): array
    {
        return [
            'valid' => false,
            'code' => $code,
            'reason' => $reason,
            'tenant' => $tenant,
            'subscription' => $sub,
            'plan' => $plan,
            'usage' => [
                'projectsCount' => 0,
                'chatbotsCount' => 0,
                'documentsCount' => 0,
                'messagesCount' => 0,
                'totalTokens' => 0,
                'byokTokens' => 0,
                'includedTokens' => 0,
                'estimatedCostUsd' => 0.0,
            ],
            'fromCache' => false,
        ];
    }
}
