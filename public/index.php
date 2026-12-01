<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/Core/Autoloader.php';

use App\Core\Autoloader;
use App\Core\Config;
use App\Core\Database;
use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;

Autoloader::register();
Config::loadEnv();

$request = Request::capture();

// Servir el dashboard HTML5 en rutas no-API (compatible con Vercel PHP runtime)
if (!str_starts_with($request->path, '/api/')) {
    $htmlPath = __DIR__ . '/index.html';
    if (is_file($htmlPath)) {
        header('Content-Type: text/html; charset=utf-8');
        readfile($htmlPath);
        exit;
    }
    Response::json(['error' => 'Dashboard no encontrado.'], 404);
}

try {
    $db = Database::getInstance();
    $router = new Router();
    $registerRoutes = require dirname(__DIR__) . '/routes/api.php';
    $registerRoutes($router, $db);
    $router->dispatch($request);
} catch (\Throwable $e) {
    Logger::error('Unhandled API exception', [
        'path' => $request->path,
        'error' => $e->getMessage(),
    ]);
    Response::json([
        'error' => 'Error interno del servidor PHP.',
    ], 500);
}
