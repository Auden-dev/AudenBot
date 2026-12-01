<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Middleware\CorsMiddleware;
use App\Middleware\RateLimitMiddleware;
use App\Repositories\CacheRepository;
use App\Repositories\ChatbotRepository;
use App\Repositories\ConversationRepository;
use App\Repositories\IntegrationRepository;
use App\Repositories\IntentRepository;
use App\Repositories\KnowledgeRepository;
use App\Repositories\ProjectRepository;
use App\Repositories\UsageLogRepository;
use App\Services\CacheService;
use App\Services\ChatService;
use App\Services\CryptoService;
use App\Services\LicenseService;
use App\Services\WebhookService;
use App\Validators\InputValidator;

final class WidgetController
{
    public function __construct(private readonly Database $db)
    {
    }

    public function config(Request $request, array $context): never
    {
        $slugOrId = (string) ($context['params']['slug'] ?? '');
        [$bot, $project, $integration] = $this->resolvePublicBot($request, $slugOrId);

        $scoped = (new IntentRepository($this->db))->listScoped($bot['projectId'], $bot['id']);
        $suggestions = [];
        foreach ($scoped['responses'] as $r) {
            foreach (($r['followUpSuggestions'] ?? []) as $s) {
                $sStr = trim((string) $s);
                if ($sStr !== '' && !in_array($sStr, $suggestions, true)) {
                    $suggestions[] = $sStr;
                }
            }
        }

        $withinHours = LicenseService::isWithinBusinessHours($bot['businessHours'] ?? []);

        Response::json([
            'id' => $bot['id'],
            'slug' => $bot['slug'],
            'projectName' => $project['name'],
            'name' => $bot['name'],
            'subtitle' => $bot['subtitle'],
            'description' => $bot['description'],
            'status' => $bot['status'] ?? 'active',
            'maintenanceMessage' => $bot['maintenanceMessage'] ?? '',
            'offHoursMessage' => $bot['offHoursMessage'] ?? '',
            'withinBusinessHours' => $withinHours,
            'handoffContact' => $bot['handoffContact'] ?? [],
            'welcomeMessage' => $bot['welcomeMessage'],
            'placeholderText' => $bot['placeholderText'],
            'primaryColor' => $bot['primaryColor'],
            'accentColor' => $bot['accentColor'],
            'boxBgColor' => $bot['boxBgColor'],
            'panelBgColor' => $bot['panelBgColor'],
            'botBubbleColor' => $bot['botBubbleColor'],
            'botTextColor' => $bot['botTextColor'],
            'userTextColor' => $bot['userTextColor'],
            'fontFamily' => $bot['fontFamily'],
            'borderRadius' => $bot['borderRadius'],
            'launcherPosition' => $bot['launcherPosition'],
            'logoUrl' => $bot['logoUrl'],
            'aiEnabled' => $bot['aiEnabled'],
            'sseEnabled' => $integration === null || (bool) ($integration['sseEnabled'] ?? true),
            'quickButtons' => $bot['quickButtons'] ?? [],
            'quickSuggestions' => array_slice($suggestions, 0, 3),
        ], 200, CorsMiddleware::widgetHeaders());
    }

    public function history(Request $request, array $context): never
    {
        $convId = (string) ($context['params']['id'] ?? '');
        $chatbotSlug = (string) ($request->queryParam('chatbotId', '') ?? '');
        if ($chatbotSlug === '') {
            Response::json(['error' => 'Falta el identificador del asistente.'], 400, CorsMiddleware::widgetHeaders());
        }

        [$bot] = $this->resolvePublicBot($request, $chatbotSlug);
        $convRepo = new ConversationRepository($this->db);
        $conv = $convRepo->findScoped($convId, $bot['projectId'], $bot['id']);
        if ($conv === null) {
            Response::json(['error' => 'Conversación no encontrada.'], 404, CorsMiddleware::widgetHeaders());
        }

        $messages = $convRepo->listMessagesForConversation($conv['id'], $bot['projectId']);
        Response::json([
            'conversation' => $conv,
            'messages' => $messages,
        ], 200, CorsMiddleware::widgetHeaders());
    }

