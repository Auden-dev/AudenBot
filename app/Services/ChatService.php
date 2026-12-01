<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Providers\AIProviderFactory;
use App\Repositories\ConversationRepository;
use App\Repositories\IntegrationRepository;
use App\Repositories\IntentRepository;
use App\Repositories\KnowledgeRepository;
use App\Repositories\UsageLogRepository;

final class ChatService
{
    public function __construct(
        private readonly Database $db,
        private readonly ConversationRepository $conversations,
        private readonly IntentRepository $intents,
        private readonly KnowledgeRepository $knowledge,
        private readonly IntegrationRepository $integrations,
        private readonly UsageLogRepository $usageLogs,
        private readonly CacheService $cache,
    ) {
    }

    /**
     * Procesa un mensaje de usuario mediante el motor híbrido multi-tenant:
     * 1) Validación de estado del chatbot + licencia + cuota de mensajes
     * 2) Caché FAQ -> 3) Reglas deterministas y flujos (siempre antes que IA)
     * 4) RAG aislado -> 5) Resolución IA (BYOK vs Incluida en plan) o derivación humana con horario
     *
     * @param callable(string):void|null $onStreamChunk
     */
    public function processMessage(
        array $chatbot,
        ?string $conversationId,
        string $visitorId,
        string $visitorOrigin,
        string $message,
        ?callable $onStreamChunk = null
    ): array {
        $startMs = (int) round(microtime(true) * 1000);
        $cleanMsg = trim($message);
        $tenantId = $chatbot['tenantId'] ?? null;

        // 0. Validar estado operativo del chatbot
        $botStatus = (string) ($chatbot['status'] ?? (!empty($chatbot['isActive']) ? 'active' : 'inactive'));
        if ($botStatus === 'inactive') {
            throw new \RuntimeException('Este asistente se encuentra desactivado temporalmente.');
        }

        // 0b. Validar licencia y cuota de mensajes si pertenece a un tenant
        $licenseResult = null;
        $subscription = null;
        $usage = [];
        if (is_string($tenantId) && $tenantId !== '') {
            $licSvc = new LicenseService($this->db);
            $licenseResult = $licSvc->validateTenantLicense($tenantId);
            if (empty($licenseResult['valid'])) {
                throw new \RuntimeException($licenseResult['reason'] ?: 'Servicio suspendido o licencia vencida.');
            }
            $subscription = $licenseResult['subscription'];
            $usage = $licenseResult['usage'];
            if ($subscription !== null) {
                $msgQuota = $licSvc->checkQuota($tenantId, $subscription, 'messages');
                if (!$msgQuota['allowed']) {
                    throw new \RuntimeException($msgQuota['message']);
                }
            }
        }

        $conversation = $this->getOrCreateConversation($chatbot, $conversationId, $visitorId, $visitorOrigin);
        $nowIso = gmdate('Y-m-d\TH:i:s\Z');

        $userMsg = $this->conversations->insertMessage([
            'id' => CryptoService::randomId('msg'),
            'tenantId' => $tenantId,
            'conversationId' => $conversation['id'],
            'projectId' => $chatbot['projectId'],
            'chatbotId' => $chatbot['id'],
            'sender' => 'user',
            'content' => $cleanMsg,
            'intentCode' => null,
            'confidence' => null,
            'ragChunkIds' => [],
            'tokensUsed' => 0,
            'latencyMs' => 0,
            'createdAt' => $nowIso,
        ]);

        $conversation['messageCount'] += 1;
        $conversation['lastMessageAt'] = $nowIso;

        // Modo mantenimiento: responde con el mensaje de mantenimiento sin consumir IA
        if ($botStatus === 'maintenance') {
            $maintText = trim((string) ($chatbot['maintenanceMessage'] ?? ''))
                ?: 'El asistente se encuentra en mantenimiento temporal. Intenta nuevamente en unos minutos.';
            $maintText = $this->appendHandoffInfo($maintText, $chatbot);
            return $this->finalizeBotReply(
                $chatbot,
                $conversation,
                $userMsg,
                'bot_logic',
                $maintText,
                null,
                null,
                [],
                'logic',
                'none',
                'internal',
                'mantenimiento',
                0,
                0,
                0,
                0.0,
                0.0,
                [],
                [],
                $startMs,
                false,
                $onStreamChunk
            );
        }

        $withinHours = LicenseService::isWithinBusinessHours($chatbot['businessHours'] ?? []);
        $integration = $this->integrations->findSanitizedByProject($chatbot['projectId']);
        $cacheEnabled = $integration === null || (bool) ($integration['cacheFaqEnabled'] ?? true);
        $normQuery = LogicEngineService::normalizeText($cleanMsg);

        // 1. Verificar caché FAQ en base de datos (solo si no hay condiciones horarias conflictivas)
        if ($cacheEnabled && $normQuery !== '' && $withinHours) {
            $cached = $this->cache->getCachedFaq($chatbot['projectId'], $chatbot['id'], $normQuery);
            if ($cached !== null) {
                return $this->finalizeBotReply(
                    $chatbot,
                    $conversation,
                    $userMsg,
                    'bot_logic',
                    $cached['text'],
                    $cached['intentCode'],
                    1.0,
                    [],
                    'cache',
                    'none',
                    'internal',
                    'cache-faq',
                    0,
                    0,
                    0,
                    0.0,
                    0.0,
                    $cached['suggestions'],
                    [],
                    $startMs,
                    false,
                    $onStreamChunk
                );
            }
        }

        // 2. Motor Lógico determinista y reglas de negocio (SIEMPRE antes que la IA)
        $scoped = $this->intents->listScoped($chatbot['projectId'], $chatbot['id']);
        $logicMatch = LogicEngineService::matchIntent(
            $cleanMsg,
            $scoped['intents'],
            $scoped['responses'],
            (float) $chatbot['logicThreshold'],
            $withinHours
        );

        if ($logicMatch['matched'] && $logicMatch['renderedText'] !== '') {
            $intent = $logicMatch['intent'] ?? [];
            $intentCode = $intent['code'] ?? null;
            $actionType = (string) ($intent['actionType'] ?? 'reply');
            $replyText = $logicMatch['renderedText'];
            $needsHuman = false;

            if ($actionType === 'handoff') {
                $replyText = $this->appendHandoffInfo($replyText, $chatbot);
                $needsHuman = true;
            } elseif ($actionType === 'capture_contact') {
                $replyText .= "\n\nPor favor indícanos tu nombre y correo o teléfono para que un asesor te contacte.";
                $needsHuman = true;
            }

            $hasTimeCondition = !empty($intent['conditions']['businessHoursOnly']) || !empty($intent['conditions']['offHoursOnly']);
            if ($cacheEnabled && $normQuery !== '' && $withinHours && !$hasTimeCondition) {
                $this->cache->setCachedFaq(
                    $chatbot['projectId'],
                    $chatbot['id'],
                    $normQuery,
                    $replyText,
                    $intentCode,
                    $logicMatch['suggestions']
                );
            }

            return $this->finalizeBotReply(
                $chatbot,
                $conversation,
                $userMsg,
                'bot_logic',
                $replyText,
                $intentCode,
                $logicMatch['confidence'],
                [],
                'logic',
                'none',
                'internal',
                'motor-logico',
                0,
                0,
                0,
                0.0,
                0.0,
                $logicMatch['suggestions'],
                [],
                $startMs,
                $needsHuman,
                $onStreamChunk
            );
        }

        // 3. Resolver disponibilidad y credenciales de IA según licencia (BYOK vs Incluida en Plan)
        $aiResolution = ['allowed' => false, 'billingMode' => 'none', 'apiKey' => null, 'reason' => 'IA desactivada', 'maxTokensCap' => 800];
        if (is_string($tenantId) && $tenantId !== '') {
            $aiResolution = (new LicenseService($this->db))->resolveAiExecution($chatbot, $integration, $subscription, $usage);
        } elseif (!empty($chatbot['aiEnabled']) && ($chatbot['aiProvider'] ?? 'none') !== 'none') {
            $byokKey = $this->integrations->getDecryptedApiKey($chatbot['projectId']);
            $globalKey = (new \App\Repositories\GlobalProviderRepository($this->db, new CryptoService()))->getDecryptedKey((string) $chatbot['aiProvider']);
            $resolvedKey = $byokKey ?? $globalKey;
            if ($resolvedKey !== null) {
                $aiResolution = [
                    'allowed' => true,
                    'billingMode' => $byokKey !== null ? 'byok' : 'included',
                    'apiKey' => $resolvedKey,
                    'reason' => 'OK',
                    'maxTokensCap' => 2048,
                ];
            }
        }

        $provider = !empty($aiResolution['allowed']) ? AIProviderFactory::make((string) $chatbot['aiProvider']) : null;
        $resolvedApiKey = $aiResolution['apiKey'] ?? null;
        $billingMode = (string) ($aiResolution['billingMode'] ?? 'none');

        // 4. Recuperar fragmentos RAG estrictamente aislados
        $hasEmbeddings = $this->knowledge->hasScopedEmbeddings($chatbot['projectId'], $chatbot['id']);
        $queryEmbedding = ($hasEmbeddings && $provider !== null)
            ? $provider->embed($cleanMsg, $resolvedApiKey)
            : null;

        if ($queryEmbedding !== null && $this->db->isPostgres()) {
            $ragHits = $this->knowledge->vectorSearchPgvector(
                $chatbot['projectId'],
                $chatbot['id'],
                $queryEmbedding,
                (int) $chatbot['ragTopK']
            );
        } else {
            $scopedChunks = $this->knowledge->listScopedChunksWithEmbeddings($chatbot['projectId'], $chatbot['id']);
            $ragHits = RagService::retrieveRelevantChunks(
                $cleanMsg,
                $scopedChunks,
                $chatbot['projectId'],
                $chatbot['id'],
                (int) $chatbot['ragTopK'],
                $queryEmbedding
            );
        }

        $ragSources = array_map(static fn (array $h): array => [
            'chunkId' => $h['chunk']['id'],
            'score' => $h['score'],
            'snippet' => $h['chunk']['content'],
        ], $ragHits);

        // 5. Fallback sin IA o fuera de horario sin IA
        if ($provider === null) {
            if (!$withinHours && trim((string) ($chatbot['offHoursMessage'] ?? '')) !== '') {
                $fallbackText = trim((string) $chatbot['offHoursMessage']);
            } elseif ($ragHits !== []) {
                $fallbackText = "Según nuestra base de conocimiento:\n\n" . $ragHits[0]['chunk']['content'];
            } elseif (trim((string) ($chatbot['fallbackMessage'] ?? '')) !== '') {
                $fallbackText = trim((string) $chatbot['fallbackMessage']);
            } else {
                $fallbackText = 'No encontré una respuesta automática exacta para tu consulta en este momento. Hemos derivado tu mensaje para que un asesor te responda pronto.';
            }
            $fallbackText = $this->appendHandoffInfo($fallbackText, $chatbot);

            return $this->finalizeBotReply(
                $chatbot,
                $conversation,
                $userMsg,
                'bot_logic',
                $fallbackText,
                null,
                null,
                array_map(static fn (array $h): string => $h['chunk']['id'], $ragHits),
                'fallback',
                'none',
                'internal',
                'motor-logico',
                0,
                0,
                0,
                0.0,
                0.0,
                [],
                $ragSources,
                $startMs,
                $ragHits === [],
                $onStreamChunk
            );
        }

        // 6. Escalar al proveedor IA con historial corto + contexto RAG + parámetros de generación
        $allMsgs = $this->conversations->listMessagesForConversation($conversation['id'], $chatbot['projectId']);
        $history = ContextService::buildShortHistory($allMsgs, (int) $chatbot['maxHistoryMessages']);
        if ($history !== []) {
            array_pop($history);
        }

        $ragContextParts = [];
        foreach ($ragHits as $idx => $hit) {
            $num = $idx + 1;
            $ragContextParts[] = "[Fragmento {$num} · relevancia {$hit['score']}]\n" . $hit['chunk']['content'];
        }
        $ragContextText = implode("\n\n", $ragContextParts);

        $offHoursHint = !$withinHours
            ? 'Nota operativa: Actualmente estamos fuera del horario de atención humana.'
                . (trim((string) ($chatbot['offHoursMessage'] ?? '')) !== '' ? ' Menciona amablemente: ' . $chatbot['offHoursMessage'] : '')
            : '';

        $systemInstruction = implode("\n", array_filter([
            ($chatbot['systemPrompt'] !== '' ? $chatbot['systemPrompt'] : "Eres el asistente de {$chatbot['name']}."),
            "Personalidad: {$chatbot['personality']}.",
            "Resumen de contexto previo: {$conversation['summary']}",
            $offHoursHint,
            'Reglas estrictas: Basa tu respuesta únicamente en el contexto del negocio proporcionado. No inventes precios, planes, plazos ni condiciones. Si el contexto no contiene la información solicitada, dilo con honestidad y ofrece derivar a un asesor humano.',
        ]));

        $genOptions = [
            'temperature' => (float) ($chatbot['temperature'] ?? ($integration['temperature'] ?? 0.40)),
            'maxTokens' => min(
                (int) ($aiResolution['maxTokensCap'] ?? 2048),
                max(64, (int) ($chatbot['maxTokens'] ?? ($integration['maxTokens'] ?? 800)))
            ),
        ];

        try {
            $aiResult = $onStreamChunk !== null
                ? $provider->stream(
                    (string) $chatbot['aiModel'],
                    $systemInstruction,
                    $history,
                    $cleanMsg,
                    $ragContextText,
                    $onStreamChunk,
                    $resolvedApiKey,
                    $genOptions
                )
                : $provider->generate(
                    (string) $chatbot['aiModel'],
                    $systemInstruction,
                    $history,
                    $cleanMsg,
                    $ragContextText,
                    $resolvedApiKey,
                    $genOptions
                );

            return $this->finalizeBotReply(
                $chatbot,
                $conversation,
                $userMsg,
                'bot_ai',
                $aiResult['text'],
                null,
                null,
                array_map(static fn (array $h): string => $h['chunk']['id'], $ragHits),
                'ai',
                $billingMode,
                (string) $chatbot['aiProvider'],
                (string) $chatbot['aiModel'],
                (int) $aiResult['promptTokens'],
                (int) $aiResult['completionTokens'],
                (int) $aiResult['totalTokens'],
                (float) $aiResult['estimatedCostUsd'],
                $aiResult['reportedCostUsd'],
                [],
                $ragSources,
                $startMs,
                false,
                null
            );
        } catch (\Throwable $e) {
            $latencyMs = max(1, ((int) round(microtime(true) * 1000)) - $startMs);
            $errMsg = $e->getMessage() ?: 'Error al consultar el proveedor de IA.';

            $this->usageLogs->insert([
                'id' => CryptoService::randomId('log'),
                'tenantId' => $tenantId,
                'projectId' => $chatbot['projectId'],
                'chatbotId' => $chatbot['id'],
                'conversationId' => $conversation['id'],
                'engine' => 'ai',
                'billingMode' => $billingMode,
                'provider' => (string) $chatbot['aiProvider'],
                'model' => (string) $chatbot['aiModel'],
                'promptTokens' => 0,
                'completionTokens' => 0,
                'totalTokens' => 0,
                'estimatedCostUsd' => 0.0,
                'reportedCostUsd' => null,
                'latencyMs' => $latencyMs,
                'status' => 'error',
                'errorMessage' => $errMsg,
                'createdAt' => gmdate('Y-m-d\TH:i:s\Z'),
            ]);

            $conversation['status'] = 'human_required';
            $conversation['needsAttention'] = true;
            $this->conversations->updateConversation($conversation);

            throw $e;
        }
    }

