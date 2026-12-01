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
use App\Repositories\ConversationRepository;
use App\Repositories\GlobalProviderRepository;
use App\Repositories\IntegrationRepository;
use App\Repositories\IntentRepository;
use App\Repositories\KnowledgeRepository;
use App\Repositories\ProjectRepository;
use App\Repositories\UsageLogRepository;
use App\Repositories\UserRepository;
use App\Services\CryptoService;

final class AdminDashboardController
{
    public function __construct(private readonly Database $db)
    {
    }

    public function bootstrap(Request $request, array $context): never
    {
        // El cliente puede ver su panel en modo lectura incluso si su licencia venció/fue suspendida (muestra alerta)
        $context = RoleMiddleware::requireClient($this->db, false)($request, $context);
        $user = $context['user'];
        $tenantId = (string) $user['tenantId'];
        $license = $context['license'];

        $allowedProjectIds = $context['allowedProjectIds'] ?? [];
        $projectsRepo = new ProjectRepository($this->db);
        $botsRepo = new ChatbotRepository($this->db);
        $intentsRepo = new IntentRepository($this->db);
        $knowledgeRepo = new KnowledgeRepository($this->db);
        $convRepo = new ConversationRepository($this->db);
        $crypto = new CryptoService();
        $intgRepo = new IntegrationRepository($this->db, $crypto);
        $logsRepo = new UsageLogRepository($this->db);
        $usersRepo = new UserRepository($this->db);
        $globalRepo = new GlobalProviderRepository($this->db, $crypto);

        $projects = $projectsRepo->listByIds($allowedProjectIds);
        $chatbots = $botsRepo->listByProjectIds($allowedProjectIds);
        $intents = $intentsRepo->listByProjectIds($allowedProjectIds);
        $responses = $intentsRepo->listResponsesByProjectIds($allowedProjectIds);
        $documents = $knowledgeRepo->listDocumentsByProjectIds($allowedProjectIds);
        $chunks = $knowledgeRepo->listChunksSafeByProjectIds($allowedProjectIds);
        $conversations = $convRepo->listByProjectIds($allowedProjectIds);
        $messages = $convRepo->listMessagesByProjectIds($allowedProjectIds);
        $integrations = $intgRepo->listByProjectIds($allowedProjectIds);
        $usageLogs = $logsRepo->listByProjectIds($allowedProjectIds);
        $projectUsers = $usersRepo->listProjectUsers($allowedProjectIds);

        $teamUsers = in_array($user['role'] ?? '', ['client_admin', 'owner'], true)
            ? $usersRepo->listByTenant($tenantId)
            : [];

        $planId = (string) ($license['subscription']['planId'] ?? '');
        $globalProvidersInfo = array_map(static function (array $gp) use ($planId): array {
            $allowedForPlan = $gp['allowedPlanIds'] === [] || in_array($planId, $gp['allowedPlanIds'], true);
            return [
                'provider' => $gp['provider'],
                'displayName' => $gp['displayName'],
                'isEnabled' => (bool) $gp['isEnabled'],
                'availableForIncluded' => (bool) $gp['isEnabled'] && (bool) $gp['hasGlobalKey'] && $allowedForPlan,
                'defaultModel' => $gp['defaultModel'],
                'availableModels' => $gp['availableModels'],
                'maxTokensLimit' => $gp['maxTokensLimit'],
            ];
        }, $globalRepo->listSanitized());

        $overview = $this->computeOverview($conversations, $usageLogs, $projects, $chatbots);
        $providersCfg = Config::get('providers.providers', []);

        Response::json([
            'currentUser' => $user,
            'tenant' => $license['tenant'],
            'license' => [
                'valid' => $license['valid'],
                'code' => $license['code'],
                'reason' => $license['reason'],
                'subscription' => $license['subscription'],
                'plan' => $license['plan'],
                'usage' => $license['usage'],
            ],
            'providersCatalog' => $providersCfg,
            'globalProvidersInfo' => $globalProvidersInfo,
            'teamUsers' => $teamUsers,
            'projectUsers' => $projectUsers,
            'projects' => $projects,
            'chatbots' => $chatbots,
            'intents' => $intents,
            'responses' => $responses,
            'knowledgeDocuments' => $documents,
            'knowledgeChunks' => $chunks,
            'conversations' => $conversations,
            'messages' => $messages,
            'integrations' => $integrations,
            'usageLogs' => $usageLogs,
            'overview' => $overview,
        ]);
    }

