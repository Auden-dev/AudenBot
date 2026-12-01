<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/Core/Autoloader.php';

use App\Core\Autoloader;
use App\Core\Database;
use App\Repositories\CacheRepository;
use App\Repositories\ChatbotRepository;
use App\Repositories\ConversationRepository;
use App\Repositories\GlobalProviderRepository;
use App\Repositories\IntegrationRepository;
use App\Repositories\IntentRepository;
use App\Repositories\KnowledgeRepository;
use App\Repositories\PlanRepository;
use App\Repositories\ProjectRepository;
use App\Repositories\RateLimitRepository;
use App\Repositories\SubscriptionRepository;
use App\Repositories\TenantRepository;
use App\Repositories\UsageLogRepository;
use App\Repositories\UserRepository;
use App\Services\CacheService;
use App\Services\ChatService;
use App\Services\CryptoService;
use App\Services\LicenseService;
use App\Services\LogicEngineService;
use App\Services\RagService;
use App\Validators\InputValidator;

Autoloader::register();

$passed = 0;
$failed = 0;

function assertTrue(bool $condition, string $label): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        fwrite(STDERR, "[FAIL] {$label}\n");
    }
}

function assertEquals(mixed $expected, mixed $actual, string $label): void
{
    assertTrue($expected === $actual, $label . ' (esperado=' . json_encode($expected) . ', actual=' . json_encode($actual) . ')');
}

// 1. Motor Lógico determinista + normalización UTF-8 + interpolación + condiciones all/any/horarios
$norm = LogicEngineService::normalizeText('  ¿Cuánto CUESTA el servicio?!  ');
assertEquals('cuanto cuesta el servicio', $norm, 'Normalización UTF-8 de tildes y signos');

$interpolated = LogicEngineService::interpolateTemplate(
    'Plan Base: ${{price}} USD ({{hours}})',
    ['price' => 490, 'hours' => '20 h']
);
assertEquals('Plan Base: $490 USD (20 h)', $interpolated, 'Interpolación de plantilla con variables estructuradas');

$sampleIntents = [
    [
        'id' => 'int_1',
        'projectId' => 'proj_1',
        'chatbotId' => 'bot_1',
        'code' => 'consultar_precio',
        'name' => 'Consultar precio',
        'keywords' => ['precio', 'cuesta', 'tarifa'],
        'synonyms' => ['costo', 'mensualidad'],
        'conditions' => ['matchMode' => 'any', 'businessHoursOnly' => false, 'offHoursOnly' => false],
        'actionType' => 'reply',
        'minConfidence' => 0.45,
        'priority' => 10,
        'isActive' => true,
    ],
    [
        'id' => 'int_all',
        'projectId' => 'proj_1',
        'chatbotId' => 'bot_1',
        'code' => 'soporte_urgente',
        'name' => 'Soporte urgente',
        'keywords' => ['factura', 'urgente'],
        'synonyms' => [],
        'conditions' => ['matchMode' => 'all', 'businessHoursOnly' => true, 'offHoursOnly' => false],
        'actionType' => 'handoff',
        'minConfidence' => 0.45,
        'priority' => 15,
        'isActive' => true,
    ],
];
$sampleResponses = [
    [
        'id' => 'resp_1',
        'projectId' => 'proj_1',
        'chatbotId' => 'bot_1',
        'intentId' => 'int_1',
        'templateText' => 'El plan cuesta ${{price}} USD.',
        'structuredData' => ['price' => 490],
        'followUpSuggestions' => ['Ver planes'],
    ],
    [
        'id' => 'resp_all',
        'projectId' => 'proj_1',
        'chatbotId' => 'bot_1',
        'intentId' => 'int_all',
        'templateText' => 'Derivando tu factura urgente a un asesor.',
        'structuredData' => [],
        'followUpSuggestions' => [],
    ],
];

$match = LogicEngineService::matchIntent('¿Cuánto cuesta el servicio?', $sampleIntents, $sampleResponses, 0.45, true);
assertTrue($match['matched'] === true, 'Match determinista de consultar_precio');
assertEquals('El plan cuesta $490 USD.', $match['renderedText'], 'Respuesta interpolada desde datos estructurados');

