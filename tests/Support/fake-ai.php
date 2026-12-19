<?php
declare(strict_types=1);

/**
 * A stand-in for an "OpenAI-compatible" AI service (AiClient), run by the API tests on PHP's built-in
 * server (php -S 127.0.0.1:PORT tests/Support/fake-ai.php). Its state is a JSON file (FAKE_AI_STATE)
 * that the tests also read and change, through FakeAi:
 *
 *   POST /v1/chat/completions   answers with the next queued reply (or HTTP 500 when none is queued),
 *                               and records the request so tests can check what was sent
 */
$stateFile = (string)getenv('FAKE_AI_STATE');
$path = (string)parse_url((string)$_SERVER['REQUEST_URI'], PHP_URL_PATH);
$reply = static function (int $status, array $payload): never {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
};
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $path !== '/v1/chat/completions') {
    $reply(404, ['error' => ['message' => 'Not found']]);
}

$handle = fopen($stateFile, 'c+');
if ($handle === false || !flock($handle, LOCK_EX)) {
    $reply(500, ['error' => ['message' => 'Fake AI state is unavailable']]);
}
$state = json_decode((string)stream_get_contents($handle), true) ?: ['replies' => [], 'requests' => []];
$state['requests'][] = [
    'authorization' => (string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''),
    'body' => json_decode((string)file_get_contents('php://input'), true),
];
$next = array_shift($state['replies']);
ftruncate($handle, 0);
rewind($handle);
fwrite($handle, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
fflush($handle);
flock($handle, LOCK_UN);
fclose($handle);

if (!is_array($next)) {
    $reply(500, ['error' => ['message' => 'No reply queued in the fake AI']]);
}
if (($next['status'] ?? 200) !== 200) {
    $reply((int)$next['status'], ['error' => ['message' => (string)($next['message'] ?? 'Fake failure')]]);
}
$reply(200, [
    'id' => 'chatcmpl-fake',
    'object' => 'chat.completion',
    'model' => 'fake-chef',
    'choices' => [['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => (string)$next['content']]]],
]);
