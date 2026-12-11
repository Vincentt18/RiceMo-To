<?php
declare(strict_types=1);

final class Transaction
{
    /**
     * Runs $work in a database transaction: committed if it returns, rolled back if it throws
     * (the exception is passed on).
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function run(PDO $pdo, callable $work): mixed
    {
        $pdo->beginTransaction();
        try {
            $result = $work();
            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
