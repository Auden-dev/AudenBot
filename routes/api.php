<?php
declare(strict_types=1);

use App\Controllers\AdminDashboardController;
use App\Controllers\AuthController;
use App\Controllers\ChatbotController;
use App\Controllers\ConversationController;
use App\Controllers\IntegrationController;
use App\Controllers\KnowledgeController;
use App\Controllers\ProjectController;
use App\Controllers\SuperadminController;
use App\Controllers\TeamController;
use App\Controllers\WidgetController;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Middleware\AuthMiddleware;
use App\Middleware\CorsMiddleware;
use App\Middleware\RateLimitMiddleware;
use App\Middleware\RoleMiddleware;

return static function (Router $router, Database $db): void {
    $adminHeaders = CorsMiddleware::applyAdminSecurityHeaders();
    $requireAuth = AuthMiddleware::requireAuth($db);
    $requireSuperadmin = RoleMiddleware::requireSuperadmin();
    $widgetCors = CorsMiddleware::applyWidgetCors();
    $authLimiter = RateLimitMiddleware::forAuthAttempt($db);

    $authCtrl = new AuthController($db);
    $superCtrl = new SuperadminController($db);
    $dashCtrl = new AdminDashboardController($db);
    $projCtrl = new ProjectController($db);
    $botCtrl = new ChatbotController($db);
    $knowCtrl = new KnowledgeController($db);
    $convCtrl = new ConversationController($db);
    $intgCtrl = new IntegrationController($db);
    $teamCtrl = new TeamController($db);
    $widgetCtrl = new WidgetController($db);

    // Healthcheck público mínimo
    $router->get('/api/health', static function (Request $req, array $ctx): never {
        Response::json([
            'status' => 'ok',
        ]);
    }, [$adminHeaders]);

    // Autenticación
    $router->post('/api/auth/login', [$authCtrl, 'login'], [$adminHeaders, $authLimiter]);
    $router->post('/api/auth/logout', [$authCtrl, 'logout'], [$adminHeaders, $requireAuth]);
    $router->get('/api/auth/me', [$authCtrl, 'me'], [$adminHeaders, $requireAuth]);

    // Consola Superadmin (sin acceso a conversaciones ni mensajes privados de clientes)
    $router->get('/api/superadmin/bootstrap', [$superCtrl, 'bootstrap'], [$adminHeaders, $requireAuth, $requireSuperadmin]);
    $router->post('/api/superadmin/clients', [$superCtrl, 'createClient'], [$adminHeaders, $requireAuth, $requireSuperadmin]);
    $router->patch('/api/superadmin/tenants/{id}', [$superCtrl, 'updateTenant'], [$adminHeaders, $requireAuth, $requireSuperadmin]);
    $router->patch('/api/superadmin/subscriptions/{id}', [$superCtrl, 'updateSubscription'], [$adminHeaders, $requireAuth, $requireSuperadmin]);
    $router->post('/api/superadmin/plans', [$superCtrl, 'createPlan'], [$adminHeaders, $requireAuth, $requireSuperadmin]);
    $router->patch('/api/superadmin/plans/{id}', [$superCtrl, 'updatePlan'], [$adminHeaders, $requireAuth, $requireSuperadmin]);
    $router->patch('/api/superadmin/providers/{provider}', [$superCtrl, 'updateGlobalProvider'], [$adminHeaders, $requireAuth, $requireSuperadmin]);
    $router->post('/api/superadmin/providers/{provider}/test', [$superCtrl, 'testGlobalProvider'], [$adminHeaders, $requireAuth, $requireSuperadmin]);

    // Panel Privado del Cliente Multi-Tenant
    $router->get('/api/admin/bootstrap', [$dashCtrl, 'bootstrap'], [$adminHeaders, $requireAuth]);
    $router->get('/api/admin/overview', [$dashCtrl, 'overview'], [$adminHeaders, $requireAuth]);

    $router->post('/api/admin/projects', [$projCtrl, 'create'], [$adminHeaders, $requireAuth]);
    $router->patch('/api/admin/projects/{id}', [$projCtrl, 'update'], [$adminHeaders, $requireAuth]);
    $router->delete('/api/admin/projects/{id}', [$projCtrl, 'delete'], [$adminHeaders, $requireAuth]);

    $router->post('/api/admin/chatbots', [$botCtrl, 'create'], [$adminHeaders, $requireAuth]);
    $router->patch('/api/admin/chatbots/{id}', [$botCtrl, 'update'], [$adminHeaders, $requireAuth]);

    $router->post('/api/admin/intents', [$knowCtrl, 'createIntent'], [$adminHeaders, $requireAuth]);
    $router->delete('/api/admin/intents/{id}', [$knowCtrl, 'deleteIntent'], [$adminHeaders, $requireAuth]);
    $router->post('/api/admin/logic/simulate', [$knowCtrl, 'simulateLogic'], [$adminHeaders, $requireAuth]);

    $router->post('/api/admin/knowledge', [$knowCtrl, 'createDocument'], [$adminHeaders, $requireAuth]);
    $router->delete('/api/admin/knowledge/{id}', [$knowCtrl, 'deleteDocument'], [$adminHeaders, $requireAuth]);
    $router->post('/api/admin/rag/search', [$knowCtrl, 'searchRag'], [$adminHeaders, $requireAuth]);

    $router->post('/api/admin/conversations/{id}/reply', [$convCtrl, 'humanReply'], [$adminHeaders, $requireAuth]);
    $router->patch('/api/admin/conversations/{id}/status', [$convCtrl, 'updateStatus'], [$adminHeaders, $requireAuth]);

    $router->patch('/api/admin/integrations/{projectId}', [$intgCtrl, 'update'], [$adminHeaders, $requireAuth]);
    $router->post('/api/admin/integrations/{projectId}/test-ai', [$intgCtrl, 'testAiConnection'], [$adminHeaders, $requireAuth]);
    $router->post('/api/admin/integrations/{projectId}/test-webhook', [$intgCtrl, 'testWebhook'], [$adminHeaders, $requireAuth]);

    $router->post('/api/admin/team', [$teamCtrl, 'create'], [$adminHeaders, $requireAuth]);
    $router->patch('/api/admin/team/{id}', [$teamCtrl, 'updateStatus'], [$adminHeaders, $requireAuth]);

    // API Pública del Widget
    $router->options('/api/widget/config/{slug}', static fn () => null, [$widgetCors]);
    $router->options('/api/widget/conversations/{id}', static fn () => null, [$widgetCors]);
    $router->options('/api/widget/chat', static fn () => null, [$widgetCors]);
    $router->options('/api/widget/chat/stream', static fn () => null, [$widgetCors]);

    $router->get('/api/widget/config/{slug}', [$widgetCtrl, 'config'], [$widgetCors]);
    $router->get('/api/widget/conversations/{id}', [$widgetCtrl, 'history'], [$widgetCors]);
    $router->post('/api/widget/chat', [$widgetCtrl, 'chat'], [$widgetCors]);
    $router->post('/api/widget/chat/stream', [$widgetCtrl, 'stream'], [$widgetCors]);
};
