<?php
declare(strict_types=1);

/**
 * Staff time in / time out.
 *
 * Staff and riders time themselves in and out. Admins can time someone in or out, correct
 * an entry, add one that was missed, or delete a mistaken one (always with a reason, which
 * is kept on the entry and in the audit log).
 *
 * Clock times come from the database clock (NOW()), not the phone, so they can't be faked
 * by changing the device time. One person never has two shifts at the same time.
 */
final class ShiftService
{
    public const TRACKED_ROLES = ['staff', 'rider'];
    /** An open shift older than this is flagged: they probably forgot to time out. */
    public const LONG_SHIFT_HOURS = 14;
    /** The longest entry an admin can save. */
    public const MAX_SHIFT_HOURS = 24;
    public const REASON_MAX = 200;
    public const ROW_LIMIT = 5000;

    public function __construct(private PDO $pdo)
    {
    }

    // ---------- One person ----------

    /** The account's name, or '' if there is no such account. */
    public function personName(int $userId): string
    {
        $stmt = $this->pdo->prepare('SELECT name FROM users WHERE id=?');
        $stmt->execute([$userId]);
        return (string)($stmt->fetchColumn() ?: '');
    }

    /** @return array{on_shift:bool,shift_id:?int,since:?string,seconds:int,today_seconds:int,long:bool} */
    public function status(int $userId): array
    {
        $stmt = $this->pdo->prepare('SELECT id, clock_in_at, TIMESTAMPDIFF(SECOND, clock_in_at, NOW()) AS seconds
            FROM staff_shifts WHERE user_id=? AND clock_out_at IS NULL ORDER BY clock_in_at DESC, id DESC LIMIT 1');
        $stmt->execute([$userId]);
        $open = $stmt->fetch() ?: null;
        $seconds = $open ? max(0, (int)$open['seconds']) : 0;
        return [
            'on_shift' => $open !== null,
            'shift_id' => $open ? (int)$open['id'] : null,
            'since' => $open ? (string)$open['clock_in_at'] : null,
            'seconds' => $seconds,
            'today_seconds' => $this->todaySeconds($userId),
            'long' => $open !== null && self::isLong($seconds),
        ];
    }

    /** Time in now. $actorId is the person themself, or the admin doing it for them. */
    public function clockIn(int $userId, int $actorId): array
    {
        $this->transaction(function () use ($userId, $actorId): void {
            $person = $this->lockPerson($userId);
            if (!in_array($person['role'], self::TRACKED_ROLES, true) || !(int)$person['is_active']) {
                throw new DomainException('Only active staff and riders can time in.');
            }
            if ($this->openShiftId($userId) !== null) {
                throw new DomainException($userId === $actorId ? 'You’re already timed in.' : $person['name'] . ' is already timed in.');
            }
            $this->pdo->prepare('INSERT INTO staff_shifts (user_id, clock_in_at, clock_in_by) VALUES (?, NOW(), ?)')
                ->execute([$userId, $actorId]);
            $shiftId = (int)$this->pdo->lastInsertId();
            if ($person['role'] === 'rider') {
                // Starting a shift makes a rider available for deliveries.
                $this->pdo->prepare('UPDATE users SET rider_online=1, rider_break_until=NULL WHERE id=?')->execute([$userId]);
            }
            $this->log($actorId, 'shift_time_in', $userId, ['shift_id' => $shiftId, 'by_admin' => $actorId !== $userId]);
        });
        return $this->status($userId);
    }

    /** Time out now. Works even if the person was deactivated meanwhile, so no shift stays open for good. */
    public function clockOut(int $userId, int $actorId): array
    {
        $this->transaction(function () use ($userId, $actorId): void {
            $person = $this->lockPerson($userId);
            $shiftId = $this->openShiftId($userId);
            if ($shiftId === null) {
                throw new DomainException($userId === $actorId ? 'You’re not timed in.' : $person['name'] . ' is not timed in.');
            }
            $this->pdo->prepare('UPDATE staff_shifts SET clock_out_at=GREATEST(NOW(), clock_in_at), clock_out_by=? WHERE id=?')
                ->execute([$actorId, $shiftId]);
            if ($person['role'] === 'rider') {
                // Off shift means no new deliveries. Deliveries they are carrying stay theirs.
                $this->pdo->prepare('UPDATE users SET rider_online=0, rider_break_until=NULL WHERE id=?')->execute([$userId]);
            }
            $this->log($actorId, 'shift_time_out', $userId, ['shift_id' => $shiftId, 'by_admin' => $actorId !== $userId]);
        });
        return $this->status($userId);
    }

    // ---------- Admin corrections ----------

    /**
     * Add an entry ($shiftId null) or correct one. Times are 'Y-m-d\TH:i' from a
     * datetime-local field; an empty time out means they are still working.
     * Returns the shift id.
     */
    public function saveEntry(int $actorId, ?int $shiftId, int $userId, string $inText, string $outText, string $reason, DateTimeImmutable $now): int
    {
        $in = self::parseLocal($inText);
        $out = trim($outText) === '' ? null : self::parseLocal($outText);
        if (trim($outText) !== '' && $out === null) {
            throw new InvalidArgumentException('Enter a valid time out, or leave it empty if they are still working.');
        }
        $error = self::validateEntry($in, $out, $now);
        if ($error !== '') throw new InvalidArgumentException($error);
        $reason = self::cleanReason($reason);

        return $this->transaction(function () use ($actorId, $shiftId, $userId, $in, $out, $reason): int {
            $before = null;
            if ($shiftId !== null) {
                $stmt = $this->pdo->prepare('SELECT * FROM staff_shifts WHERE id=?');
                $stmt->execute([$shiftId]);
                $before = $stmt->fetch();
                if (!$before) throw new DomainException('That entry no longer exists. Refresh the page.');
                $userId = (int)$before['user_id']; // an entry always stays with its person
            }
            $person = $this->lockPerson($userId);
            if ($shiftId === null && !in_array($person['role'], self::TRACKED_ROLES, true)) {
                throw new DomainException('Choose a staff member or rider.');
            }
            if ($shiftId !== null) {
                // Re-read under the person lock, in case it changed in between.
                $stmt = $this->pdo->prepare('SELECT * FROM staff_shifts WHERE id=? FOR UPDATE');
                $stmt->execute([$shiftId]);
                $before = $stmt->fetch();
                if (!$before) throw new DomainException('That entry no longer exists. Refresh the page.');
            }

            $inSql = $in->format('Y-m-d H:i:s');
            $outSql = $out?->format('Y-m-d H:i:s');
            // Another entry for the same person may not overlap this one (an open entry runs until now).
            $overlap = $this->pdo->prepare('SELECT clock_in_at, clock_out_at FROM staff_shifts
                WHERE user_id=? AND id<>? AND clock_in_at < COALESCE(?, NOW()) AND COALESCE(clock_out_at, NOW()) > ?
                ORDER BY clock_in_at LIMIT 1');
            $overlap->execute([$userId, $shiftId ?? 0, $outSql, $inSql]);
            if ($clash = $overlap->fetch()) {
                $from = new DateTimeImmutable((string)$clash['clock_in_at']);
                $to = $clash['clock_out_at'] !== null ? (new DateTimeImmutable((string)$clash['clock_out_at']))->format('g:i A') : 'still open';
                throw new DomainException(sprintf('This overlaps %s’s entry on %s (%s – %s). Correct or delete that entry first.',
                    $person['name'], $from->format('M j'), $from->format('g:i A'), $to));
            }

            if ($shiftId === null) {
                $this->pdo->prepare('INSERT INTO staff_shifts (user_id, clock_in_at, clock_out_at, clock_in_by, clock_out_by, edited_by, edited_at, edit_reason)
                    VALUES (?, ?, ?, ?, ?, ?, NOW(), ?)')
                    ->execute([$userId, $inSql, $outSql, $actorId, $outSql === null ? null : $actorId, $actorId, $reason]);
                $id = (int)$this->pdo->lastInsertId();
                $this->log($actorId, 'shift_added', $userId, ['shift_id' => $id, 'in' => $inSql, 'out' => $outSql, 'reason' => $reason]);
                return $id;
            }

            $outBy = $before['clock_out_by'];
            if ($outSql !== $before['clock_out_at']) $outBy = $outSql === null ? null : $actorId;
            $this->pdo->prepare('UPDATE staff_shifts SET clock_in_at=?, clock_out_at=?, clock_out_by=?, edited_by=?, edited_at=NOW(), edit_reason=? WHERE id=?')
                ->execute([$inSql, $outSql, $outBy, $actorId, $reason, $shiftId]);
            $this->log($actorId, 'shift_edited', $userId, [
                'shift_id' => $shiftId,
                'before' => ['in' => $before['clock_in_at'], 'out' => $before['clock_out_at']],
                'after' => ['in' => $inSql, 'out' => $outSql],
                'reason' => $reason,
            ]);
            return $shiftId;
        });
    }

    public function deleteEntry(int $actorId, int $shiftId, string $reason): void
    {
        $reason = self::cleanReason($reason);
        $this->transaction(function () use ($actorId, $shiftId, $reason): void {
            $stmt = $this->pdo->prepare('SELECT * FROM staff_shifts WHERE id=? FOR UPDATE');
            $stmt->execute([$shiftId]);
            $shift = $stmt->fetch();
            if (!$shift) throw new DomainException('That entry no longer exists. Refresh the page.');
            $this->pdo->prepare('DELETE FROM staff_shifts WHERE id=?')->execute([$shiftId]);
            $this->log($actorId, 'shift_deleted', (int)$shift['user_id'], [
                'shift_id' => $shiftId, 'in' => $shift['clock_in_at'], 'out' => $shift['clock_out_at'], 'reason' => $reason,
            ]);
        });
    }

    // ---------- Admin views ----------

    /** Active staff and riders (plus anyone else with a shift still open), people on shift first. */
    public function team(): array
    {
        $roles = "'" . implode("','", self::TRACKED_ROLES) . "'";
        $rows = $this->pdo->query("SELECT u.id, u.name, u.role, u.is_active, u.phone,
                s.id AS shift_id, s.clock_in_at, TIMESTAMPDIFF(SECOND, s.clock_in_at, NOW()) AS open_seconds,
                (SELECT MAX(x.clock_out_at) FROM staff_shifts x WHERE x.user_id=u.id) AS last_out,
                (SELECT COALESCE(SUM(GREATEST(0, TIMESTAMPDIFF(SECOND, GREATEST(t.clock_in_at, CURDATE()), LEAST(COALESCE(t.clock_out_at, NOW()), NOW())))), 0)
                   FROM staff_shifts t
                  WHERE t.user_id=u.id AND t.clock_in_at < CURDATE() + INTERVAL 1 DAY AND COALESCE(t.clock_out_at, NOW()) > CURDATE()) AS today_seconds
            FROM users u
            LEFT JOIN staff_shifts s ON s.user_id=u.id AND s.clock_out_at IS NULL
            WHERE (u.role IN ($roles) AND u.is_active=1) OR s.id IS NOT NULL
            ORDER BY s.id IS NULL, FIELD(u.role, 'staff', 'rider'), u.name, u.id")->fetchAll();
        return array_map(static fn(array $row): array => [
            'id' => (int)$row['id'],
            'name' => (string)$row['name'],
            'role' => (string)$row['role'],
            'is_active' => (bool)$row['is_active'],
            'phone' => $row['phone'],
            'shift_id' => $row['shift_id'] !== null ? (int)$row['shift_id'] : null,
            'since' => $row['clock_in_at'],
            'open_seconds' => max(0, (int)$row['open_seconds']),
            'last_out' => $row['last_out'],
            'today_seconds' => (int)$row['today_seconds'],
        ], $rows);
    }

    /** Staff and riders, and anyone who has shifts on record (for filters and "Add entry"). */
    public function people(): array
    {
        $roles = "'" . implode("','", self::TRACKED_ROLES) . "'";
        return $this->pdo->query("SELECT id, name, role, is_active FROM users
            WHERE role IN ($roles) OR id IN (SELECT DISTINCT user_id FROM staff_shifts)
            ORDER BY is_active DESC, name, id")->fetchAll();
    }

    /** Shifts that started in the period, newest first. Open shifts count up to now. */
    public function timesheet(ReportPeriod $period, ?int $userId = null): array
    {
        $sql = 'SELECT s.id, s.user_id, u.name, u.role, s.clock_in_at, s.clock_out_at,
                TIMESTAMPDIFF(SECOND, s.clock_in_at, COALESCE(s.clock_out_at, NOW())) AS seconds,
                s.clock_in_by, s.clock_out_by, ib.name AS in_by_name, ob.name AS out_by_name,
                s.edited_at, s.edit_reason, e.name AS edited_by_name
            FROM staff_shifts s
            JOIN users u ON u.id=s.user_id
            LEFT JOIN users ib ON ib.id=s.clock_in_by
            LEFT JOIN users ob ON ob.id=s.clock_out_by
            LEFT JOIN users e ON e.id=s.edited_by
            WHERE s.clock_in_at >= ? AND s.clock_in_at < ?';
        $params = [$period->sqlStart(), $period->sqlEnd()];
        if ($userId !== null) {
            $sql .= ' AND s.user_id=?';
            $params[] = $userId;
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY s.clock_in_at DESC, s.id DESC LIMIT ' . self::ROW_LIMIT);
        $stmt->execute($params);
        return array_map(static function (array $row): array {
            $row['id'] = (int)$row['id'];
            $row['user_id'] = (int)$row['user_id'];
            $row['seconds'] = max(0, (int)$row['seconds']);
            $row['open'] = $row['clock_out_at'] === null;
            return $row;
        }, $stmt->fetchAll());
    }

    /**
     * Totals per person: days worked, shifts, total and average time, open shifts.
     * @param list<array{user_id:int,name:string,role:string,clock_in_at:string,seconds:int,open:bool}> $rows
     */
    public static function summarize(array $rows): array
    {
        $people = [];
        foreach ($rows as $row) {
            $id = (int)$row['user_id'];
            $people[$id] ??= ['user_id' => $id, 'name' => (string)$row['name'], 'role' => (string)$row['role'], 'days' => [], 'shifts' => 0, 'seconds' => 0, 'open' => 0];
            $people[$id]['days'][substr((string)$row['clock_in_at'], 0, 10)] = true;
            $people[$id]['shifts']++;
            $people[$id]['seconds'] += (int)$row['seconds'];
            if (!empty($row['open'])) $people[$id]['open']++;
        }
        $result = [];
        foreach ($people as $person) {
            $days = count($person['days']);
            $result[] = ['user_id' => $person['user_id'], 'name' => $person['name'], 'role' => $person['role'], 'days' => $days,
                'shifts' => $person['shifts'], 'seconds' => $person['seconds'], 'average' => $days ? intdiv($person['seconds'], $days) : 0, 'open' => $person['open']];
        }
        usort($result, static fn(array $a, array $b): int => [$b['seconds'], $a['name']] <=> [$a['seconds'], $b['name']]);
        return $result;
    }

    // ---------- Pure helpers (tested in tests/shift_test.php) ----------

    /** '' when the entry is fine, otherwise what to fix. */
    public static function validateEntry(?DateTimeImmutable $in, ?DateTimeImmutable $out, DateTimeImmutable $now): string
    {
        if ($in === null) return 'Enter a valid time in.';
        if ($in > $now) return 'Time in can’t be in the future.';
        $limit = self::MAX_SHIFT_HOURS * 3600;
        if ($out === null) {
            return $now->getTimestamp() - $in->getTimestamp() > $limit
                ? 'Enter the time out. An entry left open can’t have started more than ' . self::MAX_SHIFT_HOURS . ' hours ago.'
                : '';
        }
        if ($out <= $in) return 'Time out must be after time in.';
        if ($out > $now) return 'Time out can’t be in the future.';
        if ($out->getTimestamp() - $in->getTimestamp() > $limit) return 'A shift can’t be longer than ' . self::MAX_SHIFT_HOURS . ' hours. Split it into separate entries.';
        return '';
    }

    /** Parses a datetime-local value ('2026-12-06T08:30'); impossible dates are rejected. */
    public static function parseLocal(string $value): ?DateTimeImmutable
    {
        $value = trim($value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?$/', $value) !== 1) return null;
        $format = strlen($value) === 16 ? '!Y-m-d\TH:i' : '!Y-m-d\TH:i:s';
        $date = DateTimeImmutable::createFromFormat($format, $value);
        return $date !== false && $date->format(substr($format, 1)) === $value ? $date : null;
    }

    public static function cleanReason(string $reason): string
    {
        $reason = trim(preg_replace('/\s+/u', ' ', $reason) ?? '');
        if (mb_strlen($reason) < 3) throw new InvalidArgumentException('Write a short reason for the change (for example “forgot to time out”).');
        if (mb_strlen($reason) > self::REASON_MAX) throw new InvalidArgumentException('Keep the reason under ' . self::REASON_MAX . ' characters.');
        return $reason;
    }

    /** 0 → "0m", 2700 → "45m", 27000 → "7h 30m". */
    public static function formatDuration(int $seconds): string
    {
        $minutes = intdiv(max(0, $seconds), 60);
        if ($minutes < 60) return $minutes . 'm';
        return sprintf('%dh %02dm', intdiv($minutes, 60), $minutes % 60);
    }

    /** Hours with two decimals, for spreadsheets: 27000 → "7.50". */
    public static function hoursDecimal(int $seconds): string
    {
        return number_format(max(0, $seconds) / 3600, 2, '.', '');
    }

    public static function isLong(int $openSeconds): bool
    {
        return $openSeconds > self::LONG_SHIFT_HOURS * 3600;
    }

    // ---------- Internals ----------

    private function todaySeconds(int $userId): int
    {
        $stmt = $this->pdo->prepare('SELECT COALESCE(SUM(GREATEST(0, TIMESTAMPDIFF(SECOND, GREATEST(clock_in_at, CURDATE()), LEAST(COALESCE(clock_out_at, NOW()), NOW())))), 0)
            FROM staff_shifts WHERE user_id=? AND clock_in_at < CURDATE() + INTERVAL 1 DAY AND COALESCE(clock_out_at, NOW()) > CURDATE()');
        $stmt->execute([$userId]);
        return (int)$stmt->fetchColumn();
    }

    /** Locks the person's row so two taps (or two admins) can't open two shifts at once. */
    private function lockPerson(int $userId): array
    {
        $stmt = $this->pdo->prepare('SELECT id, name, role, is_active FROM users WHERE id=? FOR UPDATE');
        $stmt->execute([$userId]);
        $person = $stmt->fetch();
        if (!$person) throw new DomainException('That account no longer exists.');
        return $person;
    }

    private function openShiftId(int $userId): ?int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM staff_shifts WHERE user_id=? AND clock_out_at IS NULL ORDER BY clock_in_at DESC LIMIT 1 FOR UPDATE');
        $stmt->execute([$userId]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int)$id;
    }

    private function log(int $actorId, string $action, int $userId, array $details): void
    {
        $this->pdo->prepare('INSERT INTO activity_logs (user_id, action, entity_type, entity_id, details_json) VALUES (?, ?, ?, ?, ?)')
            ->execute([$actorId, $action, 'user', $userId, json_encode($details, JSON_UNESCAPED_UNICODE)]);
    }

    private function transaction(callable $work): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $work();
            $this->pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }
}
