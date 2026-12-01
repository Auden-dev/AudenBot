<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Middleware\ProjectAccessMiddleware;
use App\Middleware\RoleMiddleware;
use App\Providers\AIProviderFactory;
use App\Repositories\CacheRepository;
use App\Repositories\GlobalProviderRepository;
use App\Repositories\IntegrationRepository;
use App\Services\CacheService;
use App\Services\CryptoService;
use App\Services\LicenseService;
use App\Services\WebhookService;
use App\Validators\InputValidator;

final class IntegrationController
{
    public function __construct(private readonly Database $db)
    {
    }

    public function update(Request $request, array $context): never
    {
        $context = RoleMiddleware::requireClient($this->db, true, true)($request, $context);
        $tenantId = (string) $context['user']['tenantId'];
        $subscription = $context['license']['subscription'] ?? [];

        $projectId = (string) ($context['params']['projectId'] ?? '');
        ProjectAccessMiddleware::assertProjectRole($this->db, $context, $projectId, ['client_admin', 'owner', 'admin']);

        $provider = InputValidator::cleanString($request->input('provider', 'gemini'), 32);
        if (!InputValidator::isValidProvider($provider)) {
            Response::json(['error' => 'Proveedor de IA inválido.'], 422);
        }

        $aiBillingMode = InputValidator::cleanString($request->input('aiBillingMode', 'auto'), 24);
        if (!InputValidator::isValidBillingPreference($aiBillingMode)) {
            $aiBillingMode = 'auto';
        }

        $allowedProviders = $subscription['allowedAiProviders'] ?? [];
        if ($provider !== 'none' && $allowedProviders !== [] && !in_array($provider, $allowedProviders, true)) {
            Response::json(['error' => "Tu plan actual no permite configurar el proveedor '{$provider}'."], 403);
        }

        $webhookUrl = InputValidator::cleanString($request->input('webhookUrl', ''), 500);
        if (!InputValidator::isSafeWebhookUrl($webhookUrl)) {
            Response::json(['error' => 'La URL de webhook fue rechazada por validación de seguridad (usa HTTPS público).'], 422);
        }

        $webhookEnabled = (bool) $request->input('webhookEnabled', false);
        if ($webhookEnabled && !(new LicenseService($this->db))->hasFeature($subscription, 'webhooks')) {
            Response::json(['error' => 'Los webhooks salientes no están habilitados en tu licencia actual.'], 403);
        }

        $payload = [
            'tenantId' => $tenantId,
            'provider' => $provider,
            'aiBillingMode' => $aiBillingMode,
            'temperature' => max(0.0, min(1.5, (float) $request->input('temperature', 0.40))),
            'maxTokens' => max(64, min(4096, (int) $request->input('maxTokens', 800))),
            'webhookUrl' => $webhookUrl,
            'webhookEnabled' => $webhookEnabled,
            'webhookEvents' => InputValidator::parseStringList($request->input('webhookEvents', [])),
            'sseEnabled' => (bool) $request->input('sseEnabled', true),
            'cacheFaqEnabled' => (bool) $request->input('cacheFaqEnabled', true),
            'clearApiKey' => (bool) $request->input('clearApiKey', false),
        ];

        $apiKey = $request->input('apiKey');
        if (is_string($apiKey) && trim($apiKey) !== '') {
            if (!in_array($subscription['aiMode'] ?? 'none', ['byok', 'both'], true)) {
                Response::json(['error' => 'Tu licencia actual no admite claves propias (BYOK).'], 403);
            }
            $payload['apiKey'] = trim($apiKey);
        }

        $webhookSecret = $request->input('webhookSecret');
        if (is_string($webhookSecret) && trim($webhookSecret) !== '') {
            $payload['webhookSecret'] = trim($webhookSecret);
        }

        $repo = new IntegrationRepository($this->db, new CryptoService());
        $updated = $repo->upsert($projectId, $payload);

        if (!$payload['cacheFaqEnabled']) {
            (new CacheService(new CacheRepository($this->db)))->invalidateProject($projectId);
        }

        Response::json(['integration' => $updated]);
    }

