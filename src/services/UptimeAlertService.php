<?php
declare(strict_types=1);

final class UptimeAlertService
{
    public static function databaseUnavailable(): void
    {
        self::transition('down');
    }

    public static function databaseAvailable(): void
    {
        self::transition('up');
    }

    private static function transition(string $status): void
    {
        $logDirectory = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'log';
        if (!is_dir($logDirectory) && !mkdir($logDirectory, 0750, true) && !is_dir($logDirectory)) {
            error_log('Unable to create the uptime state directory.');
            return;
        }

        $statePath = $logDirectory . DIRECTORY_SEPARATOR . 'uptime-state.txt';
        $lock = fopen($statePath . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            error_log('Unable to lock the uptime state file.');
            return;
        }

        try {
            $previous = '';
            if (is_file($statePath)) {
                $state = file_get_contents($statePath);
                if ($state === false) {
                    error_log('Unable to read the uptime state file.');
                    return;
                }
                $previous = trim($state);
            }
            if ($previous === $status) {
                return;
            }
            if (file_put_contents($statePath, $status, LOCK_EX) === false) {
                error_log('Unable to update the uptime state file.');
                return;
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        if ($previous === '' && $status === 'up') {
            return;
        }
        $recipient = trim((string)env_value('UPTIME_ALERT_EMAIL'));
        if (filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
            error_log('Uptime email alert skipped: configure UPTIME_ALERT_EMAIL.');
            return;
        }

        $subject = $status === 'down'
            ? 'Rice Mo’To uptime alert: database unavailable'
            : 'Rice Mo’To uptime alert: service recovered';
        $body = $status === 'down'
            ? 'The Rice Mo’To application could not connect to its database. The site is returning a temporary-unavailability response.'
            : 'The Rice Mo’To application database connection has recovered.';
        $body .= "\n\nDetected at " . date(DATE_ATOM) . '.';

        try {
            require_once __DIR__ . '/MailService.php';
            MailService::send($recipient, 'Rice Mo’To monitoring', $subject, $body);
        } catch (Throwable $error) {
            error_log('Uptime email alert failed: ' . (string)$error);
        }
    }
}
