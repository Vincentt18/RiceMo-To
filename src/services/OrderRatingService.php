<?php
declare(strict_types=1);

/**
 * Customer ratings: 1–5 stars and an optional comment, one per completed order.
 * A customer can rate, or change their rating, for 14 days after the order was completed.
 */
final class OrderRatingService
{
    public const RATE_DAYS = 14;
    public const COMMENT_MAX = 500;

    public function __construct(private PDO $pdo)
    {
    }

    /** @return array{rating:int,comment:?string,order_number:string} */
    public function rate(int $userId, string $orderNumber, mixed $rating, mixed $comment, DateTimeImmutable $now): array
    {
        [$rating, $comment] = self::validate($rating, $comment);
        $orderNumber = trim($orderNumber);
        if ($orderNumber === '' || strlen($orderNumber) > 24) throw new InvalidArgumentException('Choose an order to rate.');

        $stmt = $this->pdo->prepare('SELECT id, status, completed_at, created_at FROM orders WHERE order_number=? AND user_id=?');
        $stmt->execute([$orderNumber, $userId]);
        $order = $stmt->fetch();
        if (!$order) throw new DomainException('That order could not be found in your account.');
        if ($order['status'] !== 'completed') throw new DomainException('You can rate an order once it has been completed.');
        if (!self::canRate((string)$order['status'], $order['completed_at'], (string)$order['created_at'], $now)) {
            throw new DomainException('Ratings can be given up to ' . self::RATE_DAYS . ' days after an order is completed.');
        }
        $this->pdo->prepare('INSERT INTO order_ratings (order_id, user_id, rating, comment) VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE rating=VALUES(rating), comment=VALUES(comment), user_id=VALUES(user_id)')
            ->execute([(int)$order['id'], $userId, $rating, $comment]);
        return ['rating' => $rating, 'comment' => $comment, 'order_number' => $orderNumber];
    }

    /**
     * Ratings for these orders, by order id. Returns [] while the ratings table doesn't exist
     * yet (database not upgraded), so order lists keep working.
     * @param list<int> $orderIds
     * @return array<int,array{rating:int,comment:?string}>
     */
    public function forOrders(array $orderIds): array
    {
        if (!$orderIds) return [];
        try {
            $stmt = $this->pdo->prepare('SELECT order_id, rating, comment FROM order_ratings WHERE order_id IN (' . implode(',', array_fill(0, count($orderIds), '?')) . ')');
            $stmt->execute(array_values($orderIds));
        } catch (PDOException $e) {
            if ($e->getCode() === '42S02') return [];
            throw $e;
        }
        $ratings = [];
        foreach ($stmt->fetchAll() as $row) {
            $ratings[(int)$row['order_id']] = ['rating' => (int)$row['rating'], 'comment' => $row['comment']];
        }
        return $ratings;
    }

    /**
     * For Reports: ratings of orders placed in the period.
     * @return array{count:int,average:float,distribution:array<int,int>,recent:list<array>}
     */
    public function report(ReportPeriod $period): array
    {
        $stmt = $this->pdo->prepare('SELECT r.rating, r.comment, r.updated_at, o.order_number, o.order_type
            FROM order_ratings r JOIN orders o ON o.id=r.order_id
            WHERE o.created_at >= ? AND o.created_at < ?
            ORDER BY r.updated_at DESC, r.id DESC');
        $stmt->execute([$period->sqlStart(), $period->sqlEnd()]);
        return self::summarize($stmt->fetchAll());
    }

    /**
     * @param list<array{rating:int|string,comment:?string}> $rows newest first
     * @return array{count:int,average:float,distribution:array<int,int>,recent:list<array>}
     */
    public static function summarize(array $rows, int $recentLimit = 10): array
    {
        $distribution = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
        $total = 0;
        $recent = [];
        foreach ($rows as $row) {
            $stars = max(1, min(5, (int)$row['rating']));
            $distribution[$stars]++;
            $total += $stars;
            if (count($recent) < $recentLimit && trim((string)($row['comment'] ?? '')) !== '') $recent[] = $row;
        }
        $count = count($rows);
        return ['count' => $count, 'average' => $count ? round($total / $count, 2) : 0.0, 'distribution' => $distribution, 'recent' => $recent];
    }

    /** @return array{0:int,1:?string} stars and tidied comment (null when empty) */
    public static function validate(mixed $rating, mixed $comment): array
    {
        $stars = filter_var($rating, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5]]);
        if ($stars === false || is_bool($rating)) throw new InvalidArgumentException('Choose from 1 to 5 stars.');
        if ($comment !== null && !is_string($comment)) throw new InvalidArgumentException('The comment must be text.');
        $comment = trim(preg_replace('/[^\P{C}\n]+/u', '', (string)$comment) ?? '');
        if (mb_strlen($comment) > self::COMMENT_MAX) throw new InvalidArgumentException('Keep the comment under ' . self::COMMENT_MAX . ' characters.');
        return [(int)$stars, $comment === '' ? null : $comment];
    }

    public static function canRate(string $status, ?string $completedAt, ?string $createdAt, DateTimeImmutable $now): bool
    {
        if ($status !== 'completed') return false;
        $finished = $completedAt ?? $createdAt;
        if ($finished === null) return false;
        return $now <= (new DateTimeImmutable($finished))->modify('+' . self::RATE_DAYS . ' days');
    }
}
