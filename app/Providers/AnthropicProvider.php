<?php
declare(strict_types=1);

namespace App\Providers;

use App\Core\Config;
use RuntimeException;

final class AnthropicProvider implements AIProviderInterface
{
    public function id(): string
    {
        return 'anthropic';
    }

    public function generate(
        string $model,
        string $systemInstruction,
        array $history,
        string $userMessage,
        string $ragContext,
        ?string $projectApiKey = null,
        array $options = []
    ): array {
        $apiKey = trim((string) ($projectApiKey ?: Config::get('providers.providers.anthropic.api_key', '')));
        if ($apiKey === '') {
            throw new RuntimeException('El proveedor Anthropic requiere configurar una API key válida.');
        }

        $messages = [];
        foreach ($history as $h) {
            $messages[] = [
                'role' => $h['role'] === 'model' ? 'assistant' : 'user',
                'content' => (string) $h['text'],
            ];
        }
        $messages[] = [
            'role' => 'user',
            'content' => $ragContext !== ''
                ? "Contexto verificado del negocio:\n{$ragContext}\n\nPregunta:\n{$userMessage}"
                : $userMessage,
        ];

        $maxTokens = isset($options['maxTokens']) && (int) $options['maxTokens'] > 0
            ? max(64, min(4096, (int) $options['maxTokens']))
            : 1024;
        $payload = [
            'model' => $model !== '' ? $model : 'claude-3-5-haiku-latest',
            'max_tokens' => $maxTokens,
            'system' => $systemInstruction,
            'messages' => $messages,
        ];
        if (isset($options['temperature'])) {
            $payload['temperature'] = max(0.0, min(1.0, (float) $options['temperature']));
        }

        $ch = curl_init('https://api.anthropic.com/v1/messages');
        if ($ch === false) {
            throw new RuntimeException('No se pudo inicializar cURL para Anthropic.');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'x-api-key: ' . $apiKey,
                'anthropic-version: 2023-06-01',
            ],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        ]);

        $body = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($err !== '' || $code >= 400) {
            throw new RuntimeException("Anthropic respondió ({$code}): " . ($err ?: mb_substr($body, 0, 160, 'UTF-8')));
        }

        $data = json_decode($body, true) ?: [];
        $text = trim((string) ($data['content'][0]['text'] ?? ''));
        $prompt = (int) ($data['usage']['input_tokens'] ?? 0);
        $completion = (int) ($data['usage']['output_tokens'] ?? 0);
        $total = $prompt + $completion;
        $cost = round((($prompt / 1_000_000) * 0.25) + (($completion / 1_000_000) * 1.25), 6);

        return [
            'text' => $text,
            'promptTokens' => $prompt,
            'completionTokens' => $completion,
            'totalTokens' => $total,
            'estimatedCostUsd' => $cost,
            'reportedCostUsd' => null,
        ];
    }

    public function stream(
        string $model,
        string $systemInstruction,
        array $history,
        string $userMessage,
        string $ragContext,
        callable $onChunk,
        ?string $projectApiKey = null,
        array $options = []
    ): array {
        $result = $this->generate($model, $systemInstruction, $history, $userMessage, $ragContext, $projectApiKey, $options);
        if ($result['text'] !== '') {
            $onChunk($result['text']);
        }
        return $result;
    }

    public function embed(string $text, ?string $projectApiKey = null): ?array
    {
        return null;
    }

    public function testConnection(string $model, ?string $apiKey = null): array
    {
        $start = (int) round(microtime(true) * 1000);
        $resolved = $model !== '' ? $model : 'claude-3-5-haiku-latest';
        try {
            $res = $this->generate($resolved, 'Responde OK.', [], 'Ping', '', $apiKey, ['maxTokens' => 16, 'temperature' => 0.0]);
            return [
                'ok' => $res['text'] !== '',
                'message' => 'Conexión verificada correctamente con Anthropic (' . $resolved . ').',
                'latencyMs' => max(1, ((int) round(microtime(true) * 1000)) - $start),
                'model' => $resolved,
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'message' => $e->getMessage(),
                'latencyMs' => max(1, ((int) round(microtime(true) * 1000)) - $start),
                'model' => $resolved,
            ];
        }
    }
}