    public function chat(Request $request, array $context): never
    {
        $chatbotSlug = InputValidator::cleanString($request->input('chatbotId', ''), 80);
        $message = InputValidator::cleanString($request->input('message', ''), 2000);
        if ($chatbotSlug === '' || $message === '') {
            Response::json(['error' => 'El asistente y el mensaje son obligatorios.'], 422, CorsMiddleware::widgetHeaders());
        }

        [$bot, , $integration] = $this->resolvePublicBot($request, $chatbotSlug);
        RateLimitMiddleware::check(
            $this->db,
            'widget:' . $bot['id'] . ':' . hash('sha256', $request->ip),
            max(5, (int) $bot['rateLimitPerMinute']),
            60,
            CorsMiddleware::widgetHeaders()
        );

        $convId = InputValidator::cleanString($request->input('conversationId', ''), 64) ?: null;
        $visitorId = InputValidator::cleanString($request->input('visitorId', ''), 80);
        $origin = $request->header('origin') ?: $request->header('referer') ?: 'direct';

        $chatService = $this->makeChatService();
        try {
            $result = $chatService->processMessage($bot, $convId, $visitorId, $origin, $message);
            $this->maybeTriggerWebhook($bot, $integration, $result);

            Response::json([
                'conversationId' => $result['conversation']['id'],
                'engine' => $result['engine'],
                'billingMode' => $result['billingMode'] ?? 'none',
                'intentCode' => $result['replyMessage']['intentCode'],
                'confidence' => $result['replyMessage']['confidence'],
                'reply' => $result['replyMessage'],
                'suggestions' => $result['suggestions'],
                'ragSources' => $result['ragSources'],
            ], 200, CorsMiddleware::widgetHeaders());
        } catch (\Throwable $e) {
            Response::json([
                'error' => $e->getMessage() ?: 'No se pudo procesar tu consulta en este momento.',
            ], 502, CorsMiddleware::widgetHeaders());
        }
    }

