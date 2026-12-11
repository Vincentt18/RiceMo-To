<?php
declare(strict_types=1);

/**
 * Team accounts made by an admin: staff, riders and admins get a temporary password,
 * which they must replace with their own the first time they sign in.
 * The temporary password is shown to the admin once and never stored in plain text.
 */
final class TeamAccountService
{
    public const ROLES = ['staff' => 'Staff', 'rider' => 'Rider', 'admin' => 'Admin'];
    /** No look-alike characters (0/O, 1/l/I), so it can be read out or copied by hand. */
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';

    public function __construct(private PDO $pdo)
    {
    }

    /** @return array{id:int,name:string,email:string,role:string,password:string} */
    public function create(int $adminId, string $name, string $email, string $phone, string $role): array
    {
        [$name, $email, $phone, $role] = self::validate($name, $email, $phone, $role);
        $password = self::temporaryPassword();

        $this->pdo->beginTransaction();
        try {
            $exists = $this->pdo->prepare('SELECT id FROM users WHERE email=? FOR UPDATE');
            $exists->execute([$email]);
            if ($exists->fetchColumn() !== false) {
                throw new DomainException('An account with that email already exists. Search for it below and change its role instead.');
            }
            // Verified straight away (an admin is vouching for them). New riders start Offline until they time in.
            $this->pdo->prepare('INSERT INTO users (name, email, phone, password_hash, role, is_active, rider_online, email_verified_at, must_change_password)
                VALUES (?, ?, ?, ?, ?, 1, ?, NOW(), 1)')
                ->execute([$name, $email, $phone, password_hash($password, PASSWORD_DEFAULT), $role, $role === 'rider' ? 0 : 1]);
            $id = (int)$this->pdo->lastInsertId();
            $this->pdo->prepare("INSERT INTO activity_logs (user_id, action, entity_type, entity_id, details_json) VALUES (?, 'team_member_created', 'user', ?, JSON_OBJECT('role', ?))")
                ->execute([$adminId, $id, $role]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if ($e instanceof PDOException && $e->getCode() === '23000') {
                throw new DomainException('An account with that email already exists. Search for it below and change its role instead.');
            }
            throw $e;
        }
        return ['id' => $id, 'name' => $name, 'email' => $email, 'role' => $role, 'password' => $password];
    }

    /**
     * New temporary password for a team member who forgot theirs. Signs them out everywhere.
     * @return array{id:int,name:string,email:string,role:string,password:string}
     */
    public function resetPassword(int $adminId, int $userId): array
    {
        if ($userId === $adminId) {
            throw new DomainException('Change your own password on your Profile page.');
        }
        $password = self::temporaryPassword();
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare('SELECT id, name, email, role FROM users WHERE id=? FOR UPDATE');
            $stmt->execute([$userId]);
            $account = $stmt->fetch();
            if (!$account) throw new DomainException('That account no longer exists.');
            if (!isset(self::ROLES[$account['role']])) {
                throw new DomainException('Customers reset their own password with “Forgot password” on the sign-in page.');
            }
            $this->pdo->prepare('UPDATE users SET password_hash=?, must_change_password=1, auth_version=auth_version+1 WHERE id=?')
                ->execute([password_hash($password, PASSWORD_DEFAULT), $userId]);
            $this->pdo->prepare("INSERT INTO activity_logs (user_id, action, entity_type, entity_id, details_json) VALUES (?, 'team_password_reset', 'user', ?, NULL)")
                ->execute([$adminId, $userId]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
        return ['id' => $userId, 'name' => (string)$account['name'], 'email' => (string)$account['email'], 'role' => (string)$account['role'], 'password' => $password];
    }

    /** @return array{0:string,1:string,2:?string,3:string} name, email, phone (or null), role */
    public static function validate(string $name, string $email, string $phone, string $role): array
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '' || mb_strlen($name) > 120) throw new InvalidArgumentException('Enter their name (up to 120 characters).');
        $email = strtolower(trim($email));
        if (strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) throw new InvalidArgumentException('Enter a valid email address. They will sign in with it.');
        $phone = trim($phone);
        $phone = $phone === '' ? null : CheckoutQuoteService::normalizePhilippinePhone($phone);
        if (!isset(self::ROLES[$role])) throw new InvalidArgumentException('Choose Staff, Rider or Admin.');
        return [$name, $email, $phone, $role];
    }

    /** e.g. "Kq7m-Xt3P-a9Hw": 12 random characters (about 69 bits), in groups of 4. */
    public static function temporaryPassword(): string
    {
        $last = strlen(self::ALPHABET) - 1;
        $characters = '';
        for ($i = 0; $i < 12; $i++) {
            $characters .= self::ALPHABET[random_int(0, $last)];
        }
        return implode('-', str_split($characters, 4));
    }
}
