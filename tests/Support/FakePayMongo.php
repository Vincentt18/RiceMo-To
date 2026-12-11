<?php
declare(strict_types=1);

/** What the tests can see and change in the fake PayMongo (tests/Support/fake-paymongo.php). */
final class FakePayMongo
{
    public function __construct(private string $stateFile)
    {
    }

    /** @return array{sessions: array<string, array{id:string, amount:int, reference:string, payments:list<array<string, mixed>>}>, refunds: list<array{id:string, payment_id:string, amount:int}>, fail_refunds: bool, requests: list<array{method:string, path:string}>} */
    public function state(): array
    {
        return json_decode((string)file_get_contents($this->stateFile), true);
    }

    /** The customer pays the session (by default the exact amount it was created with). */
    public function pay(string $sessionId, ?int $amountCents = null, string $method = 'gcash'): string
    {
        $paymentId = 'pay_' . bin2hex(random_bytes(8));
        $this->update(static function (array $state) use ($sessionId, $amountCents, $method, $paymentId): array {
            if (!isset($state['sessions'][$sessionId])) {
                throw new RuntimeException("Fake PayMongo has no session {$sessionId}");
            }
            $state['sessions'][$sessionId]['payments'][] = ['id' => $paymentId, 'type' => 'payment', 'attributes' => [
                'status' => 'paid',
                'amount' => $amountCents ?? $state['sessions'][$sessionId]['amount'],
                'source' => ['type' => $method],
            ]];
            return $state;
        });
        return $paymentId;
    }

    public function failRefunds(bool $fail = true): void
    {
        $this->update(static function (array $state) use ($fail): array {
            $state['fail_refunds'] = $fail;
            return $state;
        });
    }

    /** @return list<array{id:string, payment_id:string, amount:int}> */
    public function refunds(): array
    {
        return $this->state()['refunds'];
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $change */
    private function update(callable $change): void
    {
        $handle = fopen($this->stateFile, 'c+');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new RuntimeException('Fake PayMongo state is unavailable');
        }
        try {
            $state = $change(json_decode((string)stream_get_contents($handle), true));
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
