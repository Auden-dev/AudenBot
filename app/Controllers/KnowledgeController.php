<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Middleware\ProjectAccessMiddleware;
use App\Middleware\RoleMiddleware;
use App\Providers\AIProviderFactory;
use App\Repositories\ChatbotRepository;
use App\Repositories\IntegrationRepository;
use App\Repositories\IntentRepository;
use App\Repositories\KnowledgeRepository;
use App\Services\CacheService;
use App\Services\CryptoService;
use App\Services\LicenseService;
use App\Services\LogicEngineService;
use App\Services\RagService;
use App\Validators\InputValidator;

final class KnowledgeController
{
    public function __construct(private readonly Database $db)
    {
    }

    public function createIntent(Request $request, array $context): never
    {
        $context = RoleMiddleware::requireClient($this->db, true, true)($request, $context);
        $tenantId = (string) $context['user']['tenantId'];
        $projectId = InputValidator::cleanString($request->input('projectId', ''), 64);
        $chatbotId = InputValidator::cleanString($request->input('chatbotId', ''), 64);
        ProjectAccessMiddleware::assertProjectRole($this->db, $context, $projectId, ['client_admin', 'owner', 'admin']);

        $bot = (new ChatbotRepository($this->db))->findByIdAndProject($chatbotId, $projectId);
        if ($bot === null) {
            Response::json(['error' => 'El chatbot no pertenece al proyecto seleccionado.'], 404);
        }

        $name = InputValidator::cleanString($request->input('name', ''), 120);
        $code = InputValidator::slugify(
            InputValidator::cleanString($request->input('code', '') ?: $name, 80),
            'intencion'
        );
        $code = str_replace('-', '_', $code);

        $keywords = InputValidator::parseStringList($request->input('keywords', []));
        $synonyms = InputValidator::parseStringList($request->input('synonyms', []));
        $templateText = InputValidator::cleanString($request->input('templateText', ''), 4000);

        if ($name === '' || $keywords === [] || $templateText === '') {
            Response::json(['error' => 'Nombre, palabras clave y plantilla de respuesta son obligatorios.'], 422);
        }

        $structuredData = $request->input('structuredData', []);
        if (is_string($structuredData) && trim($structuredData) !== '') {
            $decoded = json_decode($structuredData, true);
            $structuredData = is_array($decoded) ? $decoded : [];
        } elseif (!is_array($structuredData)) {
            $structuredData = [];
        }

        $rawConditions = is_array($request->input('conditions')) ? $request->input('conditions') : [];
        $matchMode = ($rawConditions['matchMode'] ?? 'any') === 'all' ? 'all' : 'any';
        $conditions = [
            'matchMode' => $matchMode,
            'businessHoursOnly' => (bool) ($rawConditions['businessHoursOnly'] ?? false),
            'offHoursOnly' => (bool) ($rawConditions['offHoursOnly'] ?? false),
        ];

        $actionType = InputValidator::cleanString($request->input('actionType', 'reply'), 32);
        if (!InputValidator::isValidIntentAction($actionType)) {
            $actionType = 'reply';
        }
        $actionPayload = is_array($request->input('actionPayload')) ? $request->input('actionPayload') : [];

        $suggestions = InputValidator::parseStringList($request->input('followUpSuggestions', []));
        $minConf = max(0.2, min(0.95, (float) $request->input('minConfidence', 0.45)));
        $priority = max(1, min(20, (int) $request->input('priority', 8)));

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $intentId = CryptoService::randomId('int', 4);
        $respId = CryptoService::randomId('resp', 4);

        $created = (new IntentRepository($this->db))->createWithResponse([
            'id' => $intentId,
            'tenantId' => $tenantId,
            'projectId' => $projectId,
            'chatbotId' => $chatbotId,
            'code' => $code,
            'name' => $name,
            'description' => InputValidator::cleanString($request->input('description', ''), 400),
            'keywords' => $keywords,
            'synonyms' => $synonyms,
            'conditions' => $conditions,
            'actionType' => $actionType,
            'actionPayload' => $actionPayload,
            'minConfidence' => $minConf,
            'priority' => $priority,
            'isActive' => true,
            'createdAt' => $now,
        ], [
            'id' => $respId,
            'tenantId' => $tenantId,
            'projectId' => $projectId,
            'chatbotId' => $chatbotId,
            'intentId' => $intentId,
            'title' => InputValidator::cleanString($request->input('responseTitle', $name), 120),
            'templateText' => $templateText,
            'structuredData' => $structuredData,
            'followUpSuggestions' => $suggestions,
            'updatedAt' => $now,
        ]);

        (new CacheService(new \App\Repositories\CacheRepository($this->db)))->invalidateChatbot($projectId, $chatbotId);

        Response::json($created, 201);
    }

