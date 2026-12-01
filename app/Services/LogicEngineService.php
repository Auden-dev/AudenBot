<?php
declare(strict_types=1);

namespace App\Services;

final class LogicEngineService
{
    private const SPANISH_STOPWORDS = [
        'el', 'la', 'los', 'las', 'un', 'una', 'unos', 'unas', 'de', 'del', 'al', 'a',
        'en', 'con', 'por', 'para', 'sobre', 'sin', 'y', 'o', 'pero', 'que', 'como',
        'cual', 'quien', 'cuando', 'donde', 'cuanto', 'cuanta', 'cuantos', 'cuantas',
        'es', 'son', 'esta', 'estan', 'ser', 'estar', 'tener', 'tiene', 'tienen',
        'quiero', 'necesito', 'puedo', 'puede', 'hola', 'buenos', 'buenas', 'dias',
        'tardes', 'noches', 'gracias', 'porfa', 'favor', 'me', 'te', 'se', 'nos', 'mi',
    ];

    private const DIACRITICS_MAP = [
        'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a',
        'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
        'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i',
        'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o',
        'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u',
        'ñ' => 'n', 'ç' => 'c',
    ];

    public static function normalizeText(string $input): string
    {
        $lower = mb_strtolower($input, 'UTF-8');
        $ascii = strtr($lower, self::DIACRITICS_MAP);
        $clean = preg_replace('/[^a-z0-9\s]/', ' ', $ascii) ?? '';
        $collapsed = preg_replace('/\s+/', ' ', $clean) ?? '';
        return trim($collapsed);
    }

