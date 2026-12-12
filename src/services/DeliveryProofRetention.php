<?php
declare(strict_types=1);

/**
 * Deletes delivery proof photos once they are older than KEEP_DAYS, as the Privacy Notice promises.
 *
 * Only the photo goes: the delivery_proofs row stays (it records which rider delivered the order and
 * whether they handed over the cash), with image_path set to '' to mean "photo deleted".
 * Runs from the admin dashboard (at most once a minute) and from the scheduled clean-up
 * (scripts/expire-unpaid-orders.php, api/cron/expire-unpaid.php), in small batches.
 */
final class DeliveryProofRetention
{
    public const KEEP_DAYS = 90;
    private const BATCH = 50;
    private const PATH_PATTERN = '/^delivery-proofs\/[a-f0-9]{48}\.(?:jpg|png|webp)$/';

    public function __construct(private PDO $pdo, private ?string $storageDir = null)
    {
        $this->storageDir ??= dirname(__DIR__) . '/storage/delivery-proofs';
    }

    /** Deletes up to one batch of expired photos. Returns how many were deleted. */
    public function purgeExpired(): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT order_id,image_path FROM delivery_proofs
             WHERE image_path<>'' AND created_at < NOW() - INTERVAL " . self::KEEP_DAYS . ' DAY
             ORDER BY created_at LIMIT ' . self::BATCH
        );
        $stmt->execute();
        $deleted = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $proof) {
            $path = (string)$proof['image_path'];
            if (preg_match(self::PATH_PATTERN, $path) === 1) {
                $file = $this->storageDir . DIRECTORY_SEPARATOR . basename($path);
                if (is_file($file) && !@unlink($file)) {
                    error_log('Could not delete expired delivery proof photo for order ' . (int)$proof['order_id']);
                    continue; // keep the path so the next run tries again
                }
            }
            $this->pdo->prepare("UPDATE delivery_proofs SET image_path='' WHERE order_id=?")->execute([(int)$proof['order_id']]);
            $deleted++;
        }
        return $deleted;
    }

    /** purgeExpired(), at most once a minute site-wide, never failing the page that triggered it. */
    public static function purgeExpiredThrottled(PDO $pdo, bool $throttle = true): int
    {
        try {
            if ($throttle && (new PublicApiRateLimiter($pdo))->consume('delivery-proof-retention', '0.0.0.0', 1) !== null) {
                return 0;
            }
            return (new self($pdo))->purgeExpired();
        } catch (Throwable $e) {
            error_log('Deleting expired delivery proof photos failed: ' . $e->getMessage());
            return 0;
        }
    }
}
