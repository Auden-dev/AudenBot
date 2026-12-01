<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\UserRepository;
use App\Services\LicenseService;
use App\Validators\InputValidator;

final class AuthController
{
    public function __construct(private readonly Database $db)
    {
    }

    public function login(Request $request, array $context): never
    {
        $users = new UserRepository($this->db);
        $email = InputValidator::cleanString($request->input('email', ''), 180);
        $password = (string) $request->input('password', '');

        if ($email === '' || $password === '') {
            Response::json(['error' => 'Ingresa tu correo y contraseña de acceso.'], 422);
        }

        $user = $users->findByEmail($email);
        if ($user === null || $user['passwordHash'] === '' || !password_verify($password, $user['passwordHash'])) {
            Response::json(['error' => 'Correo o contraseña incorrectos.'], 401);
        }

        if (($user['status'] ?? 'active') !== 'active') {
            Response::json(['error' => 'Tu cuenta de usuario ha sido suspendida.'], 403);
        }

        $licenseSummary = null;
        if (($user['role'] ?? '') !== 'superadmin' && !empty($user['tenantId'])) {
            $lic = (new LicenseService($this->db))->validateTenantLicense((string) $user['tenantId'], true);
            $licenseSummary = [
                'valid' => $lic['valid'],
                'code' => $lic['code'],
                'reason' => $lic['reason'],
                'status' => $lic['subscription']['status'] ?? 'none',
            ];
        }

        $token = bin2hex(random_bytes(32));
        $ttl = (int) (Config::get('app.session_ttl_seconds', 43200));
        $users->createSession(hash('sha256', $token), $user['id'], $ttl);

        Response::json([
            'token' => $token,
            'expiresIn' => $ttl,
            'user' => [
                'id' => $user['id'],
                'tenantId' => $user['tenantId'],
                'name' => $user['name'],
                'email' => $user['email'],
                'role' => $user['role'],
                'status' => $user['status'],
            ],
            'license' => $licenseSummary,
        ]);
    }

    public function logout(Request $request, array $context): never
    {
        $tokenHash = (string) ($context['tokenHash'] ?? '');
        if ($tokenHash !== '') {
            (new UserRepository($this->db))->deleteSession($tokenHash);
        }
        Response::json(['ok' => true]);
    }

    public function me(Request $request, array $context): never
    {
        $user = $context['user'] ?? null;
        $licenseSummary = null;
        if (is_array($user) && ($user['role'] ?? '') !== 'superadmin' && !empty($user['tenantId'])) {
            $lic = (new LicenseService($this->db))->validateTenantLicense((string) $user['tenantId']);
            $licenseSummary = [
                'valid' => $lic['valid'],
                'code' => $lic['code'],
                'reason' => $lic['reason'],
                'status' => $lic['subscription']['status'] ?? 'none',
            ];
        }

        Response::json([
            'user' => $user,
            'allowedProjectIds' => $context['allowedProjectIds'] ?? [],
            'license' => $licenseSummary,
        ]);
    }
}
