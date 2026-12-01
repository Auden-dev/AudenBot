<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Providers\AIProviderFactory;
use App\Repositories\ChatbotRepository;
use App\Repositories\GlobalProviderRepository;
use App\Repositories\KnowledgeRepository;
use App\Repositories\PlanRepository;
use App\Repositories\ProjectRepository;
use App\Repositories\SubscriptionRepository;
use App\Repositories\TenantRepository;
use App\Repositories\UsageLogRepository;
use App\Repositories\UserRepository;
use App\Services\CryptoService;
use App\Services\LicenseService;
use App\Validators\InputValidator;

final class SuperadminController
{
    public function __construct(private readonly Database $db)
    {
    }

    public function bootstrap(Request $request, array $context): never
    {
        $tenantsRepo = new TenantRepository($this->db);
        $plansRepo = new PlanRepository($this->db);
        $subsRepo = new SubscriptionRepository($this->db);
        $usersRepo = new UserRepository($this->db);
        $globalRepo = new GlobalProviderRepository($this->db, new CryptoService());
        $logsRepo = new UsageLogRepository($this->db);
        $projRepo = new ProjectRepository($this->db);
        $botsRepo = new ChatbotRepository($this->db);
        $knowRepo = new KnowledgeRepository($this->db);

        $tenants = $tenantsRepo->listAll();
        $plans = $plansRepo->listAll();
        $subscriptions = $subsRepo->listAll();
        $globalProviders = $globalRepo->listSanitized();
        $auditLogs = $subsRepo->listAuditLogs(null, 150);
        $clientUsers = $usersRepo->listAllClientAdmins();
        $platformStats = $logsRepo->getPlatformAggregateStats();

        // Construir índice de suscripción más reciente y conteo de recursos por tenant (sin mensajes ni conversaciones)
        $latestSubByTenant = [];
        foreach ($subscriptions as $sub) {
            if (!isset($latestSubByTenant[$sub['tenantId']])) {
                $latestSubByTenant[$sub['tenantId']] = $sub;
            }
        }

        $statsByTenant = [];
        foreach ($platformStats['byTenant'] as $row) {
            $statsByTenant[$row['tenantId']] = $row;
        }

        $nowTs = time();
        $soonTs = $nowTs + (7 * 86400);
        $statusCounts = [
            'active' => 0,
            'trial' => 0,
            'pending_activation' => 0,
            'suspended' => 0,
            'expired' => 0,
            'canceled' => 0,
            'revoked' => 0,
        ];
        $expiringSoon = 0;

        $enrichedTenants = [];
        foreach ($tenants as $t) {
            $tid = $t['id'];
            $sub = $latestSubByTenant[$tid] ?? null;
            $subStatus = $sub['status'] ?? 'none';

            // Verificar expiración automática al vuelo para reportes precisos
            if ($sub !== null && in_array($subStatus, ['active', 'trial'], true)) {
                $expStr = $subStatus === 'trial' && !empty($sub['trialEndsAt']) ? $sub['trialEndsAt'] : $sub['expiresAt'];
                if (!empty($expStr)) {
                    $expTs = strtotime((string) $expStr);
                    if ($expTs !== false) {
                        if ($expTs <= $nowTs) {
                            $sub = $subsRepo->update($sub['id'], ['status' => 'expired']) ?? $sub;
                            $subStatus = 'expired';
                        } elseif ($expTs <= $soonTs) {
                            $expiringSoon++;
                        }
                    }
                }
            }

            if (isset($statusCounts[$subStatus])) {
                $statusCounts[$subStatus]++;
            }

            $tUsage = $statsByTenant[$tid] ?? [
                'interactions' => 0,
                'totalTokens' => 0,
                'byokTokens' => 0,
                'includedTokens' => 0,
                'errors' => 0,
                'estimatedCostUsd' => 0.0,
            ];

            $enrichedTenants[] = [
                'tenant' => $t,
                'subscription' => $sub,
                'resourceCounts' => [
                    'projectsCount' => $projRepo->countByTenant($tid),
                    'chatbotsCount' => $botsRepo->countByTenant($tid),
                    'documentsCount' => $knowRepo->countDocumentsByTenant($tid),
                ],
                'usageStats' => $tUsage,
            ];
        }

        Response::json([
            'currentUser' => $context['user'],
            'providersCatalog' => Config::get('providers.providers', []),
            'tenants' => $tenants,
            'enrichedTenants' => $enrichedTenants,
            'plans' => $plans,
            'subscriptions' => $subscriptions,
            'globalProviders' => $globalProviders,
            'auditLogs' => $auditLogs,
            'clientUsers' => $clientUsers,
            'analytics' => [
                'totalTenants' => count($tenants),
                'activeTenants' => count(array_filter($tenants, static fn (array $t): bool => $t['status'] === 'active')),
                'suspendedTenants' => count(array_filter($tenants, static fn (array $t): bool => $t['status'] === 'suspended')),
                'licenseStatusCounts' => $statusCounts,
                'expiringSoonCount' => $expiringSoon,
                'platformUsage' => $platformStats['summary'],
                'byProvider' => $platformStats['byProvider'],
            ],
        ]);
    }

