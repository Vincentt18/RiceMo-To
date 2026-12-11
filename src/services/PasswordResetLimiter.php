<?php
declare(strict_types=1);

final class PasswordResetRateLimitException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly int $retryAfterSeconds
    ) {
        parent::__construct('Password reset request limit reached.');
    }
}

final class PasswordResetLimiter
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
                throw new PasswordResetRateLimitException('cooldown', $remaining);
            }
        }

        $today = $now->format('Y-m-d');
        $sendCount = $row['send_date'] === $today ? (int)$row['send_count'] : 0;
        if ($sendCount >= self::MAX_SENDS_PER_DAY) {
            $tomorrow = $now->modify('tomorrow')->setTime(0, 0);
            throw new PasswordResetRateLimitException('daily', $tomorrow->getTimestamp() - $now->getTimestamp());
        }

        $stmt = $this->pdo->prepare(
            'UPDATE password_reset_codes SET send_count=?,send_date=?,last_sent_at=? WHERE email_hash=?'
        );
        $stmt->execute([$sendCount + 1, $today, $now->format('Y-m-d H:i:s'), $this->emailHash($email)]);
    }

    public function storeCode(string $email, string $codeHash, DateTimeImmutable $expiresAt): void
    {
        $this->requireTransaction();
        $stmt = $this->pdo->prepare(
            'UPDATE password_reset_codes SET code_hash=?,expires_at=?,failed_attempts=0 WHERE email_hash=?'
        );
        $stmt->execute([$codeHash, $expiresAt->format('Y-m-d H:i:s'), $this->emailHash($email)]);
    }

    public function lock(string $email): array
    {
        $this->requireTransaction();
        return $this->lockRow($email);
    }

    public function recordFailure(string $email): int
    {
        $this->requireTransaction();
        $row = $this->lockRow($email);
        $attempts = min(self::MAX_FAILED_ATTEMPTS, (int)$row['failed_attempts'] + 1);
        $stmt = $this->pdo->prepare(
            'UPDATE password_reset_codes SET failed_attempts=?,code_hash=?,expires_at=? WHERE email_hash=?'
        );
        $stmt->execute([
            $attempts,
            $attempts >= self::MAX_FAILED_ATTEMPTS ? null : $row['code_hash'],
            $attempts >= self::MAX_FAILED_ATTEMPTS ? null : $row['expires_at'],
            $this->emailHash($email),
        ]);
        return $attempts;
    }

    public function invalidate(string $email, bool $clearFailures = true): void
    {
        $this->requireTransaction();
        $sql = $clearFailures
            ? 'UPDATE password_reset_codes SET code_hash=NULL,expires_at=NULL,failed_attempts=0 WHERE email_hash=?'
            : 'UPDATE password_reset_codes SET code_hash=NULL,expires_at=NULL WHERE email_hash=?';
        $this->pdo->prepare($sql)->execute([$this->emailHash($email)]);
    }

    private function lockRow(string $email): array
    {
        $emailHash = $this->emailHash($email);
        $this->pdo->prepare('INSERT IGNORE INTO password_reset_codes (email_hash) VALUES (?)')->execute([$emailHash]);
        $stmt = $this->pdo->prepare('SELECT * FROM password_reset_codes WHERE email_hash=? FOR UPDATE');
        $stmt->execute([$emailHash]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new RuntimeException('Password reset state could not be loaded.');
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
            throw new LogicException('Password reset state must be updated within a database transaction.');
        }
    }
}
