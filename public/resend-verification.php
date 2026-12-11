<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/includes/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /verify-email.php');
    exit;
}

$postedToken = (string)($_POST['csrf_token'] ?? '');
$sessionToken = (string)($_SESSION['csrf_token'] ?? '');
$email = filter_var(trim((string)($_POST['email'] ?? '')), FILTER_VALIDATE_EMAIL) ?: '';
if ($sessionToken === '' || $postedToken === '' || !hash_equals($sessionToken, $postedToken)) {
    $_SESSION['pending_verification_error'] = 'Your session expired. Please refresh the page and try again.';
} elseif ($email === '' || !is_account_email($email)) {
    $_SESSION['pending_verification_error'] = 'Enter a valid email address and try again.';
} else {
    $pdo = db();
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare(
            'SELECT id,name,email,is_active,email_verified_at FROM users WHERE email=? FOR UPDATE'
        );
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user && (int)$user['is_active'] && empty($user['email_verified_at'])) {
            (new EmailVerificationLimiter($pdo))->reserveSend($email);
            $code = create_email_verification($user, $pdo);
            $pdo->commit();
            try {
                send_account_verification_email($user, $code, $pdo);
            } catch (Throwable $mailError) {
                error_log('Verification email resend failed: ' . $mailError->getMessage());
            }
        } else {
            $pdo->commit();
        }
    } catch (EmailVerificationRateLimitException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Verification email resend failed: ' . $e->getMessage());
    }

    $_SESSION['pending_verification_email'] = $email;
    $_SESSION['pending_verification_notice'] = 'If an unverified account matches this address and the request is eligible, a new code will be sent. Check your inbox and spam folder.';
    $_SESSION['verification_resend_available_at'] = time() + 60;
}

header('Location: /verify-email.php');
exit;
