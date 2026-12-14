<?php
declare(strict_types=1);

/**
 * database/create_admin.php --sql: the SQL it prints, run as-is (as in phpMyAdmin), gives an
 * administrator who can sign in, both for a new email and for an existing account.
 */
final class CreateAdminSqlTest extends ApiTestCase
{
    private const ADMIN_PASSWORD = 'Str0ng!Admin#Pass';

    public function testNewAdministratorCanSignIn(): void
    {
        $this->runSql($this->generate('Admin', 'new.admin@gmail.com', '09123456789'));

        $row = $this->env->db->query("SELECT role, is_active, email_verified_at, phone FROM users WHERE email='new.admin@gmail.com'")->fetch();
        self::assertSame('admin', $row['role']);
        self::assertSame(1, (int)$row['is_active']);
        self::assertNotNull($row['email_verified_at']);
        self::assertSame('09123456789', $row['phone']);
        $this->assertCanOpenAdmin('new.admin@gmail.com');
    }

    public function testExistingAccountBecomesAdministrator(): void
    {
        $customer = $this->createUser('customer');
        $this->runSql($this->generate("O'Brien", $customer['email'], '')); // --phone= (empty): no prompt

        self::assertSame('admin', $this->value('SELECT role FROM users WHERE email=?', [$customer['email']]));
        self::assertSame("O'Brien", $this->value('SELECT name FROM users WHERE email=?', [$customer['email']]));
        $this->assertCanOpenAdmin($customer['email']);
    }

    public function testAnswersTypedAtThePromptsStayOutOfTheSql(): void
    {
        // No --phone and no --password: the script asks for both on the terminal.
        $sql = $this->generate('Admin', 'prompted.admin@gmail.com', null, "\n" . self::ADMIN_PASSWORD . "\n");
        self::assertStringStartsWith("-- Rice Mo'To administrator.", $sql, 'Only SQL on standard output');
        self::assertStringNotContainsString('Password (', $sql);
        $this->runSql($sql);
        $this->assertCanOpenAdmin('prompted.admin@gmail.com');
    }

    public function testOutSavesAUtf8FileButNeverInsidePublic(): void
    {
        $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rm_admin_' . bin2hex(random_bytes(4)) . '.sql';
        try {
            self::assertSame('', $this->generate('Admin', 'file.admin@gmail.com', '', null, ["--out={$file}"]), 'Nothing on standard output');
            $sql = (string)file_get_contents($file);
            self::assertStringStartsWith("-- Rice Mo'To administrator.", $sql, 'UTF-8 without a byte-order mark');
            self::assertTrue(mb_check_encoding($sql, 'UTF-8'));
            $this->runSql($sql);
            $this->assertCanOpenAdmin('file.admin@gmail.com');
        } finally {
            @unlink($file);
        }

        foreach (['public/admin.sql' => 'inside public/', 'admin.txt' => '--out=FILE.sql', 'no-such-folder/admin.sql' => '--out=FILE.sql'] as $out => $message) {
            [$code, , $errors] = $this->runScript('Admin', 'x.admin@gmail.com', '', null, ["--out={$out}"]);
            self::assertSame(1, $code, $out);
            self::assertStringContainsString($message, $errors, $out);
        }
        self::assertFileDoesNotExist(dirname(__DIR__, 2) . '/public/admin.sql');
    }

    /** Runs the script; $phone null leaves it out (so the script asks), $stdin answers its questions. */
    /** @param list<string> $extra more arguments */
    private function generate(string $name, string $email, ?string $phone, ?string $stdin = null, array $extra = []): string
    {
        [$code, $sql, $errors] = $this->runScript($name, $email, $phone, $stdin, $extra);
        self::assertSame(0, $code, $errors . $sql);
        return $sql;
    }

    /**
     * @param list<string> $extra
     * @return array{int, string, string} exit code, standard output, error output
     */
    private function runScript(string $name, string $email, ?string $phone, ?string $stdin, array $extra): array
    {
        $args = [PHP_BINARY, 'database/create_admin.php', '--sql', "--name={$name}", "--email={$email}", ...$extra];
        if ($phone !== null) $args[] = "--phone={$phone}";
        if ($stdin === null) $args[] = '--password=' . self::ADMIN_PASSWORD;
        $process = proc_open(
            $args,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 2)
        );
        self::assertIsResource($process);
        fwrite($pipes[0], (string)$stdin);
        fclose($pipes[0]);
        $output = (string)stream_get_contents($pipes[1]);
        $errors = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $output, $errors];
    }

    /** Runs every statement, as phpMyAdmin does, reading each result (the last one is a SELECT). */
    private function runSql(string $sql): void
    {
        $statement = $this->env->db->query($sql);
        do {
            if ($statement->columnCount() > 0) {
                $rows = $statement->fetchAll();
                self::assertSame('admin', $rows[0]['role'] ?? null, 'The closing SELECT shows the admin');
            }
        } while ($statement->nextRowset());
    }

    private function assertCanOpenAdmin(string $email): void
    {
        $browser = $this->anonymous();
        $browser->signIn($email, self::ADMIN_PASSWORD);
        $this->assertStatus(200, $browser->get('/admin/dashboard.php'));
    }
}
