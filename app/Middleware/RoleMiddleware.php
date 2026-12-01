<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Services\LicenseService;

final class RoleMiddleware
{
    public static function requireSuperadmin(): callable
    {
        return static function (Request $request, array $context): array {
            $user = $context['user'] ?? null;
            if (!is_array($user) || ($user['role'] ?? '') !== 'superadmin') {
                Response::json([
                    'error' => 'Acceso restringido al administrador general de la plataforma.',
                ], 403);
            }
            if (($user['status'] ?? 'active') !== 'active') {
                Response::json(['error' => 'Tu usuario está suspendido.'], 403);
            }
            return $context;
        };
    }

    public static function requireClient(Database $db, bool $requireActiveLicense = true, bool $requireClientAdmin = false): callable
    {
        return static function (Request $request, array $context) use ($db, $requireActiveLicense, $requireClientAdmin): array {
            $user = $context['user'] ?? null;
            if (!is_array($user) || empty($user['id'])) {
                Response::json(['error' => 'Autenticación requerida.'], 401);
            }

            $role = (string) ($user['role'] ?? '');
            if ($role === 'superadmin') {
                Response::json([
                    'error' => 'Por privacidad multi-tenant, el Superadmin no tiene acceso al espacio privado ni conversaciones de clientes.',
                ], 403);
            }

            if (($user['status'] ?? 'active') !== 'active') {
                Response::json(['error' => 'Tu cuenta de usuario ha sido suspendida.'], 403);
            }

            $tenantId = (string) ($user['tenantId'] ?? '');
            if ($tenantId === '') {
                Response::json(['error' => 'Usuario sin organización asignada.'], 403);
            }

            if ($requireClientAdmin && !in_array($role, ['client_admin', 'owner'], true)) {
                Response::json(['error' => 'Esta acción requiere permisos de administrador del cliente.'], 403);
            }

            $license = (new LicenseService($db))->validateTenantLicense($tenantId);
            $context['license'] = $license;

            if ($requireActiveLicense && empty($license['valid'])) {
                Response::json([
                    'error' => $license['reason'] ?: 'Licencia inactiva o vencida.',
                    'licenseCode' => $license['code'] ?? 'LICENSE_INVALID',
                ], 403);
            }

            return $context;
        };
    }
}