    public function createClient(Request $request, array $context): never
    {
        $companyName = InputValidator::cleanString($request->input('companyName', ''), 120);
        $contactEmail = InputValidator::cleanString($request->input('contactEmail', ''), 180);
        $adminName = InputValidator::cleanString($request->input('adminName', ''), 120);
        $adminEmail = InputValidator::cleanString($request->input('adminEmail', $contactEmail), 180);
        $adminPassword = (string) $request->input('adminPassword', '');
        $planId = InputValidator::cleanString($request->input('planId', ''), 64);
        $subStatus = InputValidator::cleanString($request->input('status', 'active'), 32);
        $notes = InputValidator::cleanString($request->input('notes', ''), 500);

        if (mb_strlen($companyName, 'UTF-8') < 2) {
            Response::json(['error' => 'El nombre de la empresa o cliente es obligatorio.'], 422);
        }
        if (!InputValidator::isValidEmail($adminEmail)) {
            Response::json(['error' => 'El correo del administrador del cliente no es válido.'], 422);
        }
        if (mb_strlen($adminPassword, 'UTF-8') < 8) {
            Response::json(['error' => 'La contraseña inicial debe tener al menos 8 caracteres.'], 422);
        }
        if (!in_array($subStatus, ['active', 'trial', 'pending_activation'], true)) {
            Response::json(['error' => 'Estado inicial de licencia inválido.'], 422);
        }

        $usersRepo = new UserRepository($this->db);
        if ($usersRepo->emailExists($adminEmail)) {
            Response::json(['error' => 'Ya existe una cuenta registrada con ese correo electrónico.'], 409);
        }

        $plansRepo = new PlanRepository($this->db);
        $plan = $plansRepo->findById($planId);
        if ($plan === null) {
            Response::json(['error' => 'Selecciona un plan válido para asignar la licencia.'], 422);
        }

        $tenantsRepo = new TenantRepository($this->db);
        $baseSlug = InputValidator::slugify($companyName, 'cliente');
        $slug = $baseSlug;
        if ($tenantsRepo->slugExists($slug)) {
            $slug = $baseSlug . '-' . substr(bin2hex(random_bytes(2)), 0, 4);
        }

        $nowTs = time();
        $nowIso = gmdate('Y-m-d\TH:i:s\Z', $nowTs);
        $durationDays = max(1, (int) $request->input('durationDays', $plan['durationDays'] ?? 30));
        $expiresAt = gmdate('Y-m-d\TH:i:s\Z', $nowTs + ($durationDays * 86400));
        $trialEndsAt = $subStatus === 'trial'
            ? gmdate('Y-m-d\TH:i:s\Z', $nowTs + (max(1, (int) $request->input('trialDays', 14)) * 86400))
            : null;

        $tenantId = CryptoService::randomId('ten', 4);
        $userId = CryptoService::randomId('usr', 4);
        $subId = CryptoService::randomId('sub', 4);

        $tenant = $tenantsRepo->create([
            'id' => $tenantId,
            'name' => $companyName,
            'slug' => $slug,
            'contactEmail' => $contactEmail !== '' ? $contactEmail : $adminEmail,
            'status' => 'active',
            'notes' => $notes,
            'createdAt' => $nowIso,
            'updatedAt' => $nowIso,
        ]);

        $adminUser = $usersRepo->create([
            'id' => $userId,
            'tenantId' => $tenantId,
            'name' => $adminName !== '' ? $adminName : $companyName,
            'email' => $adminEmail,
            'passwordHash' => password_hash($adminPassword, PASSWORD_BCRYPT),
            'role' => 'client_admin',
            'status' => 'active',
            'permissions' => ['manage_projects', 'manage_chatbots', 'manage_integrations', 'manage_team'],
            'createdAt' => $nowIso,
        ]);
        unset($adminUser['passwordHash']);

        $subsRepo = new SubscriptionRepository($this->db);
        $subscription = $subsRepo->create([
            'id' => $subId,
            'tenantId' => $tenantId,
            'planId' => $plan['id'],
            'status' => $subStatus,
            'startsAt' => $nowIso,
            'expiresAt' => $expiresAt,
            'trialEndsAt' => $trialEndsAt,
            'limits' => [
                'maxProjects' => $plan['maxProjects'],
                'maxChatbots' => $plan['maxChatbots'],
                'maxMessagesPerPeriod' => $plan['maxMessagesPerPeriod'],
                'maxAiTokensPerPeriod' => $plan['maxAiTokensPerPeriod'],
                'maxKnowledgeDocs' => $plan['maxKnowledgeDocs'],
            ],
            'features' => $plan['features'],
            'aiMode' => $plan['aiMode'],
            'allowedAiProviders' => $plan['allowedAiProviders'],
            'allowedAiModels' => $plan['allowedAiModels'],
            'renewalTerms' => InputValidator::cleanString($request->input('renewalTerms', "Cada {$durationDays} días"), 120),
            'autoRenew' => (bool) $request->input('autoRenew', false),
            'createdAt' => $nowIso,
            'updatedAt' => $nowIso,
        ]);

        $subsRepo->addAuditLog([
            'id' => CryptoService::randomId('aud', 4),
            'subscriptionId' => $subscription['id'],
            'tenantId' => $tenantId,
            'actorUserId' => $context['user']['id'],
            'action' => 'client_created',
            'previousState' => [],
            'newState' => [
                'planId' => $subscription['planId'],
                'status' => $subscription['status'],
                'expiresAt' => $subscription['expiresAt'],
                'aiMode' => $subscription['aiMode'],
            ],
            'reason' => 'Alta inicial de cliente y emisión de licencia.',
            'createdAt' => $nowIso,
        ]);

        Response::json([
            'tenant' => $tenant,
            'adminUser' => $adminUser,
            'subscription' => $subscription,
        ], 201);
    }

