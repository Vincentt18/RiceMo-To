<?php
declare(strict_types=1);

function app_base_url(): string
{
    load_project_env();

    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ($host !== '') {
        $scheme = request_is_https() ? 'https' : 'http';
        $scriptName = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
        $dir = str_replace('\\', '/', dirname($scriptName));
        $dir = rtrim($dir, '/');
        if ($dir === '.' || $dir === '/') {
            $dir = '';
        }
        return $scheme . '://' . $host . $dir;
    }

    $configured = trim((string)(env_value('APP_URL') ?: ''));
    if ($configured !== '') {
        return rtrim($configured, '/');
    }

    return 'http://localhost';
}

function smtp_is_configured(): bool
{
    return MailService::isConfigured();
}

function verification_code_hash_key(): string
{
    load_project_env();
    $key = trim((string)(env_value('VERIFICATION_CODE_HMAC_KEY') ?: ''));
    if (strlen($key) < 32) {
        throw new RuntimeException('VERIFICATION_CODE_HMAC_KEY must contain at least 32 characters.');
    }
    return $key;
}

function verification_code_hash(string $code): string
{
    return hash_hmac('sha256', $code, verification_code_hash_key());
}

function create_email_verification(array $user, PDO $pdo): string
{
    $code = (string)random_int(100000, 999999);
    $hash = verification_code_hash($code);
    $expiresAt = (new DateTimeImmutable('+15 minutes'))->format('Y-m-d H:i:s');

    $stmt = $pdo->prepare('UPDATE users SET verification_token_hash = ?, verification_token_expires_at = ?, email_verified_at = NULL WHERE id = ?');
    $stmt->execute([$hash, $expiresAt, (int)$user['id']]);

    return $code;
}

function send_account_verification_email(array $user, string $code, PDO $pdo): void
{
    $name = trim((string)($user['name'] ?? ''));
    $email = (string)$user['email'];
    $footer = $pdo->query('SELECT address, business_hours, contact_email FROM store_settings WHERE id=1')->fetch();
    if (!$footer) {
        throw new RuntimeException('Store email footer settings are unavailable.');
    }

    $subject = "Your Rice Mo'To verification code";
    $text = "Your Rice Mo'To verification code is: {$code}\n"
        . "This code expires in 15 minutes.\n"
        . "If you did not request this, you can ignore this email.";
    $html = EmailTemplate::render(
        'Verify your email',
        'Your code expires in 15 minutes.',
        EmailTemplate::verificationContent($name, $code),
        $footer,
        MailService::logoUrl()
    );

    MailService::send($email, $name, $subject, $text, $html);
}

function send_account_verified_email(array $user, PDO $pdo): void
{
    $name = trim((string)($user['name'] ?? ''));
    $email = trim((string)($user['email'] ?? ''));
    if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        throw new RuntimeException('Invalid recipient email address for verification confirmation.');
    }

    $footer = $pdo->query('SELECT address, business_hours, contact_email FROM store_settings WHERE id=1')->fetch();
    if (!$footer) {
        throw new RuntimeException('Store email footer settings are unavailable.');
    }

    $loginUrl = rtrim(app_base_url(), '/') . '/login.php';
    $subject = "Your Account in Rice Mo'To has been verified.";
    $text = "Hi {$name},\n\n"
        . "Good news! Your account in Rice Mo'To has been verified.\n\n"
        . "Your email address ({$email}) is now active and verified, and you can sign in anytime to browse our menu, place orders, and track your deliveries.\n\n"
        . "Sign in to Rice Mo'To: {$loginUrl}\n\n"
        . "Thank you for choosing Rice Mo'To!\n"
        . "— Rice Mo'To Team (ricemoto.store@gmail.com)";
    $html = EmailTemplate::render(
        'Your account is verified',
        'Your Rice Mo’To account is now active and verified.',
        EmailTemplate::accountVerifiedContent($name, $email, $loginUrl),
        $footer,
        MailService::logoUrl()
    );

    MailService::send($email, $name, $subject, $text, $html);
}

function send_password_reset_email(array $user, string $code, PDO $pdo): void
{
    $name = trim((string)($user['name'] ?? ''));
    $email = (string)$user['email'];
    $footer = $pdo->query('SELECT address, business_hours, contact_email FROM store_settings WHERE id=1')->fetch();
    if (!$footer) {
        throw new RuntimeException('Store email footer settings are unavailable.');
    }

    $subject = "Your Rice Mo'To password reset code";
    $text = "Your Rice Mo'To password reset code is: {$code}\n"
        . "This code expires in 15 minutes.\n"
        . "If you did not request a password reset, you can safely ignore this email.";
    $html = EmailTemplate::render(
        'Reset your password',
        'Your password reset code expires in 15 minutes.',
        EmailTemplate::passwordResetContent($name, $code),
        $footer,
        MailService::logoUrl()
    );

    MailService::send($email, $name, $subject, $text, $html);
}
