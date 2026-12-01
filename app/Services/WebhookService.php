<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Logger;
use App\Validators\InputValidator;

final class WebhookService
{
    /**
     * @return array{ok: bool, statusCode: int, signatureHeader: string, error?: string}
     */
    public static function dispatch(string $url, string $event, array $payload, ?string $secret = null): array
    {
        if ($url === '' || !InputValidator::isSafeWebhookUrl($url)) {
            return [
                'ok' => false,
                'statusCode' => 400,
                'signatureHeader' => '',
                'error' => 'URL de webhook inválida o bloqueada por seguridad.',
            ];
        }

        $body = json_encode([
            'event' => $event,
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
            'data' => $payload,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        $headers = [
            'Content-Type: application/json',
            'User-Agent: NexoBot-Webhook/1.0',
        ];
        $sigHeader = 'sin firma HMAC';
        if ($secret !== null && $secret !== '') {
            $sig = hash_hmac('sha256', $body, $secret);
            $headers[] = 'X-NexoBot-Signature: sha256=' . $sig;
            $sigHeader = 'X-NexoBot-Signature: sha256=' . substr($sig, 0, 12) . '...';
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'statusCode' => 500, 'signatureHeader' => $sigHeader, 'error' => 'No se pudo inicializar cURL.'];
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => $body,
        ]);

        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($err !== '') {
            Logger::info('Webhook dispatch warning', ['url' => $url, 'error' => $err]);
            return [
                'ok' => false,
                'statusCode' => 0,
                'signatureHeader' => $sigHeader,
                'error' => 'El destino no respondió: ' . $err,
            ];
        }

        return [
            'ok' => $code >= 200 && $code < 300,
            'statusCode' => $code,
            'signatureHeader' => $sigHeader,
        ];
    }
}