    public function overview(Request $request, array $context): never
    {
        $context = RoleMiddleware::requireClient($this->db, false)($request, $context);
        $allowedProjectIds = $context['allowedProjectIds'] ?? [];
        $projectId = $request->queryParam('projectId');
        $chatbotId = $request->queryParam('chatbotId');

        if ($projectId !== null && $projectId !== '' && $projectId !== 'all') {
            ProjectAccessMiddleware::assertProjectRole(
                $this->db,
                $context,
                $projectId,
                ['client_admin', 'client_operator', 'owner', 'admin', 'operator'],
                false
            );
            $scopeIds = [$projectId];
        } else {
            $scopeIds = $allowedProjectIds;
        }

        $projects = (new ProjectRepository($this->db))->listByIds($scopeIds);
        $chatbots = (new ChatbotRepository($this->db))->listByProjectIds($scopeIds);
        $conversations = (new ConversationRepository($this->db))->listByProjectIds($scopeIds);
        $usageLogs = (new UsageLogRepository($this->db))->listByProjectIds($scopeIds);

        if ($chatbotId !== null && $chatbotId !== '' && $chatbotId !== 'all') {
            $chatbots = array_values(array_filter($chatbots, static fn (array $b): bool => $b['id'] === $chatbotId));
            $conversations = array_values(array_filter($conversations, static fn (array $c): bool => $c['chatbotId'] === $chatbotId));
            $usageLogs = array_values(array_filter($usageLogs, static fn (array $l): bool => $l['chatbotId'] === $chatbotId));
        }

        Response::json([
            'overview' => $this->computeOverview($conversations, $usageLogs, $projects, $chatbots),
        ]);
    }

    private function computeOverview(array $conversations, array $usageLogs, array $projects, array $chatbots): array
    {
        $totalConversations = count($conversations);
        $logicResolved = 0;
        $aiResolved = 0;
        $humanQueue = 0;
        foreach ($conversations as $c) {
            $logicResolved += (int) ($c['resolvedByLogicCount'] ?? 0);
            $aiResolved += (int) ($c['resolvedByAiCount'] ?? 0);
            if (($c['status'] ?? '') === 'human_required' || !empty($c['needsAttention'])) {
                $humanQueue++;
            }
        }

        $totalBotResponses = max(1, $logicResolved + $aiResolved);
        $logicSharePct = (int) round(($logicResolved / $totalBotResponses) * 100);

        $totalTokens = 0;
        $byokTokens = 0;
        $includedTokens = 0;
        $totalEstimatedCost = 0.0;
        $latencySum = 0;
        $latencyCount = 0;
        foreach ($usageLogs as $l) {
            $tok = (int) ($l['totalTokens'] ?? 0);
            $totalTokens += $tok;
            if (($l['billingMode'] ?? '') === 'byok') {
                $byokTokens += $tok;
            } elseif (($l['billingMode'] ?? '') === 'included') {
                $includedTokens += $tok;
            }
            $totalEstimatedCost += (float) ($l['estimatedCostUsd'] ?? 0.0);
            if (($l['latencyMs'] ?? 0) > 0) {
                $latencySum += (int) $l['latencyMs'];
                $latencyCount++;
            }
        }

        return [
            'projectsCount' => count($projects),
            'activeChatbotsCount' => count(array_filter($chatbots, static fn (array $b): bool => ($b['status'] ?? ($b['isActive'] ? 'active' : 'inactive')) === 'active')),
            'totalConversations' => $totalConversations,
            'logicResolvedCount' => $logicResolved,
            'aiResolvedCount' => $aiResolved,
            'logicSharePct' => $logicSharePct,
            'humanQueueCount' => $humanQueue,
            'totalTokens' => $totalTokens,
            'byokTokens' => $byokTokens,
            'includedTokens' => $includedTokens,
            'estimatedCostUsd' => round($totalEstimatedCost, 5),
            'avgLatencyMs' => $latencyCount > 0 ? (int) round($latencySum / $latencyCount) : 0,
        ];
    }
}