    public function deleteIntent(Request $request, array $context): never
    {
        $intentId = (string) ($context['params']['id'] ?? '');
        $repo = new IntentRepository($this->db);
        $intent = $repo->findById($intentId);
        if ($intent === null) {
            Response::json(['error' => 'Intención no encontrada.'], 404);
        }

        ProjectAccessMiddleware::assertProjectRole($this->db, $context, $intent['projectId'], ['client_admin', 'owner', 'admin']);
        $repo->delete($intentId);
        (new CacheService(new \App\Repositories\CacheRepository($this->db)))
            ->invalidateChatbot($intent['projectId'], $intent['chatbotId']);

        Response::json(['ok' => true, 'deletedId' => $intentId]);
    }

    public function simulateLogic(Request $request, array $context): never
    {
        $projectId = InputValidator::cleanString($request->input('projectId', ''), 64);
        $chatbotId = InputValidator::cleanString($request->input('chatbotId', ''), 64);
        $query = InputValidator::cleanString($request->input('query', ''), 500);

        ProjectAccessMiddleware::assertProjectRole($this->db, $context, $projectId);
        $bot = (new ChatbotRepository($this->db))->findByIdAndProject($chatbotId, $projectId);
        if ($bot === null) {
            Response::json(['error' => 'Chatbot no encontrado en este proyecto.'], 404);
        }

        $withinHours = LicenseService::isWithinBusinessHours($bot['businessHours'] ?? []);
        $scoped = (new IntentRepository($this->db))->listScoped($projectId, $chatbotId);
        $result = LogicEngineService::matchIntent(
            $query,
            $scoped['intents'],
            $scoped['responses'],
            (float) $bot['logicThreshold'],
            $withinHours
        );

        Response::json([
            'matched' => $result['matched'],
            'confidence' => $result['confidence'],
            'matchedTerms' => $result['matchedTerms'],
            'intentCode' => $result['intent']['code'] ?? null,
            'intentName' => $result['intent']['name'] ?? null,
            'actionType' => $result['intent']['actionType'] ?? null,
            'renderedText' => $result['renderedText'],
            'suggestions' => $result['suggestions'],
            'withinBusinessHours' => $withinHours,
            'tokensUsed' => 0,
        ]);
    }

    public function createDocument(Request $request, array $context): never
    {
        $context = RoleMiddleware::requireClient($this->db, true, true)($request, $context);
        $tenantId = (string) $context['user']['tenantId'];
        $subscription = $context['license']['subscription'] ?? [];

        $projectId = InputValidator::cleanString($request->input('projectId', ''), 64);
        $chatbotId = InputValidator::cleanString($request->input('chatbotId', ''), 64);
        ProjectAccessMiddleware::assertProjectRole($this->db, $context, $projectId, ['client_admin', 'owner', 'admin']);

        $licSvc = new LicenseService($this->db);
        $docQuota = $licSvc->checkQuota($tenantId, $subscription, 'documents');
        if (!$docQuota['allowed']) {
            Response::json(['error' => $docQuota['message']], 403);
        }

        $bot = (new ChatbotRepository($this->db))->findByIdAndProject($chatbotId, $projectId);
        if ($bot === null) {
            Response::json(['error' => 'El chatbot no pertenece al proyecto seleccionado.'], 404);
        }

        $title = InputValidator::cleanString($request->input('title', ''), 180);
        $category = InputValidator::cleanString($request->input('category', 'service'), 40);
        if (!InputValidator::isValidCategory($category)) {
            $category = 'service';
        }
        $content = InputValidator::cleanString($request->input('content', ''), 20000);
        if (mb_strlen($title, 'UTF-8') < 2 || mb_strlen($content, 'UTF-8') < 20) {
            Response::json(['error' => 'Título (mín. 2 caracteres) y contenido (mín. 20 caracteres) son obligatorios.'], 422);
        }

        $pieces = RagService::chunkDocumentText($content, 420, 80);
        $docId = CryptoService::randomId('doc', 4);
        $now = gmdate('Y-m-d\TH:i:s\Z');

        $generateEmbeddings = (bool) $request->input('generateEmbeddings', true);
        $intg = (new IntegrationRepository($this->db, new CryptoService()))->findSanitizedByProject($projectId);
        $aiExec = $licSvc->resolveAiExecution($bot, $intg, $subscription, $context['license']['usage'] ?? []);
        $provider = ($generateEmbeddings && !empty($aiExec['allowed']))
            ? AIProviderFactory::make((string) $bot['aiProvider'])
            : null;
        $resolvedKey = $aiExec['apiKey'] ?? null;

        $chunks = [];
        $hasAllEmbeddings = $provider !== null;
        foreach ($pieces as $idx => $piece) {
            $vec = $provider !== null ? $provider->embed($piece, $resolvedKey) : null;
            if ($vec === null) {
                $hasAllEmbeddings = false;
            }
            $chunks[] = [
                'id' => 'chk_' . $docId . '_' . $idx,
                'tenantId' => $tenantId,
                'documentId' => $docId,
                'projectId' => $projectId,
                'chatbotId' => $chatbotId,
                'chunkIndex' => $idx,
                'content' => $piece,
                'tokenEstimate' => RagService::estimateTokens($piece),
                'embedding' => $vec,
            ];
        }

        $doc = [
            'id' => $docId,
            'tenantId' => $tenantId,
            'projectId' => $projectId,
            'chatbotId' => $chatbotId,
            'title' => $title,
            'category' => $category,
            'content' => $content,
            'chunkCount' => count($chunks),
            'hasEmbeddings' => $hasAllEmbeddings,
            'embeddingModel' => $hasAllEmbeddings ? 'gemini-embedding-2 (768d)' : 'búsqueda léxica activa',
            'createdAt' => $now,
            'updatedAt' => $now,
        ];

        (new KnowledgeRepository($this->db))->createDocumentWithChunks($doc, $chunks);

        $safeChunks = array_map(static fn (array $c): array => [
            'id' => $c['id'],
            'documentId' => $c['documentId'],
            'projectId' => $c['projectId'],
            'chatbotId' => $c['chatbotId'],
            'chunkIndex' => $c['chunkIndex'],
            'content' => $c['content'],
            'tokenEstimate' => $c['tokenEstimate'],
            'hasEmbedding' => is_array($c['embedding']) && $c['embedding'] !== [],
        ], $chunks);

        Response::json(['document' => $doc, 'chunks' => $safeChunks], 201);
    }

