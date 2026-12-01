<?php
declare(strict_types=1);

namespace App\Services;

final class ContextService
{
    /**
     * Genera un resumen compacto de la conversación para evitar reenviar historiales extensos a la IA.
     *
     * @param array<int, array<string, mixed>> $messages
     */
    public static function buildConversationSummary(array $messages): string
    {
        $userMsgs = array_values(array_filter(
            $messages,
            static fn (array $m): bool => ($m['sender'] ?? '') === 'user'
        ));
        if ($userMsgs === []) {
            return 'Conversación iniciada.';
        }
        $recent = array_slice($userMsgs, -3);
        $topics = array_map(
            static fn (array $m): string => mb_substr((string) ($m['content'] ?? ''), 0, 65, 'UTF-8'),
            $recent
        );
        return 'Resumen reciente: ' . implode(' | ', $topics);
    }

    /**
     * Devuelve el historial reciente limitado para contexto del modelo.
     *
     * @param array<int, array<string, mixed>> $messages
     * @return array<int, array{role: string, text: string}>
     */
    public static function buildShortHistory(array $messages, int $maxMessages = 6): array
    {
        $valid = array_values(array_filter(
            $messages,
            static fn (array $m): bool => in_array(
                $m['sender'] ?? '',
                ['user', 'bot_logic', 'bot_ai', 'human_operator'],
                true
            )
        ));
        $sliced = array_slice($valid, -$maxMessages);

        return array_map(static fn (array $m): array => [
            'role' => ($m['sender'] ?? '') === 'user' ? 'user' : 'model',
            'text' => (string) ($m['content'] ?? ''),
        ], $sliced);
    }
}
