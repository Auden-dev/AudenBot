<?php
declare(strict_types=1);

namespace App\Providers;

use App\Core\Config;
use RuntimeException;

final class GeminiProvider implements AIProviderInterface
{
    private const VALID_MODELS = [
        'gemini-4-hydrogen',
        'gemini-3.1-flash-lite',
        'gemini-4-neon',
        'gemini-4-carbon',
        'gemini-4-argon',
    ];

    public function id(): string
    {
        return 'gemini';
    }

    private function resolveApiKey(?string $projectApiKey): string
    {
        $key = trim((string) ($projectApiKey ?: Config::get('providers.providers.gemini.api_key', '')));
        if ($key === '') {
            throw new RuntimeException(
                'No hay una clave API configurada para Gemini. Configúrala en IA e Integraciones o utiliza el modo sin IA.'
            );
        }
        return $key;
    }

    private function resolveModel(string $requested): string
    {
        return in_array($requested, self::VALID_MODELS, true) ? $requested : 'gemini-4-hydrogen';
    }

    /**
     * @param array<int, array{role: string, text: string}> $history
     */
    private function buildPayload(
        string $systemInstruction,
        array $history,
        string $userMessage,
        string $ragContext,
        array $options = []
    ): array {
        $contents = [];
        foreach ($history as $item) {
            $contents[] = [
                'role' => $item['role'] === 'model' ? 'model' : 'user',
                'parts' => [['text' => (string) $item['text']]],
            ];
        }

        $groundedPrompt = $ragContext !== ''
            ? "Contexto verificado del negocio (usa exclusivamente esta información si responde la pregunta):\n{$ragContext}\n\nConsulta del usuario:\n{$userMessage}"
            : "Consulta del usuario:\n{$userMessage}";

        $contents[] = [
            'role' => 'user',
            'parts' => [['text' => $groundedPrompt]],
        ];

        $genCfg = [
            'thinkingConfig' => [
                'thinkingLevel' => 'LOW',
            ],
        ];
        if (isset($options['temperature'])) {
            $genCfg['temperature'] = max(0.0, min(1.5, (float) $options['temperature']));
        }
        if (isset($options['maxTokens']) && (int) $options['maxTokens'] > 0) {
            $genCfg['maxOutputTokens'] = max(64, min(4096, (int) $options['maxTokens']));
        }

        return [
            'systemInstruction' => [
                'parts' => [['text' => $systemInstruction]],
            ],
            'contents' => $contents,
            'generationConfig' => $genCfg,
        ];
    }

    private function estimateCostUsd(int $promptTokens, int $completionTokens): float
    {
        $inputCost = ($promptTokens / 1_000_000) * 0.15;
        $outputCost = ($completionTokens / 1_000_000) * 0.60;
        return round($inputCost + $outputCost, 6);
    }

