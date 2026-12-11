<?php
declare(strict_types=1);

/**
 * Logs an unexpected error and tells the owner: database outages through the uptime
 * "down / recovered" emails, everything else through ErrorAlertService (at most one
 * email every 15 minutes). Use it in catch blocks instead of error_log((string)$e).
 */
function report_error(Throwable $error): void
{
    error_log((string)$error);
    if (is_database_unavailable($error)) {
        if (class_exists('UptimeAlertService')) UptimeAlertService::databaseUnavailable();
        return;
    }
    ErrorAlertService::report($error);
}

function is_database_unavailable(Throwable $error): bool
{
    if ($error instanceof DatabaseUnavailableException) {
        return true;
    }
    if (!$error instanceof PDOException) {
        return false;
    }

    $state = (string)$error->getCode();
    $driverCode = (int)($error->errorInfo[1] ?? 0);
    return str_starts_with($state, '08')
        || in_array($driverCode, [1045, 2002, 2003, 2005, 2006, 2013, 2055], true);
}

function is_database_error(Throwable $error): bool
{
    return $error instanceof DatabaseUnavailableException || $error instanceof PDOException;
}

function register_application_error_handlers(): void
{
    if (ob_get_level() === 0 && !headers_sent()) {
        ob_start();
    }

    set_exception_handler(static function (Throwable $error): void {
        error_log((string)$error);
        $databaseUnavailable = is_database_unavailable($error);
        if ($databaseUnavailable && class_exists('UptimeAlertService')) {
            UptimeAlertService::databaseUnavailable();
        } elseif (!$databaseUnavailable) {
            ErrorAlertService::report($error);
        }
        emit_application_error(is_database_error($error) ? 503 : 500);
    });

    register_shutdown_function(static function (): void {
        $error = error_get_last();
        if ($error === null || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
            return;
        }

        error_log(sprintf(
            'Fatal PHP error: %s in %s:%d',
            $error['message'],
            $error['file'],
            $error['line']
        ));
        ErrorAlertService::report(sprintf('Fatal PHP error: %s in %s:%d', $error['message'], basename((string)$error['file']), $error['line']));
        emit_application_error(500);
    });
}

function emit_application_error(int $status): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (!headers_sent()) {
        http_response_code($status);
        header('Cache-Control: no-store');
        if ($status === 503) {
            header('Retry-After: 30');
        }
    }

    $message = $status === 503
        ? 'Our service is temporarily unavailable. Please try again in a few minutes.'
        : 'Something went wrong. Please try again shortly.';
    $path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    $accept = (string)($_SERVER['HTTP_ACCEPT'] ?? '');
    if (str_starts_with($path, '/api/') || $path === '/health.php' || str_contains($accept, 'application/json')) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
    }
    $title = $status === 503 ? 'Temporarily unavailable' : 'Something went wrong';
    // The error can happen before bootstrap.php has loaded asset_url().
    $asset = static fn(string $path): string => function_exists('asset_url') ? asset_url($path) : $path;
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="theme-color" content="#18181b"><title>'
        . $title
        . ' — Rice Mo’To</title><link rel="stylesheet" href="' . htmlspecialchars($asset('/assets/css/tailwind.css'), ENT_QUOTES) . '"><link rel="stylesheet" href="' . htmlspecialchars($asset('/assets/css/app.css'), ENT_QUOTES) . '"></head><body class="min-h-screen bg-stone-50 text-zinc-900"><main class="mx-auto flex min-h-screen max-w-xl flex-col justify-center px-6 py-16"><p class="text-sm font-bold uppercase tracking-widest text-amber-700">Rice Mo’To</p><h1 class="mt-3 font-display text-4xl font-extrabold">'
        . $title
        . '</h1><p class="mt-4 leading-7 text-zinc-600">'
        . $message
        . '</p><a class="primary-button mt-8 w-fit" href="/">Try again</a></main></body></html>';
    exit;
}
