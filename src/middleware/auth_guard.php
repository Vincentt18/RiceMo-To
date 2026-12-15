<?php
declare(strict_types=1);

/**
 * True for an address accounts may use: any provider, valid syntax, a dotted domain
 * (so "name@localhost" is refused) and no longer than the users.email column (190).
 */
function is_account_email(string $email): bool
{
    return strlen($email) <= 190
        && filter_var($email, FILTER_VALIDATE_EMAIL) !== false
        && (bool)preg_match('/@[^@\s]+\.[a-z]{2,}$/i', $email);
}

function request_is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    if ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443) {
        return true;
    }
    // Shared hosts (e.g. InfinityFree) terminate TLS at a front proxy.
    if (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
        return true;
    }
    return strtolower(trim((string)env_value('APP_HTTPS'))) === 'true';
}

/**
 * The client's IP for rate limiting. X-Forwarded-For is honoured only when the
 * direct peer is listed in TRUSTED_PROXIES (comma-separated IPs), so clients
 * cannot spoof their address. With no trusted proxies this is REMOTE_ADDR.
 */
function client_ip(): string
{
    load_project_env();
    $remote = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    $trusted = array_values(array_filter(array_map('trim', explode(',', (string)env_value('TRUSTED_PROXIES')))));
    if ($remote === '' || !$trusted || !in_array($remote, $trusted, true)) {
        return $remote;
    }
    $forwarded = array_map('trim', explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')));
    // Walk from the nearest hop outward; the first untrusted address is the client.
    foreach (array_reverse($forwarded) as $hop) {
        if (filter_var($hop, FILTER_VALIDATE_IP) === false) {
            break;
        }
        if (!in_array($hop, $trusted, true)) {
            return $hop;
        }
    }
    return $remote;
}

/** Minutes a kitchen (staff) or rider sign-in survives without activity: one shift by default. */
const SHIFT_IDLE_MINUTES_DEFAULT = 720;
/** Minutes customers and admins stay signed in without activity. */
const STANDARD_IDLE_MINUTES = 30;

/**
 * Seconds of inactivity before this role is signed out. Kitchen tablets and rider phones sit idle
 * between orders, so staff and riders get a shift-long limit (STAFF_IDLE_TIMEOUT_MINUTES, 30-1440,
 * default 720 = 12 hours). Admins and customers keep 30 minutes: an admin account can change
 * prices, staff and refunds, so use a staff account on a shared kitchen device.
 */
function session_idle_seconds(string $role): int
{
    if (!in_array($role, ['staff', 'rider'], true)) {
        return STANDARD_IDLE_MINUTES * 60;
    }
    load_project_env();
    $minutes = filter_var(env_value('STAFF_IDLE_TIMEOUT_MINUTES'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 30, 'max_range' => 1440]]);
    return ($minutes === false ? SHIFT_IDLE_MINUTES_DEFAULT : $minutes) * 60;
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    // Session files must outlive the longest idle limit (24 h max), or PHP's cleanup would end a
    // kitchen sign-in early. A private folder keeps other sites' shorter cleanup off our sessions.
    $sessionDir = app_var_dir() . '/sessions';
    if ((is_dir($sessionDir) || @mkdir($sessionDir, 0700, true)) && is_writable($sessionDir)) {
        session_save_path($sessionDir);
        ini_set('session.gc_maxlifetime', '86400');
    }
    session_set_cookie_params([
        'httponly' => true,
        'secure' => request_is_https(),
        'samesite' => 'Lax',
    ]);
    session_start();
}

function current_user(bool $touchActivity = true): ?array
{
    if (!isset($_SESSION['user']) || !is_array($_SESSION['user'])) {
        return null;
    }

    $lastActivity = filter_var($_SESSION['last_activity_at'] ?? null, FILTER_VALIDATE_INT);
    $role = (string)($_SESSION['user']['role'] ?? '');
    if ($lastActivity === false || $lastActivity < time() - session_idle_seconds($role)) {
        unset($_SESSION['user'], $_SESSION['last_activity_at']);
        session_regenerate_id(true);
        return null;
    }

    if ($touchActivity) $_SESSION['last_activity_at'] = time();
    return $_SESSION['user'];
}

/**
 * The signed-in account, fresh from the database, with must_change_password and staff_position
 * (StaffAccess). On an older database still missing one of those columns, a missing
 * must_change_password counts as 0 and a missing staff_position as 'all', so sign-in keeps working
 * until the migration runs.
 */
function fetch_session_account(int $userId): array|false
{
    static $columnSets = [
        'must_change_password,staff_position',
        "must_change_password,'all' AS staff_position",
        "0 AS must_change_password,'all' AS staff_position",
    ];
    while ($columnSets) {
        try {
            $stmt = db()->prepare('SELECT id,name,email,phone,role,is_active,auth_version,' . $columnSets[0] . ' FROM users WHERE id=?');
            $stmt->execute([$userId]);
            return $stmt->fetch();
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S22' || count($columnSets) === 1) throw $e; // only "unknown column"
            array_shift($columnSets);
        }
    }
    return false;
}

