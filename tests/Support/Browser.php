<?php
declare(strict_types=1);

/**
 * One person using the test site: keeps their session cookie and form (CSRF) token, like a browser.
 */
final class Browser
{
    /** @var array<string, string> */
    private array $cookies = [];
    private string $csrfToken = '';

    public function __construct(private string $baseUrl)
    {
    }

    /** Signs in through the real login form. Fails the test unless the site accepts it. */
    public function signIn(string $email, string $password): void
    {
        $form = $this->get('/login.php');
        if (preg_match('/name="csrf_token" value="([a-f0-9]{64})"/', $form->body, $match) !== 1) {
            throw new RuntimeException("The login page has no form token (HTTP {$form->status}).");
        }
        $this->csrfToken = $match[1];
        $response = $this->request('POST', '/login.php', http_build_query(['csrf_token' => $this->csrfToken, 'email' => $email, 'password' => $password]), ['Content-Type: application/x-www-form-urlencoded']);
        if ($response->status !== 302 || str_contains($response->header('location'), 'login.php')) {
            preg_match('/class="[^"]*(?:error|alert)[^"]*"[^>]*>(.*?)</s', $response->body, $error);
            throw new RuntimeException("Sign-in as {$email} failed (HTTP {$response->status}): " . trim(strip_tags($error[1] ?? '')));
        }
    }

    /**
     * Sends JSON with the session's form token, as the site's own pages do.
     * @param array<mixed> $data
     */
    public function postJson(string $path, array $data, bool $withToken = true): HttpResponse
    {
        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if ($withToken) {
            $headers[] = 'X-CSRF-Token: ' . $this->csrfToken;
        }
        return $this->request('POST', $path, (string)json_encode($data), $headers);
    }

    public function get(string $path): HttpResponse
    {
        return $this->request('GET', $path);
    }

    /** @param list<string> $headers */
    public function request(string $method, string $path, ?string $body = null, array $headers = []): HttpResponse
    {
        if ($this->cookies) {
            $headers[] = 'Cookie: ' . implode('; ', array_map(static fn (string $name, string $value): string => $name . '=' . $value, array_keys($this->cookies), $this->cookies));
        }
        $responseHeaders = [];
        $handle = curl_init($this->baseUrl . $path);
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $responseHeaders[] = [strtolower(trim($name)), trim($value)];
                }
                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }
        $result = curl_exec($handle);
        if ($result === false) {
            throw new RuntimeException("{$method} {$path} failed: " . curl_error($handle));
        }
        $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        foreach ($responseHeaders as [$name, $value]) {
            if ($name === 'set-cookie') {
                $this->rememberCookie($value);
            }
        }
        return new HttpResponse($status, $responseHeaders, (string)$result);
    }

    private function rememberCookie(string $header): void
    {
        $parts = array_map('trim', explode(';', $header));
        [$name, $value] = array_pad(explode('=', (string)array_shift($parts), 2), 2, '');
        $expired = $value === '' || $value === 'deleted';
        foreach ($parts as $part) {
            if (preg_match('/^max-age=(-?\d+)$/i', $part, $match) === 1 && (int)$match[1] <= 0) {
                $expired = true;
            }
        }
        if ($expired) {
            unset($this->cookies[$name]);
        } else {
            $this->cookies[$name] = $value;
        }
    }
}

final class HttpResponse
{
    /** @param list<array{string, string}> $headers lower-case name, value */
    public function __construct(public readonly int $status, private array $headers, public readonly string $body)
    {
    }

    public function header(string $name): string
    {
        foreach ($this->headers as [$headerName, $value]) {
            if ($headerName === strtolower($name)) {
                return $value;
            }
        }
        return '';
    }

    /** @return array<string, mixed> */
    public function json(): array
    {
        $data = json_decode($this->body, true);
        if (!is_array($data)) {
            throw new RuntimeException("Expected JSON, got HTTP {$this->status}: " . substr($this->body, 0, 500));
        }
        return $data;
    }

    public function describe(): string
    {
        return "HTTP {$this->status}: " . substr($this->body, 0, 800);
    }
}
