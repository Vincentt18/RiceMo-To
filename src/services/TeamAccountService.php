<?php
declare(strict_types=1);

/**
 * Team accounts made by an admin: staff, riders and admins get a temporary password,
 * which they must replace with their own the first time they sign in.
 * The temporary password is shown to the admin once and never stored in plain text.
 */
final class TeamAccountService
{
    /** Roles a team account can be created with. */
    public const ROLES = ['staff' => 'Staff', 'rider' => 'Rider', 'admin' => 'Admin'];
    /** Every role an account can have. */
    public const ALL_ROLES = ['customer', 'staff', 'rider', 'admin'];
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

    /**
     * Gives any account (customers too) a role and turns its access on or off, and signs it out
     * everywhere. Refused: removing your own admin access, leaving no active admin, and taking a
     * rider off duty while they carry deliveries, since those orders could then never be completed.
     *
     * @throws InvalidArgumentException|DomainException with a message safe to show; nothing is saved
     */
    public function updateAccess(int $adminId, int $userId, string $role, bool $active): void
    {
        if ($userId < 1 || !in_array($role, self::ALL_ROLES, true)) {
            throw new InvalidArgumentException('Select a valid account and role.');
        }
        if ($userId === $adminId && ($role !== 'admin' || !$active)) {
            throw new DomainException('You cannot remove your own administrator access.');
        }
        Transaction::run($this->pdo, function () use ($adminId, $userId, $role, $active): void {
            $stmt = $this->pdo->prepare('SELECT role,is_active FROM users WHERE id=? FOR UPDATE');
            $stmt->execute([$userId]);
            $existing = $stmt->fetch();
            if (!$existing) {
                throw new DomainException('Account not found.');
            }
            if ($existing['role'] === 'admin' && (!(int)$existing['is_active'] || $role !== 'admin' || !$active)) {
                $admins = $this->pdo->query("SELECT id FROM users WHERE role='admin' AND is_active=1 FOR UPDATE")->fetchAll();
                if (count($admins) <= 1) {
                    throw new DomainException('At least one active administrator must remain.');
                }
            }
            if ($existing['role'] === 'rider' && ($role !== 'rider' || !$active)) {
                $carrying = $this->pdo->prepare("SELECT COUNT(*) FROM orders WHERE rider_id=? AND status='out_for_delivery'");
                $carrying->execute([$userId]);
                $count = (int)$carrying->fetchColumn();
                if ($count > 0) {
                    throw new DomainException('This rider is carrying ' . $count . ' ' . ($count === 1 ? 'delivery' : 'deliveries')
                        . '. Reassign ' . ($count === 1 ? 'it' : 'them') . ' on the kitchen board first, then try again.');
                }
            }
            $activeFlag = $active ? 1 : 0;
            $this->pdo->prepare('UPDATE users SET role=?,is_active=?,auth_version=auth_version+1 WHERE id=?')->execute([$role, $activeFlag, $userId]);
            $this->pdo->prepare("INSERT INTO activity_logs (user_id,action,entity_type,entity_id,details_json) VALUES (?,'user_updated','user',?,JSON_OBJECT('role',?,'active',?))")
                ->execute([$adminId, $userId, $role, $activeFlag]);
        });
    }

    /**
     * One page of accounts: admins, staff, riders, then customers, each by name. $search matches
     * name, email or phone (% and _ literally); $role is one of ALL_ROLES or 'all'. A page past the
     * end gives the last page.
     *
     * @return array{accounts: list<array<string, mixed>>, total: int, page: int, pages: int}
     */
    public function listAccounts(string $search, string $role, int $page, int $perPage = 50): array
    {
        $where = [];
        $params = [];
        if (in_array($role, self::ALL_ROLES, true)) {
            $where[] = 'role=?';
            $params[] = $role;
        }
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $where[] = '(name LIKE ? OR email LIKE ? OR phone LIKE ?)';
            array_push($params, $like, $like, $like);
        }
        $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $count = $this->pdo->prepare("SELECT COUNT(*) FROM users $whereSql");
        $count->execute($params);
        $total = (int)$count->fetchColumn();
        $pages = max(1, (int)ceil($total / $perPage));
        $page = min(max(1, $page), $pages);

        $stmt = $this->pdo->prepare("SELECT id,name,email,phone,role,is_active,created_at FROM users $whereSql
            ORDER BY FIELD(role,'admin','staff','rider','customer'),name,id LIMIT " . $perPage . ' OFFSET ' . (($page - 1) * $perPage));
        $stmt->execute($params);
        return ['accounts' => $stmt->fetchAll(), 'total' => $total, 'page' => $page, 'pages' => $pages];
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
