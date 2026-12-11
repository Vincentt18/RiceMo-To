<?php
declare(strict_types=1);

final class LoginAttemptLimiter
{
    private const WINDOW_MINUTES = 15;
    private const EMAIL_ATTEMPT_LIMIT = 5;
    private const IP_ATTEMPT_LIMIT = 20;

    public function __construct(private PDO $pdo) {}

    public function isBlocked(string $email, string $ip): bool
    {
        $pairStmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM login_attempts WHERE email_hash=? AND ip_hash=? AND attempted_at>=DATE_SUB(NOW(), INTERVAL ' . self::WINDOW_MINUTES . ' MINUTE)'
        );
        $pairStmt->execute([$this->emailHash($email), $this->ipHash($ip)]);
        if ((int)$pairStmt->fetchColumn() >= self::EMAIL_ATTEMPT_LIMIT) {
            return true;
        }

        $ipStmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM login_attempts WHERE ip_hash=? AND attempted_at>=DATE_SUB(NOW(), INTERVAL ' . self::WINDOW_MINUTES . ' MINUTE)'
        );
        $ipStmt->execute([$this->ipHash($ip)]);
        return (int)$ipStmt->fetchColumn() >= self::IP_ATTEMPT_LIMIT;
    }

    public function recordFailure(string $email, string $ip): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO login_attempts (email_hash,ip_hash) VALUES (?,?)');
        $stmt->execute([$this->emailHash($email), $this->ipHash($ip)]);
        $this->pdo->exec('DELETE FROM login_attempts WHERE attempted_at<DATE_SUB(NOW(), INTERVAL 1 DAY)');
    }

    public function clearEmail(string $email): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM login_attempts WHERE email_hash=?');
        $stmt->execute([$this->emailHash($email)]);
    }

    public function clearPair(string $email, string $ip): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM login_attempts WHERE email_hash=? AND ip_hash=?');
        $stmt->execute([$this->emailHash($email), $this->ipHash($ip)]);
    }

    private function emailHash(string $email): string
    {
        return hash('sha256', 'email:' . strtolower(trim($email)));
    }

    private function ipHash(string $ip): string
    {
        $ip = trim($ip);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            $identity = 'unknown';
        } else {
            $packedIp = inet_pton($ip);
            $identity = is_string($packedIp) ? bin2hex($packedIp) : strtolower($ip);
        }
        return hash('sha256', 'ip:' . $identity);
    }
}
