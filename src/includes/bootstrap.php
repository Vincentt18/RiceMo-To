<?php
declare(strict_types=1);
// Classes in src/services and src/models load on first use (Composer classmap). After adding a
// class file there, run "composer dump-autoload" (the deploy build does this for you).
require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/error_handling.php';
register_application_error_handlers();
configure_php_error_logging();
require_once __DIR__ . '/../middleware/auth_guard.php';
require_once __DIR__ . '/http_client.php';
require_once __DIR__ . '/service_helpers.php';
require_once __DIR__ . '/assets.php';
date_default_timezone_set('Asia/Manila');

function payment_sandbox_enabled(): bool
{
    load_project_env();
    if (strtolower(trim((string)env_value('APP_ENV'))) !== 'development') {
        return false;
    }

    $enabled = env_value('PAYMENT_SANDBOX_ENABLED');
    return $enabled !== false && filter_var($enabled, FILTER_VALIDATE_BOOLEAN) === true;
}

function h(string|int|float|null $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csp_nonce(): string
{
    static $nonce = null;
    if ($nonce === null) {
        $nonce = base64_encode(random_bytes(18));
    }
    return $nonce;
}

function configure_security_headers(): void
{
    load_project_env();
    $nonce = csp_nonce();
    $policy = implode('; ', [
        "default-src 'self'",
        "base-uri 'self'",
        "object-src 'none'",
        "frame-ancestors 'self'",
        "form-action 'self'",
        "script-src 'self' 'nonce-" . $nonce . "' https://cdn.jsdelivr.net",
        "script-src-attr 'none'",
        "style-src 'self' 'nonce-" . $nonce . "' https://fonts.googleapis.com",
        "style-src-attr 'unsafe-inline'",
        "font-src 'self' data: https://fonts.gstatic.com",
        "img-src 'self' data: blob: https:",
        "connect-src 'self' https://fonts.googleapis.com https://fonts.gstatic.com https://nominatim.openstreetmap.org",
        "worker-src 'self' blob:",
    ]);
    header('Content-Security-Policy: ' . $policy);

    $httpsEnabled = filter_var(env_value('APP_HTTPS') ?: 'false', FILTER_VALIDATE_BOOLEAN)
        || (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off');
    if ($httpsEnabled) {
        header('Strict-Transport-Security: max-age=31536000');
    }
}

function json_response(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function read_json(): array
{
    $data = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($data)) {
        json_response(['error' => 'A valid JSON request body is required'], 400);
    }
    return $data;
}

require_once __DIR__ . '/api.php';
require_once __DIR__ . '/mail_verification.php';
require_once __DIR__ . '/store_hours.php';
require_once __DIR__ . '/legal_policies.php';
require_once __DIR__ . '/faq.php';
require_once __DIR__ . '/map_config.php';
require_once __DIR__ . '/js_modules.php';
configure_security_headers();
