<?php
declare(strict_types=1);

return [
    'default' => 'gemini',
    'providers' => [
        'none' => [
            'label' => 'Solo Motor Lógico (sin IA)',
            'default_model' => 'solo-logica',
            'models' => ['solo-logica'],
        ],
        'gemini' => [
            'label' => 'Gemini (Google GenAI)',
            'api_key' => $_ENV['GEMINI_API_KEY'] ?? getenv('GEMINI_API_KEY') ?: '',
            'default_model' => 'gemini-4-hydrogen',
            'embedding_model' => 'gemini-embedding-2',
            'models' => ['gemini-4-hydrogen', 'gemini-3.1-flash-lite', 'gemini-4-neon', 'gemini-4-carbon', 'gemini-4-argon'],
        ],
        'openai' => [
            'label' => 'OpenAI',
            'api_key' => $_ENV['OPENAI_API_KEY'] ?? getenv('OPENAI_API_KEY') ?: '',
            'default_model' => 'gpt-4o-mini',
            'models' => ['gpt-4o-mini', 'gpt-4.1-mini', 'gpt-4o'],
        ],
        'anthropic' => [
            'label' => 'Anthropic Claude',
            'api_key' => $_ENV['ANTHROPIC_API_KEY'] ?? getenv('ANTHROPIC_API_KEY') ?: '',
            'default_model' => 'claude-3-5-haiku-latest',
            'models' => ['claude-3-5-haiku-latest', 'claude-3-7-sonnet-latest'],
        ],
        'ollama' => [
            'label' => 'Ollama (Auto-hospedado)',
            'base_url' => $_ENV['OLLAMA_BASE_URL'] ?? getenv('OLLAMA_BASE_URL') ?: 'http://127.0.0.1:11434',
            'default_model' => 'llama3.1:8b',
            'models' => ['llama3.1:8b', 'qwen2.5:7b', 'mistral:7b'],
        ],
    ],
];
