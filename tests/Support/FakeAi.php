<?php
declare(strict_types=1);

/** What the tests can see and change in the fake AI service (tests/Support/fake-ai.php). */
final class FakeAi
{
    public function __construct(private string $stateFile)
    {
    }

    /**
     * The next request is answered with this as the model's reply: text, or an array sent as JSON.
     *
     * @param string|array<string, mixed> $content
     */
    public function reply(string|array $content): void
    {
        $this->queue(['status' => 200, 'content' => is_array($content) ? json_encode($content, JSON_UNESCAPED_UNICODE) : $content]);
    }

    /** The next request fails with this HTTP status. */
    public function fail(int $status = 500, string $message = 'Service unavailable'): void
    {
        $this->queue(['status' => $status, 'message' => $message]);
    }

    /** @return list<array{authorization:string, body:array<string, mixed>}> */
    public function requests(): array
    {
        return json_decode((string)file_get_contents($this->stateFile), true)['requests'];
    }

    /** @param array<string, mixed> $reply */
    private function queue(array $reply): void
    {
        $state = json_decode((string)file_get_contents($this->stateFile), true);
        $state['replies'][] = $reply;
        file_put_contents($this->stateFile, json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
    }
}
