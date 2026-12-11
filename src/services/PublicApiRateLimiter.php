<?php
declare(strict_types=1);

final class PublicApiRateLimiter
{
    private const WINDOW_SECONDS = 60;
    private const CLEANUP_AFTER_SECONDS = 86400;

    public function __construct(private PDO $pdo) {}

    public function consume(string $scope, string $ip, int $limit): ?int
    {
        if (!preg_match('/^[a-z0-9._-]{1,64}$/i', $scope) || $limit < 1) {
            throw new InvalidArgumentException('Invalid API rate-limit configuration');
        }

        $packedIp = filter_var(trim($ip), FILTER_VALIDATE_IP) !== false
            ? inet_pton(trim($ip))
            : false;
        $identity = is_string($packedIp) ? bin2hex($packedIp) : 'unknown';
        $bucketHash = hash('sha256', 'public-api:' . strtolower($scope) . ':' . $identity);

        $upsert = $this->pdo->prepare(
            'INSERT INTO api_rate_limits (bucket_hash, window_started_at, request_count)
             VALUES (?, UNIX_TIMESTAMP(), 1)
             ON DUPLICATE KEY UPDATE
               request_count = IF(window_started_at <= UNIX_TIMESTAMP() - ?, 1, LEAST(request_count + 1, ?)),
               window_started_at = IF(window_started_at <= UNIX_TIMESTAMP() - ?, UNIX_TIMESTAMP(), window_started_at)'
        );
        $upsert->execute([
            $bucketHash,
            self::WINDOW_SECONDS,
            $limit + 1,
            self::WINDOW_SECONDS,
        ]);

        $select = $this->pdo->prepare(
            'SELECT request_count, GREATEST(1, window_started_at + ? - UNIX_TIMESTAMP()) AS retry_after
             FROM api_rate_limits
             WHERE bucket_hash=?'
        );
        $select->execute([self::WINDOW_SECONDS, $bucketHash]);
        $state = $select->fetch(PDO::FETCH_ASSOC);
        if (!is_array($state)) {
            throw new RuntimeException('API rate-limit state could not be loaded');
        }

        if (random_int(1, 100) === 1) {
            $cleanup = $this->pdo->prepare(
                'DELETE FROM api_rate_limits WHERE window_started_at < UNIX_TIMESTAMP() - ?'
            );
            $cleanup->execute([self::CLEANUP_AFTER_SECONDS]);
        }

        return (int)$state['request_count'] > $limit ? (int)$state['retry_after'] : null;
    }
}
