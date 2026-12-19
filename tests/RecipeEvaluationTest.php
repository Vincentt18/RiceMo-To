<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Scoring an AI recipe suggestion against the real recipe (RecipeEvaluation). */
final class RecipeEvaluationTest extends TestCase
{
    public function testAPerfectSuggestion(): void
    {
        $score = RecipeEvaluation::score([1 => 250.0, 2 => 130.0], [1 => 250.0, 2 => 130.0], 4, 4, 189.0, 189.0);
        self::assertSame(['precision' => 1.0, 'recall' => 1.0, 'f1' => 1.0, 'amount_error' => 0.0, 'within_20' => 1.0, 'category_ok' => true, 'price_error' => 0.0], $score);
    }

    public function testExtraMissingAndOffAmounts(): void
    {
        // Real: rice 250, chicken 180, packaging 1. Suggested: rice 300 (+20 %), chicken 90 (-50 %), egg 1 (extra).
        $score = RecipeEvaluation::score([1 => 250.0, 2 => 180.0, 3 => 1.0], [1 => 300.0, 2 => 90.0, 4 => 1.0], 2, 5, 169.0, 199.0);
        self::assertEqualsWithDelta(2 / 3, $score['precision'], 1e-9);
        self::assertEqualsWithDelta(2 / 3, $score['recall'], 1e-9);
        self::assertEqualsWithDelta(2 / 3, $score['f1'], 1e-9);
        self::assertEqualsWithDelta(0.35, $score['amount_error'], 1e-9);
        self::assertSame(0.5, $score['within_20'], 'Exactly 20 % off still counts as close');
        self::assertFalse($score['category_ok']);
        self::assertEqualsWithDelta(30 / 169, $score['price_error'], 1e-9);
    }

    public function testNothingRightOrNothingToCompare(): void
    {
        $score = RecipeEvaluation::score([1 => 250.0], [], null, 3, 100.0, null);
        self::assertSame([0.0, 0.0, 0.0, null, null, null, null], array_values($score));
    }

    public function testSummaryAveragesTheAnsweredDishesAndCountsFailures(): void
    {
        $summary = RecipeEvaluation::summary([
            ['status' => 'ok', 'duration_ms' => 2000, 'scores' => RecipeEvaluation::score([1 => 100.0], [1 => 100.0], 1, 1, 100.0, 100.0)],
            ['status' => 'ok', 'duration_ms' => 4000, 'scores' => RecipeEvaluation::score([1 => 100.0, 2 => 10.0], [1 => 150.0], 1, 2, 100.0, null)],
            ['status' => 'failed', 'duration_ms' => 6000, 'scores' => null],
        ]);
        self::assertSame([3, 2, 1], [$summary['dishes'], $summary['answered'], $summary['failed']]);
        self::assertSame(1.0, $summary['precision']);
        self::assertSame(0.75, $summary['recall']);
        self::assertSame(0.25, $summary['amount_error']);
        self::assertSame(0.5, $summary['within_20']);
        self::assertSame(0.5, $summary['category_ok']);
        self::assertSame(0.0, $summary['price_error'], 'Dishes without a suggested price are left out');
        self::assertSame(4.0, $summary['seconds']);
    }
}