    public function updateTenant(Request $request, array $context): never
    {
        $tenantId = (string) ($context['params']['id'] ?? '');
        $tenantsRepo = new TenantRepository($this->db);
        $existing = $tenantsRepo->findById($tenantId);
        if ($existing === null) {
            Response::json(['error' => 'Cliente no encontrado.'], 404);
        }

        $fields = [];
        if ($request->input('name') !== null) {
            $name = InputValidator::cleanString($request->input('name'), 120);
            if (mb_strlen($name, 'UTF-8') < 2) {
                Response::json(['error' => 'El nombre del cliente debe tener al menos 2 caracteres.'], 422);
            }
            $fields['name'] = $name;
        }
        if ($request->input('contactEmail') !== null) {
            $email = InputValidator::cleanString($request->input('contactEmail'), 180);
            if ($email !== '' && !InputValidator::isValidEmail($email)) {
                Response::json(['error' => 'Correo de contacto inválido.'], 422);
            }
            $fields['contactEmail'] = $email;
        }
        if ($request->input('notes') !== null) {
            $fields['notes'] = InputValidator::cleanString($request->input('notes'), 500);
        }
        if ($request->input('status') !== null) {
            $status = InputValidator::cleanString($request->input('status'), 32);
            if (!in_array($status, ['active', 'suspended'], true)) {
                Response::json(['error' => 'Estado de cuenta inválido (active o suspended).'], 422);
            }
            $fields['status'] = $status;
        }

        $updated = $tenantsRepo->update($tenantId, $fields);
        $subsRepo = new SubscriptionRepository($this->db);
        $subsRepo->invalidateTenantCache($tenantId);

        if (isset($fields['status']) && $fields['status'] !== $existing['status']) {
            $sub = $subsRepo->findLatestByTenant($tenantId);
            if ($sub !== null) {
                $subsRepo->addAuditLog([
                    'id' => CryptoService::randomId('aud', 4),
                    'subscriptionId' => $sub['id'],
                    'tenantId' => $tenantId,
                    'actorUserId' => $context['user']['id'],
                    'action' => $fields['status'] === 'suspended' ? 'tenant_suspended' : 'tenant_activated',
                    'previousState' => ['tenantStatus' => $existing['status']],
                    'newState' => ['tenantStatus' => $fields['status']],
                    'reason' => InputValidator::cleanString($request->input('reason', ''), 240) ?: 'Cambio de estado operativo del cliente.',
                    'createdAt' => gmdate('Y-m-d\TH:i:s\Z'),
                ]);
            }
        }

        Response::json(['tenant' => $updated]);
    }

