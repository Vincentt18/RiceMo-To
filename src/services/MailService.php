<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;

final class MailService
{
    public static function isConfigured(): bool
    {
        $config = self::settings();
        return $config['host'] !== ''
            && $config['port'] >= 1
            && $config['port'] <= 65535
            && $config['username'] !== ''
            && $config['password'] !== ''
            && filter_var($config['from_address'], FILTER_VALIDATE_EMAIL) !== false
            && filter_var($config['reply_to_address'], FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function logoUrl(): string
    {
        $logoUrl = self::settings()['logo_url'];
        if (filter_var($logoUrl, FILTER_VALIDATE_URL) === false || strtolower((string)parse_url($logoUrl, PHP_URL_SCHEME)) !== 'https') {
            return '';
        }
        return $logoUrl;
    }

    public static function send(string $toEmail, string $toName, string $subject, string $textBody, ?string $htmlBody = null): void
    {
        $config = self::settings();
        if (!self::isConfigured()) {
            throw new RuntimeException('SMTP configuration is incomplete.');
        }
        if (filter_var($toEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('Invalid recipient email address.');
        }

        $mailer = new PHPMailer(true);
        $mailer->isSMTP();
        $mailer->Host = $config['host'];
        $mailer->SMTPAuth = true;
        $mailer->Username = $config['username'];
        $mailer->Password = $config['password'];
        $mailer->Port = $config['port'];
        $mailer->Timeout = 15;
        $mailer->SMTPDebug = 0;
        $mailer->SMTPSecure = $config['encryption'] === 'ssl'
            ? PHPMailer::ENCRYPTION_SMTPS
            : PHPMailer::ENCRYPTION_STARTTLS;
        $mailer->CharSet = PHPMailer::CHARSET_UTF8;
        $mailer->Encoding = PHPMailer::ENCODING_BASE64;
        $mailer->WordWrap = 78;
        $mailer->setFrom($config['from_address'], $config['from_name']);
        $mailer->addReplyTo($config['reply_to_address'], $config['reply_to_name']);
        $mailer->addAddress($toEmail, $toName);
        $mailer->Subject = $subject;
        $mailer->isHTML($htmlBody !== null);
        $mailer->Body = $htmlBody ?? $textBody;
        if ($htmlBody !== null) {
            $mailer->AltBody = $textBody;
        }

        try {
            $mailer->send();
        } catch (PHPMailerException $e) {
            throw new RuntimeException('SMTP delivery failed: ' . $e->getMessage(), 0, $e);
        }
    }

    private static function settings(): array
    {
        load_project_env();
        $localConfigPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'mail.php';
        $localConfig = is_file($localConfigPath) ? require $localConfigPath : [];
        if (!is_array($localConfig)) {
            throw new RuntimeException('The local mail config must return an array.');
        }

        $read = static function (string $key, string $environmentKey, string $default = '') use ($localConfig): string {
            $value = $localConfig[$key] ?? env_value($environmentKey);
            return $value === false || $value === null ? $default : trim((string)$value);
        };
        $encryption = strtolower($read('encryption', 'SMTP_ENCRYPTION', 'tls'));
        if (!in_array($encryption, ['tls', 'ssl'], true)) {
            throw new RuntimeException('SMTP encryption must be tls or ssl.');
        }

        return [
            'host' => $read('host', 'SMTP_HOST', 'smtp.gmail.com'),
            'port' => (int)$read('port', 'SMTP_PORT', '587'),
            'encryption' => $encryption,
            'username' => $read('username', 'SMTP_USER'),
            'password' => $read('password', 'SMTP_PASS'),
            'from_address' => $read('from_address', 'MAIL_FROM_ADDRESS', $read('username', 'SMTP_USER')),
            'from_name' => $read('from_name', 'MAIL_FROM_NAME', "Rice Mo'To"),
            'reply_to_address' => $read('reply_to_address', 'MAIL_REPLY_TO_ADDRESS', 'ricemoto.store@gmail.com'),
            'reply_to_name' => $read('reply_to_name', 'MAIL_REPLY_TO_NAME', "Rice Mo'To"),
            'logo_url' => $read('logo_url', 'MAIL_LOGO_URL'),
        ];
    }
}
