<?php
declare(strict_types=1);

final class GoogleAuthException extends RuntimeException {}

/**
 * "Continue with Google" for sign-in and sign-up (OpenID Connect, authorization-code flow with PKCE).
 * The browser is sent to Google and back to /auth/google-callback.php; the code is exchanged
 * server-to-server, so no Google script runs on our pages and the CSP stays unchanged.
 * Off until GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET are set.
 */
final class GoogleAuthService
{
    public const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    public const ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];
    public const STATE_TTL = 600;

    public static function clientId(): string
    {
        load_project_env();
        return trim((string)env_value('GOOGLE_CLIENT_ID'));
    }

    public static function clientSecret(): string
    {
        load_project_env();
        return trim((string)env_value('GOOGLE_CLIENT_SECRET'));
    }

    public static function enabled(): bool
    {
        return self::clientId() !== '' && self::clientSecret() !== '' && function_exists('curl_init');
    }

    public static function redirectUri(): string
    {
        return site_root_url() . '/auth/google-callback.php';
    }

    /** Starts a sign-in: remembers state, nonce and PKCE verifier in the session and returns Google's URL. */
    public static function begin(array &$session): string
    {
        $flow = [
            'state' => self::randomToken(),
            'nonce' => self::randomToken(),
            'verifier' => self::randomToken(48),
            'created' => time(),
        ];
        $session['google_oauth'] = $flow;
        return self::authorizationUrl($flow['state'], $flow['nonce'], $flow['verifier'], self::clientId(), self::redirectUri());
    }

    public static function authorizationUrl(string $state, string $nonce, string $verifier, string $clientId, string $redirectUri): string
    {
        return self::AUTH_URL . '?' . http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::codeChallenge($verifier),
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public static function codeChallenge(string $verifier): string
    {
        return self::base64UrlEncode(hash('sha256', $verifier, true));
    }

    /** Checks the returned state against the one saved by begin(); each state works once. */
    public static function takeFlow(array &$session, string $returnedState, int $now): array
    {
        $flow = $session['google_oauth'] ?? null;
        unset($session['google_oauth']);
        if (!is_array($flow) || !is_string($flow['state'] ?? null) || $returnedState === ''
            || !hash_equals($flow['state'], $returnedState)) {
            throw new GoogleAuthException('That Google sign-in link has expired. Please try again.');
        }
        if ($now - (int)($flow['created'] ?? 0) > self::STATE_TTL) {
            throw new GoogleAuthException('The Google sign-in took too long. Please try again.');
        }
        return $flow;
    }

    /** Exchanges the code for an ID token and returns its checked profile: sub, email, name. */
    public static function exchangeCode(string $code, array $flow): array
    {
        $response = self::post(self::TOKEN_URL, [
            'code' => $code,
            'client_id' => self::clientId(),
            'client_secret' => self::clientSecret(),
            'redirect_uri' => self::redirectUri(),
            'grant_type' => 'authorization_code',
            'code_verifier' => (string)$flow['verifier'],
        ]);
        $idToken = $response['id_token'] ?? null;
        if (!is_string($idToken)) {
            throw new RuntimeException('Google token response had no id_token: ' . (string)($response['error'] ?? 'unknown'));
        }
        // The token came straight from Google over TLS, so its signature needs no separate check
        // (OpenID Connect Core 3.1.3.7); its claims are still verified.
        return self::validateClaims(self::decodeIdToken($idToken), self::clientId(), (string)$flow['nonce'], time());
    }

    public static function decodeIdToken(string $jwt): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new GoogleAuthException('Google sent an unreadable sign-in token.');
        }
        $claims = json_decode(self::base64UrlDecode($parts[1]), true);
        if (!is_array($claims)) {
            throw new GoogleAuthException('Google sent an unreadable sign-in token.');
        }
        return $claims;
    }

    public static function validateClaims(array $claims, string $clientId, string $nonce, int $now): array
    {
        $audience = $claims['aud'] ?? null;
        $audienceOk = is_array($audience) ? in_array($clientId, $audience, true) : $audience === $clientId;
        if (!in_array($claims['iss'] ?? null, self::ISSUERS, true) || !$audienceOk || $clientId === '') {
            throw new GoogleAuthException('That Google sign-in was not meant for this site.');
        }
        if ((int)($claims['exp'] ?? 0) < $now - 60 || (int)($claims['iat'] ?? 0) > $now + 300) {
            throw new GoogleAuthException('The Google sign-in expired. Please try again.');
        }
        if (!is_string($claims['nonce'] ?? null) || !hash_equals($nonce, $claims['nonce'])) {
            throw new GoogleAuthException('That Google sign-in could not be confirmed. Please try again.');
        }
        $sub = (string)($claims['sub'] ?? '');
        $email = strtolower(trim((string)($claims['email'] ?? '')));
        $verified = ($claims['email_verified'] ?? false) === true || ($claims['email_verified'] ?? '') === 'true';
        if ($sub === '' || strlen($sub) > 64 || !is_account_email($email)) {
            throw new GoogleAuthException('Your Google account did not share a usable email address.');
        }
        if (!$verified) {
            throw new GoogleAuthException('Please verify your email address with Google first, or create an account with a password.');
        }
        $name = trim(preg_replace('/\s+/u', ' ', (string)($claims['name'] ?? '')) ?? '');
        if (mb_strlen($name) > 120) {
            $name = mb_substr($name, 0, 120);
        }
        return ['sub' => $sub, 'email' => $email, 'name' => $name];
    }

    /**
     * Finds the account for a Google profile, linking it by email the first time.
     * Returns the session fields of an active account, or null when the person needs to sign up.
     */
    public static function findAccount(PDO $pdo, array $profile): ?array
    {
        $columns = 'id,name,email,phone,role,is_active,auth_version,email_verified_at,google_sub';
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT {$columns} FROM users WHERE google_sub=?" . self::forUpdate($pdo));
            $stmt->execute([$profile['sub']]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$user) {
                $stmt = $pdo->prepare("SELECT {$columns} FROM users WHERE LOWER(email)=?" . self::forUpdate($pdo));
                $stmt->execute([$profile['email']]);
                $user = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($user && !empty($user['google_sub'])) {
                    throw new GoogleAuthException('This email is already linked to a different Google account. Sign in with that one or use your password.');
                }
                if ($user) {
                    if (empty($user['email_verified_at'])) {
                        // Never-verified sign-up for this address: whoever made it never proved they own it,
                        // so its password is dropped and Google becomes the way in.
                        $pdo->prepare('UPDATE users SET google_sub=?, email_verified_at=CURRENT_TIMESTAMP, password_hash=NULL, auth_version=auth_version+1, verification_token_hash=NULL, verification_token_expires_at=NULL WHERE id=?')
                            ->execute([$profile['sub'], (int)$user['id']]);
                        $user['auth_version'] = (int)$user['auth_version'] + 1;
                    } else {
                        $pdo->prepare('UPDATE users SET google_sub=? WHERE id=?')->execute([$profile['sub'], (int)$user['id']]);
                    }
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        if (!$user) {
            return null;
        }
        if (!(int)$user['is_active']) {
            throw new GoogleAuthException('This account is not active. Please contact Rice Mo’To.');
        }
        return self::sessionUser($user);
    }

    /** Creates a verified customer account for a Google profile (sign-up finished on /auth/google-complete.php). */
    public static function createAccount(PDO $pdo, array $profile, string $name, ?string $phone): array
    {
        $insert = $pdo->prepare("INSERT INTO users (name, email, phone, password_hash, role, is_active, email_verified_at, google_sub) VALUES (?, ?, ?, NULL, 'customer', 1, CURRENT_TIMESTAMP, ?)");
        $insert->execute([$name, $profile['email'], $phone, $profile['sub']]);
        $id = (int)$pdo->lastInsertId();
        return ['id' => $id, 'name' => $name, 'email' => $profile['email'], 'phone' => $phone, 'role' => 'customer', 'auth_version' => 0];
    }

    private static function sessionUser(array $user): array
    {
        return [
            'id' => (int)$user['id'],
            'name' => (string)$user['name'],
            'email' => (string)$user['email'],
            'phone' => $user['phone'],
            'role' => (string)$user['role'],
            'auth_version' => (int)$user['auth_version'],
        ];
    }

    private static function forUpdate(PDO $pdo): string
    {
        return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
    }

    private static function post(string $url, array $fields): array
    {
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($fields),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_USERAGENT => outbound_user_agent('google-sign-in'),
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'],
        ]);
        $body = curl_exec($handle);
        if ($body === false) {
            throw new RuntimeException('Google token request failed: ' . curl_error($handle));
        }
        $decoded = json_decode((string)$body, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Google token response was not JSON (HTTP ' . (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE) . ').');
        }
        return $decoded;
    }

    private static function randomToken(int $bytes = 32): string
    {
        return self::base64UrlEncode(random_bytes($bytes));
    }

    private static function base64UrlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $text): string
    {
        $decoded = base64_decode(strtr($text, '-_', '+/') . str_repeat('=', (4 - strlen($text) % 4) % 4), true);
        return $decoded === false ? '' : $decoded;
    }
}
