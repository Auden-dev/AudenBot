<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\UserRepository;

final class AuthMiddleware
{
    public static function requireAuth(Database $db): callable
    {
        $users = new UserRepository($db);

        return static function (Request $request, array $context) use ($users): array {
            $token = $request->bearerToken();
            if ($token === null || $token === '') {
                Response::json(['error' => 'Autenticación requerida. Inicia sesión para continuar.'], 401);
            }

            $tokenHash = hash('sha256', $token);
            $user = $users->findUserBySessionTokenHash($tokenHash);
            if ($user === null) {
                Response::json(['error' => 'Sesión inválida o expirada. Vuelve a iniciar sesión.'], 401);
            }

            if (($user['status'] ?? 'active') !== 'active') {
                Response::json(['error' => 'Tu cuenta de usuario se encuentra suspendida.'], 403);
            }

            $context['user'] = $user;
            $context['tokenHash'] = $tokenHash;
            $context['allowedProjectIds'] = $users->getAuthorizedProjectIds(
                (string) $user['id'],
                (string) ($user['role'] ?? ''),
                $user['tenantId'] ?? null
            );
            return $context;
        };
    }
}
