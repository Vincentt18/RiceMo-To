<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/includes/bootstrap.php';

// Google sends the browser back here with ?code=…&state=… (or ?error=… if the person cancelled).
header('Cache-Control: no-store');

$fail = static function (string $message): never {
    $_SESSION['google_auth_error'] = $message;
    header('Location: /login.php');
    exit;
};

if (!google_auth_enabled()) {
    $fail('Google sign-in is not available right now. Please use your email and password.');
}

try {
    $flow = GoogleAuthService::takeFlow($_SESSION, (string)($_GET['state'] ?? ''), time());
    $googleError = (string)($_GET['error'] ?? '');
    if ($googleError !== '') {
        $fail($googleError === 'access_denied'
            ? 'Google sign-in was cancelled.'
            : 'Google could not sign you in. Please try again.');
    }
    $code = (string)($_GET['code'] ?? '');
    if ($code === '' || strlen($code) > 512) {
        $fail('Google did not finish the sign-in. Please try again.');
    }

    $profile = GoogleAuthService::exchangeCode($code, $flow);
    $pdo = db();
    $user = GoogleAuthService::findAccount($pdo, $profile);
    if ($user) {
        unset($_SESSION['google_signup']);
        sign_in_and_redirect($user);
    }

    // New here: ask for the few details Google doesn't give us, and the policy consent.
    session_regenerate_id(true);
    $_SESSION['google_signup'] = $profile + ['expires' => time() + 1800];
    header('Location: /auth/google-complete.php');
    exit;
} catch (GoogleAuthException $e) {
    $fail($e->getMessage());
} catch (PDOException $e) {
    if ($e->getCode() === '42S22') {
        $fail('Google sign-in will be available after the site’s next update. Please use your email and password.');
    }
    report_error($e);
    $fail('Google sign-in is temporarily unavailable. Please use your email and password.');
} catch (Throwable $e) {
    report_error($e);
    $fail('Google sign-in is temporarily unavailable. Please use your email and password.');
}
