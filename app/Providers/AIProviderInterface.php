<?php
declare(strict_types=1);

namespace App\Providers;

interface AIProviderInterface
{
    public function id(): string;

    /**
     * @param array<int, array{role: string, text: string}> $history
     * @param array{temperature?: float, maxTokens?: int} $options
     * @return array{text: string, promptTokens: int, completionTokens: int, totalTokens: int, estimatedCostUsd: float, reportedCostUsd: ?float}
     */
    public function generate(
        string $model,
        string $systemInstruction,
        array $history,
        string $userMessage,
        string $ragContext,
        ?string $projectApiKey = null,
        array $options = []
    ): array;

    /**
     * @param array<int, array{role: string, text: string}> $history
     * @param callable(string):void $onChunk
     * @param array{temperature?: float, maxTokens?: int} $options
     * @return array{text: string, promptTokens: int, completionTokens: int, totalTokens: int, estimatedCostUsd: float, reportedCostUsd: ?float}
     */
    public function stream(
        string $model,
        string $systemInstruction,
        array $history,
        string $userMessage,
        string $ragContext,
        callable $onChunk,
        ?string $projectApiKey = null,
        array $options = []
    ): array;

    /**
     * @return float[]|null
     */
    public function embed(string $text, ?string $projectApiKey = null): ?array;

    /**
     * Valida conectividad y credenciales contra el proveedor con una solicitud mínima.
     *
     * @return array{ok: bool, message: string, latencyMs: int, model: string}
     */
    public function testConnection(string $model, ?string $apiKey = null): array;
}