$partialAll = LogicEngineService::matchIntent('Tengo una duda con mi factura', $sampleIntents, $sampleResponses, 0.45, true);
assertTrue($partialAll['matched'] === false, 'Regla con matchMode=all no coincide si falta una palabra clave');

$offHoursAll = LogicEngineService::matchIntent('Necesito revisar una factura urgente', $sampleIntents, $sampleResponses, 0.45, false);
assertTrue($offHoursAll['matched'] === false, 'Regla con businessHoursOnly=true se omite fuera de horario');

$fullAll = LogicEngineService::matchIntent('Necesito revisar una factura urgente', $sampleIntents, $sampleResponses, 0.45, true);
assertTrue($fullAll['matched'] === true && $fullAll['intent']['actionType'] === 'handoff', 'Regla con matchMode=all y horario activo coincide');

// 2. RAG Chunking, similitud coseno y aislamiento por proyecto/asistente
$longDoc = "Primera oración sobre soporte técnico prioritario. Segunda oración explicando tiempos de respuesta garantizados. Tercera oración detallando canales de atención.";
$chunks = RagService::chunkDocumentText($longDoc, 90, 20);
assertTrue(count($chunks) >= 2, 'Chunking divide documentos largos en múltiples fragmentos');

$isolatedChunks = [
    ['id' => 'c1', 'projectId' => 'proj_a', 'chatbotId' => 'bot_a', 'content' => 'Soporte técnico prioritario 24/7.', 'embedding' => [1.0, 0.0]],
    ['id' => 'c2', 'projectId' => 'proj_b', 'chatbotId' => 'bot_b', 'content' => 'Soporte de envíos de otra tienda.', 'embedding' => [0.99, 0.01]],
];
$hits = RagService::retrieveRelevantChunks('soporte técnico', $isolatedChunks, 'proj_a', 'bot_a', 3, [1.0, 0.0]);
assertEquals(1, count($hits), 'Aislamiento estricto por projectId y chatbotId');
assertEquals('c1', $hits[0]['chunk']['id'], 'Devuelve solo fragmentos del asistente autorizado');
assertEquals('[0.5,-0.25]', RagService::toPgVectorLiteral([0.5, -0.25]), 'Formato literal de pgvector');

// 3. Validación visual, logos y seguridad SSRF/libsodium
assertTrue(InputValidator::isValidFont('Plus Jakarta Sans'), 'Acepta fuente permitida Plus Jakarta Sans');
assertTrue(!InputValidator::isValidFont('Comic Papyrus'), 'Rechaza fuente no permitida');
assertTrue(InputValidator::isValidBorderRadius('soft'), 'Acepta border radius soft');
assertTrue(InputValidator::isValidLauncherPosition('left'), 'Acepta launcher position left');
assertTrue(InputValidator::isValidChatbotStatus('maintenance'), 'Acepta estado maintenance');
assertTrue(InputValidator::isValidAiMode('both'), 'Acepta modalidad IA híbrida both');

$validPng = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
$svgAttempt = 'data:image/svg+xml;base64,PHN2Zz48L3N2Zz4=';
assertEquals($validPng, InputValidator::validateLogoUrl($validPng), 'Acepta logo PNG válido en Data URI');
assertEquals('https://cdn.example.com/logo.png', InputValidator::validateLogoUrl('https://cdn.example.com/logo.png'), 'Acepta logo URL HTTPS');
assertEquals(null, InputValidator::validateLogoUrl($svgAttempt), 'Rechaza SVG por seguridad XSS');
assertEquals(null, InputValidator::validateLogoUrl('http://insecure.example.com/logo.png'), 'Rechaza URL HTTP no segura en logo');

$crypto = new CryptoService('clave-maestra-test-32-bytes-segura');
$cipher = $crypto->encrypt('AIzaSyTestSecretKey1234');
assertTrue($cipher !== '' && !str_contains($cipher, 'AIzaSyTestSecretKey1234'), 'libsodium cifra sin exponer texto plano');
assertEquals('AIzaSyTestSecretKey1234', $crypto->decrypt($cipher), 'libsodium descifra correctamente');
assertEquals('••••••••1234', CryptoService::maskSecret('AIzaSyTestSecretKey1234'), 'Enmascarado seguro de credenciales');

