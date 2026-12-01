<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Middleware\RoleMiddleware;
use App\Repositories\UserRepository;
use App\Services\CryptoService;
use App\Validators\InputValidator;

final class TeamController
{
    public function __construct(private readonly Database $db)
    {
    }

    public function create(Request $request, array $context): never
    {
        $context = RoleMiddleware::requireClient($this->db, true, true)($request, $context);
        $user = $context['user'];
        $tenantId = (string) $user['tenantId'];

        $name = InputValidator::cleanString($request->input('name', ''), 120);
        $email = InputValidator::cleanString($request->input('email', ''), 180);
        $password = (string) $request->input('password', '');
        $role = InputValidator::cleanString($request->input('role', 'client_operator'), 32);

        if (mb_strlen($name, 'UTF-8') < 2) {
            Response::json(['error' => 'El nombre del miembro es obligatorio.'], 422);
        }
        if (!InputValidator::isValidEmail($email)) {
            Response::json(['error' => 'Ingresa un correo electrónico válido.'], 422);
        }
        if (mb_strlen($password, 'UTF-8') < 8) {
            Response::json(['error' => 'La contraseña debe tener al menos 8 caracteres.'], 422);
        }
        if (!in_array($role, ['client_operator', 'client_admin'], true)) {
            $role = 'client_operator';
        }

        $usersRepo = new UserRepository($this->db);
        if ($usersRepo->emailExists($email)) {
            Response::json(['error' => 'Ya existe un usuario con ese correo electrónico.'], 409);
        }

        $created = $usersRepo->create([
            'id' => CryptoService::randomId('usr', 4),
            'tenantId' => $tenantId,
            'name' => $name,
            'email' => $email,
            'passwordHash' => password_hash($password, PASSWORD_BCRYPT),
            'role' => $role,
            'status' => 'active',
            'permissions' => $role === 'client_admin'
                ? ['manage_projects', 'manage_chatbots', 'manage_integrations', 'manage_team']
                : ['reply_conversations'],
            'createdAt' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);
        unset($created['passwordHash']);

        Response::json(['member' => $created], 201);
    }

    public function updateStatus(Request $request, array $context): never
    {
        $context = RoleMiddleware::requireClient($this->db, true, true)($request, $context);
        $user = $context['user'];
        $tenantId = (string) $user['tenantId'];
        $memberId = (string) ($context['params']['id'] ?? '');

        if ($memberId === $user['id']) {
            Response::json(['error' => 'No puedes suspender tu propia cuenta activa.'], 422);
        }

        $status = InputValidator::cleanString($request->input('status', ''), 24);
        if (!in_array($status, ['active', 'suspended'], true)) {
            Response::json(['error' => 'Estado de usuario inválido.'], 422);
        }

        $updated = (new UserRepository($this->db))->updateStatusForTenantUser($memberId, $tenantId, $status);
        if ($updated === null) {
            Response::json(['error' => 'Miembro del equipo no encontrado en tu organización.'], 404);
        }

        Response::json(['member' => $updated]);
    }
}