    private function formatError(int $httpCode, string $body): string
    {
        if ($httpCode === 503 || str_contains($body, 'UNAVAILABLE') || str_contains($body, 'high demand')) {
            return 'El modelo de IA está experimentando alta demanda temporal (503). Tu consulta quedó registrada para atención humana o puedes reintentar en unos segundos.';
        }
        if ($httpCode === 429 || str_contains($body, 'RESOURCE_EXHAUSTED')) {
            return 'Se alcanzó el límite temporal de cuota del proveedor de IA (429). Intenta nuevamente en unos instantes.';
        }
        if ($httpCode === 401 || $httpCode === 403 || str_contains($body, 'API_KEY_INVALID') || str_contains($body, 'PERMISSION_DENIED')) {
            return 'La clave API del proveedor Gemini es inválida o no tiene permisos. Verifica la configuración.';
        }
        $decoded = json_decode($body, true);
        $msg = is_array($decoded) ? (string) ($decoded['error']['message'] ?? $body) : $body;
        return mb_strlen($msg, 'UTF-8') > 180 ? mb_substr($msg, 0, 177, 'UTF-8') . '...' : ($msg ?: 'Error al consultar Gemini.');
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
        $apiKey = $this->resolveApiKey($projectApiKey);
        $resolvedModel = $this->resolveModel($model);
        $url = sprintf(
            'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent?key=%s',
            rawurlencode($resolvedModel),
            rawurlencode($apiKey)
        );
        $payload = json_encode($this->buildPayload($systemInstruction, $history, $userMessage, $ragContext, $options), JSON_UNESCAPED_UNICODE);

        $lastErr = '';
        for ($attempt = 0; $attempt <= 2; $attempt++) {
            $ch = curl_init($url);
            if ($ch === false) {
                throw new RuntimeException('No se pudo inicializar cURL para Gemini.');
            }
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 25,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'User-Agent: aistudio-build',
                ],
                CURLOPT_POSTFIELDS => $payload,
            ]);
            $responseBody = (string) curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            curl_close($ch);

            if ($curlErr === '' && $httpCode >= 200 && $httpCode < 300) {
                $data = json_decode($responseBody, true) ?: [];
                $parts = $data['candidates'][0]['content']['parts'] ?? [];
                $text = '';
                foreach ($parts as $p) {
                    if (isset($p['text']) && is_string($p['text'])) {
                        $text .= $p['text'];
                    }
                }
                $text = trim($text);
                $usage = $data['usageMetadata'] ?? [];
                $promptTokens = (int) ($usage['promptTokenCount'] ?? max(1, (int) ceil(strlen($userMessage) / 4)));
                $completionTokens = (int) ($usage['candidatesTokenCount'] ?? max(1, (int) ceil(strlen($text) / 4)));
                $totalTokens = (int) ($usage['totalTokenCount'] ?? ($promptTokens + $completionTokens));

                return [
                    'text' => $text,
                    'promptTokens' => $promptTokens,
                    'completionTokens' => $completionTokens,
                    'totalTokens' => $totalTokens,
                    'estimatedCostUsd' => $this->estimateCostUsd($promptTokens, $completionTokens),
                    'reportedCostUsd' => null,
                ];
            }

            $lastErr = $curlErr !== '' ? $curlErr : $this->formatError($httpCode, $responseBody);
            $isTransient = $httpCode === 503 || str_contains($responseBody, 'UNAVAILABLE');
            if (!$isTransient || $attempt === 2) {
                break;
            }
            usleep(450000 * ($attempt + 1));
        }

        throw new RuntimeException($lastErr ?: 'Error al consultar el proveedor Gemini.');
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
        $apiKey = $this->resolveApiKey($projectApiKey);
        $resolvedModel = $this->resolveModel($model);
        $url = sprintf(
            'https://generativelanguage.googleapis.com/v1beta/models/%s:streamGenerateContent?alt=sse&key=%s',
            rawurlencode($resolvedModel),
            rawurlencode($apiKey)
        );
        $payload = json_encode($this->buildPayload($systemInstruction, $history, $userMessage, $ragContext, $options), JSON_UNESCAPED_UNICODE);

        $fullText = '';
        $promptTokens = 0;
        $completionTokens = 0;
        $totalTokens = 0;
        $rawErrorBody = '';
        $buffer = '';

        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('No se pudo inicializar stream cURL para Gemini.');
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => 28,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'User-Agent: aistudio-build',
            ],
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_WRITEFUNCTION => static function ($curl, string $data) use (&$buffer, &$fullText, &$promptTokens, &$completionTokens, &$totalTokens, &$rawErrorBody, $onChunk): int {
                $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
                if ($status >= 400) {
                    $rawErrorBody .= $data;
                    return strlen($data);
                }

                $buffer .= str_replace("\r\n", "\n", $data);
                while (($pos = strpos($buffer, "\n\n")) !== false) {
                    $frame = trim(substr($buffer, 0, $pos));
                    $buffer = substr($buffer, $pos + 2);
                    foreach (explode("\n", $frame) as $line) {
                        $line = trim($line);
                        if (!str_starts_with($line, 'data:')) {
                            continue;
                        }
                        $jsonStr = trim(substr($line, 5));
                        $chunk = json_decode($jsonStr, true);
                        if (!is_array($chunk)) {
                            continue;
                        }
                        $parts = $chunk['candidates'][0]['content']['parts'] ?? [];
                        foreach ($parts as $p) {
                            if (isset($p['text']) && is_string($p['text']) && $p['text'] !== '') {
                                $fullText .= $p['text'];
                                $onChunk($p['text']);
                            }
                        }
                        if (isset($chunk['usageMetadata']) && is_array($chunk['usageMetadata'])) {
                            $promptTokens = (int) ($chunk['usageMetadata']['promptTokenCount'] ?? $promptTokens);
                            $completionTokens = (int) ($chunk['usageMetadata']['candidatesTokenCount'] ?? $completionTokens);
                            $totalTokens = (int) ($chunk['usageMetadata']['totalTokenCount'] ?? $totalTokens);
                        }
                    }
                }
                return strlen($data);
            },
        ]);

        curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($curlErr !== '') {
            throw new RuntimeException('Error de red al conectar con Gemini: ' . $curlErr);
        }
        if ($httpCode >= 400) {
            throw new RuntimeException($this->formatError($httpCode, $rawErrorBody));
        }

        if ($totalTokens === 0) {
            $promptTokens = (int) ceil((strlen($userMessage) + strlen($ragContext)) / 4);
            $completionTokens = (int) ceil(strlen($fullText) / 4);
            $totalTokens = $promptTokens + $completionTokens;
        }

        return [
            'text' => trim($fullText),
            'promptTokens' => $promptTokens,
            'completionTokens' => $completionTokens,
            'totalTokens' => $totalTokens,
            'estimatedCostUsd' => $this->estimateCostUsd($promptTokens, $completionTokens),
            'reportedCostUsd' => null,
        ];
    }

    public function embed(string $text, ?string $projectApiKey = null): ?array
    {
        $key = trim((string) ($projectApiKey ?: Config::get('providers.providers.gemini.api_key', '')));
        if ($key === '' || trim($text) === '') {
            return null;
        }

        $url = sprintf(
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-embedding-2:embedContent?key=%s',
            rawurlencode($key)
        );
        $payload = json_encode([
            'model' => 'models/gemini-embedding-2',
            'content' => [
                'parts' => [['text' => $text]],
            ],
            'outputDimensionality' => 768,
        ], JSON_UNESCAPED_UNICODE);

        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'User-Agent: aistudio-build',
            ],
            CURLOPT_POSTFIELDS => $payload,
        ]);
        $res = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code < 200 || $code >= 300) {
            return null;
        }
        $data = json_decode($res, true);
        $values = $data['embedding']['values'] ?? null;
        return is_array($values) ? array_map('floatval', $values) : null;
    }

    public function testConnection(string $model, ?string $apiKey = null): array
    {
        $start = (int) round(microtime(true) * 1000);
        $resolvedModel = $this->resolveModel($model);
        try {
            $res = $this->generate($resolvedModel, 'Responde únicamente OK.', [], 'Ping', '', $apiKey, ['maxTokens' => 16, 'temperature' => 0.0]);
            return [
                'ok' => $res['text'] !== '',
                'message' => 'Conexión verificada correctamente con Gemini (' . $resolvedModel . ').',
                'latencyMs' => max(1, ((int) round(microtime(true) * 1000)) - $start),
                'model' => $resolvedModel,
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'message' => $e->getMessage(),
                'latencyMs' => max(1, ((int) round(microtime(true) * 1000)) - $start),
                'model' => $resolvedModel,
            ];
        }
    }
}
