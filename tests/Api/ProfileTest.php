<?php
declare(strict_types=1);

/**
 * Your profile (/profile.php): name and phone, order update emails (customers) and the password.
 */
final class ProfileTest extends ApiTestCase
{
    private const PAGE = '/profile.php';
    private const NEW_PASSWORD = 'a-brand-new-passphrase';

    public function testUpdatesNameAndPhone(): void
    {
        $customer = $this->signedIn('customer', ['email' => 'ana@example.test']);
        $id = $this->userId('ana@example.test');

        $response = $customer->postForm(self::PAGE, ['form_action' => 'profile', 'name' => '  Ana Cruz  ', 'phone' => '+63 917 765 4321']);
        $this->assertNotice('Profile updated.', $response);
        self::assertStringContainsString('value="Ana Cruz"', $response->body);
        self::assertSame(['Ana Cruz', CheckoutQuoteService::normalizePhilippinePhone('+63 917 765 4321')], $this->details($id));

        $this->assertNotice('Profile updated.', $customer->postForm(self::PAGE, ['form_action' => 'profile', 'name' => 'Ana Cruz', 'phone' => '']));
        self::assertSame(['Ana Cruz', null], $this->details($id), 'The phone is optional');
        self::assertStringContainsString('Ana Cruz', $customer->get(self::PAGE)->body, 'The session shows the new name');
    }

    public function testShowsProfileFieldErrors(): void
    {
        $customer = $this->signedIn('customer', ['name' => 'Ana', 'email' => 'ana@example.test']);
        $id = $this->userId('ana@example.test');

        $response = $customer->postForm(self::PAGE, ['form_action' => 'profile', 'name' => ' ', 'phone' => '12345']);
        $this->assertStatus(200, $response);
        self::assertSame('Enter your name.', $this->fieldError($response, 'profile-name-error'));
        self::assertNotSame('', $this->fieldError($response, 'profile-phone-error'));
        self::assertSame('Your name must be 120 characters or fewer.', $this->fieldError($customer->postForm(self::PAGE, ['form_action' => 'profile', 'name' => str_repeat('x', 121)]), 'profile-name-error'));
        self::assertSame(['Ana', self::PHONE], $this->details($id), 'Nothing is saved');
    }

    public function testCustomersChooseOrderEmails(): void
    {
        $customer = $this->signedIn('customer', ['email' => 'ana@example.test']);
        $id = $this->userId('ana@example.test');
        self::assertStringContainsString('name="order_emails" value="1" checked', $customer->get(self::PAGE)->body, 'On by default');

        $response = $customer->postForm(self::PAGE, ['form_action' => 'notifications']);
        $this->assertNotice('Order update emails are off. You’ll still get the email codes you need to sign in.', $response);
        self::assertSame(0, (int)$this->value('SELECT order_emails FROM users WHERE id=?', [$id]));
        self::assertStringContainsString('name="order_emails" value="1">', $response->body);

        $this->assertNotice('Order update emails are on.', $customer->postForm(self::PAGE, ['form_action' => 'notifications', 'order_emails' => '1']));
        self::assertSame(1, (int)$this->value('SELECT order_emails FROM users WHERE id=?', [$id]));

        $staff = $this->signedIn('staff');
        $this->assertGeneralError('Choose a profile action', $staff->postForm(self::PAGE, ['form_action' => 'notifications', 'order_emails' => '1']));
        $this->assertGeneralError('Choose a profile action', $customer->postForm(self::PAGE, ['form_action' => 'delete_everything']));
        $this->assertGeneralError('Your session expired', $customer->postForm(self::PAGE, ['form_action' => 'profile', 'name' => 'X'], false));
    }

    public function testChangesThePasswordAndSignsOutOtherSessions(): void
    {
        $customer = $this->signedIn('customer', ['email' => 'ana@example.test']);
        $otherDevice = $this->anonymous();
        $otherDevice->signIn('ana@example.test', self::PASSWORD);
        $id = $this->userId('ana@example.test');
        $version = (int)$this->value('SELECT auth_version FROM users WHERE id=?', [$id]);

        $response = $customer->postForm(self::PAGE, ['form_action' => 'password', 'current_password' => self::PASSWORD, 'new_password' => self::NEW_PASSWORD, 'confirm_password' => self::NEW_PASSWORD]);
        $this->assertNotice('Password updated.', $response);
        self::assertTrue(password_verify(self::NEW_PASSWORD, (string)$this->value('SELECT password_hash FROM users WHERE id=?', [$id])));
        self::assertSame($version + 1, (int)$this->value('SELECT auth_version FROM users WHERE id=?', [$id]));
        self::assertSame(200, $customer->get(self::PAGE)->status, 'This session stays signed in');
        self::assertStringContainsString('login.php', $otherDevice->get(self::PAGE)->header('location'), 'Other sessions are signed out');
        $this->anonymous()->signIn('ana@example.test', self::NEW_PASSWORD);
    }

