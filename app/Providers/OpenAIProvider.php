<?php
declare(strict_types=1);

namespace App\Providers;

use App\Core\Config;
use RuntimeException;

final class OpenAIProvider implements AIProviderInterface
{
    public function id(): string
    {
        return 'openai';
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
        $apiKey = trim((string) ($projectApiKey ?: Config::get('providers.providers.openai.api_key', '')));
        if ($apiKey === '') {
            throw new RuntimeException('El proveedor OpenAI requiere configurar una API key válida.');
        }

        $messages = [['role' => 'system', 'content' => $systemInstruction]];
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

        $bodyPayload = [
            'model' => $model !== '' ? $model : 'gpt-4o-mini',
            'messages' => $messages,
        ];
        if (isset($options['temperature'])) {
            $bodyPayload['temperature'] = max(0.0, min(1.5, (float) $options['temperature']));
        }
        if (isset($options['maxTokens']) && (int) $options['maxTokens'] > 0) {
            $bodyPayload['max_tokens'] = max(64, min(4096, (int) $options['maxTokens']));
        }

        $ch = curl_init('https://api.openai.com/v1/chat/completions');
        if ($ch === false) {
            throw new RuntimeException('No se pudo inicializar cURL para OpenAI.');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $apiKey,
            ],
            CURLOPT_POSTFIELDS => json_encode($bodyPayload, JSON_UNESCAPED_UNICODE),
        ]);

        $body = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($err !== '' || $code >= 400) {
            throw new RuntimeException("OpenAI respondió ({$code}): " . ($err ?: mb_substr($body, 0, 160, 'UTF-8')));
        }

        $data = json_decode($body, true) ?: [];
        $text = trim((string) ($data['choices'][0]['message']['content'] ?? ''));
        $prompt = (int) ($data['usage']['prompt_tokens'] ?? 0);
        $completion = (int) ($data['usage']['completion_tokens'] ?? 0);
        $total = (int) ($data['usage']['total_tokens'] ?? ($prompt + $completion));
        $cost = round((($prompt / 1_000_000) * 0.15) + (($completion / 1_000_000) * 0.60), 6);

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
        $resolved = $model !== '' ? $model : 'gpt-4o-mini';
        try {
            $res = $this->generate($resolved, 'Responde OK.', [], 'Ping', '', $apiKey, ['maxTokens' => 16, 'temperature' => 0.0]);
            return [
                'ok' => $res['text'] !== '',
                'message' => 'Conexión verificada correctamente con OpenAI (' . $resolved . ').',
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
