<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/includes/bootstrap.php';

// Sends the browser to Google's account chooser. Google returns to /auth/google-callback.php.
if (authenticated_user()) {
    header('Location: /index.php');
    exit;
}
if (!google_auth_enabled()) {
    $_SESSION['google_auth_error'] = 'Google sign-in is not available right now. Please use your email and password.';
    header('Location: /login.php');
    exit;
}
header('Cache-Control: no-store');
header('Location: ' . GoogleAuthService::begin($_SESSION));
exit;
