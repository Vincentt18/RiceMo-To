<?php
declare(strict_types=1);

/**
 * How well the AI suggests recipes (RecipeSuggester), measured on the restaurant's own dishes.
 * For each dish with a recipe, the AI gets the dish name (and its menu description as the notes)
 * while that dish's real recipe is hidden from it, then the suggestion is scored against the real
 * one (RecipeEvaluation): right ingredients, how far off the amounts are, category and price.
 *
 *   php scripts/ai-recipe-eval.php                  every dish, with the AI service set in .env
 *   php scripts/ai-recipe-eval.php --limit=5        the first 5 dishes only
 *   php scripts/ai-recipe-eval.php --dish=pancit-canton
 *   php scripts/ai-recipe-eval.php --no-notes       the dish name only, no description
 *   php scripts/ai-recipe-eval.php --pause=3        wait 3 seconds between dishes (free-tier limits)
 *
 * To compare services, change AI_BASE_URL / AI_MODEL in .env and run it again. Results go to
 * var/ai-eval/: one CSV with every dish and one with the summary (both open in Excel). Each request
 * is also logged in ai_suggestions as feature "recipe-eval". Nothing else in the database changes.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/src/includes/bootstrap.php';

$usage = "Usage: php scripts/ai-recipe-eval.php [--limit=N] [--dish=SLUG] [--no-notes] [--pause=SECONDS]\n";
$options = ['limit' => null, 'dish' => null, 'notes' => true, 'pause' => 0.0];
foreach (array_slice(array_map('strval', (array)($_SERVER['argv'] ?? [])), 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        echo $usage;
        exit(0);
    } elseif ($arg === '--no-notes') {
        $options['notes'] = false;
    } elseif (preg_match('/^--limit=(\d+)$/', $arg, $m) === 1 && (int)$m[1] > 0) {
        $options['limit'] = (int)$m[1];
    } elseif (preg_match('/^--dish=([a-z0-9-]+)$/', $arg, $m) === 1) {
        $options['dish'] = $m[1];
    } elseif (preg_match('/^--pause=(\d+(?:\.\d+)?)$/', $arg, $m) === 1) {
        $options['pause'] = min(60.0, (float)$m[1]);
    } else {
        fwrite(STDERR, "Unknown option: {$arg}\n{$usage}");
        exit(2);
    }
}

try {
    $ai = AiClient::fromEnv();
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
if ($ai === null) {
    fwrite(STDERR, "AI is off: set AI_BASE_URL and AI_MODEL in .env first (see .env.example).\n");
    exit(1);
}

$pdo = db();
$dishes = $pdo->query('SELECT m.id, m.name, m.slug, m.description, m.price, m.category_id FROM menu_items m WHERE EXISTS (SELECT 1 FROM recipes r WHERE r.menu_item_id=m.id) ORDER BY m.id')->fetchAll();
if ($options['dish'] !== null) {
    $dishes = array_values(array_filter($dishes, static fn (array $dish): bool => $dish['slug'] === $options['dish']));
}
if ($options['limit'] !== null) {
    $dishes = array_slice($dishes, 0, $options['limit']);
}
if ($dishes === []) {
    fwrite(STDERR, "No dishes with a recipe to test.\n");
    exit(1);
}
$recipeStmt = $pdo->prepare('SELECT r.ingredient_id, r.quantity, i.name, i.unit FROM recipes r JOIN ingredients i ON i.id=r.ingredient_id WHERE r.menu_item_id=? ORDER BY i.name');
$describe = static fn (array $lines): string => implode('; ', array_map(static fn (array $line): string => "{$line['name']} " . rtrim(rtrim(number_format((float)$line['quantity'], 3, '.', ''), '0'), '.') . " {$line['unit']}", $lines));
$percent = static fn (?float $share): string => $share === null ? '—' : round($share * 100) . '%';

$suggester = new RecipeSuggester($pdo, $ai);
$started = date('Y-m-d H:i');
echo "AI recipe test: {$ai->label()}, " . count($dishes) . ' dish' . (count($dishes) === 1 ? '' : 'es') . ($options['notes'] ? ', name + description' : ', name only') . "\n\n";
printf("%-28s %6s %6s %7s %9s %6s %7s\n", 'Dish', 'Ingr.', 'Found', 'Amount', 'Category', 'Price', 'Time');

$results = [];
$rows = [];
foreach ($dishes as $index => $dish) {
    if ($index > 0 && $options['pause'] > 0) {
        usleep((int)($options['pause'] * 1e6));
    }
    $recipeStmt->execute([$dish['id']]);
    $realLines = $recipeStmt->fetchAll();
    $real = [];
    foreach ($realLines as $line) {
        $real[(int)$line['ingredient_id']] = (float)$line['quantity'];
    }
    $notes = $options['notes'] ? mb_substr(trim((string)$dish['description']), 0, 300) : '';
    $clock = hrtime(true);
    try {
        $suggestion = $suggester->suggest((string)$dish['name'], $notes, null, RecipeSuggester::EVAL_FEATURE);
        $suggested = [];
        foreach ($suggestion['recipe'] as $line) {
            $suggested[$line['ingredient_id']] = (float)$line['quantity'];
        }
        $scores = RecipeEvaluation::score($real, $suggested, $dish['category_id'] !== null ? (int)$dish['category_id'] : null, $suggestion['category_id'],
            (float)$dish['price'], $suggestion['price'] !== null ? (float)$suggestion['price'] : null);
        $result = ['status' => 'ok', 'duration_ms' => $suggestion['duration_ms'], 'scores' => $scores];
        $suggestedText = $describe(array_map(static fn (array $line): array => ['name' => $line['name'], 'quantity' => $line['quantity'], 'unit' => $line['unit']], $suggestion['recipe']));
        $error = '';
        $missing = implode('; ', $suggestion['missing']);
        $suggestedPrice = $suggestion['price'] ?? '';
    } catch (AiException $e) {
        $result = ['status' => 'failed', 'duration_ms' => (int)round((hrtime(true) - $clock) / 1e6), 'scores' => null];
        $scores = null;
        $suggestedText = $missing = $suggestedPrice = '';
        $error = $e->getMessage();
    }
    $results[] = $result;
    printf(
        "%-28s %6s %6s %7s %9s %6s %6.1fs\n",
        mb_strimwidth((string)$dish['name'], 0, 28, '…'),
        $scores ? $percent($scores['precision']) : 'FAIL',
        $scores ? $percent($scores['recall']) : '',
        $scores ? ($scores['amount_error'] === null ? '—' : '±' . $percent($scores['amount_error'])) : '',
        $scores ? ($scores['category_ok'] === null ? '—' : ($scores['category_ok'] ? 'right' : 'wrong')) : '',
        $scores ? ($scores['price_error'] === null ? '—' : '±' . $percent($scores['price_error'])) : '',
        $result['duration_ms'] / 1000,
    );
    $rows[] = [
        $dish['name'], $result['status'], $error,
        $scores ? round($scores['precision'], 3) : '', $scores ? round($scores['recall'], 3) : '', $scores ? round($scores['f1'], 3) : '',
        $scores && $scores['amount_error'] !== null ? round($scores['amount_error'], 3) : '',
        $scores && $scores['within_20'] !== null ? round($scores['within_20'], 3) : '',
        $scores && $scores['category_ok'] !== null ? ($scores['category_ok'] ? 'yes' : 'no') : '',
        (string)$dish['price'], $suggestedPrice,
        $scores && $scores['price_error'] !== null ? round($scores['price_error'], 3) : '',
        round($result['duration_ms'] / 1000, 2),
        $describe($realLines), $suggestedText, $missing,
    ];
}

$summary = RecipeEvaluation::summary($results);
echo "\nSummary ({$summary['answered']} of {$summary['dishes']} answered" . ($summary['failed'] ? ", {$summary['failed']} failed" : '') . ")\n";
echo '  Ingredients suggested that are right (precision): ' . $percent($summary['precision']) . "\n";
echo '  Real ingredients it found (recall):               ' . $percent($summary['recall']) . "\n";
echo '  F1 (both together):                               ' . $percent($summary['f1']) . "\n";
echo '  Amounts off by, on average:                       ' . ($summary['amount_error'] === null ? '—' : '±' . $percent($summary['amount_error'])) . "\n";
echo '  Amounts within 20% of the real one:               ' . $percent($summary['within_20']) . "\n";
echo '  Right category:                                   ' . $percent($summary['category_ok']) . "\n";
echo '  Price off by, on average:                         ' . ($summary['price_error'] === null ? '—' : '±' . $percent($summary['price_error'])) . "\n";
echo '  Average time per dish:                            ' . ($summary['seconds'] === null ? '—' : number_format($summary['seconds'], 1) . ' s') . "\n";

$dir = app_var_dir() . DIRECTORY_SEPARATOR . 'ai-eval';
if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
    fwrite(STDERR, "Could not create {$dir}\n");
    exit(1);
}
$base = $dir . DIRECTORY_SEPARATOR . date('Ymd-His') . '-' . trim((string)preg_replace('/[^A-Za-z0-9.]+/', '-', $ai->identity()['model']), '-');
$write = static function (string $file, array $header, array $lines): void {
    $handle = fopen($file, 'w');
    fwrite($handle, "\xEF\xBB\xBF"); // so Excel reads ₱ and accents
    fputcsv($handle, $header, ',', '"', '');
    foreach ($lines as $line) {
        fputcsv($handle, $line, ',', '"', '');
    }
    fclose($handle);
};
$write($base . '-dishes.csv', ['Dish', 'Status', 'Error', 'Precision', 'Recall', 'F1', 'Amount error', 'Within 20%', 'Right category', 'Real price', 'Suggested price', 'Price error', 'Seconds', 'Real recipe', 'Suggested recipe', 'Missing ingredients'], $rows);
$write($base . '-summary.csv', ['Date', 'Service', 'Model', 'Input', 'Dishes', 'Answered', 'Failed', 'Precision', 'Recall', 'F1', 'Amount error', 'Within 20%', 'Right category', 'Price error', 'Seconds per dish'], [[
    $started, $ai->identity()['provider'], $ai->identity()['model'], $options['notes'] ? 'name + description' : 'name only',
    $summary['dishes'], $summary['answered'], $summary['failed'],
    ...array_map(static fn (?float $value): string => $value === null ? '' : (string)round($value, 3), [
        $summary['precision'], $summary['recall'], $summary['f1'], $summary['amount_error'], $summary['within_20'], $summary['category_ok'], $summary['price_error'],
    ]),
    $summary['seconds'] === null ? '' : round($summary['seconds'], 2),
]]);
echo "\nSaved: {$base}-dishes.csv\n       {$base}-summary.csv\n";