    public function addHumanReply(string $projectId, string $conversationId, string $operatorMessage): ?array
    {
        $conv = $this->conversations->findById($conversationId);
        if (!$conv || $conv['projectId'] !== $projectId) {
            return null;
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $msg = $this->conversations->insertMessage([
            'id' => CryptoService::randomId('msg'),
            'tenantId' => $conv['tenantId'] ?? null,
            'conversationId' => $conv['id'],
            'projectId' => $conv['projectId'],
            'chatbotId' => $conv['chatbotId'],
            'sender' => 'human_operator',
            'content' => trim($operatorMessage),
            'intentCode' => null,
            'confidence' => null,
            'ragChunkIds' => [],
            'tokensUsed' => 0,
            'latencyMs' => 0,
            'createdAt' => $now,
        ]);

        $conv['messageCount'] += 1;
        $conv['status'] = 'human_active';
        $conv['needsAttention'] = false;
        $conv['lastMessageAt'] = $now;
        $this->conversations->updateConversation($conv);

        $this->usageLogs->insert([
            'id' => CryptoService::randomId('log'),
            'tenantId' => $conv['tenantId'] ?? null,
            'projectId' => $conv['projectId'],
            'chatbotId' => $conv['chatbotId'],
            'conversationId' => $conv['id'],
            'engine' => 'human',
            'billingMode' => 'none',
            'provider' => 'internal',
            'model' => 'operador-humano',
            'promptTokens' => 0,
            'completionTokens' => 0,
            'totalTokens' => 0,
            'estimatedCostUsd' => 0.0,
            'reportedCostUsd' => 0.0,
            'latencyMs' => 0,
            'status' => 'ok',
            'errorMessage' => null,
            'createdAt' => $now,
        ]);

        return ['conversation' => $conv, 'message' => $msg];
    }

    private function finalizeBotReply(
        array $chatbot,
        array $conversation,
        array $userMsg,
        string $sender,
        string $text,
        ?string $intentCode,
        ?float $confidence,
        array $ragChunkIds,
        string $engine,
        string $billingMode,
        string $providerName,
        string $modelName,
        int $promptTokens,
        int $completionTokens,
        int $totalTokens,
        float $estimatedCostUsd,
        ?float $reportedCostUsd,
        array $suggestions,
        array $ragSources,
        int $startMs,
        bool $needsAttention,
        ?callable $onStreamChunk
    ): array {
        $latencyMs = max(1, ((int) round(microtime(true) * 1000)) - $startMs);
        if ($onStreamChunk !== null) {
            $onStreamChunk($text);
        }

        $reply = $this->conversations->insertMessage([
            'id' => CryptoService::randomId('msg'),
            'tenantId' => $chatbot['tenantId'] ?? null,
            'conversationId' => $conversation['id'],
            'projectId' => $chatbot['projectId'],
            'chatbotId' => $chatbot['id'],
            'sender' => $sender,
            'content' => $text,
            'intentCode' => $intentCode,
            'confidence' => $confidence,
            'ragChunkIds' => $ragChunkIds,
            'tokensUsed' => $totalTokens,
            'latencyMs' => $latencyMs,
            'createdAt' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);

        $historyMsgs = $this->conversations->listMessagesForConversation($conversation['id'], $chatbot['projectId']);
        $conversation['messageCount'] += 1;
        if ($engine === 'ai') {
            $conversation['resolvedByAiCount'] += 1;
            $conversation['status'] = 'escalated_ai';
        } else {
            $conversation['resolvedByLogicCount'] += 1;
            $conversation['status'] = $needsAttention ? 'human_required' : 'resolved_logic';
        }
        $conversation['detectedIntent'] = $intentCode ?? $conversation['detectedIntent'];
        $conversation['needsAttention'] = $needsAttention;
        $conversation['lastMessageAt'] = $reply['createdAt'];
        $conversation['summary'] = ContextService::buildConversationSummary($historyMsgs);
        $this->conversations->updateConversation($conversation);

        $this->usageLogs->insert([
            'id' => CryptoService::randomId('log'),
            'tenantId' => $chatbot['tenantId'] ?? null,
            'projectId' => $chatbot['projectId'],
            'chatbotId' => $chatbot['id'],
            'conversationId' => $conversation['id'],
            'engine' => $engine === 'fallback' ? 'logic' : $engine,
            'billingMode' => $billingMode,
            'provider' => $providerName,
            'model' => $modelName,
            'promptTokens' => $promptTokens,
            'completionTokens' => $completionTokens,
            'totalTokens' => $totalTokens,
            'estimatedCostUsd' => $estimatedCostUsd,
            'reportedCostUsd' => $reportedCostUsd,
            'latencyMs' => $latencyMs,
            'status' => 'ok',
            'errorMessage' => null,
            'createdAt' => $reply['createdAt'],
        ]);

        return [
            'conversation' => $conversation,
            'userMessage' => $userMsg,
            'replyMessage' => $reply,
            'engine' => $engine,
            'billingMode' => $billingMode,
            'suggestions' => $suggestions,
            'ragSources' => $ragSources,
        ];
    }

    private function appendHandoffInfo(string $text, array $chatbot): string
    {
        $handoff = is_array($chatbot['handoffContact'] ?? null) ? $chatbot['handoffContact'] : [];
        $parts = [];
        if (!empty($handoff['whatsapp'])) {
            $parts[] = 'WhatsApp: ' . $handoff['whatsapp'];
        }
        if (!empty($handoff['phone'])) {
            $parts[] = 'Teléfono: ' . $handoff['phone'];
        }
        if (!empty($handoff['email'])) {
            $parts[] = 'Correo: ' . $handoff['email'];
        }
        if (!empty($handoff['url'])) {
            $parts[] = 'Enlace: ' . $handoff['url'];
        }
        if ($parts === []) {
            return $text;
        }
        return $text . "\n\nCanales de contacto directo:\n" . implode(' · ', $parts);
    }

    private function getOrCreateConversation(
        array $chatbot,
        ?string $conversationId,
        string $visitorId,
        string $visitorOrigin
    ): array {
        if ($conversationId !== null && trim($conversationId) !== '') {
            $existing = $this->conversations->findScoped(
                trim($conversationId),
                $chatbot['projectId'],
                $chatbot['id']
            );
            if ($existing !== null) {
                return $existing;
            }
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        return $this->conversations->createConversation([
            'id' => CryptoService::randomId('conv'),
            'tenantId' => $chatbot['tenantId'] ?? null,
            'projectId' => $chatbot['projectId'],
            'chatbotId' => $chatbot['id'],
            'visitorId' => $visitorId !== '' ? $visitorId : CryptoService::randomId('vis', 3),
            'visitorOrigin' => $visitorOrigin !== '' ? $visitorOrigin : 'direct',
            'status' => 'active',
            'detectedIntent' => null,
            'summary' => 'Nueva conversación iniciada desde widget.',
            'messageCount' => 0,
            'resolvedByLogicCount' => 0,
            'resolvedByAiCount' => 0,
            'needsAttention' => false,
            'startedAt' => $now,
            'lastMessageAt' => $now,
        ]);
    }
}
