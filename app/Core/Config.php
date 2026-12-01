<?php
declare(strict_types=1);

namespace App\Core;

final class Config
{
    /** @var array<string, mixed> */
    private static array $cache = [];
    private static bool $envLoaded = false;

    public static function loadEnv(?string $envPath = null): void
    {
        if (self::$envLoaded) {
            return;
        }
        self::$envLoaded = true;

        $path = $envPath ?? dirname(__DIR__, 2) . '/.env';
        if (!is_file($path) || !is_readable($path)) {
            return;
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $pos = strpos($trimmed, '=');
            if ($pos === false) {
                continue;
            }
            $key = trim(substr($trimmed, 0, $pos));
            $val = trim(substr($trimmed, $pos + 1));
            if ($key === '') {
                continue;
            }
            if (
                (str_starts_with($val, '"') && str_ends_with($val, '"')) ||
                (str_starts_with($val, "'") && str_ends_with($val, "'"))
            ) {
                $val = substr($val, 1, -1);
            }
            if (getenv($key) === false && !array_key_exists($key, $_ENV)) {
                $_ENV[$key] = $val;
                putenv("{$key}={$val}");
            }
        }
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        self::loadEnv();
        $segments = explode('.', $key);
        $file = array_shift($segments);
        if (!$file) {
            return $default;
        }

        if (!isset(self::$cache[$file])) {
            $configPath = dirname(__DIR__, 2) . '/config/' . $file . '.php';
            self::$cache[$file] = is_file($configPath) ? require $configPath : [];
        }

        $current = self::$cache[$file];
        foreach ($segments as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return $default;
            }
            $current = $current[$segment];
        }

        return $current;
    }

    public static function env(string $key, string $default = ''): string
    {
        self::loadEnv();
        $val = $_ENV[$key] ?? getenv($key);
        return is_string($val) ? $val : $default;
    }
}
