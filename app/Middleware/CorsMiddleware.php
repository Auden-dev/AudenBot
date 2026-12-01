<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Core\Request;
use App\Core\Response;

final class CorsMiddleware
{
    public static function widgetHeaders(): array
    {
        return [
            'Access-Control-Allow-Origin' => '*',
            'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
            'Access-Control-Allow-Headers' => 'Content-Type, Authorization, X-Requested-With',
            'Access-Control-Max-Age' => '86400',
        ];
    }

    public static function applyWidgetCors(): callable
    {
        return static function (Request $request, array $context): array {
            foreach (self::widgetHeaders() as $k => $v) {
                header("{$k}: {$v}");
            }
            if ($request->method === 'OPTIONS') {
                Response::empty(204, self::widgetHeaders());
            }
            return $context;
        };
    }

    public static function applyAdminSecurityHeaders(): callable
    {
        return static function (Request $request, array $context): array {
            header('X-Content-Type-Options: nosniff');
            header('Referrer-Policy: strict-origin-when-cross-origin');
            return $context;
        };
    }
}