    public function testAiConnection(Request $request, array $context): never
    {
        $context = RoleMiddleware::requireClient($this->db, true, true)($request, $context);
        $subscription = $context['license']['subscription'] ?? [];

        $projectId = (string) ($context['params']['projectId'] ?? '');
        ProjectAccessMiddleware::assertProjectRole($this->db, $context, $projectId, ['client_admin', 'owner', 'admin']);

        $crypto = new CryptoService();
        $repo = new IntegrationRepository($this->db, $crypto);
        $existing = $repo->findSanitizedByProject($projectId);

        $provider = strtolower(InputValidator::cleanString(
            $request->input('provider', $existing['provider'] ?? 'gemini'),
            32
        ));
        if (!in_array($provider, ['gemini', 'openai', 'anthropic', 'ollama'], true)) {
            Response::json(['ok' => false, 'message' => 'Selecciona un proveedor de IA válido para validar la conexión.'], 422);
        }

        $allowedProviders = $subscription['allowedAiProviders'] ?? [];
        if ($allowedProviders !== [] && !in_array($provider, $allowedProviders, true)) {
            Response::json(['ok' => false, 'message' => "Tu licencia no habilita el proveedor '{$provider}'."], 403);
        }

        $mode = InputValidator::cleanString($request->input('mode', $existing['aiBillingMode'] ?? 'byok'), 24);
        $model = InputValidator::cleanString($request->input('model', ''), 120);
        if ($model === '') {
            $model = (string) Config::get("providers.providers.{$provider}.default_model", '');
        }

        $apiKeyToTest = null;
        if ($mode === 'included') {
            if (!in_array($subscription['aiMode'] ?? 'none', ['included', 'both'], true)) {
                Response::json(['ok' => false, 'message' => 'Tu plan actual no incluye cuota de IA gestionada por la plataforma.'], 403);
            }
            $globalRepo = new GlobalProviderRepository($this->db, $crypto);
            $gp = $globalRepo->findSanitized($provider);
            $allowedPlanIds = $gp['allowedPlanIds'] ?? [];
            $planOk = $gp !== null && !empty($gp['isEnabled']) && ($allowedPlanIds === [] || in_array($subscription['planId'], $allowedPlanIds, true));
            $apiKeyToTest = $planOk ? $globalRepo->getDecryptedKey($provider) : null;
            if ($apiKeyToTest === null) {
                Response::json(['ok' => false, 'message' => 'La IA incluida para este proveedor no está disponible actualmente en tu plan.'], 422);
            }
        } else {
            if (!in_array($subscription['aiMode'] ?? 'none', ['byok', 'both'], true)) {
                Response::json(['ok' => false, 'message' => 'Tu plan actual no habilita claves propias (BYOK).'], 403);
            }
            $rawKey = $request->input('apiKey');
            $apiKeyToTest = (is_string($rawKey) && trim($rawKey) !== '')
                ? trim($rawKey)
                : $repo->getDecryptedApiKey($projectId);
            if ($apiKeyToTest === null || $apiKeyToTest === '') {
                Response::json(['ok' => false, 'message' => 'Ingresa o guarda primero una API key propia para validar la conexión.'], 422);
            }
        }

        $impl = AIProviderFactory::make($provider);
        if ($impl === null) {
            Response::json(['ok' => false, 'message' => 'Proveedor sin adaptador compatible.'], 422);
        }

        $result = $impl->testConnection($model, $apiKeyToTest);
        $repo->recordValidationResult($projectId, (bool) $result['ok'], $result['ok'] ? null : $result['message']);

        Response::json([
            'result' => $result,
            'integration' => $repo->findSanitizedByProject($projectId),
        ], $result['ok'] ? 200 : 502);
    }

    public function testWebhook(Request $request, array $context): never
    {
        $projectId = (string) ($context['params']['projectId'] ?? '');
        ProjectAccessMiddleware::assertProjectRole($this->db, $context, $projectId, ['client_admin', 'owner', 'admin']);

        $repo = new IntegrationRepository($this->db, new CryptoService());
        $intg = $repo->findSanitizedByProject($projectId);
        $url = InputValidator::cleanString($request->input('webhookUrl', $intg['webhookUrl'] ?? ''), 500);
        if ($url === '') {
            Response::json(['error' => 'Configura primero una URL de webhook válida.'], 422);
        }

        $secret = $repo->getDecryptedWebhookSecret($projectId);
        $result = WebhookService::dispatch($url, 'nexobot.test_ping', [
            'projectId' => $projectId,
            'triggeredBy' => $context['user']['email'] ?? 'admin',
            'sampleMessage' => 'Evento de verificación desde NexoBot',
        ], $secret);

        Response::json($result, $result['ok'] ? 200 : 502);
    }
}
