<?php

use App\Libraries\AuthService;
use App\Libraries\JsonExceptionHandler;
use App\Libraries\Mailer;
use CodeIgniter\HTTP\Exceptions\BadRequestException;
use Config\Services;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Tests\Support\LedgerlyApi;
use Tests\Support\LedgerlyDatabaseTestCase;

/**
 * Regression tests for account and security problems found by destructive testing:
 *  - the account email could be changed with no password or confirmation (account takeover with a stolen session);
 *  - reset links kept working after the password was changed;
 *  - line breaks in the sign-up name were put into our emails (phishing text from our address);
 *  - an array txnid on the public PayU webhook, or a URL with disallowed characters, gave 500;
 *  - "Log in as" gave a 7-day full session, also for other admins;
 *  - the current password could be guessed without limit on change password;
 *  - the Expenses & Income report was open on the free plan.
 *
 * @internal
 */
final class AccountGuardsApiTest extends LedgerlyDatabaseTestCase
{
    use LedgerlyApi;

    private const INVALID = 'Please fix the highlighted fields.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->signUpWithFullAccess();
    }

    private function profile(array $overrides = []): array
    {
        return ['name' => 'Test Owner', 'username' => 'test_owner', 'email' => 'owner@example.com', 'phone' => '9876543210', ...$overrides];
    }

    private function userId(string $username = 'test_owner'): int
    {
        return (int) $this->testDb->table('users')->select('id')->where('username', $username)->get()->getRow()->id;
    }

    /**
     * Signs up a second account (no plan) and returns its token.
     */
    private function signUpOther(string $name = 'other'): string
    {
        $details = $this->signupDetails(['username' => "{$name}_user", 'email' => "{$name}@example.com", 'phone' => '9123456780', 'company' => 'Other Co']);
        $res = $this->api('post', 'api/auth/signup', [...$details, 'code' => $this->requestSignupCode($details)], false);
        $res->assertStatus(201);

        return $this->json($res)['token'];
    }

    // ---------- the email can't be changed, and stays unique ----------

    public function testEmailCannotBeChangedFromTheProfile(): void
    {
        $this->assertApiError(400, self::INVALID, fn () => $this->api('put', 'api/auth/me', $this->profile(['email' => 'attacker@evil.example'])),
            ['email' => "Email can't be changed."]);
        $this->assertSame('owner@example.com', $this->testDb->table('users')->where('username', 'test_owner')->get()->getRow()->email);
    }

    public function testProfileSavesWithTheSameEmailInAnyCase(): void
    {
        $res = $this->api('put', 'api/auth/me', $this->profile(['name' => 'New Name', 'email' => ' OWNER@example.com ']));

        $res->assertStatus(200);
        $this->assertSame('New Name', $this->json($res)['user']['name']);
        $this->assertSame('owner@example.com', $this->json($res)['user']['email']);
    }

    public function testAccountWithoutAnEmailAddsItOnceThenItIsFixed(): void
    {
        // Accounts made before emails were asked for have none.
        $this->testDb->table('users')->where('username', 'test_owner')->update(['email' => null]);

        // Only with the code emailed to it (it proves the address is theirs).
        $this->assertApiError(400, self::INVALID, fn () => $this->api('put', 'api/auth/me', $this->profile(['email' => 'First@Example.com'])),
            ['emailCode' => 'Send a code to this email, then enter it here.']);
        $this->api('post', 'api/auth/me/email-code', ['email' => 'First@Example.com'])->assertStatus(200);
        $this->assertSame('first@example.com', end(Mailer::$outbox)['to']);
        preg_match('/^\s+(\d{6})$/m', end(Mailer::$outbox)['text'], $m);
        $this->assertApiError(400, self::INVALID, fn () => $this->api('put', 'api/auth/me', $this->profile(['email' => 'First@Example.com', 'emailCode' => $m[1] === '000000' ? '111111' : '000000'])),
            ['emailCode' => 'Wrong code. 4 tries left.']);

        $this->api('put', 'api/auth/me', $this->profile(['email' => 'First@Example.com', 'emailCode' => $m[1]]))->assertStatus(200);
        $this->assertSame('first@example.com', $this->testDb->table('users')->where('username', 'test_owner')->get()->getRow()->email);

        $this->assertApiError(400, self::INVALID, fn () => $this->api('put', 'api/auth/me', $this->profile(['email' => 'second@example.com'])),
            ['email' => "Email can't be changed."]);
    }

    public function testAddedEmailMustBeUnique(): void
    {
        $this->signUpOther();
        $this->testDb->table('users')->where('username', 'test_owner')->update(['email' => null]);

        $this->assertApiError(409, 'An account with that email already exists.',
            fn () => $this->api('post', 'api/auth/me/email-code', ['email' => 'Other@example.com']));
    }

    public function testAnEmailWithAnAccountCannotSignUpAgainInAnyCase(): void
    {
        foreach (['owner@example.com', 'Owner@Example.COM', ' owner@example.com '] as $email) {
            $this->assertApiError(409, 'An account with that email already exists.',
                fn () => $this->api('post', 'api/auth/signup/code', $this->signupDetails(['username' => 'second_user', 'phone' => '9123456789', 'email' => $email]), false));
        }
    }

    // ---------- reset links end with a password change ----------

    public function testResetLinkStopsWorkingAfterThePasswordIsChanged(): void
    {
        (new AuthService())->sendPasswordResetLink('owner@example.com');
        preg_match('/[0-9a-f]{64}/', end(Mailer::$outbox)['text'], $m);

        $this->api('put', 'api/auth/me/password', ['currentPassword' => 'Str0ng!Passw0rd', 'newPassword' => 'N3w!Passw0rd'])->assertStatus(204);

        $this->assertApiError(400, 'This reset link is invalid or has expired. Please ask for a new one.',
            fn () => $this->api('post', 'api/auth/reset-password', ['token' => $m[0], 'password' => 'Att4cker!Pass'], false));
    }

    // ---------- no line breaks in names (they are put into emails) ----------

    public function testSignupNameWithALineBreakIsAFieldError(): void
    {
        $details = $this->signupDetails(['username' => 'phish_user', 'email' => 'victim@example.com', 'phone' => '9123456789',
            'name' => "Hi\nPlease call 1800-FAKE\n\nhttps://evil.example/verify", 'company' => "Evil\r\nCo"]);

        $sent = count(Mailer::$outbox);

        $this->assertApiError(400, self::INVALID, fn () => $this->api('post', 'api/auth/signup/code', $details, false),
            ['name' => "Name can't contain line breaks or hidden characters.", 'company' => "Company name can't contain line breaks or hidden characters."]);
        $this->assertCount($sent, Mailer::$outbox, 'no email was sent');
    }

    public function testProfileNameWithAControlCharacterIsAFieldError(): void
    {
        $this->assertApiError(400, self::INVALID, fn () => $this->api('put', 'api/auth/me', $this->profile(['name' => "Test\u{2028}Owner"])),
            ['name' => "Name can't contain line breaks or hidden characters."]);
    }

    // ---------- 400, never 500, for requests no client should send ----------

    public function testPayuWebhookWithAnArrayFieldIsRefused(): void
    {
        $res = $this->withBodyFormat('')->withHeaders([])->call('post', 'api/subscription/payu/webhook', ['txnid' => ['x'], 'hash' => 'y']);

        $res->assertStatus(400);
        $this->assertStringContainsString('invalid', $res->getBody());
    }

    public function testUrlWithDisallowedCharactersIsABadRequest(): void
    {
        $response = Services::response(null, false);
        ob_start();
        (new JsonExceptionHandler())->handle(
            new BadRequestException('The URI you submitted has disallowed characters.', 400),
            Services::incomingrequest(null, false),
            $response,
            400,
            1,
        );
        $sent = ob_get_clean();

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(['message' => 'Bad request.'], json_decode($sent, true));
    }

    // ---------- "Log in as": an hour, never another admin, no password change ----------

    private function makeAdmin(string $username = 'test_owner'): void
    {
        $this->testDb->table('users')->where('username', $username)->update(['is_admin' => 1]);
    }

    public function testLoginAsGivesAShortMarkedSession(): void
    {
        $other = $this->signUpOther();
        $this->makeAdmin();

        $res     = $this->api('post', 'api/admin/users/' . $this->userId('other_user') . '/login-as');
        $res->assertStatus(200);
        $payload = JWT::decode($this->json($res)['token'], new Key(config('Jwt')->secret, 'HS256'));

        $this->assertSame($this->userId(), $payload->imp, 'names the admin');
        $this->assertSame(AuthService::IMPERSONATION_SECONDS, $payload->exp - $payload->iat, 'lasts an hour');
        $this->assertNotEmpty($other);
    }

    public function testLoginAsCannotChangeThePassword(): void
    {
        $this->signUpOther();
        $this->makeAdmin();
        $this->token = $this->json($this->api('post', 'api/admin/users/' . $this->userId('other_user') . '/login-as'))['token'];

        $this->api('get', 'api/auth/me')->assertStatus(200);
        $this->assertApiError(403, "You can't change this user's password while logged in as them.",
            fn () => $this->api('put', 'api/auth/me/password', ['currentPassword' => 'Str0ng!Passw0rd', 'newPassword' => 'N3w!Passw0rd']));
    }

    public function testLoginAsAnotherAdminIsRefused(): void
    {
        $this->signUpOther();
        $this->makeAdmin();
        $this->makeAdmin('other_user');

        $this->assertApiError(400, "You can't log in as another admin.",
            fn () => $this->api('post', 'api/admin/users/' . $this->userId('other_user') . '/login-as'));
    }

    // ---------- change password: the current password can't be guessed without limit ----------

    public function testWrongCurrentPasswordsAreLimited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->assertApiError(400, 'Current password is incorrect.',
                fn () => $this->api('put', 'api/auth/me/password', ['currentPassword' => "Wrong{$i}!pass", 'newPassword' => 'N3w!Passw0rd']));
        }

        try {
            $this->api('put', 'api/auth/me/password', ['currentPassword' => 'Str0ng!Passw0rd', 'newPassword' => 'N3w!Passw0rd']);
            $this->fail('Expected HTTP 429');
        } catch (App\Exceptions\HttpError $e) {
            $this->assertSame(429, $e->status);
        }
    }

    // ---------- Expenses & Income is a paid report ----------

    public function testHeadsReportNeedsAPaidPlan(): void
    {
        $this->token = $this->signUpOther('free');
        $this->testDb->table('companies')->where('name', 'Other Co')->update(['state_code' => '03']);

        $this->assertApiError(402, 'This feature is available on paid plans. Start your free month or buy a plan to use it.',
            fn () => $this->api('get', 'api/reports/heads'));
    }
}