    public function updateSubscription(Request $request, array $context): never
    {
        $subId = (string) ($context['params']['id'] ?? '');
        $subsRepo = new SubscriptionRepository($this->db);
        $existing = $subsRepo->findById($subId);
        if ($existing === null) {
            Response::json(['error' => 'Licencia no encontrada.'], 404);
        }

        $action = InputValidator::cleanString($request->input('action', 'update'), 40);
        $reason = InputValidator::cleanString($request->input('reason', ''), 240);
        $plansRepo = new PlanRepository($this->db);
        $nowTs = time();
        $nowIso = gmdate('Y-m-d\TH:i:s\Z', $nowTs);

        $patch = [];
        if ($action === 'suspend') {
            $patch['status'] = 'suspended';
        } elseif ($action === 'activate') {
            $patch['status'] = 'active';
        } elseif ($action === 'revoke') {
            $patch['status'] = 'revoked';
        } elseif ($action === 'cancel') {
            $patch['status'] = 'canceled';
        } elseif ($action === 'renew') {
            $plan = $plansRepo->findById($existing['planId']);
            $extendDays = max(1, (int) $request->input('extendDays', $plan['durationDays'] ?? 30));
            $baseTs = !empty($existing['expiresAt']) ? max($nowTs, (int) strtotime((string) $existing['expiresAt'])) : $nowTs;
            $patch['status'] = 'active';
            $patch['expiresAt'] = gmdate('Y-m-d\TH:i:s\Z', $baseTs + ($extendDays * 86400));
            $patch['trialEndsAt'] = null;
        } elseif ($action === 'change_plan') {
            $newPlanId = InputValidator::cleanString($request->input('planId', ''), 64);
            $newPlan = $plansRepo->findById($newPlanId);
            if ($newPlan === null) {
                Response::json(['error' => 'El plan seleccionado no existe.'], 422);
            }
            $patch['planId'] = $newPlan['id'];
            $patch['limits'] = [
                'maxProjects' => $newPlan['maxProjects'],
                'maxChatbots' => $newPlan['maxChatbots'],
                'maxMessagesPerPeriod' => $newPlan['maxMessagesPerPeriod'],
                'maxAiTokensPerPeriod' => $newPlan['maxAiTokensPerPeriod'],
                'maxKnowledgeDocs' => $newPlan['maxKnowledgeDocs'],
            ];
            $patch['features'] = $newPlan['features'];
            $patch['aiMode'] = $newPlan['aiMode'];
            $patch['allowedAiProviders'] = $newPlan['allowedAiProviders'];
            $patch['allowedAiModels'] = $newPlan['allowedAiModels'];
            if ($request->input('status') !== null) {
                $st = InputValidator::cleanString($request->input('status'), 32);
                if (InputValidator::isValidSubscriptionStatus($st)) {
                    $patch['status'] = $st;
                }
            }
        }

        // Permitir sobrescrituras puntuales por cliente sin afectar al plan global
        if ($request->input('status') !== null && $action === 'update') {
            $st = InputValidator::cleanString($request->input('status'), 32);
            if (!InputValidator::isValidSubscriptionStatus($st)) {
                Response::json(['error' => 'Estado de licencia inválido.'], 422);
            }
            $patch['status'] = $st;
        }
        if ($request->input('expiresAt') !== null) {
            $expStr = trim((string) $request->input('expiresAt'));
            if ($expStr === '') {
                $patch['expiresAt'] = null;
            } else {
                $expTs = strtotime($expStr);
                if ($expTs === false) {
                    Response::json(['error' => 'Fecha de vencimiento inválida.'], 422);
                }
                $patch['expiresAt'] = gmdate('Y-m-d\TH:i:s\Z', $expTs);
            }
        }
        if ($request->input('aiMode') !== null) {
            $aiMode = InputValidator::cleanString($request->input('aiMode'), 24);
            if (!InputValidator::isValidAiMode($aiMode)) {
                Response::json(['error' => 'Modalidad de IA inválida.'], 422);
            }
            $patch['aiMode'] = $aiMode;
        }
        if ($request->input('allowedAiProviders') !== null) {
            $patch['allowedAiProviders'] = InputValidator::parseStringList($request->input('allowedAiProviders'));
        }
        if ($request->input('allowedAiModels') !== null) {
            $patch['allowedAiModels'] = InputValidator::parseStringList($request->input('allowedAiModels'));
        }
        if (is_array($request->input('limits'))) {
            $rawLim = $request->input('limits');
            $curLim = $existing['limits'] ?? [];
            $patch['limits'] = [
                'maxProjects' => max(1, (int) ($rawLim['maxProjects'] ?? $curLim['maxProjects'] ?? 1)),
                'maxChatbots' => max(1, (int) ($rawLim['maxChatbots'] ?? $curLim['maxChatbots'] ?? 1)),
                'maxMessagesPerPeriod' => max(50, (int) ($rawLim['maxMessagesPerPeriod'] ?? $curLim['maxMessagesPerPeriod'] ?? 1000)),
                'maxAiTokensPerPeriod' => max(0, (int) ($rawLim['maxAiTokensPerPeriod'] ?? $curLim['maxAiTokensPerPeriod'] ?? 100000)),
                'maxKnowledgeDocs' => max(1, (int) ($rawLim['maxKnowledgeDocs'] ?? $curLim['maxKnowledgeDocs'] ?? 10)),
            ];
        }
        if (is_array($request->input('features'))) {
            $rawFeat = $request->input('features');
            $curFeat = $existing['features'] ?? [];
            foreach ($rawFeat as $fk => $fv) {
                $curFeat[(string) $fk] = (bool) $fv;
            }
            $patch['features'] = $curFeat;
        }
        if ($request->input('renewalTerms') !== null) {
            $patch['renewalTerms'] = InputValidator::cleanString($request->input('renewalTerms'), 120);
        }
        if ($request->input('autoRenew') !== null) {
            $patch['autoRenew'] = (bool) $request->input('autoRenew');
        }

        // Invalidación instantánea de caché de validación
        $patch['validationCacheUntil'] = null;
        $patch['cacheInvalidatedAt'] = $nowIso;

        $updated = $subsRepo->update($subId, $patch);
        $subsRepo->invalidateTenantCache($existing['tenantId']);

        $subsRepo->addAuditLog([
            'id' => CryptoService::randomId('aud', 4),
            'subscriptionId' => $subId,
            'tenantId' => $existing['tenantId'],
            'actorUserId' => $context['user']['id'],
            'action' => $action,
            'previousState' => [
                'planId' => $existing['planId'],
                'status' => $existing['status'],
                'expiresAt' => $existing['expiresAt'],
                'aiMode' => $existing['aiMode'],
                'limits' => $existing['limits'],
            ],
            'newState' => [
                'planId' => $updated['planId'] ?? $existing['planId'],
                'status' => $updated['status'] ?? $existing['status'],
                'expiresAt' => $updated['expiresAt'] ?? $existing['expiresAt'],
                'aiMode' => $updated['aiMode'] ?? $existing['aiMode'],
                'limits' => $updated['limits'] ?? $existing['limits'],
            ],
            'reason' => $reason ?: "Acción administrativa: {$action}",
            'createdAt' => $nowIso,
        ]);

        // Sincronizar validación al vuelo para devolver estado fresco
        $freshValidation = (new LicenseService($this->db))->validateTenantLicense($existing['tenantId'], true);

        Response::json([
            'subscription' => $freshValidation['subscription'] ?? $updated,
            'licenseValid' => $freshValidation['valid'],
        ]);
    }

