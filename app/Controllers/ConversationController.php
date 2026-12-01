<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Middleware\ProjectAccessMiddleware;
use App\Repositories\CacheRepository;
use App\Repositories\ConversationRepository;
use App\Repositories\IntegrationRepository;
use App\Repositories\IntentRepository;
use App\Repositories\KnowledgeRepository;
use App\Repositories\UsageLogRepository;
use App\Services\CacheService;
use App\Services\ChatService;
use App\Services\CryptoService;
use App\Validators\InputValidator;

final class ConversationController
{
    public function __construct(private readonly Database $db)
    {
    }

    public function humanReply(Request $request, array $context): never
    {
        $convId = (string) ($context['params']['id'] ?? '');
        $convRepo = new ConversationRepository($this->db);
        $conv = $convRepo->findById($convId);
        if ($conv === null) {
            Response::json(['error' => 'Conversación no encontrada.'], 404);
        }

        ProjectAccessMiddleware::assertProjectRole(
            $this->db,
            $context,
            $conv['projectId'],
            ['client_admin', 'client_operator', 'owner', 'admin', 'operator']
        );

        $text = InputValidator::cleanString($request->input('message', ''), 3000);
        if ($text === '') {
            Response::json(['error' => 'El mensaje del operador no puede estar vacío.'], 422);
        }

        $chatService = new ChatService(
            $this->db,
            $convRepo,
            new IntentRepository($this->db),
            new KnowledgeRepository($this->db),
            new IntegrationRepository($this->db, new CryptoService()),
            new UsageLogRepository($this->db),
            new CacheService(new CacheRepository($this->db))
        );

        $result = $chatService->addHumanReply($conv['projectId'], $conv['id'], $text);
        if ($result === null) {
            Response::json(['error' => 'No se pudo guardar la respuesta.'], 500);
        }

        Response::json($result, 201);
    }

    public function updateStatus(Request $request, array $context): never
    {
        $convId = (string) ($context['params']['id'] ?? '');
        $convRepo = new ConversationRepository($this->db);
        $conv = $convRepo->findById($convId);
        if ($conv === null) {
            Response::json(['error' => 'Conversación no encontrada.'], 404);
        }

        ProjectAccessMiddleware::assertProjectRole(
            $this->db,
            $context,
            $conv['projectId'],
            ['client_admin', 'client_operator', 'owner', 'admin', 'operator']
        );

        $status = InputValidator::cleanString($request->input('status', ''), 32);
        if (!InputValidator::isValidConversationStatus($status)) {
            Response::json(['error' => 'Estado de conversación inválido.'], 422);
        }

        $conv['status'] = $status;
        $conv['needsAttention'] = $status === 'human_required';
        $convRepo->updateConversation($conv);

        Response::json(['conversation' => $conv]);
    }
}
