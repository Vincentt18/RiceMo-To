<?php
declare(strict_types=1);

/**
 * Emails the admin when the live site hits a server error.
 *
 * At most one email every 15 minutes: errors in between are counted and the count goes in
 * the next email, so a broken page can't flood the inbox. Database outages have their own
 * "down / recovered" emails (UptimeAlertService), so they are not repeated here.
 *
 * Recipient: ERROR_ALERT_EMAIL, or UPTIME_ALERT_EMAIL when that isn't set. Nothing is sent
 * when neither is set, or when email (SMTP) isn't configured. Personal details (email
 * addresses, phone numbers) are blanked out of the message.
 */
final class ErrorAlertService
{
    public const INTERVAL_SECONDS = 900;

    public static function report(Throwable|string $error): void
    {
        try {
            $recipient = self::recipient();
            if ($recipient === null) return;
            $pending = self::claimSendSlot(time());
            if ($pending === null) return; // inside the quiet period: counted for the next email

            require_once __DIR__ . '/MailService.php';
            if (!MailService::isConfigured()) return;
            $path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
            $body = self::summary($error, $path !== '' ? $path : '(command line)', (string)($_SERVER['REQUEST_METHOD'] ?? 'CLI'), $pending, new DateTimeImmutable());
            MailService::send($recipient, 'Rice Mo’To owner', 'Rice Mo’To: server error on ' . ($path !== '' ? $path : 'the site'), $body);
        } catch (Throwable $alertError) {
            // Never let the alert itself break the page; and don't alert about the alert.
            error_log('Error alert email failed: ' . $alertError->getMessage());
        }
    }

    /** The email text. Pure, so it can be tested. */
    public static function summary(Throwable|string $error, string $path, string $method, int $earlierErrors, DateTimeImmutable $at): string
    {
        if ($error instanceof Throwable) {
            $type = $error::class;
            $message = $error->getMessage();
            $where = self::relativePath($error->getFile()) . ':' . $error->getLine();
        } else {
            $type = 'PHP error';
            $message = $error;
            $where = '';
        }
        $message = self::redact(mb_substr(trim($message), 0, 600));
        $lines = [
            'The Rice Mo’To site had a server error. Visitors saw a “Something went wrong” message.',
            '',
            'When:   ' . $at->format('M j, Y g:i:s A'),
            'Page:   ' . strtoupper($method) . ' ' . $path,
            'Error:  ' . $type,
            'Detail: ' . ($message !== '' ? $message : '(no message)'),
        ];
        if ($where !== '') $lines[] = 'Where:  ' . $where;
        if ($earlierErrors > 0) {
            $lines[] = '';
            $lines[] = sprintf('There %s also %d more %s since the last alert email.', $earlierErrors === 1 ? 'was' : 'were', $earlierErrors, $earlierErrors === 1 ? 'error' : 'errors');
        }
        $lines[] = '';
        $lines[] = 'The full details are in the server error log. You get at most one of these emails every ' . intdiv(self::INTERVAL_SECONDS, 60) . ' minutes.';
        return implode("\n", $lines);
    }

    /** Blanks out email addresses and phone-like numbers. */
    public static function redact(string $text): string
    {
        $text = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[email]', $text) ?? $text;
        return preg_replace('/\+?\d[\d \-]{8,}\d/', '[number]', $text) ?? $text;
    }

    /**
     * Decides whether this error may send an email now. Returns the number of errors counted
     * since the last email (and starts a new quiet period), or null when it's too soon.
     * Pure decision, tested in tests/error_alert_test.php.
     * @param array{last_sent?:int,suppressed?:int} $state
     * @return array{0:?int,1:array{last_sent:int,suppressed:int}}
     */
    public static function decide(array $state, int $now): array
    {
        $lastSent = (int)($state['last_sent'] ?? 0);
        $suppressed = (int)($state['suppressed'] ?? 0);
        if ($lastSent > 0 && $now - $lastSent < self::INTERVAL_SECONDS && $now >= $lastSent) {
            return [null, ['last_sent' => $lastSent, 'suppressed' => $suppressed + 1]];
        }
        return [$suppressed, ['last_sent' => $now, 'suppressed' => 0]];
    }

    private static function recipient(): ?string
    {
        if (!function_exists('env_value')) return null;
        foreach (['ERROR_ALERT_EMAIL', 'UPTIME_ALERT_EMAIL'] as $key) {
            $value = trim((string)env_value($key));
            if ($value !== '' && filter_var($value, FILTER_VALIDATE_EMAIL) !== false) return $value;
        }
        return null;
    }

    /** File-based (not the database, which may be what failed). Locked so parallel errors count correctly. */
    private static function claimSendSlot(int $now): ?int
    {
        $directory = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'log';
        if (!is_dir($directory) && !@mkdir($directory, 0750, true) && !is_dir($directory)) return null;
        $handle = @fopen($directory . DIRECTORY_SEPARATOR . 'error-alerts.json', 'c+');
        if ($handle === false) return null; // can't keep count: better no email than a flood
        try {
            if (!flock($handle, LOCK_EX)) return null;
            $state = json_decode((string)stream_get_contents($handle), true);
            [$pending, $next] = self::decide(is_array($state) ? $state : [], $now);
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string)json_encode($next));
            fflush($handle);
            flock($handle, LOCK_UN);
            return $pending;
        } finally {
            fclose($handle);
        }
    }

    private static function relativePath(string $file): string
    {
        $root = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;
        return str_starts_with($file, $root) ? str_replace('\\', '/', substr($file, strlen($root))) : basename($file);
    }
}
