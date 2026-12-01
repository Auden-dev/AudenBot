<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Middleware\ProjectAccessMiddleware;
use App\Middleware\RoleMiddleware;
use App\Repositories\ChatbotRepository;
use App\Services\CryptoService;
use App\Services\LicenseService;
use App\Validators\InputValidator;

final class ChatbotController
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

        $projectId = InputValidator::cleanString($request->input('projectId', ''), 64);
        ProjectAccessMiddleware::assertProjectRole($this->db, $context, $projectId, ['client_admin', 'owner', 'admin']);

        $licSvc = new LicenseService($this->db);
        $botQuota = $licSvc->checkQuota($tenantId, $subscription, 'chatbots');
        if (!$botQuota['allowed']) {
            Response::json(['error' => $botQuota['message']], 403);
        }

        $name = InputValidator::cleanString($request->input('name', ''), 120);
        if (mb_strlen($name, 'UTF-8') < 2) {
            Response::json(['error' => 'El nombre del asistente es obligatorio.'], 422);
        }

        $botsRepo = new ChatbotRepository($this->db);
        $baseSlug = InputValidator::slugify((string) ($request->input('slug', '') ?: $name), 'chatbot');
        $slug = $baseSlug;
        if ($botsRepo->slugExists($slug)) {
            $slug = $baseSlug . '-' . substr(bin2hex(random_bytes(2)), 0, 4);
        }

        $aiEnabled = (bool) $request->input('aiEnabled', true);
        $provider = InputValidator::cleanString($request->input('aiProvider', $aiEnabled ? 'gemini' : 'none'), 32);
        if (!InputValidator::isValidProvider($provider)) {
            Response::json(['error' => 'Proveedor de IA inválido.'], 422);
        }
        $aiModel = InputValidator::cleanString($request->input('aiModel', $aiEnabled ? 'gemini-4-hydrogen' : 'solo-logica'), 80);
        $this->assertAiAllowedByLicense($subscription, $aiEnabled, $provider, $aiModel);

        $billingPref = InputValidator::cleanString($request->input('aiBillingPreference', 'auto'), 24);
        if (!InputValidator::isValidBillingPreference($billingPref)) {
            $billingPref = 'auto';
        }

        $status = InputValidator::cleanString($request->input('status', 'active'), 24);
        if (!InputValidator::isValidChatbotStatus($status)) {
            $status = (bool) $request->input('isActive', true) ? 'active' : 'inactive';
        }

        $primaryColor = $this->cleanColorOrDefault($request->input('primaryColor'), '#2563EB');
        $accentColor = $this->cleanColorOrDefault($request->input('accentColor'), '#0F172A');
        $boxBgColor = $this->cleanColorOrDefault($request->input('boxBgColor'), '#F8FAFC');
        $panelBgColor = $this->cleanColorOrDefault($request->input('panelBgColor'), '#FFFFFF');
        $botBubbleColor = $this->cleanColorOrDefault($request->input('botBubbleColor'), '#FFFFFF');
        $botTextColor = $this->cleanColorOrDefault($request->input('botTextColor'), '#0F172A');
        $userTextColor = $this->cleanColorOrDefault($request->input('userTextColor'), '#FFFFFF');

        $fontFamily = InputValidator::cleanString($request->input('fontFamily', 'DM Sans'), 64);
        if (!InputValidator::isValidFont($fontFamily)) {
            $fontFamily = 'DM Sans';
        }
        $borderRadius = InputValidator::cleanString($request->input('borderRadius', 'rounded'), 16);
        if (!InputValidator::isValidBorderRadius($borderRadius)) {
            $borderRadius = 'rounded';
        }
        $launcherPosition = InputValidator::cleanString($request->input('launcherPosition', 'right'), 16);
        if (!InputValidator::isValidLauncherPosition($launcherPosition)) {
            $launcherPosition = 'right';
        }

        $logoUrl = '';
        if ($request->input('logoUrl') !== null) {
            $validatedLogo = InputValidator::validateLogoUrl($request->input('logoUrl'));
            if ($validatedLogo === null) {
                Response::json(['error' => 'El logo debe ser una imagen PNG, JPEG o WEBP válida o una URL HTTPS.'], 422);
            }
            $logoUrl = $validatedLogo;
        }

        $threshold = max(0.20, min(0.95, (float) $request->input('logicThreshold', 0.45)));
        $temperature = max(0.0, min(1.5, (float) $request->input('temperature', 0.40)));
        $maxTokens = max(64, min(4096, (int) $request->input('maxTokens', 800)));

        $bot = $botsRepo->create([
            'id' => CryptoService::randomId('bot', 4),
            'tenantId' => $tenantId,
            'projectId' => $projectId,
            'slug' => $slug,
            'name' => $name,
            'subtitle' => InputValidator::cleanString($request->input('subtitle', 'En línea'), 120) ?: 'En línea',
            'description' => InputValidator::cleanString($request->input('description', ''), 500),
            'welcomeMessage' => InputValidator::cleanString(
                $request->input('welcomeMessage', "Hola, soy {$name}. ¿En qué puedo ayudarte?"),
                500
            ),
            'placeholderText' => InputValidator::cleanString($request->input('placeholderText', 'Escribe tu consulta...'), 160),
            'fallbackMessage' => InputValidator::cleanString($request->input('fallbackMessage', ''), 600),
            'offHoursMessage' => InputValidator::cleanString($request->input('offHoursMessage', ''), 600),
            'maintenanceMessage' => InputValidator::cleanString($request->input('maintenanceMessage', 'El asistente se encuentra en mantenimiento temporal. Intenta nuevamente en unos minutos.'), 600),
            'primaryColor' => $primaryColor,
            'accentColor' => $accentColor,
            'boxBgColor' => $boxBgColor,
            'panelBgColor' => $panelBgColor,
            'botBubbleColor' => $botBubbleColor,
            'botTextColor' => $botTextColor,
            'userTextColor' => $userTextColor,
            'fontFamily' => $fontFamily,
            'borderRadius' => $borderRadius,
            'launcherPosition' => $launcherPosition,
            'logoUrl' => $logoUrl,
            'personality' => InputValidator::cleanString($request->input('personality', 'Profesional y claro.'), 300),
            'systemPrompt' => InputValidator::cleanString($request->input('systemPrompt', ''), 2500),
            'aiEnabled' => $aiEnabled && $provider !== 'none',
            'aiProvider' => $aiEnabled ? $provider : 'none',
            'aiModel' => $aiModel,
            'aiBillingPreference' => $billingPref,
            'temperature' => $temperature,
            'maxTokens' => $maxTokens,
            'logicThreshold' => $threshold,
            'ragTopK' => max(1, min(8, (int) $request->input('ragTopK', 3))),
            'maxHistoryMessages' => max(2, min(16, (int) $request->input('maxHistoryMessages', 6))),
            'rateLimitPerMinute' => max(5, min(120, (int) $request->input('rateLimitPerMinute', 30))),
            'businessHours' => InputValidator::sanitizeBusinessHours($request->input('businessHours', [])),
            'handoffContact' => InputValidator::sanitizeHandoffContact($request->input('handoffContact', [])),
            'quickButtons' => array_slice(InputValidator::parseStringList($request->input('quickButtons', [])), 0, 5),
            'status' => $status,
            'isActive' => $status === 'active',
            'createdAt' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);

        Response::json(['chatbot' => $bot], 201);
    }

    public function update(Request $request, array $context): never
    {
        $context = RoleMiddleware::requireClient($this->db, true, true)($request, $context);
        $subscription = $context['license']['subscription'] ?? [];

        $botId = (string) ($context['params']['id'] ?? '');
        $botsRepo = new ChatbotRepository($this->db);
        $existing = $botsRepo->findBySlugOrId($botId);
        if ($existing === null) {
            Response::json(['error' => 'Asistente no encontrado.'], 404);
        }

        ProjectAccessMiddleware::assertProjectRole($this->db, $context, $existing['projectId'], ['client_admin', 'owner', 'admin']);

        $fields = [];
        if ($request->input('name') !== null) {
            $name = InputValidator::cleanString($request->input('name'), 120);
            if (mb_strlen($name, 'UTF-8') < 2) {
                Response::json(['error' => 'El nombre del asistente debe tener al menos 2 caracteres.'], 422);
            }
            $fields['name'] = $name;
        }
        if ($request->input('subtitle') !== null) {
            $fields['subtitle'] = InputValidator::cleanString($request->input('subtitle'), 120) ?: 'En línea';
        }
        if ($request->input('description') !== null) {
            $fields['description'] = InputValidator::cleanString($request->input('description'), 500);
        }
        if ($request->input('welcomeMessage') !== null) {
            $fields['welcomeMessage'] = InputValidator::cleanString($request->input('welcomeMessage'), 500);
        }
        if ($request->input('placeholderText') !== null) {
            $fields['placeholderText'] = InputValidator::cleanString($request->input('placeholderText'), 160);
        }
        if ($request->input('fallbackMessage') !== null) {
            $fields['fallbackMessage'] = InputValidator::cleanString($request->input('fallbackMessage'), 600);
        }
        if ($request->input('offHoursMessage') !== null) {
            $fields['offHoursMessage'] = InputValidator::cleanString($request->input('offHoursMessage'), 600);
        }
        if ($request->input('maintenanceMessage') !== null) {
            $fields['maintenanceMessage'] = InputValidator::cleanString($request->input('maintenanceMessage'), 600);
        }

        $colorFields = [
            'primaryColor',
            'accentColor',
            'boxBgColor',
            'panelBgColor',
            'botBubbleColor',
            'botTextColor',
            'userTextColor',
        ];
        foreach ($colorFields as $cf) {
            if ($request->input($cf) !== null) {
                $color = InputValidator::cleanString($request->input($cf), 16);
                if (!InputValidator::isValidHexColor($color)) {
                    Response::json(['error' => 'Color hexadecimal inválido (usa formato #RRGGBB).'], 422);
                }
                $fields[$cf] = $color;
            }
        }

        if ($request->input('fontFamily') !== null) {
            $font = InputValidator::cleanString($request->input('fontFamily'), 64);
            if (!InputValidator::isValidFont($font)) {
                Response::json(['error' => 'Tipografía no permitida.'], 422);
            }
            $fields['fontFamily'] = $font;
        }
        if ($request->input('borderRadius') !== null) {
            $radius = InputValidator::cleanString($request->input('borderRadius'), 16);
            if (!InputValidator::isValidBorderRadius($radius)) {
                Response::json(['error' => 'Estilo de bordes inválido.'], 422);
            }
            $fields['borderRadius'] = $radius;
        }
        if ($request->input('launcherPosition') !== null) {
            $pos = InputValidator::cleanString($request->input('launcherPosition'), 16);
            if (!InputValidator::isValidLauncherPosition($pos)) {
                Response::json(['error' => 'Posición del chatbox inválida.'], 422);
            }
            $fields['launcherPosition'] = $pos;
        }
        if ($request->input('logoUrl') !== null) {
            $validatedLogo = InputValidator::validateLogoUrl($request->input('logoUrl'));
            if ($validatedLogo === null) {
                Response::json(['error' => 'El logo debe ser una imagen PNG, JPEG o WEBP válida (máx. 300 KB) o una URL HTTPS.'], 422);
            }
            $fields['logoUrl'] = $validatedLogo;
        }

        if ($request->input('personality') !== null) {
            $fields['personality'] = InputValidator::cleanString($request->input('personality'), 300);
        }
        if ($request->input('systemPrompt') !== null) {
            $fields['systemPrompt'] = InputValidator::cleanString($request->input('systemPrompt'), 2500);
        }

        $targetAiEnabled = $request->input('aiEnabled') !== null ? (bool) $request->input('aiEnabled') : (bool) $existing['aiEnabled'];
        $targetProvider = $request->input('aiProvider') !== null
            ? InputValidator::cleanString($request->input('aiProvider'), 32)
            : (string) $existing['aiProvider'];
        if (!InputValidator::isValidProvider($targetProvider)) {
            Response::json(['error' => 'Proveedor de IA inválido.'], 422);
        }
        $targetModel = $request->input('aiModel') !== null
            ? InputValidator::cleanString($request->input('aiModel'), 80)
            : (string) $existing['aiModel'];

        $this->assertAiAllowedByLicense($subscription, $targetAiEnabled, $targetProvider, $targetModel);

        if ($request->input('aiEnabled') !== null) {
            $fields['aiEnabled'] = $targetAiEnabled;
        }
        if ($request->input('aiProvider') !== null) {
            $fields['aiProvider'] = $targetProvider;
        }
        if ($request->input('aiModel') !== null) {
            $fields['aiModel'] = $targetModel;
        }
        if ($request->input('aiBillingPreference') !== null) {
            $pref = InputValidator::cleanString($request->input('aiBillingPreference'), 24);
            if (!InputValidator::isValidBillingPreference($pref)) {
                Response::json(['error' => 'Preferencia de modalidad IA inválida.'], 422);
            }
            $fields['aiBillingPreference'] = $pref;
        }
        if ($request->input('temperature') !== null) {
            $fields['temperature'] = max(0.0, min(1.5, (float) $request->input('temperature')));
        }
        if ($request->input('maxTokens') !== null) {
            $fields['maxTokens'] = max(64, min(4096, (int) $request->input('maxTokens')));
        }
        if ($request->input('logicThreshold') !== null) {
            $fields['logicThreshold'] = max(0.20, min(0.95, (float) $request->input('logicThreshold')));
        }
        if ($request->input('businessHours') !== null) {
            $fields['businessHours'] = InputValidator::sanitizeBusinessHours($request->input('businessHours'));
        }
        if ($request->input('handoffContact') !== null) {
            $fields['handoffContact'] = InputValidator::sanitizeHandoffContact($request->input('handoffContact'));
        }
        if ($request->input('quickButtons') !== null) {
            $fields['quickButtons'] = array_slice(InputValidator::parseStringList($request->input('quickButtons')), 0, 5);
        }
        if ($request->input('status') !== null) {
            $status = InputValidator::cleanString($request->input('status'), 24);
            if (!InputValidator::isValidChatbotStatus($status)) {
                Response::json(['error' => 'Estado del chatbot inválido (active, inactive, maintenance).'], 422);
            }
            $fields['status'] = $status;
            $fields['isActive'] = $status === 'active';
        } elseif ($request->input('isActive') !== null) {
            $active = (bool) $request->input('isActive');
            $fields['isActive'] = $active;
            $fields['status'] = $active ? 'active' : 'inactive';
        }

        $updated = $botsRepo->update($existing['id'], $fields);
        Response::json(['chatbot' => $updated]);
    }

    private function assertAiAllowedByLicense(array $subscription, bool $aiEnabled, string $provider, string $model): void
    {
        if (!$aiEnabled || $provider === 'none') {
            return;
        }
        $aiMode = (string) ($subscription['aiMode'] ?? 'byok');
        if ($aiMode === 'none') {
            Response::json(['error' => 'Tu licencia actual solo incluye Motor Lógico y no habilita proveedores de IA.'], 403);
        }
        $allowedProviders = $subscription['allowedAiProviders'] ?? [];
        if ($allowedProviders !== [] && !in_array($provider, $allowedProviders, true)) {
            Response::json(['error' => "Tu plan actual no habilita el proveedor '{$provider}'."], 403);
        }
        $allowedModels = $subscription['allowedAiModels'] ?? [];
        if ($allowedModels !== [] && $model !== '' && !in_array($model, $allowedModels, true)) {
            Response::json(['error' => "El modelo '{$model}' no está incluido en los permisos de tu licencia."], 403);
        }
    }

    private function cleanColorOrDefault(mixed $raw, string $default): string
    {
        $color = InputValidator::cleanString($raw ?? '', 16);
        return InputValidator::isValidHexColor($color) ? $color : $default;
    }
}