    public function deleteDocument(Request $request, array $context): never
    {
        $docId = (string) ($context['params']['id'] ?? '');
        $repo = new KnowledgeRepository($this->db);
        $doc = $repo->findDocumentById($docId);
        if ($doc === null) {
            Response::json(['error' => 'Documento no encontrado.'], 404);
        }

        ProjectAccessMiddleware::assertProjectRole($this->db, $context, $doc['projectId'], ['client_admin', 'owner', 'admin']);
        $repo->deleteDocument($docId);
        Response::json(['ok' => true, 'deletedId' => $docId]);
    }

    public function searchRag(Request $request, array $context): never
    {
        $context = RoleMiddleware::requireClient($this->db, true)($request, $context);
        $subscription = $context['license']['subscription'] ?? [];

        $projectId = InputValidator::cleanString($request->input('projectId', ''), 64);
        $chatbotId = InputValidator::cleanString($request->input('chatbotId', ''), 64);
        $query = InputValidator::cleanString($request->input('query', ''), 500);

        ProjectAccessMiddleware::assertProjectRole($this->db, $context, $projectId);
        $bot = (new ChatbotRepository($this->db))->findByIdAndProject($chatbotId, $projectId);
        if ($bot === null) {
            Response::json(['error' => 'Chatbot no encontrado en este proyecto.'], 404);
        }
        if ($query === '') {
            Response::json(['results' => []]);
        }

        $knowledgeRepo = new KnowledgeRepository($this->db);
        $hasEmbeddings = $knowledgeRepo->hasScopedEmbeddings($projectId, $chatbotId);
        $intg = (new IntegrationRepository($this->db, new CryptoService()))->findSanitizedByProject($projectId);
        $aiExec = (new LicenseService($this->db))->resolveAiExecution($bot, $intg, $subscription, $context['license']['usage'] ?? []);
        $provider = !empty($aiExec['allowed']) ? AIProviderFactory::make((string) $bot['aiProvider']) : null;
        $apiKey = $aiExec['apiKey'] ?? null;
        $queryVec = ($hasEmbeddings && $provider !== null) ? $provider->embed($query, $apiKey) : null;

        if ($queryVec !== null && $this->db->isPostgres()) {
            $hits = $knowledgeRepo->vectorSearchPgvector($projectId, $chatbotId, $queryVec, (int) $bot['ragTopK']);
        } else {
            $chunks = $knowledgeRepo->listScopedChunksWithEmbeddings($projectId, $chatbotId);
            $hits = RagService::retrieveRelevantChunks($query, $chunks, $projectId, $chatbotId, (int) $bot['ragTopK'], $queryVec);
        }

        $formatted = array_map(static fn (array $h): array => [
            'chunkId' => $h['chunk']['id'],
            'documentId' => $h['chunk']['documentId'],
            'score' => $h['score'],
            'method' => $h['method'],
            'content' => $h['chunk']['content'],
            'tokenEstimate' => $h['chunk']['tokenEstimate'],
        ], $hits);

        Response::json(['results' => $formatted]);
    }
}
