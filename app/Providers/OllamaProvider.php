<?php
declare(strict_types=1);

namespace App\Providers;

use App\Core\Config;
use RuntimeException;

final class OllamaProvider implements AIProviderInterface
{
    public function id(): string
    {
        return 'ollama';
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
        $baseUrl = rtrim((string) ($projectApiKey ?: Config::get('providers.providers.ollama.base_url', 'http://127.0.0.1:11434')), '/');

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

        $payload = [
            'model' => $model !== '' ? $model : 'llama3.1:8b',
            'stream' => false,
            'messages' => $messages,
        ];
        if (isset($options['temperature']) || isset($options['maxTokens'])) {
            $payload['options'] = [];
            if (isset($options['temperature'])) {
                $payload['options']['temperature'] = max(0.0, min(1.5, (float) $options['temperature']));
            }
            if (isset($options['maxTokens']) && (int) $options['maxTokens'] > 0) {
                $payload['options']['num_predict'] = max(64, min(4096, (int) $options['maxTokens']));
            }
        }

        $ch = curl_init($baseUrl . '/api/chat');
        if ($ch === false) {
            throw new RuntimeException('No se pudo inicializar cURL para Ollama.');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        ]);

        $body = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($err !== '' || $code >= 400) {
            throw new RuntimeException('No se pudo conectar con Ollama en ' . $baseUrl . ': ' . ($err ?: "HTTP {$code}"));
        }

        $data = json_decode($body, true) ?: [];
        $text = trim((string) ($data['message']['content'] ?? ''));
        $prompt = (int) ($data['prompt_eval_count'] ?? 0);
        $completion = (int) ($data['eval_count'] ?? 0);

        return [
            'text' => $text,
            'promptTokens' => $prompt,
            'completionTokens' => $completion,
            'totalTokens' => $prompt + $completion,
            'estimatedCostUsd' => 0.0,
            'reportedCostUsd' => 0.0,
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
        $resolved = $model !== '' ? $model : 'llama3.1:8b';
        try {
            $res = $this->generate($resolved, 'Responde OK.', [], 'Ping', '', $apiKey, ['maxTokens' => 16, 'temperature' => 0.0]);
            return [
                'ok' => $res['text'] !== '',
                'message' => 'Conexión verificada correctamente con Ollama (' . $resolved . ').',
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
