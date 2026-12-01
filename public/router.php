<?php
declare(strict_types=1);

$uri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url($uri, PHP_URL_PATH) ?: '/';
$filePath = __DIR__ . $path;

// Servir widget.js con encabezados CORS abiertos para sitios externos
if ($path === '/widget.js' && is_file($filePath)) {
    header('Content-Type: application/javascript; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    header('Cache-Control: public, max-age=300');
    readfile($filePath);
    return true;
}

// Servir archivos estáticos existentes en /public (CSS, JS, imágenes)
if ($path !== '/' && is_file($filePath)) {
    return false;
}

require __DIR__ . '/index.php';
return true;
