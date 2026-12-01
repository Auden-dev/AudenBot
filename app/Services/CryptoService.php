<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Config;

final class CryptoService
{
    private string $key;

    public function __construct(?string $masterSecret = null)
    {
        $raw = $masterSecret
            ?? Config::env('APP_ENCRYPTION_KEY')
            ?: Config::env('GEMINI_API_KEY')
            ?: 'nexobot-php83-ephemeral-dev-key-change-in-prod';

        // Derivamos exactamente SODIUM_CRYPTO_SECRETBOX_KEYBYTES (32 bytes) con SHA-256 binario
        $this->key = hash('sha256', $raw, true);
    }

    public function encrypt(string $plainText): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($plainText, $nonce, $this->key);
        return base64_encode($nonce . $cipher);
    }

    public function decrypt(string $encoded): string
    {
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return '';
        }
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open($cipher, $nonce, $this->key);
        return $plain === false ? '' : $plain;
    }

    public static function maskSecret(string $secret): string
    {
        $trimmed = trim($secret);
        if ($trimmed === '') {
            return '';
        }
        if (strlen($trimmed) <= 4) {
            return '••••';
        }
        return '••••••••' . substr($trimmed, -4);
    }

    public static function isOriginAuthorized(?string $originOrHost, array $authorizedDomains): bool
    {
        if ($authorizedDomains === []) {
            return false;
        }
        if (in_array('*', $authorizedDomains, true)) {
            return true;
        }
        if ($originOrHost === null || trim($originOrHost) === '') {
            return false;
        }

        $candidate = strtolower(trim($originOrHost));
        if (str_starts_with($candidate, 'http://') || str_starts_with($candidate, 'https://')) {
            $parsedHost = parse_url($candidate, PHP_URL_HOST);
            if (!is_string($parsedHost) || $parsedHost === '') {
                return false;
            }
            $hostname = strtolower($parsedHost);
        } else {
            $hostname = explode(':', $candidate)[0];
        }

        foreach ($authorizedDomains as $patternRaw) {
            $pattern = strtolower(trim((string) $patternRaw));
            if ($pattern === '') {
                continue;
            }
            if ($pattern === $hostname) {
                return true;
            }
            if (str_starts_with($pattern, '*.')) {
                $base = substr($pattern, 2);
                if ($hostname === $base || str_ends_with($hostname, '.' . $base)) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function randomId(string $prefix, int $bytes = 5): string
    {
        return $prefix . '_' . bin2hex(random_bytes($bytes));
    }
}
