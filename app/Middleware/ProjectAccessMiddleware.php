<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Core\Database;
use App\Core\Response;
use App\Repositories\UserRepository;
use App\Services\LicenseService;

final class ProjectAccessMiddleware
{
    /**
     * Verifica que el usuario autenticado pertenezca al tenant propietario del proyecto,
     * cumpla el rol requerido y posea una licencia activa.
     *
     * @param string[] $allowedRoles
     */
    public static function assertProjectRole(
        Database $db,
        array $context,
        string $projectId,
        array $allowedRoles = ['client_admin', 'client_operator', 'owner', 'admin', 'operator'],
        bool $requireValidLicense = true
    ): string {
        $user = $context['user'] ?? null;
        if (!is_array($user) || empty($user['id'])) {
            Response::json(['error' => 'Usuario no autenticado.'], 401);
        }

        if (($user['role'] ?? '') === 'superadmin') {
            Response::json(['error' => 'El Superadmin no tiene acceso a datos operativos privados del cliente.'], 403);
        }

        if ($projectId === '') {
            Response::json(['error' => 'El identificador de proyecto es obligatorio.'], 400);
        }

        $tenantId = (string) ($user['tenantId'] ?? '');
        if ($tenantId === '') {
            Response::json(['error' => 'Usuario sin organización asignada.'], 403);
        }

        $users = new UserRepository($db);
        $role = $users->getProjectRole(
            (string) $user['id'],
            $projectId,
            (string) ($user['role'] ?? ''),
            $tenantId
        );
        if ($role === null || !in_array($role, $allowedRoles, true)) {
            Response::json(['error' => 'No tienes permisos suficientes sobre este proyecto.'], 403);
        }

        if ($requireValidLicense) {
            $license = $context['license'] ?? (new LicenseService($db))->validateTenantLicense($tenantId);
            if (empty($license['valid'])) {
                Response::json([
                    'error' => $license['reason'] ?: 'Licencia inactiva o vencida.',
                    'licenseCode' => $license['code'] ?? 'LICENSE_INVALID',
                ], 403);
            }
        }

        return $role;
    }
}
