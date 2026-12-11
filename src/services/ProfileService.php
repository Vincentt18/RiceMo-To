<?php
declare(strict_types=1);

/**
 * Your profile: name and phone, order update emails (customers) and changing your password.
 * The page keeps the session in step; this class only reads and writes the account.
 *
 * Forms that are checked field by field return their errors as [field => message] (empty when
 * saved), so the page can show every problem at once next to its field.
 */
final class ProfileService
{
    /** Fewest characters (not bytes) a password may have. */
    public const MIN_PASSWORD_LENGTH = 10;
    private const MAX_NAME_BYTES = 120;

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Saves a trimmed name and a normalized Philippine phone (blank: none).
     *
     * @return array{name: string, phone: string, errors: array<string, string>}
     *   name and phone as cleaned up, to show again; errors by field (name, phone), empty when saved.
     */
    public function updateDetails(int $userId, string $name, string $phone): array
    {
        $name = trim($name);
        $phone = trim($phone);
        $errors = [];
        if ($name === '') {
            $errors['name'] = 'Enter your name.';
        } elseif (strlen($name) > self::MAX_NAME_BYTES) {
            $errors['name'] = 'Your name must be 120 characters or fewer.';
        }
        if ($phone !== '') {
            try {
                $phone = CheckoutQuoteService::normalizePhilippinePhone($phone);
            } catch (InvalidArgumentException $e) {
                $errors['phone'] = $e->getMessage();
            }
        }
        if (!$errors) {
            $this->pdo->prepare('UPDATE users SET name=?,phone=? WHERE id=?')->execute([$name, $phone !== '' ? $phone : null, $userId]);
        }
        return ['name' => $name, 'phone' => $phone, 'errors' => $errors];
    }

    /** @throws InvalidArgumentException while the database has no order_emails column yet */
    public function setOrderEmails(int $userId, bool $wanted): void
    {
        try {
            $this->pdo->prepare('UPDATE users SET order_emails=? WHERE id=?')->execute([$wanted ? 1 : 0, $userId]);
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S22') {
                throw $e;
            }
            throw new InvalidArgumentException('This setting will be available after the site’s next update.');
        }
    }

    /** Order update emails are on unless turned off (and on for older databases without the setting). */
    public function wantsOrderEmails(int $userId): bool
    {
        try {
            $stmt = $this->pdo->prepare('SELECT order_emails FROM users WHERE id=?');
            $stmt->execute([$userId]);
            return (int)$stmt->fetchColumn() === 1;
        } catch (Throwable) {
            return true;
        }
    }

    /** Accounts made with "Continue with Google" have no password until they set one with "Forgot password". */
    public function hasPassword(int $userId): bool
    {
        try {
            $stmt = $this->pdo->prepare('SELECT password_hash IS NOT NULL FROM users WHERE id=?');
            $stmt->execute([$userId]);
            return (bool)$stmt->fetchColumn();
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * Replaces the password of an active account after checking the current one, and signs the
     * account out everywhere else (auth_version). $endTemporaryPassword: the account was on a temporary
     * password from an admin (must_change_password), which this replaces.
     *
     * @return array<string, string> errors by field (current_password, new_password, confirm_password); empty when saved
     */
    public function changePassword(int $userId, string $currentPassword, string $newPassword, string $confirmPassword, bool $endTemporaryPassword = false): array
    {
        $errors = [];
        if ($currentPassword === '') {
            $errors['current_password'] = 'Enter your current password.';
        }
        if (preg_match_all('/./us', $newPassword) < self::MIN_PASSWORD_LENGTH) {
            $errors['new_password'] = 'Use at least 10 characters.';
        }
        if (!hash_equals($newPassword, $confirmPassword)) {
            $errors['confirm_password'] = 'The new passwords do not match.';
        }
        if ($errors) {
            return $errors;
        }

        return Transaction::run($this->pdo, function () use ($userId, $currentPassword, $newPassword, $endTemporaryPassword): array {
            $stmt = $this->pdo->prepare('SELECT password_hash,is_active FROM users WHERE id=? FOR UPDATE');
            $stmt->execute([$userId]);
            $account = $stmt->fetch();
            if (!$account || !(int)$account['is_active'] || !is_string($account['password_hash']) || !password_verify($currentPassword, $account['password_hash'])) {
                return ['current_password' => 'Your current password is incorrect.'];
            }
            if (password_verify($newPassword, $account['password_hash'])) {
                return ['new_password' => 'Choose a new password that is different from your current one.'];
            }
            $this->pdo->prepare('UPDATE users SET password_hash=?,auth_version=auth_version+1 WHERE id=?')
                ->execute([password_hash($newPassword, PASSWORD_DEFAULT), $userId]);
            // Only then: older databases have no must_change_password column.
            if ($endTemporaryPassword) {
                $this->pdo->prepare('UPDATE users SET must_change_password=0 WHERE id=?')->execute([$userId]);
            }
            return [];
        });
    }
}
