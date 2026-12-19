<?php
declare(strict_types=1);

/**
 * Scores an AI recipe suggestion against the real recipe (scripts/ai-recipe-eval.php).
 *
 * Per dish:
 *   precision      share of the suggested ingredients that the real recipe uses
 *   recall         share of the real recipe's ingredients the AI suggested
 *   f1             the two combined (harmonic mean)
 *   amount_error   average difference in amount for the ingredients it got right, as a share of
 *                  the real amount (0.2 = 20 % off)
 *   within_20      share of those ingredients whose amount is within 20 % of the real one
 *   category_ok    whether it chose the dish's real category (null when the dish has none)
 *   price_error    difference from the real price, as a share of it
 */
final class RecipeEvaluation
{
    /** An amount counts as close when it is within this share of the real one. */
    public const CLOSE = 0.2;

    /**
     * @param array<int, float> $real ingredient id => amount
     * @param array<int, float> $suggested ingredient id => amount
     * @return array{precision: float, recall: float, f1: float, amount_error: ?float, within_20: ?float, category_ok: ?bool, price_error: ?float}
     */
    public static function score(array $real, array $suggested, ?int $realCategory, ?int $suggestedCategory, float $realPrice, ?float $suggestedPrice): array
    {
        $matched = array_intersect_key($suggested, $real);
        $precision = $suggested === [] ? 0.0 : count($matched) / (float)count($suggested);
        $recall = $real === [] ? 0.0 : count($matched) / (float)count($real);
        $f1 = $precision + $recall > 0 ? 2 * $precision * $recall / ($precision + $recall) : 0.0;

        $errors = [];
        foreach ($matched as $ingredientId => $amount) {
            $errors[] = abs($amount - $real[$ingredientId]) / max($real[$ingredientId], 0.001);
        }
        return [
            'precision' => $precision,
            'recall' => $recall,
            'f1' => $f1,
            'amount_error' => $errors === [] ? null : array_sum($errors) / count($errors),
            'within_20' => $errors === [] ? null : count(array_filter($errors, static fn (float $error): bool => $error <= self::CLOSE + 1e-9)) / (float)count($errors),
            'category_ok' => $realCategory === null ? null : $realCategory === $suggestedCategory,
            'price_error' => $suggestedPrice === null || $realPrice <= 0 ? null : abs($suggestedPrice - $realPrice) / $realPrice,
        ];
    }

    /**
     * Averages over the dishes the AI answered, and how many failed.
     *
     * @param list<array{status: string, duration_ms: int, scores: ?array<string, float|bool|null>}> $results
     * @return array{dishes: int, answered: int, failed: int, precision: ?float, recall: ?float, f1: ?float, amount_error: ?float, within_20: ?float, category_ok: ?float, price_error: ?float, seconds: ?float}
     */
    public static function summary(array $results): array
    {
        $answered = array_values(array_filter($results, static fn (array $result): bool => $result['status'] === 'ok' && $result['scores'] !== null));
        $average = static function (string $key) use ($answered): ?float {
            $values = [];
            foreach ($answered as $result) {
                $value = $result['scores'][$key] ?? null;
                if ($value !== null) {
                    $values[] = is_bool($value) ? ($value ? 1.0 : 0.0) : (float)$value;
                }
            }
            return $values === [] ? null : array_sum($values) / count($values);
        };
        $durations = array_map(static fn (array $result): int => $result['duration_ms'], $results);
        return [
            'dishes' => count($results),
            'answered' => count($answered),
            'failed' => count($results) - count($answered),
            'precision' => $average('precision'),
            'recall' => $average('recall'),
            'f1' => $average('f1'),
            'amount_error' => $average('amount_error'),
            'within_20' => $average('within_20'),
            'category_ok' => $average('category_ok'),
            'price_error' => $average('price_error'),
            'seconds' => $durations === [] ? null : array_sum($durations) / (float)count($durations) / 1000,
        ];
    }
}
