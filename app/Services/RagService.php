<?php
declare(strict_types=1);

namespace App\Services;

final class RagService
{
    /**
     * Divide un documento en fragmentos con solapamiento preservando límites de oración.
     *
     * @return string[]
     */
    public static function chunkDocumentText(string $content, int $maxChars = 420, int $overlapChars = 80): array
    {
        $cleaned = trim(str_replace("\r\n", "\n", $content));
        if ($cleaned === '') {
            return [];
        }
        if (mb_strlen($cleaned, 'UTF-8') <= $maxChars) {
            return [$cleaned];
        }

        $sentences = preg_split('/(?<=[.!?\n])\s+/u', $cleaned, -1, PREG_SPLIT_NO_EMPTY);
        if ($sentences === false) {
            $sentences = [$cleaned];
        }

        $chunks = [];
        $current = '';

        foreach ($sentences as $rawSentence) {
            $sentence = trim($rawSentence);
            if ($sentence === '') {
                continue;
            }

            if (mb_strlen($sentence, 'UTF-8') > $maxChars) {
                if ($current !== '') {
                    $chunks[] = trim($current);
                    $current = '';
                }
                $start = 0;
                $len = mb_strlen($sentence, 'UTF-8');
                $step = max(1, $maxChars - $overlapChars);
                while ($start < $len) {
                    $slice = trim(mb_substr($sentence, $start, $maxChars, 'UTF-8'));
                    if ($slice !== '') {
                        $chunks[] = $slice;
                    }
                    if ($start + $maxChars >= $len) {
                        break;
                    }
                    $start += $step;
                }
                continue;
            }

            $candidate = $current !== '' ? $current . ' ' . $sentence : $sentence;
            if (mb_strlen($candidate, 'UTF-8') <= $maxChars) {
                $current = $candidate;
            } else {
                if ($current !== '') {
                    $chunks[] = trim($current);
                }
                $tail = trim(mb_substr($current, -$overlapChars, null, 'UTF-8'));
                $current = ($tail !== '' && mb_strlen($tail . ' ' . $sentence, 'UTF-8') <= $maxChars)
                    ? $tail . ' ' . $sentence
                    : $sentence;
            }
        }

        if (trim($current) !== '') {
            $chunks[] = trim($current);
        }

        return $chunks;
    }

    public static function estimateTokens(string $text): int
    {
        return max(1, (int) ceil(mb_strlen(trim($text), 'UTF-8') / 4));
    }

    /**
     * @param float[] $a
     * @param float[] $b
     */
    public static function cosineSimilarity(array $a, array $b): float
    {
        $len = count($a);
        if ($len === 0 || $len !== count($b)) {
            return 0.0;
        }
        $dot = 0.0;
        $magA = 0.0;
        $magB = 0.0;
        for ($i = 0; $i < $len; $i++) {
            $va = (float) $a[$i];
            $vb = (float) $b[$i];
            $dot += $va * $vb;
            $magA += $va * $va;
            $magB += $vb * $vb;
        }
        $denom = sqrt($magA) * sqrt($magB);
        return $denom > 0.0 ? ($dot / $denom) : 0.0;
    }

    public static function lexicalSimilarity(string $query, string $chunkText): float
    {
        $qTokens = LogicEngineService::tokenizeNormalized($query, true);
        $cTokens = LogicEngineService::tokenizeNormalized($chunkText, true);
        if ($qTokens === [] || $cTokens === []) {
            return 0.0;
        }

        $cFreq = array_count_values($cTokens);
        $uniqueQ = array_values(array_unique($qTokens));
        $hits = 0.0;

        foreach ($uniqueQ as $qt) {
            if (isset($cFreq[$qt])) {
                $hits += 1.0 + min(0.5, ($cFreq[$qt] - 1) * 0.25);
            } else {
                foreach (array_keys($cFreq) as $ct) {
                    $ctStr = (string) $ct;
                    if (
                        strlen($qt) >= 5
                        && strlen($ctStr) >= 5
                        && (str_starts_with($ctStr, substr($qt, 0, 5)) || str_starts_with($qt, substr($ctStr, 0, 5)))
                    ) {
                        $hits += 0.65;
                        break;
                    }
                }
            }
        }

        $lengthNorm = max(count($uniqueQ), sqrt(count($uniqueQ) * min(count($cTokens), 24)));
        return $lengthNorm > 0 ? min(1.0, round($hits / $lengthNorm, 4)) : 0.0;
    }

    /**
     * Recupera los K fragmentos más relevantes aislados por projectId y chatbotId.
     *
     * @param array<int, array<string, mixed>> $chunks
     * @param float[]|null $queryEmbedding
     * @return array<int, array{chunk: array<string, mixed>, score: float, method: string}>
     */
    public static function retrieveRelevantChunks(
        string $query,
        array $chunks,
        string $projectId,
        string $chatbotId,
        int $topK = 3,
        ?array $queryEmbedding = null
    ): array {
        $scored = [];

        foreach ($chunks as $chunk) {
            if (($chunk['projectId'] ?? '') !== $projectId || ($chunk['chatbotId'] ?? '') !== $chatbotId) {
                continue;
            }
            $lexScore = self::lexicalSimilarity($query, (string) ($chunk['content'] ?? ''));
            $emb = $chunk['embedding'] ?? null;

            if ($queryEmbedding !== null && is_array($emb) && count($emb) === count($queryEmbedding)) {
                $vecScore = max(0.0, self::cosineSimilarity($queryEmbedding, $emb));
                $blended = round(($vecScore * 0.72) + ($lexScore * 0.28), 4);
                $scored[] = ['chunk' => $chunk, 'score' => $blended, 'method' => 'hybrid'];
            } else {
                $scored[] = ['chunk' => $chunk, 'score' => $lexScore, 'method' => 'lexical'];
            }
        }

        $filtered = array_values(array_filter(
            $scored,
            static fn (array $item): bool => $item['score'] >= 0.12
        ));

        usort($filtered, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        return array_slice($filtered, 0, $topK);
    }

    /**
     * Formatea un vector de floats al literal de pgvector: "[0.12,-0.34,...]"
     *
     * @param float[] $vector
     */
    public static function toPgVectorLiteral(array $vector): string
    {
        return '[' . implode(',', array_map(static fn (float|int $v): string => (string) (float) $v, $vector)) . ']';
    }
}
