<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['error' => 'Method not allowed'], 405);
try {
    $pdo = db();
    $retryAfter = (new PublicApiRateLimiter($pdo))->consume(
        'chatbot',
        client_ip(),
        20
    );
    if ($retryAfter !== null) {
        header('Retry-After: ' . $retryAfter);
        json_response(['error' => 'Too many requests. Please wait a moment before trying again.'], 429);
    }
    $user = authenticated_user();
    $data = read_json();
    $message = trim((string)($data['message'] ?? ''));
    if ($message === '' || mb_strlen($message) > 500) json_response(['error' => 'Message must be 1–500 characters'], 422);
    $answer = (new ChatbotService($pdo))->answer($message, $user ? (int)$user['id'] : null);
    json_response($answer);
} catch (Throwable $e) {
    report_error($e);
    json_response(['error' => 'Chat service is temporarily unavailable'], 500);
}
