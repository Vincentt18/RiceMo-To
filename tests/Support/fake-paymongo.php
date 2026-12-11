<?php
declare(strict_types=1);

/**
 * A stand-in for the parts of the PayMongo API the site uses, run by the API tests on PHP's built-in
 * server (php -S 127.0.0.1:PORT tests/Support/fake-paymongo.php). Its state is a JSON file
 * (FAKE_PAYMONGO_STATE) that the tests also read and change, through FakePayMongo:
 *
 *   POST /v1/checkout_sessions        creates an unpaid session (amount from the single line item)
 *   GET  /v1/checkout_sessions/{id}   the session, with its payment once a test marked it paid
 *   POST /v1/refunds                  records a refund, or answers 400 while "fail_refunds" is on
 */
$stateFile = (string)getenv('FAKE_PAYMONGO_STATE');
$method = $_SERVER['REQUEST_METHOD'];
$path = (string)parse_url((string)$_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = json_decode((string)file_get_contents('php://input'), true);

$reply = static function (int $status, array $payload): never {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
};

$handle = fopen($stateFile, 'c+');
if ($handle === false || !flock($handle, LOCK_EX)) {
    $reply(500, ['errors' => [['detail' => 'Fake PayMongo state is unavailable']]]);
}
$state = json_decode((string)stream_get_contents($handle), true) ?: ['sessions' => [], 'refunds' => [], 'fail_refunds' => false, 'requests' => []];
$save = static function (array $state) use ($handle): void {
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    fflush($handle);
};

$state['requests'][] = ['method' => $method, 'path' => $path];
$auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
if (!str_starts_with($auth, 'Basic ') || !str_starts_with((string)base64_decode(substr($auth, 6)), 'sk_test_')) {
    $save($state);
    $reply(401, ['errors' => [['detail' => 'API key is missing or not a test key']]]);
}

$sessionView = static function (array $session): array {
    return ['data' => [
        'id' => $session['id'],
        'type' => 'checkout_session',
        'attributes' => [
            'checkout_url' => 'https://checkout.fake-paymongo.test/' . $session['id'],
            'reference_number' => $session['reference'],
            'payments' => $session['payments'],
        ],
    ]];
};

if ($method === 'POST' && $path === '/v1/checkout_sessions') {
    $attributes = $body['data']['attributes'] ?? [];
    $id = 'cs_' . bin2hex(random_bytes(12));
    $state['sessions'][$id] = [
        'id' => $id,
        'amount' => (int)($attributes['line_items'][0]['amount'] ?? 0),
        'reference' => (string)($attributes['reference_number'] ?? ''),
        'payments' => [],
    ];
    $save($state);
    $reply(200, $sessionView($state['sessions'][$id]));
}

if ($method === 'GET' && preg_match('#^/v1/checkout_sessions/(cs_[A-Za-z0-9]+)$#', $path, $match) === 1) {
    $session = $state['sessions'][$match[1]] ?? null;
    $save($state);
    if ($session === null) {
        $reply(404, ['errors' => [['detail' => 'No such checkout session']]]);
    }
    $reply(200, $sessionView($session));
}

if ($method === 'POST' && $path === '/v1/refunds') {
    $attributes = $body['data']['attributes'] ?? [];
    if (!empty($state['fail_refunds'])) {
        $save($state);
        $reply(400, ['errors' => [['detail' => 'Refunds are switched off in this test']]]);
    }
    $refund = ['id' => 'ref_' . bin2hex(random_bytes(8)), 'payment_id' => (string)($attributes['payment_id'] ?? ''), 'amount' => (int)($attributes['amount'] ?? 0)];
    $state['refunds'][] = $refund;
    $save($state);
    $reply(200, ['data' => ['id' => $refund['id'], 'type' => 'refund', 'attributes' => $refund]]);
}

$save($state);
$reply(404, ['errors' => [['detail' => "Fake PayMongo has no {$method} {$path}"]]]);
