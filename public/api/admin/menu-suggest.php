<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';

// Admin → Menu → Add menu item → "Suggest with AI" (RecipeSuggester, AiClient).
//   POST {"name": "Lechon Kawali Bowl", "notes": "crispy pork belly, liver sauce"}
//   200: the suggestion (description, category_id, price, recipe lines, missing ingredients, warnings,
//        food cost) for the admin to review; nothing is saved.
//   503: AI is switched off on this site (no AI_BASE_URL / AI_MODEL in .env).
//   502: the AI service failed or sent something unusable (logged in ai_suggestions).
$admin = api_post_endpoint(['admin']);
$data = read_json();

$ai = AiClient::fromEnv();
if ($ai === null) {
    json_response(['error' => 'AI suggestions are turned off on this site. Fill in the dish by hand.'], 503);
}
$retryAfter = (new PublicApiRateLimiter(db()))->consume('ai-menu-suggest-' . (int)$admin['id'], client_ip(), 10);
if ($retryAfter !== null) {
    header('Retry-After: ' . $retryAfter);
    json_response(['error' => 'Too many suggestions in a minute. Wait a moment and try again.'], 429);
}

api_respond(static function () use ($admin, $data, $ai): array {
    try {
        return (new RecipeSuggester(db(), $ai))->suggest(
            is_string($data['name'] ?? null) ? $data['name'] : '',
            is_string($data['notes'] ?? null) ? $data['notes'] : '',
            (int)$admin['id'],
        );
    } catch (AiException $e) {
        json_response(['error' => 'The AI suggestion didn’t work this time. Try again, or fill in the dish by hand.'], 502);
    }
}, 'Could not get a suggestion');