    public function createPlan(Request $request, array $context): never
    {
        $name = InputValidator::cleanString($request->input('name', ''), 120);
        $code = InputValidator::slugify(InputValidator::cleanString($request->input('code', '') ?: $name, 64), 'plan');
        $aiMode = InputValidator::cleanString($request->input('aiMode', 'byok'), 24);

        if (mb_strlen($name, 'UTF-8') < 2) {
            Response::json(['error' => 'El nombre del plan es obligatorio.'], 422);
        }
        if (!InputValidator::isValidAiMode($aiMode)) {
            Response::json(['error' => 'Modalidad de IA inválida.'], 422);
        }

        $plansRepo = new PlanRepository($this->db);
        if ($plansRepo->codeExists($code)) {
            $code .= '-' . substr(bin2hex(random_bytes(2)), 0, 4);
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $rawFeatures = is_array($request->input('features')) ? $request->input('features') : [];
        $features = [
            'custom_branding' => (bool) ($rawFeatures['custom_branding'] ?? true),
            'webhooks' => (bool) ($rawFeatures['webhooks'] ?? true),
            'rag' => (bool) ($rawFeatures['rag'] ?? true),
            'integrations' => (bool) ($rawFeatures['integrations'] ?? true),
            'business_hours' => (bool) ($rawFeatures['business_hours'] ?? true),
            'analytics_export' => (bool) ($rawFeatures['analytics_export'] ?? true),
        ];

        $plan = $plansRepo->create([
            'id' => CryptoService::randomId('plan', 4),
            'code' => $code,
            'name' => $name,
            'description' => InputValidator::cleanString($request->input('description', ''), 400),
            'isActive' => (bool) $request->input('isActive', true),
            'durationDays' => max(1, (int) $request->input('durationDays', 30)),
            'priceMonthlyUsd' => max(0.0, (float) $request->input('priceMonthlyUsd', 0.0)),
            'maxProjects' => max(1, (int) $request->input('maxProjects', 1)),
            'maxChatbots' => max(1, (int) $request->input('maxChatbots', 1)),
            'maxMessagesPerPeriod' => max(50, (int) $request->input('maxMessagesPerPeriod', 1500)),
            'maxAiTokensPerPeriod' => max(0, (int) $request->input('maxAiTokensPerPeriod', 200000)),
            'maxKnowledgeDocs' => max(1, (int) $request->input('maxKnowledgeDocs', 20)),
            'aiMode' => $aiMode,
            'allowedAiProviders' => InputValidator::parseStringList($request->input('allowedAiProviders', ['gemini'])),
            'allowedAiModels' => InputValidator::parseStringList($request->input('allowedAiModels', [])),
            'features' => $features,
            'createdAt' => $now,
            'updatedAt' => $now,
        ]);

        Response::json(['plan' => $plan], 201);
    }

    public function updatePlan(Request $request, array $context): never
    {
        $planId = (string) ($context['params']['id'] ?? '');
        $plansRepo = new PlanRepository($this->db);
        $existing = $plansRepo->findById($planId);
        if ($existing === null) {
            Response::json(['error' => 'Plan no encontrado.'], 404);
        }

        $fields = [];
        if ($request->input('name') !== null) {
            $name = InputValidator::cleanString($request->input('name'), 120);
            if (mb_strlen($name, 'UTF-8') < 2) {
                Response::json(['error' => 'El nombre del plan debe tener al menos 2 caracteres.'], 422);
            }
            $fields['name'] = $name;
        }
        if ($request->input('description') !== null) {
            $fields['description'] = InputValidator::cleanString($request->input('description'), 400);
        }
        if ($request->input('isActive') !== null) {
            $fields['isActive'] = (bool) $request->input('isActive');
        }
        if ($request->input('durationDays') !== null) {
            $fields['durationDays'] = max(1, (int) $request->input('durationDays'));
        }
        if ($request->input('priceMonthlyUsd') !== null) {
            $fields['priceMonthlyUsd'] = max(0.0, (float) $request->input('priceMonthlyUsd'));
        }
        if ($request->input('maxProjects') !== null) {
            $fields['maxProjects'] = max(1, (int) $request->input('maxProjects'));
        }
        if ($request->input('maxChatbots') !== null) {
            $fields['maxChatbots'] = max(1, (int) $request->input('maxChatbots'));
        }
        if ($request->input('maxMessagesPerPeriod') !== null) {
            $fields['maxMessagesPerPeriod'] = max(50, (int) $request->input('maxMessagesPerPeriod'));
        }
        if ($request->input('maxAiTokensPerPeriod') !== null) {
            $fields['maxAiTokensPerPeriod'] = max(0, (int) $request->input('maxAiTokensPerPeriod'));
        }
        if ($request->input('maxKnowledgeDocs') !== null) {
            $fields['maxKnowledgeDocs'] = max(1, (int) $request->input('maxKnowledgeDocs'));
        }
        if ($request->input('aiMode') !== null) {
            $aiMode = InputValidator::cleanString($request->input('aiMode'), 24);
            if (!InputValidator::isValidAiMode($aiMode)) {
                Response::json(['error' => 'Modalidad de IA inválida.'], 422);
            }
            $fields['aiMode'] = $aiMode;
        }
        if ($request->input('allowedAiProviders') !== null) {
            $fields['allowedAiProviders'] = InputValidator::parseStringList($request->input('allowedAiProviders'));
        }
        if ($request->input('allowedAiModels') !== null) {
            $fields['allowedAiModels'] = InputValidator::parseStringList($request->input('allowedAiModels'));
        }
        if (is_array($request->input('features'))) {
            $mergedFeat = $existing['features'] ?? [];
            foreach ($request->input('features') as $fk => $fv) {
                $mergedFeat[(string) $fk] = (bool) $fv;
            }
            $fields['features'] = $mergedFeat;
        }

        // La edición de un plan solo afecta a nuevas suscripciones o renovaciones explícitas (no sobrescribe suscripciones vigentes)
        $updated = $plansRepo->update($planId, $fields);
        Response::json(['plan' => $updated]);
    }

    public function updateGlobalProvider(Request $request, array $context): never
    {
        $provider = strtolower(InputValidator::cleanString((string) ($context['params']['provider'] ?? ''), 32));
        if (!in_array($provider, ['gemini', 'openai', 'anthropic', 'ollama'], true)) {
            Response::json(['error' => 'Proveedor de IA no reconocido.'], 422);
        }

        $repo = new GlobalProviderRepository($this->db, new CryptoService());
        $payload = [];

        if ($request->input('displayName') !== null) {
            $payload['displayName'] = InputValidator::cleanString($request->input('displayName'), 120);
        }
        if ($request->input('isEnabled') !== null) {
            $payload['isEnabled'] = (bool) $request->input('isEnabled');
        }
        if ($request->input('defaultModel') !== null) {
            $payload['defaultModel'] = InputValidator::cleanString($request->input('defaultModel'), 120);
        }
        if ($request->input('availableModels') !== null) {
            $payload['availableModels'] = InputValidator::parseStringList($request->input('availableModels'));
        }
        if ($request->input('maxTokensLimit') !== null) {
            $payload['maxTokensLimit'] = (int) $request->input('maxTokensLimit');
        }
        if ($request->input('allowedPlanIds') !== null) {
            $payload['allowedPlanIds'] = InputValidator::parseStringList($request->input('allowedPlanIds'));
        }
        if ((bool) $request->input('clearApiKey', false)) {
            $payload['clearApiKey'] = true;
        }
        $apiKey = $request->input('apiKey');
        if (is_string($apiKey) && trim($apiKey) !== '') {
            $payload['apiKey'] = trim($apiKey);
        }

        $updated = $repo->upsert($provider, $payload);
        Response::json(['provider' => $updated]);
    }

    public function testGlobalProvider(Request $request, array $context): never
    {
        $provider = strtolower(InputValidator::cleanString((string) ($context['params']['provider'] ?? ''), 32));
        if (!in_array($provider, ['gemini', 'openai', 'anthropic', 'ollama'], true)) {
            Response::json(['error' => 'Proveedor inválido para prueba de conexión.'], 422);
        }

        $repo = new GlobalProviderRepository($this->db, new CryptoService());
        $current = $repo->findSanitized($provider);

        $overrideKey = $request->input('apiKey');
        $key = (is_string($overrideKey) && trim($overrideKey) !== '')
            ? trim($overrideKey)
            : $repo->getDecryptedKey($provider);

        $model = InputValidator::cleanString(
            $request->input('model', $current['defaultModel'] ?? ''),
            120
        );
        if ($model === '') {
            $model = (string) Config::get("providers.providers.{$provider}.default_model", '');
        }

        $impl = AIProviderFactory::make($provider);
        if ($impl === null) {
            Response::json(['ok' => false, 'message' => 'Proveedor sin adaptador compatible.'], 422);
        }

        $result = $impl->testConnection($model, $key);
        $repo->recordCheckResult($provider, (bool) $result['ok'], $result['ok'] ? null : $result['message']);

        Response::json([
            'result' => $result,
            'provider' => $repo->findSanitized($provider),
        ], $result['ok'] ? 200 : 502);
    }
}