    public function testFirstPasswordForATeamMember(): void
    {
        $staff = $this->signedIn('staff', ['email' => 'sam@example.test', 'must_change_password' => 1]);
        $response = $staff->postForm(self::PAGE, ['form_action' => 'password', 'current_password' => self::PASSWORD, 'new_password' => self::NEW_PASSWORD, 'confirm_password' => self::NEW_PASSWORD]);
        $this->assertNotice('Your password is saved. You’re all set.', $response);
        self::assertSame(0, (int)$this->value('SELECT must_change_password FROM users WHERE email=?', ['sam@example.test']));
        self::assertSame(200, $staff->get('/staff/kitchen-board.php')->status, 'No longer sent to the profile page');
    }

    public function testShowsPasswordFieldErrors(): void
    {
        $customer = $this->signedIn('customer', ['email' => 'ana@example.test']);
        $id = $this->userId('ana@example.test');
        $hash = (string)$this->value('SELECT password_hash FROM users WHERE id=?', [$id]);
        $form = static fn (string $current, string $new, ?string $confirm = null): array =>
            ['form_action' => 'password', 'current_password' => $current, 'new_password' => $new, 'confirm_password' => $confirm ?? $new];

        $response = $customer->postForm(self::PAGE, $form('', 'short', 'shorter'));
        self::assertSame('Enter your current password.', $this->fieldError($response, 'current-password-error'));
        self::assertSame('Use at least 10 characters.', $this->fieldError($response, 'new-password-error'));
        self::assertSame('The new passwords do not match.', $this->fieldError($response, 'confirm-password-error'));
        self::assertSame('Use at least 10 characters.', $this->fieldError($customer->postForm(self::PAGE, $form(self::PASSWORD, 'ñññññññññ')), 'new-password-error'), 'Characters, not bytes');
        self::assertSame('Your current password is incorrect.', $this->fieldError($customer->postForm(self::PAGE, $form('wrong-password', self::NEW_PASSWORD)), 'current-password-error'));
        self::assertSame('Choose a new password that is different from your current one.', $this->fieldError($customer->postForm(self::PAGE, $form(self::PASSWORD, self::PASSWORD)), 'new-password-error'));

        self::assertSame($hash, (string)$this->value('SELECT password_hash FROM users WHERE id=?', [$id]), 'Nothing is saved');
    }

    public function testGoogleAccountsWithoutAPasswordAreToldHowToSetOne(): void
    {
        $customer = $this->signedIn('customer', ['email' => 'gia@example.test']);
        $this->env->db->exec("UPDATE users SET password_hash=NULL WHERE email='gia@example.test'");
        $body = $customer->get(self::PAGE)->body;
        self::assertStringContainsString('You sign in with Google, so this account doesn’t have a password.', $body);
        self::assertStringNotContainsString('id="current-password"', $body);
    }

    /** @return array{0:string, 1:?string} name, phone */
    private function details(int $id): array
    {
        $stmt = $this->env->db->prepare('SELECT name, phone FROM users WHERE id=?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return [(string)$row['name'], $row['phone'] === null ? null : (string)$row['phone']];
    }

    private function assertNotice(string $notice, HttpResponse $response): void
    {
        $this->assertStatus(200, $response);
        self::assertSame('', $this->feedback($response, 'is-error'), 'Unexpected error');
        self::assertSame($notice, $this->feedback($response, 'is-success'));
    }

    private function assertGeneralError(string $messagePart, HttpResponse $response): void
    {
        $this->assertStatus(200, $response);
        self::assertStringContainsString($messagePart, $this->feedback($response, 'is-error'));
    }

    private function feedback(HttpResponse $response, string $class): string
    {
        if (preg_match('/<p class="account-feedback ' . $class . '"[^>]*>(.*?)<\/p>/s', $response->body, $match) !== 1) {
            return '';
        }
        return html_entity_decode(trim($match[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function fieldError(HttpResponse $response, string $id): string
    {
        if (preg_match('/<p class="account-field-error" id="' . $id . '" role="alert">(.*?)<\/p>/s', $response->body, $match) !== 1) {
            return '';
        }
        return html_entity_decode(trim($match[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