    /**
     * @return string[]
     */
    public static function tokenizeNormalized(string $input, bool $removeStopwords = true): array
    {
        $norm = self::normalizeText($input);
        if ($norm === '') {
            return [];
        }
        $tokens = array_values(array_filter(explode(' ', $norm), static fn (string $t): bool => $t !== ''));
        if (!$removeStopwords) {
            return $tokens;
        }
        $filtered = array_values(array_filter(
            $tokens,
            static fn (string $t): bool => !in_array($t, self::SPANISH_STOPWORDS, true)
        ));
        return $filtered !== [] ? $filtered : $tokens;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function interpolateTemplate(string $template, array $data): string
    {
        return (string) preg_replace_callback(
            '/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/',
            static function (array $m) use ($data): string {
                $key = $m[1];
                if (array_key_exists($key, $data) && $data[$key] !== null) {
                    return (string) $data[$key];
                }
                return '{{' . $key . '}}';
            },
            $template
        );
    }

    /**
     * Evalúa una consulta del usuario contra las intenciones activas de un chatbot específico.
     * No invoca ningún proveedor de IA.
     *
     * @param array<int, array<string, mixed>> $intents
     * @param array<int, array<string, mixed>> $responses
     * @return array{matched: bool, intent: ?array<string, mixed>, response: ?array<string, mixed>, renderedText: string, confidence: float, matchedTerms: string[], suggestions: string[]}
     */
    public static function matchIntent(
        string $userMessage,
        array $intents,
        array $responses,
        float $chatbotThreshold = 0.45,
        bool $withinBusinessHours = true
    ): array {
        $normalizedMsg = self::normalizeText($userMessage);
        if ($normalizedMsg === '') {
            return [
                'matched' => false,
                'intent' => null,
                'response' => null,
                'renderedText' => '',
                'confidence' => 0.0,
                'matchedTerms' => [],
                'suggestions' => [],
            ];
        }

        $msgTokens = array_flip(self::tokenizeNormalized($userMessage, false));
        $meaningfulTokens = self::tokenizeNormalized($userMessage, true);
        $meaningfulCount = count($meaningfulTokens);

        $activeIntents = array_values(array_filter(
            $intents,
            static fn (array $i): bool => (bool) ($i['isActive'] ?? true)
        ));
        usort($activeIntents, static fn (array $a, array $b): int => (int) ($b['priority'] ?? 0) <=> (int) ($a['priority'] ?? 0));

        $bestMatch = null;

        foreach ($activeIntents as $intent) {
            $conditions = is_array($intent['conditions'] ?? null) ? $intent['conditions'] : [];
            if (!empty($conditions['businessHoursOnly']) && !$withinBusinessHours) {
                continue;
            }
            if (!empty($conditions['offHoursOnly']) && $withinBusinessHours) {
                continue;
            }

            $matchedTerms = [];
            $matchedKeywordsCount = 0;
            $rawPoints = 0.0;
            $keywordsList = $intent['keywords'] ?? [];

            foreach ($keywordsList as $kw) {
                $kwStr = (string) $kw;
                $normKw = self::normalizeText($kwStr);
                if ($normKw === '') {
                    continue;
                }
                if (str_contains($normKw, ' ')) {
                    if (str_contains($normalizedMsg, $normKw)) {
                        $rawPoints += 1.4;
                        $matchedTerms[] = $kwStr;
                        $matchedKeywordsCount++;
                    }
                } elseif (isset($msgTokens[$normKw])) {
                    $rawPoints += 1.0;
                    $matchedTerms[] = $kwStr;
                    $matchedKeywordsCount++;
                } else {
                    foreach ($meaningfulTokens as $tok) {
                        if (
                            strlen($normKw) >= 5
                            && strlen($tok) >= 5
                            && (str_starts_with($tok, substr($normKw, 0, 5)) || str_starts_with($normKw, substr($tok, 0, 5)))
                        ) {
                            $rawPoints += 0.75;
                            $matchedTerms[] = $kwStr;
                            $matchedKeywordsCount++;
                            break;
                        }
                    }
                }
            }

            if (($conditions['matchMode'] ?? 'any') === 'all' && count($keywordsList) > 0 && $matchedKeywordsCount < count($keywordsList)) {
                continue;
            }

            foreach (($intent['synonyms'] ?? []) as $syn) {
                $synStr = (string) $syn;
                $normSyn = self::normalizeText($synStr);
                if ($normSyn === '') {
                    continue;
                }
                if (str_contains($normSyn, ' ')) {
                    if (str_contains($normalizedMsg, $normSyn)) {
                        $rawPoints += 0.9;
                        $matchedTerms[] = $synStr;
                    }
                } elseif (isset($msgTokens[$normSyn])) {
                    $rawPoints += 0.7;
                    $matchedTerms[] = $synStr;
                }
            }

            if ($matchedTerms === []) {
                continue;
            }

            $denominator = max(1.5, $meaningfulCount * 0.65);
            $priorityBoost = min(0.1, ((int) ($intent['priority'] ?? 5)) * 0.01);
            $confidence = min(0.99, round(($rawPoints / $denominator) + $priorityBoost, 2));
            $effectiveThreshold = max($chatbotThreshold, (float) ($intent['minConfidence'] ?? 0.45));

            if ($confidence >= $effectiveThreshold) {
                if ($bestMatch === null || $confidence > $bestMatch['score']) {
                    $bestMatch = [
                        'intent' => $intent,
                        'score' => $confidence,
                        'matchedTerms' => array_values(array_unique($matchedTerms)),
                    ];
                }
            }
        }

        if ($bestMatch === null) {
            return [
                'matched' => false,
                'intent' => null,
                'response' => null,
                'renderedText' => '',
                'confidence' => 0.0,
                'matchedTerms' => [],
                'suggestions' => [],
            ];
        }

        $matchedIntent = $bestMatch['intent'];
        $structuredResp = null;
        foreach ($responses as $resp) {
            if (
                ($resp['intentId'] ?? '') === ($matchedIntent['id'] ?? '')
                && ($resp['chatbotId'] ?? '') === ($matchedIntent['chatbotId'] ?? '')
                && ($resp['projectId'] ?? '') === ($matchedIntent['projectId'] ?? '')
            ) {
                $structuredResp = $resp;
                break;
            }
        }

        if ($structuredResp === null) {
            return [
                'matched' => false,
                'intent' => $matchedIntent,
                'response' => null,
                'renderedText' => '',
                'confidence' => $bestMatch['score'],
                'matchedTerms' => $bestMatch['matchedTerms'],
                'suggestions' => [],
            ];
        }

        $renderedText = self::interpolateTemplate(
            (string) ($structuredResp['templateText'] ?? ''),
            is_array($structuredResp['structuredData'] ?? null) ? $structuredResp['structuredData'] : []
        );

        return [
            'matched' => true,
            'intent' => $matchedIntent,
            'response' => $structuredResp,
            'renderedText' => $renderedText,
            'confidence' => $bestMatch['score'],
            'matchedTerms' => $bestMatch['matchedTerms'],
            'suggestions' => array_values($structuredResp['followUpSuggestions'] ?? []),
        ];
    }
}
