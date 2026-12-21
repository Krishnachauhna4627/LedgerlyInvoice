<?php

use App\Libraries\Mailer;
use Tests\Support\LedgerlyApi;
use Tests\Support\LedgerlyDatabaseTestCase;

/**
 * Sign-up with an email code: step 1 checks the details and emails a 6-digit code; step 2 creates the account
 * only with that code. Username, email and phone can't be used twice.
 *
 * @internal
 */
final class SignupCodeApiTest extends LedgerlyDatabaseTestCase
{
    use LedgerlyApi;

    private function signup(array $details, string $code)
    {
        return $this->api('post', 'api/auth/signup', [...$details, 'code' => $code], false);
    }

    private function users(): int
    {
        return $this->testDb->table('users')->countAllResults();
    }

    public function testTheCodeIsEmailedAndCreatesTheAccount(): void
    {
        $details = $this->signupDetails();
        $res     = $this->api('post', 'api/auth/signup/code', $details, false);
        $res->assertStatus(200);
        $this->assertSame(['message' => "We've emailed a 6-digit code to owner@example.com.", 'expiresInMinutes' => 10], $this->json($res));

        $this->assertCount(1, Mailer::$outbox);
        $this->assertSame('owner@example.com', Mailer::$outbox[0]['to']);
        $this->assertMatchesRegularExpression('/^\d{6} is your Gogna sign-up code$/', Mailer::$outbox[0]['subject']);
        $this->assertSame(0, $this->users(), 'nothing is created before the code');
        $stored = $this->testDb->table('signup_codes')->get()->getRowArray();
        $this->assertStringNotContainsString(substr(Mailer::$outbox[0]['subject'], 0, 6), json_encode($stored), 'only a hash is stored');

        $code   = substr(Mailer::$outbox[0]['subject'], 0, 6);
        $signup = $this->signup($details, $code);
        $signup->assertStatus(201);
        $this->assertSame('test_owner', $this->json($signup)['user']['username']);
        $this->assertSame(0, $this->testDb->table('signup_codes')->countAllResults(), 'the code is used up');

        // The same code can't make a second account.
        $this->assertApiError(409, 'That username is already taken.', fn () => $this->signup($details, $code));
    }

    public function testNoAccountWithoutTheRightCode(): void
    {
        $details = $this->signupDetails();
        $this->assertApiError(400, 'Please fix the highlighted fields.', fn () => $this->signup($details, '123456'),
            ['code' => 'Ask for a code first: we email it to you.']);
        $this->assertApiError(400, 'Please fix the highlighted fields.', fn () => $this->api('post', 'api/auth/signup', $details, false),
            ['code' => 'Enter the 6-digit code we emailed you.']);

        $code  = $this->requestSignupCode($details);
        $wrong = $code === '000000' ? '111111' : '000000';
        $this->assertApiError(400, 'Please fix the highlighted fields.', fn () => $this->signup($details, $wrong), ['code' => 'Wrong code. 4 tries left.']);
        $this->assertApiError(400, 'Please fix the highlighted fields.', fn () => $this->signup($details, '12ab56'),
            ['code' => 'Enter the 6-digit code we emailed you.']);
        $this->assertSame(0, $this->users());
    }

    public function testTheCodeStopsAfterFiveWrongTries(): void
    {
        $details = $this->signupDetails();
        $code    = $this->requestSignupCode($details);
        $wrong   = $code === '000000' ? '111111' : '000000';
        foreach (['4 tries', '3 tries', '2 tries', '1 try'] as $left) {
            $this->assertApiError(400, 'Please fix the highlighted fields.', fn () => $this->signup($details, $wrong), ['code' => "Wrong code. {$left} left."]);
        }
        $this->assertApiError(400, 'Please fix the highlighted fields.', fn () => $this->signup($details, $wrong), ['code' => 'Too many wrong codes. Ask for a new one.']);
        // Even the right code no longer works.
        $this->assertApiError(400, 'Please fix the highlighted fields.', fn () => $this->signup($details, $code), ['code' => 'Too many wrong codes. Ask for a new one.']);
        $this->assertSame(0, $this->users());
    }

    public function testTheCodeExpiresAfterTenMinutes(): void
    {
        $details = $this->signupDetails();
        $code    = $this->requestSignupCode($details);
        $this->testDb->table('signup_codes')->update(['expires_at' => gmdate('Y-m-d H:i:s', time() - 1)]);

        $this->assertApiError(400, 'Please fix the highlighted fields.', fn () => $this->signup($details, $code), ['code' => 'This code has expired. Ask for a new one.']);
    }

    public function testANewCodeAfterAMinuteReplacesTheOld(): void
    {
        $details = $this->signupDetails();
        $first   = $this->requestSignupCode($details);
        $this->assertApiError(429, 'A code was just sent. Please wait a minute before asking for another.',
            fn () => $this->api('post', 'api/auth/signup/code', $details, false));
        $this->assertCount(1, Mailer::$outbox);

        $this->testDb->table('signup_codes')->update(['sent_at' => gmdate('Y-m-d H:i:s', time() - 61)]);
        $second = $this->requestSignupCode($details);
        if ($first !== $second) {
            $this->assertApiError(400, 'Please fix the highlighted fields.', fn () => $this->signup($details, $first), ['code' => 'Wrong code. 4 tries left.']);
        }
        $this->signup($details, $second)->assertStatus(201);
    }

    public function testUsernameEmailAndPhoneCanOnlyBeUsedOnce(): void
    {
        $this->signUpWithFullAccess();
        $taken = fn (array $overrides) => fn () => $this->api('post', 'api/auth/signup/code', $this->signupDetails([
            'username' => 'someone_else', 'email' => 'else@example.com', 'phone' => '9123456780', ...$overrides,
        ]), false);

        $this->assertApiError(409, 'That username is already taken.', $taken(['username' => 'test_owner']), ['username' => 'That username is already taken.']);
        $this->assertApiError(409, 'An account with that email already exists.', $taken(['email' => 'owner@example.com']), ['email' => 'An account with that email already exists.']);
        $this->assertApiError(409, 'An account with that phone number already exists.', $taken(['phone' => '+91 98765-43210']), ['phone' => 'An account with that phone number already exists.']);
        $this->assertCount(1, Mailer::$outbox, 'no code is sent for taken details');
    }

    public function testStepOneChecksTheWholeForm(): void
    {
        $res = fn () => $this->api('post', 'api/auth/signup/code', $this->signupDetails(['email' => 'not-an-email', 'password' => 'short']), false);

        try {
            $res();
            $this->fail('Expected a 400');
        } catch (App\Exceptions\HttpError $e) {
            $this->assertSame(400, $e->status);
            $this->assertArrayHasKey('email', $e->errors);
            $this->assertArrayHasKey('password', $e->errors);
        }
        $this->assertSame([], Mailer::$outbox);
    }
}
