<?php
declare(strict_types=1);

final class EmailVerificationRateLimitException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly int $retryAfterSeconds
    ) {
        parent::__construct('Verification code request limit reached.');
    }
}

final class EmailVerificationLimiter
{
    private const MAX_FAILED_ATTEMPTS = 5;
    private const RESEND_COOLDOWN_SECONDS = 60;
    private const MAX_SENDS_PER_DAY = 5;

    public function __construct(private PDO $pdo) {}

    public function reserveSend(string $email): void
    {
        $this->requireTransaction();
        $row = $this->lockRow($email);
        $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));

        if ($row['last_sent_at'] !== null) {
            $lastSent = new DateTimeImmutable((string)$row['last_sent_at'], new DateTimeZone('Asia/Manila'));
            $remaining = self::RESEND_COOLDOWN_SECONDS - ($now->getTimestamp() - $lastSent->getTimestamp());
            if ($remaining > 0) {
                throw new EmailVerificationRateLimitException('cooldown', $remaining);
            }
        }

        $today = $now->format('Y-m-d');
        $sendCount = $row['send_date'] === $today ? (int)$row['send_count'] : 0;
        if ($sendCount >= self::MAX_SENDS_PER_DAY) {
            $tomorrow = $now->modify('tomorrow')->setTime(0, 0);
            throw new EmailVerificationRateLimitException('daily', $tomorrow->getTimestamp() - $now->getTimestamp());
        }

        $stmt = $this->pdo->prepare(
            'UPDATE email_verification_limits SET failed_attempts=0,send_count=?,send_date=?,last_sent_at=? WHERE email_hash=?'
        );
        $stmt->execute([$sendCount + 1, $today, $now->format('Y-m-d H:i:s'), $this->emailHash($email)]);
    }

    public function recordFailure(string $email): int
    {
        $this->requireTransaction();
        $row = $this->lockRow($email);
        $attempts = min(self::MAX_FAILED_ATTEMPTS, (int)$row['failed_attempts'] + 1);
        $stmt = $this->pdo->prepare('UPDATE email_verification_limits SET failed_attempts=? WHERE email_hash=?');
        $stmt->execute([$attempts, $this->emailHash($email)]);
        return $attempts;
    }

    public function clearFailures(string $email): void
    {
        $this->requireTransaction();
        $stmt = $this->pdo->prepare('UPDATE email_verification_limits SET failed_attempts=0 WHERE email_hash=?');
        $stmt->execute([$this->emailHash($email)]);
    }

    private function lockRow(string $email): array
    {
        $emailHash = $this->emailHash($email);
        $insert = $this->pdo->prepare('INSERT IGNORE INTO email_verification_limits (email_hash) VALUES (?)');
        $insert->execute([$emailHash]);
        $select = $this->pdo->prepare(
            'SELECT failed_attempts,send_count,send_date,last_sent_at FROM email_verification_limits WHERE email_hash=? FOR UPDATE'
        );
        $select->execute([$emailHash]);
        $row = $select->fetch();
        if (!$row) {
            throw new RuntimeException('Verification rate-limit state could not be loaded.');
        }
        return $row;
    }

    private function emailHash(string $email): string
    {
        return hash_hmac('sha256', strtolower(trim($email)), verification_code_hash_key());
    }

    private function requireTransaction(): void
    {
        if (!$this->pdo->inTransaction()) {
            throw new LogicException('Verification limits must be updated within a database transaction.');
        }
    }
}
