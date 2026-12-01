<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Middleware\ProjectAccessMiddleware;
use App\Middleware\RoleMiddleware;
use App\Repositories\ChatbotRepository;
use App\Repositories\IntegrationRepository;
use App\Repositories\ProjectRepository;
use App\Services\CryptoService;
use App\Services\LicenseService;
use App\Validators\InputValidator;

final class ProjectController
{
    public function __construct(private readonly Database $db)
    {
    }

    public function create(Request $request, array $context): never
    {
        $context = RoleMiddleware::requireClient($this->db, true, true)($request, $context);
        $user = $context['user'];
        $tenantId = (string) $user['tenantId'];
        $subscription = $context['license']['subscription'] ?? [];

        $licSvc = new LicenseService($this->db);
        $projQuota = $licSvc->checkQuota($tenantId, $subscription, 'projects');
        if (!$projQuota['allowed']) {
            Response::json(['error' => $projQuota['message']], 403);
        }

        $name = InputValidator::cleanString($request->input('name', ''), 120);
        if (mb_strlen($name, 'UTF-8') < 2) {
            Response::json(['error' => 'El nombre del proyecto debe tener al menos 2 caracteres.'], 422);
        }

        $description = InputValidator::cleanString($request->input('description', ''), 500);
        $industry = InputValidator::cleanString($request->input('industry', 'General'), 80) ?: 'General';
        $domains = InputValidator::parseStringList($request->input('authorizedDomains', ['localhost', '127.0.0.1']));
        if ($domains === []) {
            $domains = ['localhost', '127.0.0.1'];
        }

        $projectsRepo = new ProjectRepository($this->db);
        $baseSlug = InputValidator::slugify($request->input('slug', '') ?: $name, 'proyecto');
        $slug = $baseSlug;
        if ($projectsRepo->slugExists($slug)) {
            $slug = $baseSlug . '-' . substr(bin2hex(random_bytes(2)), 0, 4);
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $project = $projectsRepo->create([
            'id' => CryptoService::randomId('proj', 4),
            'tenantId' => $tenantId,
            'slug' => $slug,
            'name' => $name,
            'description' => $description,
            'industry' => $industry,
            'logoUrl' => '',
            'authorizedDomains' => $domains,
            'createdAt' => $now,
        ], (string) $user['id']);

        $allowedProviders = $subscription['allowedAiProviders'] ?? ['gemini'];
        $aiMode = (string) ($subscription['aiMode'] ?? 'byok');
        $defaultProvider = $aiMode === 'none'
            ? 'none'
            : (is_array($allowedProviders) && $allowedProviders !== [] ? (string) $allowedProviders[0] : 'gemini');
        $defaultModel = $defaultProvider === 'none'
            ? 'solo-logica'
            : (string) Config::get("providers.providers.{$defaultProvider}.default_model", 'gemini-4-hydrogen');
        $defaultBilling = $aiMode === 'included' ? 'included' : ($aiMode === 'byok' ? 'byok' : 'auto');

        $intgRepo = new IntegrationRepository($this->db, new CryptoService());
        $integration = $intgRepo->upsert($project['id'], [
            'tenantId' => $tenantId,
            'provider' => $defaultProvider === 'none' ? 'gemini' : $defaultProvider,
            'aiBillingMode' => $defaultBilling,
            'temperature' => 0.40,
            'maxTokens' => 800,
            'sseEnabled' => true,
            'cacheFaqEnabled' => true,
            'webhookEnabled' => false,
            'webhookEvents' => [],
        ]);

        $initialChatbot = null;
        if ($request->input('createInitialBot', true)) {
            $botQuota = $licSvc->checkQuota($tenantId, $subscription, 'chatbots');
            if ($botQuota['allowed']) {
                $botsRepo = new ChatbotRepository($this->db);
                $botName = InputValidator::cleanString($request->input('initialBotName', ''), 120) ?: ('Asistente ' . $name);
                $botSlug = $slug;
                if ($botsRepo->slugExists($botSlug)) {
                    $botSlug = $slug . '-bot';
                }
                $aiEnabled = (bool) $request->input('initialBotAiEnabled', $aiMode !== 'none') && $aiMode !== 'none';
                $initialChatbot = $botsRepo->create([
                    'id' => CryptoService::randomId('bot', 4),
                    'tenantId' => $tenantId,
                    'projectId' => $project['id'],
                    'slug' => $botSlug,
                    'name' => $botName,
                    'subtitle' => 'En línea',
                    'description' => 'Asistente virtual configurado para ' . $name . '.',
                    'welcomeMessage' => "Hola, soy el asistente de {$name}. ¿En qué puedo ayudarte hoy?",
                    'placeholderText' => 'Escribe tu consulta...',
                    'fallbackMessage' => 'No encontré una respuesta exacta en este momento. ¿Deseas que te conecte con un asesor?',
                    'offHoursMessage' => 'Actualmente estamos fuera de horario de atención humana. Déjanos tus datos y te responderemos al abrir.',
                    'maintenanceMessage' => 'El asistente se encuentra en mantenimiento temporal. Intenta nuevamente en unos minutos.',
                    'primaryColor' => '#2563EB',
                    'accentColor' => '#0F172A',
                    'boxBgColor' => '#F8FAFC',
                    'panelBgColor' => '#FFFFFF',
                    'botBubbleColor' => '#FFFFFF',
                    'botTextColor' => '#0F172A',
                    'userTextColor' => '#FFFFFF',
                    'fontFamily' => 'DM Sans',
                    'borderRadius' => 'rounded',
                    'launcherPosition' => 'right',
                    'logoUrl' => '',
                    'personality' => 'Claro, profesional y directo.',
                    'systemPrompt' => "Eres el asistente virtual de {$name}. Responde únicamente con la información disponible en la base de conocimiento.",
                    'aiEnabled' => $aiEnabled,
                    'aiProvider' => $aiEnabled ? $defaultProvider : 'none',
                    'aiModel' => $aiEnabled ? $defaultModel : 'solo-logica',
                    'aiBillingPreference' => $defaultBilling,
                    'temperature' => 0.40,
                    'maxTokens' => 800,
                    'logicThreshold' => 0.45,
                    'ragTopK' => 3,
                    'maxHistoryMessages' => 6,
                    'rateLimitPerMinute' => 30,
                    'businessHours' => ['enabled' => false, 'timezone' => 'UTC', 'schedule' => []],
                    'handoffContact' => [],
                    'quickButtons' => [],
                    'status' => 'active',
                    'isActive' => true,
                    'createdAt' => $now,
                ]);
            }
        }

        Response::json([
            'project' => $project,
            'integration' => $integration,
            'chatbot' => $initialChatbot,
        ], 201);
    }

    public function update(Request $request, array $context): never
    {
        $projectId = (string) ($context['params']['id'] ?? '');
        ProjectAccessMiddleware::assertProjectRole($this->db, $context, $projectId, ['client_admin', 'owner', 'admin']);

        $fields = [];
        if ($request->input('name') !== null) {
            $name = InputValidator::cleanString($request->input('name'), 120);
            if (mb_strlen($name, 'UTF-8') < 2) {
                Response::json(['error' => 'El nombre del proyecto no puede quedar vacío.'], 422);
            }
            $fields['name'] = $name;
        }
        if ($request->input('description') !== null) {
            $fields['description'] = InputValidator::cleanString($request->input('description'), 500);
        }
        if ($request->input('industry') !== null) {
            $fields['industry'] = InputValidator::cleanString($request->input('industry'), 80);
        }
        if ($request->input('authorizedDomains') !== null) {
            $domains = InputValidator::parseStringList($request->input('authorizedDomains'));
            $fields['authorizedDomains'] = $domains !== [] ? $domains : ['localhost'];
        }

        $updated = (new ProjectRepository($this->db))->update($projectId, $fields);
        if ($updated === null) {
            Response::json(['error' => 'Proyecto no encontrado.'], 404);
        }

        Response::json(['project' => $updated]);
    }

    public function delete(Request $request, array $context): never
    {
        $projectId = (string) ($context['params']['id'] ?? '');
        ProjectAccessMiddleware::assertProjectRole($this->db, $context, $projectId, ['client_admin', 'owner']);

        $deleted = (new ProjectRepository($this->db))->delete($projectId);
        if (!$deleted) {
            Response::json(['error' => 'Proyecto no encontrado.'], 404);
        }

        Response::json(['ok' => true, 'deletedId' => $projectId]);
    }
}
