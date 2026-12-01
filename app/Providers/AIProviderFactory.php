<?php
declare(strict_types=1);

namespace App\Providers;

final class AIProviderFactory
{
    public static function make(string $provider): ?AIProviderInterface
    {
        return match (strtolower(trim($provider))) {
            'gemini' => new GeminiProvider(),
            'openai' => new OpenAIProvider(),
            'anthropic' => new AnthropicProvider(),
            'ollama' => new OllamaProvider(),
            default => null,
        };
    }
}