/** True while a team member is still on the temporary password an admin gave them. */
function must_change_password(array $user): bool
{
    return (int)($user['must_change_password'] ?? 0) === 1;
}

/** Starts a signed-in session (password or Google) and sends the user to their home page. */
function sign_in_and_redirect(array $user): never
{
    session_regenerate_id(true);
    $_SESSION['user'] = [
        'id' => (int)$user['id'],
        'name' => (string)$user['name'],
        'email' => (string)$user['email'],
        'phone' => $user['phone'] ?? null,
        'role' => (string)$user['role'],
        'auth_version' => (int)$user['auth_version'],
    ];
    $_SESSION['last_activity_at'] = time();
    $dest = ['admin' => '/admin/dashboard.php', 'staff' => '/staff/kitchen-board.php', 'rider' => '/rider/deliveries.php', 'customer' => '/index.php'];
    $returnTo = $_SESSION['auth_return_to'] ?? null;
    unset($_SESSION['auth_return_to']);
    $next = in_array($returnTo, ['/profile.php', '/customer/orders.php'], true)
        ? $returnTo
        : ($dest[$user['role']] ?? '/index.php');
    header('Location: ' . $next);
    exit;
}

function authenticated_user(bool $touchActivity = true): ?array
{
    $sessionUser = current_user($touchActivity);
    if (!$sessionUser) {
        return null;
    }
    $user = fetch_session_account((int)$sessionUser['id']);
    if (
        !$user
        || !(int)$user['is_active']
        || !isset($sessionUser['auth_version'])
        || (int)$sessionUser['auth_version'] !== (int)$user['auth_version']
    ) {
        unset($_SESSION['user']);
        session_regenerate_id(true);
        return null;
    }

    unset($user['is_active']);
    $_SESSION['user'] = $user;
    return $user;
}

function require_role(array $roles): array
{
    $user = authenticated_user();
    if (!$user) {
        header('Location: /login.php');
        exit;
    }
    // A temporary password from an admin must be replaced before anything else opens.
    if (must_change_password($user) && parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) !== '/profile.php') {
        header('Location: /profile.php?welcome=1');
        exit;
    }
    if (!in_array($user['role'] ?? '', $roles, true)) {
        http_response_code(403);
        // Explain who is signed in and where they can go, instead of a bare "Forbidden".
        $forbiddenUser = $user;
        require __DIR__ . '/../includes/forbidden-page.php';
        exit;
    }
    return $user;
}

function require_api_role(array $roles, bool $touchActivity = true): array
{
    $user = authenticated_user($touchActivity);
    if (!$user || !in_array($user['role'] ?? '', $roles, true)) {
        http_response_code($user ? 403 : 401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => $user ? 'Forbidden' : 'Authentication required']);
        exit;
    }
    if (must_change_password($user)) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Set your own password on your Profile page first.', 'password_change_required' => true]);
        exit;
    }
    return $user;
}

/**
 * A page only some staff positions may use (StaffAccess): staff without $ability see the "no
 * access" page with a reason. Call after require_role().
 * @param array<string, mixed> $user
 */
function require_staff_ability(array $user, string $ability): void
{
    if (StaffAccess::can($user, $ability)) {
        return;
    }
    http_response_code(403);
    $forbiddenUser = $user;
    $forbiddenReason = StaffAccess::refusal($ability);
    require __DIR__ . '/../includes/forbidden-page.php';
    exit;
}

/**
 * The API version of require_staff_ability(): 403 {"error"} for staff without $ability.
 * @param array<string, mixed> $user
 */
function require_api_ability(array $user, string $ability): void
{
    if (!StaffAccess::can($user, $ability)) {
        json_response(['error' => StaffAccess::refusal($ability)], 403);
    }
}
function verify_csrf(): void
{
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
    if (!isset($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string)$token)) {
        $message = 'Your session has expired. Please refresh the page and try again.';
        if (request_wants_json()) {
            // Same shape as every other API error, so the page shows this message instead of a generic failure.
            http_response_code(419);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo json_encode(['error' => $message, 'code' => 'session_expired']);
            exit;
        }
        http_response_code(419);
        header('Content-Type: text/plain; charset=utf-8');
        exit($message);
    }
}

/** True for API calls (anything under /api/, or a request that sent the token header or asked for JSON). */
function request_wants_json(): bool
{
    $path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    return str_starts_with($path, '/api/')
        || str_contains($path, '/public/api/')
        || isset($_SERVER['HTTP_X_CSRF_TOKEN'])
        || str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}
