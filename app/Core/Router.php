<?php
declare(strict_types=1);

namespace App\Core;

final class Router
{
    /** @var array<int, array{method: string, pattern: string, regex: string, params: string[], handler: callable, middleware: callable[]}> */
    private array $routes = [];

    /**
     * @param callable[] $middleware
     */
    public function add(string $method, string $pattern, callable $handler, array $middleware = []): void
    {
        $params = [];
        $regex = preg_replace_callback('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', static function (array $m) use (&$params): string {
            $params[] = $m[1];
            return '([^/]+)';
        }, $pattern);

        $this->routes[] = [
            'method' => strtoupper($method),
            'pattern' => $pattern,
            'regex' => '#^' . $regex . '$#',
            'params' => $params,
            'handler' => $handler,
            'middleware' => $middleware,
        ];
    }

    public function get(string $pattern, callable $handler, array $middleware = []): void
    {
        $this->add('GET', $pattern, $handler, $middleware);
    }

    public function post(string $pattern, callable $handler, array $middleware = []): void
    {
        $this->add('POST', $pattern, $handler, $middleware);
    }

    public function patch(string $pattern, callable $handler, array $middleware = []): void
    {
        $this->add('PATCH', $pattern, $handler, $middleware);
    }

    public function delete(string $pattern, callable $handler, array $middleware = []): void
    {
        $this->add('DELETE', $pattern, $handler, $middleware);
    }

    public function options(string $pattern, callable $handler, array $middleware = []): void
    {
        $this->add('OPTIONS', $pattern, $handler, $middleware);
    }

    public function dispatch(Request $request): void
    {
        foreach ($this->routes as $route) {
            if ($route['method'] !== $request->method && !($route['method'] === 'ANY')) {
                continue;
            }
            if (!preg_match($route['regex'], $request->path, $matches)) {
                continue;
            }

            $routeParams = [];
            foreach ($route['params'] as $idx => $name) {
                $routeParams[$name] = urldecode($matches[$idx + 1] ?? '');
            }

            $context = ['params' => $routeParams];
            foreach ($route['middleware'] as $mw) {
                $result = $mw($request, $context);
                if (is_array($result)) {
                    $context = $result;
                }
            }

            ($route['handler'])($request, $context);
            return;
        }

        Response::json(['error' => 'Ruta no encontrada.'], 404);
    }
}