    public function stream(Request $request, array $context): never
    {
        $chatbotSlug = InputValidator::cleanString($request->input('chatbotId', ''), 80);
        $message = InputValidator::cleanString($request->input('message', ''), 2000);
        if ($chatbotSlug === '' || $message === '') {
            Response::json(['error' => 'El asistente y el mensaje son obligatorios.'], 422, CorsMiddleware::widgetHeaders());
        }

        [$bot, , $integration] = $this->resolvePublicBot($request, $chatbotSlug);
        RateLimitMiddleware::check(
            $this->db,
            'widget:' . $bot['id'] . ':' . hash('sha256', $request->ip),
            max(5, (int) $bot['rateLimitPerMinute']),
            60,
            CorsMiddleware::widgetHeaders()
        );

        $convId = InputValidator::cleanString($request->input('conversationId', ''), 64) ?: null;
        $visitorId = InputValidator::cleanString($request->input('visitorId', ''), 80);
        $origin = $request->header('origin') ?: $request->header('referer') ?: 'direct';

        foreach (CorsMiddleware::widgetHeaders() as $k => $v) {
            header("{$k}: {$v}");
        }
        Response::beginSse();

        $chatService = $this->makeChatService();
        try {
            $result = $chatService->processMessage(
                $bot,
                $convId,
                $visitorId,
                $origin,
                $message,
                static function (string $chunk): void {
                    Response::sseEvent(['type' => 'chunk', 'text' => $chunk]);
                }
            );
            $this->maybeTriggerWebhook($bot, $integration, $result);

            Response::sseEvent([
                'type' => 'done',
                'conversationId' => $result['conversation']['id'],
                'sender' => $result['replyMessage']['sender'],
                'engine' => $result['engine'],
                'billingMode' => $result['billingMode'] ?? 'none',
                'intentCode' => $result['replyMessage']['intentCode'],
                'tokensUsed' => $result['replyMessage']['tokensUsed'],
                'suggestions' => $result['suggestions'],
                'ragSources' => $result['ragSources'],
            ]);
        } catch (\Throwable $e) {
            Response::sseEvent([
                'type' => 'error',
                'error' => $e->getMessage() ?: 'No se pudo procesar tu consulta en este momento.',
            ]);
        }
        exit;
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: ?array<string, mixed>}
     */
    private function resolvePublicBot(Request $request, string $slugOrId): array
    {
        $bot = (new ChatbotRepository($this->db))->findBySlugOrId($slugOrId);
        $botStatus = (string) ($bot['status'] ?? (!empty($bot['isActive']) ? 'active' : 'inactive'));
        if ($bot === null || $botStatus === 'inactive') {
            Response::json(['error' => 'Asistente no encontrado o desactivado.'], 404, CorsMiddleware::widgetHeaders());
        }

        $project = (new ProjectRepository($this->db))->findById($bot['projectId']);
        if ($project === null) {
            Response::json(['error' => 'Proyecto no encontrado.'], 404, CorsMiddleware::widgetHeaders());
        }

        // Validación obligatoria de licencia en backend antes de exponer configuración o responder
        $tenantId = (string) ($bot['tenantId'] ?? ($project['tenantId'] ?? ''));
        if ($tenantId !== '') {
            $license = (new LicenseService($this->db))->validateTenantLicense($tenantId);
            if (empty($license['valid'])) {
                Response::json([
                    'error' => $license['reason'] ?: 'Este asistente está temporalmente suspendido.',
                    'licenseCode' => $license['code'] ?? 'LICENSE_INVALID',
                ], 403, CorsMiddleware::widgetHeaders());
            }
        }

        $origin = trim($request->header('origin'));
        if ($origin !== '') {
            $allowed = $project['authorizedDomains'] ?? [];
            $host = strtolower((string) (parse_url($origin, PHP_URL_HOST) ?: ''));
            $isLocalLoopback = in_array($host, ['localhost', '127.0.0.1', '0.0.0.0'], true);
            $localPermitted = CryptoService::isOriginAuthorized('localhost', $allowed)
                || CryptoService::isOriginAuthorized('127.0.0.1', $allowed);

            if (!CryptoService::isOriginAuthorized($origin, $allowed) && !($isLocalLoopback && $localPermitted)) {
                Response::json([
                    'error' => 'Dominio de origen no autorizado para este asistente.',
                ], 403, CorsMiddleware::widgetHeaders());
            }
        }

        $intgRepo = new IntegrationRepository($this->db, new CryptoService());
        $integration = $intgRepo->findSanitizedByProject($project['id']);

        return [$bot, $project, $integration];
    }

    private function makeChatService(): ChatService
    {
        return new ChatService(
            $this->db,
            new ConversationRepository($this->db),
            new IntentRepository($this->db),
            new KnowledgeRepository($this->db),
            new IntegrationRepository($this->db, new CryptoService()),
            new UsageLogRepository($this->db),
            new CacheService(new CacheRepository($this->db))
        );
    }

    private function maybeTriggerWebhook(array $bot, ?array $integration, array $result): void
    {
        if ($integration === null || empty($integration['webhookEnabled']) || empty($integration['webhookUrl'])) {
            return;
        }
        $events = $integration['webhookEvents'] ?? [];
        $eventName = null;
        if (($result['engine'] ?? '') === 'ai' && in_array('conversation.escalated', $events, true)) {
            $eventName = 'conversation.escalated';
        } elseif (($result['conversation']['status'] ?? '') === 'human_required' && in_array('human.requested', $events, true)) {
            $eventName = 'human.requested';
        } elseif (($result['replyMessage']['intentCode'] ?? '') === 'consultar_precio' && in_array('lead.pricing_inquiry', $events, true)) {
            $eventName = 'lead.pricing_inquiry';
        }
        if ($eventName === null) {
            return;
        }

        $secret = (new IntegrationRepository($this->db, new CryptoService()))->getDecryptedWebhookSecret($bot['projectId']);
        WebhookService::dispatch((string) $integration['webhookUrl'], $eventName, [
            'projectId' => $bot['projectId'],
            'chatbotId' => $bot['id'],
            'conversationId' => $result['conversation']['id'],
            'engine' => $result['engine'],
            'intentCode' => $result['replyMessage']['intentCode'],
        ], $secret);
    }
}
