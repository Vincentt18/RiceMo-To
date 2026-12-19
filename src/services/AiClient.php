<?php
declare(strict_types=1);

/** A failed AI request. The message is safe to log, never to show customers. */
final class AiException extends RuntimeException
{
}

/** Something that answers a prompt with a JSON object: AiClient, or a stand-in in tests. */
interface AiChat
{
    /** "api.groq.com · openai/gpt-oss-20b": which service and model answered (for the log). */
    public function label(): string;

    /** @return array{provider:string, model:string} */
    public function identity(): array;

    /**
     * Sends the prompt and returns the JSON object the model replied with.
     *
     * @param array<string, mixed> $schema JSON Schema the reply must follow
     * @return array<string, mixed>
     * @throws AiException when the service fails or the reply is not a JSON object
     */
    public function chatJson(string $system, string $user, array $schema, string $schemaName): array;
}

/**
 * Talks to any AI service with the "OpenAI-compatible" chat API: Ollama on this computer
 * (http://localhost:11434/v1), Groq, Google Gemini, OpenRouter or Cloudflare. Chosen in .env:
 *
 *   AI_BASE_URL=https://api.groq.com/openai/v1   (empty: AI is off and the site works without it)
 *   AI_MODEL=openai/gpt-oss-20b
 *   AI_API_KEY=...                               (not needed for Ollama)
 *   AI_TIMEOUT_SECONDS=25                        (shared hosting stops slow requests; Ollama on a laptop needs 120)
 *   AI_JSON_MODE=schema                          (schema | object | off: how strictly to ask for JSON, if a service rejects one)
 *
 * Every reply is checked again by the caller (RecipeSuggester): the AI only suggests.
 */
final class AiClient implements AiChat
{
    private const JSON_MODES = ['schema', 'object', 'off'];

    public function __construct(
        private string $baseUrl,
        private string $model,
        private string $apiKey = '',
        private int $timeoutSeconds = 25,
        private string $jsonMode = 'schema',
    ) {
        if (!in_array($this->jsonMode, self::JSON_MODES, true)) {
            throw new InvalidArgumentException('AI_JSON_MODE must be schema, object or off.');
        }
    }

    /** The client from .env, or null when AI is switched off (no AI_BASE_URL or AI_MODEL). */
    public static function fromEnv(): ?self
    {
        $read = static fn (string $key): string => trim((string)(env_value($key) ?: ''));
        return self::fromSettings([
            'AI_BASE_URL' => $read('AI_BASE_URL'),
            'AI_MODEL' => $read('AI_MODEL'),
            'AI_API_KEY' => $read('AI_API_KEY'),
            'AI_TIMEOUT_SECONDS' => $read('AI_TIMEOUT_SECONDS'),
            'AI_JSON_MODE' => $read('AI_JSON_MODE'),
        ]);
    }

    /** @param array<string, string> $settings */
    public static function fromSettings(array $settings): ?self
    {
        $baseUrl = rtrim(trim($settings['AI_BASE_URL'] ?? ''), '/');
        $model = trim($settings['AI_MODEL'] ?? '');
        if ($baseUrl === '' || $model === '') {
            return null;
        }
        $scheme = parse_url($baseUrl, PHP_URL_SCHEME);
        if (!filter_var($baseUrl, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException('AI_BASE_URL must be an http:// or https:// address.');
        }
        $timeout = (int)($settings['AI_TIMEOUT_SECONDS'] ?? 0);
        $mode = strtolower(trim($settings['AI_JSON_MODE'] ?? '')) ?: 'schema';
        return new self($baseUrl, $model, trim($settings['AI_API_KEY'] ?? ''), $timeout > 0 ? min($timeout, 300) : 25, $mode);
    }

    public function label(): string
    {
        return implode(' · ', $this->identity());
    }

    public function identity(): array
    {
        return ['provider' => (string)(parse_url($this->baseUrl, PHP_URL_HOST) ?: $this->baseUrl), 'model' => $this->model];
    }

    public function chatJson(string $system, string $user, array $schema, string $schemaName): array
    {
        $body = [
            'model' => $this->model,
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ],
            'temperature' => 0.2,
            // Room for models that reason before answering (counted in the same limit on some services).
            'max_tokens' => 4000,
            'stream' => false,
        ];
        if ($this->jsonMode === 'schema') {
            $body['response_format'] = ['type' => 'json_schema', 'json_schema' => ['name' => $schemaName, 'strict' => true, 'schema' => $schema]];
        } elseif ($this->jsonMode === 'object') {
            $body['response_format'] = ['type' => 'json_object'];
        }

        $reply = $this->post('/chat/completions', $body);
        $content = $reply['choices'][0]['message']['content'] ?? null;
        if (!is_string($content) || trim($content) === '') {
            throw new AiException('The AI service sent an empty reply.');
        }
        return self::decodeObject($content);
    }

    /**
     * The JSON object in a model's reply, also when it wrapped it in ```json fences or a sentence.
     *
     * @return array<string, mixed>
     */
    public static function decodeObject(string $content): array
    {
        $text = trim($content);
        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $text, $match) === 1) {
            $text = $match[1];
        } elseif (!str_starts_with($text, '{')) {
            $start = strpos($text, '{');
            $end = strrpos($text, '}');
            if ($start === false || $end === false || $end < $start) {
                throw new AiException('The AI reply was not JSON.');
            }
            $text = substr($text, $start, $end - $start + 1);
        }
        try {
            $decoded = json_decode($text, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new AiException('The AI reply was not valid JSON.', 0, $e);
        }
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new AiException('The AI reply was not a JSON object.');
        }
        return $decoded;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function post(string $path, array $body): array
    {
        if (!function_exists('curl_init')) {
            throw new AiException('AI suggestions need the PHP cURL extension.');
        }
        $headers = ['Content-Type: application/json', 'Accept: application/json', 'User-Agent: ' . outbound_user_agent('menu suggestions')];
        if ($this->apiKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->apiKey;
        }
        $curl = curl_init($this->baseUrl . $path);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeoutSeconds),
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);
        $raw = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        if (PHP_VERSION_ID < 80500) {
            curl_close($curl);
        }
        if (!is_string($raw)) {
            throw new AiException('The AI service did not answer' . ($error !== '' ? ': ' . $error : '.'));
        }
        $decoded = json_decode($raw, true);
        if ($status < 200 || $status >= 300) {
            $detail = is_array($decoded) ? ($decoded['error']['message'] ?? $decoded['error'] ?? null) : null;
            throw new AiException('The AI service answered HTTP ' . $status . (is_string($detail) ? ': ' . mb_substr($detail, 0, 160) : '.'));
        }
        if (!is_array($decoded)) {
            throw new AiException('The AI service sent something other than JSON.');
        }
        return $decoded;
    }
}