assertTrue(CryptoService::isOriginAuthorized('https://app.cliente.com', ['cliente.com', '*.cliente.com']), 'Valida wildcard de subdominio');
assertTrue(!CryptoService::isOriginAuthorized('https://evil.com', ['cliente.com', '*.cliente.com']), 'Rechaza dominio externo no autorizado');
assertTrue(InputValidator::isSafeWebhookUrl('https://hooks.cliente.com/events'), 'Permite webhook HTTPS público');
assertTrue(!InputValidator::isSafeWebhookUrl('http://127.0.0.1:8080/internal'), 'Bloquea SSRF loopback');
assertTrue(!InputValidator::isSafeWebhookUrl('http://169.254.169.254/latest/meta-data'), 'Bloquea SSRF cloud metadata');

// 4. Pruebas SaaS Multi-Tenant en memoria (esquema limpio, sin datos demo)
$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('PRAGMA foreign_keys = ON;');
$db = Database::fromPdo($pdo, 'sqlite');

assertEquals(0, (int) $pdo->query('SELECT COUNT(*) FROM projects')->fetchColumn(), 'Esquema inicial sin proyectos de prueba');
assertEquals(0, (int) $pdo->query('SELECT COUNT(*) FROM tenants')->fetchColumn(), 'Esquema inicial sin clientes/tenants de prueba');
assertEquals(0, (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(), 'Esquema inicial sin usuarios de prueba');
assertEquals(3, (int) $pdo->query('SELECT COUNT(*) FROM plans')->fetchColumn(), 'Catálogo inicial incluye exactamente 3 planes base');
assertEquals(4, (int) $pdo->query('SELECT COUNT(*) FROM global_ai_providers')->fetchColumn(), 'Catálogo inicial incluye 4 proveedores IA globales');

$now = gmdate('Y-m-d\TH:i:s\Z');
$futureExp = gmdate('Y-m-d\TH:i:s\Z', time() + 86400 * 30);
$hash = password_hash('ClaveSegura2026!', PASSWORD_BCRYPT);

$pdo->prepare('INSERT INTO users (id, tenant_id, name, email, password_hash, global_role, status, created_at) VALUES (?, NULL, ?, ?, ?, ?, ?, ?)')
    ->execute(['usr_super_sql', 'Superadmin Plataforma', 'superadmin@nexobot.local', $hash, 'superadmin', 'active', $now]);

$usersRepo = new UserRepository($db);
$superUser = $usersRepo->findByEmail('superadmin@nexobot.local');
assertTrue($superUser !== null && $superUser['role'] === 'superadmin', 'Superadmin creado vía SQL se reconoce correctamente');
assertEquals([], $usersRepo->getAuthorizedProjectIds($superUser['id'], 'superadmin'), 'Superadmin tiene 0 proyectos de cliente asignados');
assertEquals(null, $usersRepo->getProjectRole($superUser['id'], 'proj_any', 'superadmin'), 'Firewall de privacidad bloquea rol de proyecto a Superadmin');

$tenantsRepo = new TenantRepository($db);
$plansRepo = new PlanRepository($db);
$subsRepo = new SubscriptionRepository($db);
$licSvc = new LicenseService($db);
$defaultCrypto = new CryptoService();
$projRepo = new ProjectRepository($db);
$botRepo = new ChatbotRepository($db);
$convRepo = new ConversationRepository($db);
$intRepo = new IntentRepository($db);
$knowRepo = new KnowledgeRepository($db);
$intgRepo = new IntegrationRepository($db, $defaultCrypto);
$globalRepo = new GlobalProviderRepository($db, $defaultCrypto);
$logRepo = new UsageLogRepository($db);
$cacheSvc = new CacheService(new CacheRepository($db));
$chatSvc = new ChatService($db, $convRepo, $intRepo, $knowRepo, $intgRepo, $logRepo, $cacheSvc);

// Crear 2 clientes aislados (Tenant A con plan_byok, Tenant B con plan_pro)
$tenantA = $tenantsRepo->create(['id' => 'ten_a', 'name' => 'Clínica A', 'slug' => 'clinica-a', 'contactEmail' => 'admin@clinicaa.com', 'status' => 'active', 'createdAt' => $now]);
$tenantB = $tenantsRepo->create(['id' => 'ten_b', 'name' => 'Tienda B', 'slug' => 'tienda-b', 'contactEmail' => 'admin@tiendab.com', 'status' => 'active', 'createdAt' => $now]);

$planByok = $plansRepo->findById('plan_byok');
$planPro = $plansRepo->findById('plan_pro');
assertTrue($planByok !== null && $planPro !== null, 'Planes catálogo plan_byok y plan_pro disponibles');

$subA = $subsRepo->create([
    'id' => 'sub_a',
    'tenantId' => $tenantA['id'],
    'planId' => $planByok['id'],
    'status' => 'active',
    'startsAt' => $now,
    'expiresAt' => $futureExp,
    'limits' => [
        'maxProjects' => 1,
        'maxChatbots' => 2,
        'maxMessagesPerPeriod' => 100,
        'maxAiTokensPerPeriod' => 50000,
        'maxKnowledgeDocs' => 5,
    ],
    'features' => $planByok['features'],
    'aiMode' => 'byok',
    'allowedAiProviders' => ['gemini'],
    'allowedAiModels' => ['gemini-4-hydrogen'],
    'renewalTerms' => 'Mensual',
    'autoRenew' => false,
    'createdAt' => $now,
]);

// Modificar la plantilla del plan NO altera retrospectivamente las suscripciones snapshot existentes
$plansRepo->update('plan_byok', ['maxProjects' => 99]);
$reloadedSubA = $subsRepo->findById('sub_a');
assertEquals(1, $reloadedSubA['limits']['maxProjects'], 'Actualizar plantilla de plan no altera suscripciones existentes sin aplicación explícita');

$usersRepo->create([
    'id' => 'usr_a_admin',
    'tenantId' => 'ten_a',
    'name' => 'Admin Clínica A',
    'email' => 'admin@clinicaa.com',
    'passwordHash' => $hash,
    'role' => 'client_admin',
    'createdAt' => $now,
]);
$usersRepo->create([
    'id' => 'usr_b_admin',
    'tenantId' => 'ten_b',
    'name' => 'Admin Tienda B',
    'email' => 'admin@tiendab.com',
    'passwordHash' => $hash,
    'role' => 'client_admin',
    'createdAt' => $now,
]);

$projA = $projRepo->create([
    'id' => 'proj_a',
    'tenantId' => 'ten_a',
    'slug' => 'clinica-a',
    'name' => 'Clínica A Web',
    'description' => 'Atención Clínica A',
    'industry' => 'Salud',
    'logoUrl' => '',
    'authorizedDomains' => ['clinicaa.com'],
    'createdAt' => $now,
], 'usr_a_admin');

$projB = $projRepo->create([
    'id' => 'proj_b',
    'tenantId' => 'ten_b',
    'slug' => 'tienda-b',
    'name' => 'Tienda B Web',
    'description' => 'Atención Tienda B',
    'industry' => 'Comercio',
    'logoUrl' => '',
    'authorizedDomains' => ['tiendab.com'],
    'createdAt' => $now,
], 'usr_b_admin');

assertEquals(['proj_a'], $usersRepo->getAuthorizedProjectIds('usr_a_admin', 'client_admin', 'ten_a'), 'Aislamiento: Tenant A solo ve sus proyectos');
assertEquals(null, $usersRepo->getProjectRole('usr_a_admin', 'proj_b', 'client_admin', 'ten_a'), 'Aislamiento: Tenant A no accede a proyecto de Tenant B');

// Validación de licencia + cuotas + invalidación instantánea de caché
$val1 = $licSvc->validateTenantLicense('ten_a');
assertTrue($val1['valid'] === true && $val1['fromCache'] === false, 'Primera validación de licencia persiste caché');
$val2 = $licSvc->validateTenantLicense('ten_a');
assertTrue($val2['valid'] === true && $val2['fromCache'] === true, 'Segunda validación usa caché de 30s');

$quotaCheck = $licSvc->checkQuota('ten_a', $val1['subscription'], 'projects');
assertTrue($quotaCheck['allowed'] === false, 'Cuota maxProjects=1 bloquea crear segundo proyecto para Tenant A');

$subsRepo->update('sub_a', ['status' => 'suspended']);
$subsRepo->invalidateTenantCache('ten_a');
$valSusp = $licSvc->validateTenantLicense('ten_a');
assertTrue($valSusp['valid'] === false && $valSusp['code'] === 'LICENSE_SUSPENDED', 'Suspensión + invalidación instantánea bloquea sin esperar 30s');

$subsRepo->update('sub_a', ['status' => 'active']);
$subsRepo->invalidateTenantCache('ten_a');
$valRenew = $licSvc->validateTenantLicense('ten_a');
assertTrue($valRenew['valid'] === true, 'Renovación/reactivación restablece licencia de inmediato');

// Resolución AI BYOK vs Included
$botA = $botRepo->create([
    'id' => 'bot_a',
    'tenantId' => 'ten_a',
    'projectId' => 'proj_a',
    'slug' => 'sofia-a',
    'name' => 'Sofía A',
    'subtitle' => 'En línea',
    'description' => '',
    'welcomeMessage' => 'Hola',
    'placeholderText' => 'Escribe...',
    'primaryColor' => '#1E40AF',
    'accentColor' => '#0F172A',
    'boxBgColor' => '#F1F5F9',
    'panelBgColor' => '#FFFFFF',
    'botBubbleColor' => '#E2E8F0',
    'botTextColor' => '#0F172A',
    'userTextColor' => '#FFFFFF',
    'fontFamily' => 'Plus Jakarta Sans',
    'borderRadius' => 'soft',
    'launcherPosition' => 'left',
    'logoUrl' => $validPng,
    'personality' => 'Amable',
    'systemPrompt' => '',
    'aiEnabled' => true,
    'aiProvider' => 'gemini',
    'aiModel' => 'gemini-4-hydrogen',
    'aiBillingPreference' => 'auto',
    'temperature' => 0.35,
    'maxTokens' => 700,
    'logicThreshold' => 0.45,
    'ragTopK' => 3,
    'maxHistoryMessages' => 6,
    'rateLimitPerMinute' => 30,
    'quickButtons' => ['Horarios', 'Citas'],
    'status' => 'active',
    'isActive' => true,
    'createdAt' => $now,
]);

// Guardar llave global de gemini pero Tenant A tiene aiMode=byok -> no debe usar llave global
$globalRepo->upsert('gemini', ['apiKey' => 'AIzaGlobalPlatformKey999', 'isEnabled' => true, 'allowedPlanIds' => ['plan_pro']]);
$intgA = $intgRepo->findSanitizedByProject('proj_a');
$resNoKey = $licSvc->resolveAiExecution($botA, $intgA, $valRenew['subscription'], $valRenew['usage']);
assertTrue($resNoKey['allowed'] === false, 'Plan BYOK sin llave propia no consume llave global');

$intgRepo->upsert('proj_a', ['tenantId' => 'ten_a', 'provider' => 'gemini', 'apiKey' => 'AIzaClientByokKey888']);
$intgA2 = $intgRepo->findSanitizedByProject('proj_a');
$resByok = $licSvc->resolveAiExecution($botA, $intgA2, $valRenew['subscription'], $valRenew['usage']);
assertTrue($resByok['allowed'] === true && $resByok['billingMode'] === 'byok' && $resByok['apiKey'] === 'AIzaClientByokKey888', 'Plan BYOK con llave propia resuelve billingMode=byok');

// Estado maintenance e inactive en ChatService
$botMaint = $botRepo->update($botA['id'], ['status' => 'maintenance', 'maintenanceMessage' => 'Volvemos a las 14:00.']);
$resMaint = $chatSvc->processMessage($botMaint, null, 'vis_1', 'https://clinicaa.com', 'Hola');
assertTrue(str_contains($resMaint['replyMessage']['content'], 'Volvemos a las 14:00'), 'Chatbot en mantenimiento responde mensaje de mantenimiento sin IA');

$botInactive = $botRepo->update($botA['id'], ['status' => 'inactive', 'isActive' => false]);
$inactiveBlocked = false;
try {
    $chatSvc->processMessage($botInactive, null, 'vis_1', 'https://clinicaa.com', 'Hola');
} catch (\RuntimeException) {
    $inactiveBlocked = true;
}
assertTrue($inactiveBlocked, 'Chatbot desactivado bloquea ejecución de widget');

// Reactivar y probar flujo determinista + caché + suspensión en widget
$botActive = $botRepo->update($botA['id'], ['status' => 'active', 'isActive' => true, 'aiEnabled' => false, 'aiProvider' => 'none']);
$intRepo->createWithResponse([
    'id' => 'int_a_1',
    'tenantId' => 'ten_a',
    'projectId' => 'proj_a',
    'chatbotId' => 'bot_a',
    'code' => 'horarios',
    'name' => 'Horarios',
    'keywords' => ['horario', 'horarios'],
    'synonyms' => ['abierto'],
    'conditions' => ['matchMode' => 'any'],
    'actionType' => 'reply',
    'minConfidence' => 0.45,
    'priority' => 10,
    'isActive' => true,
    'createdAt' => $now,
], [
    'id' => 'resp_a_1',
    'tenantId' => 'ten_a',
    'projectId' => 'proj_a',
    'chatbotId' => 'bot_a',
    'intentId' => 'int_a_1',
    'title' => 'Horarios',
    'templateText' => 'Atendemos de lunes a viernes de {{hours}}.',
    'structuredData' => ['hours' => '9:00 a 18:00 hs'],
    'followUpSuggestions' => ['Ver citas'],
    'updatedAt' => $now,
]);

$chat1 = $chatSvc->processMessage($botActive, null, 'vis_1', 'https://clinicaa.com', '¿Cuál es su horario?');
assertEquals('logic', $chat1['engine'], 'Regla lógica se evalúa antes que IA');
$chat2 = $chatSvc->processMessage($botActive, $chat1['conversation']['id'], 'vis_1', 'https://clinicaa.com', '¿Cuál es su horario?');
assertEquals('cache', $chat2['engine'], 'Segunda consulta usa caché FAQ');

$subsRepo->update('sub_a', ['status' => 'suspended']);
$subsRepo->invalidateTenantCache('ten_a');
$widgetBlockedOnSuspend = false;
try {
    $chatSvc->processMessage($botActive, null, 'vis_2', 'https://clinicaa.com', '¿Cuál es su horario?');
} catch (\RuntimeException) {
    $widgetBlockedOnSuspend = true;
}
assertTrue($widgetBlockedOnSuspend, 'Suspensión de licencia bloquea inmediatamente el widget público');

// Analítica agregada de Superadmin no expone texto de mensajes ni conversaciones
$agg = $logRepo->getPlatformAggregateStats();
assertTrue(isset($agg['summary'], $agg['byTenant'], $agg['byProvider']), 'Analítica global devuelve agregados');
$aggJson = json_encode($agg);
assertTrue(!str_contains((string) $aggJson, '¿Cuál es su horario?'), 'Analítica global nunca incluye contenido de mensajes de clientes');
assertTrue(!str_contains((string) $aggJson, 'Atendemos de lunes'), 'Analítica global nunca incluye respuestas de conversaciones');

// Rate limiter
$rl = new RateLimitRepository($db);
$r1 = $rl->hit('test:bucket', 2, 60, 1000);
$r2 = $rl->hit('test:bucket', 2, 60, 1001);
$r3 = $rl->hit('test:bucket', 2, 60, 1002);
assertTrue($r1['allowed'] && $r2['allowed'] && !$r3['allowed'], 'Rate limiter bloquea al superar máximo por ventana');

echo "\nResumen de pruebas PHP 8.3: {$passed} pasaron, {$failed} fallaron.\n";
exit($failed > 0 ? 1 : 0);
