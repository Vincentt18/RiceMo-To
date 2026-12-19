<?php
declare(strict_types=1);

/**
 * scripts/ai-recipe-eval.php: the AI recipe accuracy test, run against the test database and the
 * fake AI service (tests/Support/fake-ai.php).
 */
final class AiRecipeEvalScriptTest extends ApiTestCase
{
    public function testScoresEachDishAgainstItsHiddenRecipeAndSavesTheResults(): void
    {
        // Tapsilog Supreme exactly right; Chicken Inasal Bowl with rice 20 % off, packaging missing,
        // an extra egg and the wrong category; then the service fails for Crispy Porksilog.
        $this->ai->reply(['description' => 'x', 'category' => 'Sizzling & Silog', 'price' => 189, 'missing_ingredients' => [], 'recipe' => [
            ['ingredient' => 'Rice', 'quantity' => 250], ['ingredient' => 'Beef', 'quantity' => 130],
            ['ingredient' => 'Egg', 'quantity' => 1], ['ingredient' => 'Packaging', 'quantity' => 1],
        ]]);
        $this->ai->reply(['description' => 'x', 'category' => 'Spicy Specials', 'price' => 199, 'missing_ingredients' => [], 'recipe' => [
            ['ingredient' => 'Rice', 'quantity' => 300], ['ingredient' => 'Chicken', 'quantity' => 180], ['ingredient' => 'Egg', 'quantity' => 1],
        ]]);
        $this->ai->fail(500);

        [$code, $output] = $this->runScript(['--limit=3']);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('AI recipe test: 127.0.0.1 · fake-chef, 3 dishes, name + description', $output);
        self::assertMatchesRegularExpression('/Tapsilog Supreme\s+100%\s+100%\s+±0%\s+right\s+±0%/', $output);
        self::assertMatchesRegularExpression('/Chicken Inasal Bowl\s+67%\s+67%\s+±10%\s+wrong\s+±18%/', $output);
        self::assertMatchesRegularExpression('/Crispy Porksilog\s+FAIL/', $output);
        self::assertStringContainsString('Summary (2 of 3 answered, 1 failed)', $output);
        self::assertMatchesRegularExpression('/\(precision\):\s+83%/', $output);
        self::assertMatchesRegularExpression('/within 20% of the real one:\s+100%/', $output);
        self::assertMatchesRegularExpression('/Right category:\s+50%/', $output);

        // The AI never saw the recipe it was asked for; the description went along as the notes.
        $prompt = $this->ai->requests()[0]['body']['messages'][1]['content'];
        self::assertStringContainsString('Dish to add: Tapsilog Supreme', $prompt);
        self::assertStringContainsString("Owner's notes: Tender beef tapa, garlic rice and a golden egg.", $prompt);
        self::assertStringNotContainsString('- Tapsilog Supreme (', $prompt);

        self::assertSame(1, preg_match('/Saved: (\S+-dishes\.csv)/', $output, $match));
        $dishes = array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''), file($match[1], FILE_IGNORE_NEW_LINES));
        self::assertCount(4, $dishes);
        self::assertSame(['Chicken Inasal Bowl', 'ok', '', '0.667', '0.667', '0.667', '0.1', '1', 'no'], array_slice($dishes[2], 0, 9));
        self::assertSame('Chicken 180 grams; Packaging 1 pcs; Rice 250 grams', $dishes[2][13]);
        self::assertSame('Crispy Porksilog', $dishes[3][0]);
        self::assertSame('failed', $dishes[3][1]);
        $summary = array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''), file(str_replace('-dishes.csv', '-summary.csv', $match[1]), FILE_IGNORE_NEW_LINES));
        self::assertSame(['127.0.0.1', 'fake-chef', 'name + description', '3', '2', '1'], array_slice($summary[1], 1, 6));

        self::assertSame(3, $this->rowCount('ai_suggestions', "feature='recipe-eval' AND requested_by IS NULL"));
        self::assertSame(0, $this->rowCount('ai_suggestions', "feature='recipe'"), 'Test runs are kept apart from real use');
    }

    public function testOneDishByNameOnlyAndBadOptions(): void
    {
        $this->ai->reply(['description' => '', 'category' => '', 'price' => 0, 'missing_ingredients' => [], 'recipe' => [['ingredient' => 'Noodles', 'quantity' => 180]]]);
        [$code, $output] = $this->runScript(['--dish=pancit-canton', '--no-notes']);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('1 dish, name only', $output);
        self::assertStringNotContainsString("Owner's notes", $this->ai->requests()[0]['body']['messages'][1]['content']);

        [$code, $output] = $this->runScript(['--limit=zero']);
        self::assertSame(2, $code);
        self::assertStringContainsString('Unknown option: --limit=zero', $output);
        [$code, $output] = $this->runScript(['--dish=no-such-dish']);
        self::assertSame(1, $code);
        self::assertStringContainsString('No dishes with a recipe', $output);
    }

    /**
     * Runs the script with the test site's settings (database, fake AI, var folder).
     *
     * @param list<string> $args
     * @return array{0: int, 1: string} exit code and everything it printed
     */
    private function runScript(array $args): array
    {
        $settings = [];
        foreach (file($this->env->dir . DIRECTORY_SEPARATOR . 'test.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            [$key, $value] = explode('=', $line, 2);
            $settings[$key] = $value;
        }
        $environment = array_merge(getenv(), $settings, [
            'RICE_MOTO_ENV_FILE' => $this->env->dir . DIRECTORY_SEPARATOR . 'test.env',
            'RICE_MOTO_VAR_DIR' => $this->env->dir . DIRECTORY_SEPARATOR . 'var',
        ]);
        $process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/scripts/ai-recipe-eval.php', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2), $environment);
        self::assertIsResource($process);
        $output = (string)stream_get_contents($pipes[1]) . (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $output];
    }
}
