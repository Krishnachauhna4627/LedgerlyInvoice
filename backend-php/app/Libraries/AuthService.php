<?php

namespace App\Libraries;

use App\Exceptions\HttpError;
use App\Models\CompanyModel;
use App\Models\UserModel;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Firebase\JWT\JWT;

/**
 * Port of backend/src/modules/auth/auth.service.js.
 * Password hashes are bcrypt ($2y$ here, $2a$/$2b$ from bcryptjs); both backends accept each other's.
 */
class AuthService
{
    private const BCRYPT_COST = 12;

    // How long an admin's "Log in as" session lasts.
    public const IMPERSONATION_SECONDS = HOUR;

    // bcrypt('not-a-real-password'). Compared against when the account doesn't exist,
    // so response time doesn't reveal which usernames/emails exist.
    private const DUMMY_HASH = '$2y$12$TkJdPVcPSFHi85uqr6k5q.ZYdGtGKoU5SkBXHYNAZoGWnJp13te2.';

    // One reset email per address per window, so repeated clicks (or someone else) can't flood the inbox.
    private const RESET_COOLDOWN_SECONDS = 5 * 60;

    // How long a "Forgot password" link works.
    private const RESET_LINK_SECONDS = 30 * 60;

    private UserModel $users;

    public function __construct()
    {
        $this->users = model(UserModel::class);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getUserById(int $id): ?array
    {
        return $this->users->findPublic($id);
    }

    /**
     * @param array<string, string> $data
     *
     * @return array{token: string, user: array<string, mixed>}
     */
    public function signup(array $data): array
    {
        // Sign-ups run one at a time: two at once with the same phone number (which has no unique key) would both
        // pass the check below. This address's code lock comes first: waiting on it (a code being sent) must not
        // hold the sign-up lock, which would hold up everyone's sign-up.
        return self::withLock('signup-code:' . $data['email'], fn () => self::withLock('signup', fn () => $this->signupNow($data)));
    }

    /**
     * @param array<string, string> $data
     *
     * @return array{token: string, user: array<string, mixed>}
     */
    private function signupNow(array $data): array
    {
        $this->assertSignupFree($data);
        // The emailed code proves the address is theirs (SignupCodes); it is used up here.
        (new SignupCodes())->consumeLocked($data['email'], $data['code']);
        $passwordHash = self::hash($data['password']);
        $db           = db_connect();

        try {
            $db->transException(true)->transStart();
            $companyId = model(CompanyModel::class)->insert(['name' => $data['company']]);
            $userId    = $this->users->insert([
                'company_id'    => $companyId,
                'name'          => $data['name'],
                'username'      => $data['username'],
                'email'         => $data['email'],
                'phone'         => $data['phone'],
                'password_hash' => $passwordHash,
            ]);
            $db->transComplete();
        } catch (DatabaseException $e) {
            throw self::toDuplicateError($e);
        }

        return $this->createSession($this->getUserById((int) $userId));
    }

    /**
     * Step 1 of sign-up: checks the details are free (username, email, phone), then emails a code.
     *
     * @param array<string, string> $data
     */
    /**
     * Emails a code to the address an older account (made before emails were asked for) wants to add.
     */
    public function sendEmailCode(int $userId, string $email, bool $impersonated): void
    {
        $current = $this->users->select('email')->find($userId);
        if (trim((string) ($current['email'] ?? '')) !== '') {
            throw new HttpError(400, 'Please fix the highlighted fields.', ['email' => "Email can't be changed."]);
        }
        if ($impersonated) {
            throw new HttpError(403, "You can't add an email while logged in as this user.");
        }
        if ($this->users->where('email', $email)->countAllResults() > 0) {
            throw new HttpError(409, 'An account with that email already exists.', ['email' => 'An account with that email already exists.']);
        }
        (new SignupCodes())->send($email, 'email');
    }

    public function sendSignupCode(array $data): void
    {
        $this->assertSignupFree($data);
        (new SignupCodes())->send($data['email']);
    }

    /**
     * One account per username, email and phone number: checked before a code is sent and again on sign-up
     * (the unique keys still catch a race).
     *
     * @param array<string, string> $data
     */
    private function assertSignupFree(array $data): void
    {
        self::assertUsernameAllowed($data['username']);
        self::assertPasswordNotGuessable($data['password'], 'password', $data['username'], $data['email']);
        if ($this->users->where('username', $data['username'])->countAllResults() > 0) {
            throw new HttpError(409, 'That username is already taken.', ['username' => 'That username is already taken.']);
        }
        if ($this->users->where('email', $data['email'])->countAllResults() > 0) {
            throw new HttpError(409, 'An account with that email already exists.', ['email' => 'An account with that email already exists.']);
        }
        $this->assertPhoneFree($data['phone']);
    }

    /**
     * `login` is a username or an email; usernames can't contain '@', so that tells them apart.
     *
     * @param array<string, string> $data
     *
     * @return array{token: string, user: array<string, mixed>}
     */
    public function login(array $data): array
    {
        $column = str_contains($data['login'], '@') ? 'email' : 'username';
        $row    = $this->users->select('id, password_hash')->where($column, $data['login'])->first();
        // Failures count per account, so its username and email share one limit (not 10 guesses each).
        $account = $row ? self::loginKey((int) $row['id']) : $data['login'];
        // Tries for one account run one at a time, so many sent at once can't all pass the check before any is
        // counted (the bcrypt check in between is slow).
        $valid = self::withLock('login:' . $account, static function () use ($account, $data, $row): bool {
            RateLimit::assertLoginAllowed($account);
            $valid = $row && password_verify($data['password'], $row['password_hash']);
            if (! $row) {
                password_verify($data['password'], self::DUMMY_HASH); // same time as a real check
            }
            $valid ? RateLimit::loginSucceeded($account) : RateLimit::loginFailed($account);

            return $valid;
        });
        if (! $valid) {
            throw new HttpError(401, 'Incorrect username/email or password.');
        }

        return $this->createSession($this->getUserById((int) $row['id']));
    }

    /**
     * @param array<string, string> $data
     *
     * @return array<string, mixed>|null
     */
    public function updateProfile(int $id, array $data, bool $impersonated = false): ?array
    {
        $current = $this->users->select('phone, email, username')->find($id);
        // Once an account has an email it is fixed: changing it here would let anyone holding a session point the
        // account at their own address and take it over with "Forgot password". Accounts made before emails were
        // asked for (no email yet) add theirs once; it must be unique like any other.
        $email    = strtolower(trim((string) ($current['email'] ?? '')));
        $hasEmail = $email !== '';
        if ($current && $hasEmail && $email !== $data['email']) {
            throw new HttpError(400, 'Please fix the highlighted fields.', ['email' => "Email can't be changed."]);
        }
        if ($current && ! $hasEmail && $impersonated) {
            throw new HttpError(403, "You can't add an email while logged in as this user.");
        }
        // Adding one: the code emailed to it (sendEmailCode) proves it is theirs; otherwise anyone could take an
        // address and block its real owner's sign-up.
        $codeToUse = null;
        if ($current && ! $hasEmail) {
            $codeToUse = (string) ($data['emailCode'] ?? '');
            if ($codeToUse === '') {
                throw new HttpError(400, 'Please fix the highlighted fields.', ['emailCode' => 'Send a code to this email, then enter it here.']);
            }
        }
        if ($current && $current['username'] !== $data['username']) {
            self::assertUsernameAllowed($data['username']);
        }
        // Only a changed number is checked, so accounts that already share one can still edit their other details.
        if ($current && self::phoneKey((string) $current['phone']) !== self::phoneKey($data['phone'])) {
            $this->assertPhoneFree($data['phone'], $id);
        }
        if ($codeToUse !== null) {
            try {
                (new SignupCodes())->consume($data['email'], $codeToUse);
            } catch (HttpError $e) {
                throw new HttpError($e->status, $e->getMessage(), isset($e->errors['code']) ? ['emailCode' => $e->errors['code']] : $e->errors);
            }
        }
        try {
            $this->users->update($id, [
                'name'     => $data['name'],
                'username' => $data['username'],
                'phone'    => $data['phone'],
                ...($hasEmail ? [] : ['email' => $data['email']]),
            ]);
        } catch (DatabaseException $e) {
            throw self::toDuplicateError($e);
        }

        return $this->getUserById($id);
    }

    /**
     * Saves the new password and logs the account out everywhere (every existing token stops working),
     * including the device that changed it: the user then logs in again with the new password.
     *
     * @param array<string, string> $data
     */
    public function changePassword(int $id, array $data): void
    {
        $row = $this->users->select('password_hash, username, email')->find($id);
        if (! $row || ! password_verify($data['currentPassword'], $row['password_hash'])) {
            throw new HttpError(400, 'Current password is incorrect.', [
                'currentPassword' => 'Current password is incorrect.',
            ]);
        }
        self::assertPasswordNotGuessable($data['newPassword'], 'newPassword', $row['username'], $row['email']);
        $this->setPassword($id, $data['newPassword']);
    }

    /**
     * "Forgot password": emails a one-time link to set a new password. Nothing changes until the link is used,
     * so the current password keeps working (nobody can lock an account by asking for resets).
     * Never reports whether the email has an account.
     */
    public function sendPasswordResetLink(string $email): void
    {
        $user = $this->users->select('id, name, username, email')->where('email', $email)->first();
        if (! $user) {
            return;
        }
        // One email per account per window, however the address is typed, so nobody can flood the inbox.
        $cacheKey = 'password_reset_user_' . (int) $user['id'];
        if (cache($cacheKey) !== null) {
            return;
        }
        cache()->save($cacheKey, time(), self::RESET_COOLDOWN_SECONDS);

        // Only the hash is stored; the token itself exists only in the email. A new link replaces older ones.
        $token  = bin2hex(random_bytes(32));
        $resets = db_connect()->table('password_resets');
        $resets->where('user_id', (int) $user['id'])->delete();
        $resets->insert([
            'user_id'    => (int) $user['id'],
            'token_hash' => hash('sha256', $token),
            'expires_at' => gmdate('Y-m-d H:i:s', time() + self::RESET_LINK_SECONDS),
        ]);

        $link = self::appUrl() . 'reset-password?token=' . $token;
        // Always to the address stored on the account, never the one typed: the database compares emails ignoring
        // accents and case, so a look-alike address (on someone else's domain) can find this account.
        try {
            $this->mailResetLink($user, $link);
        } catch (\Throwable $e) {
            // Not sent: asking again straight away is allowed (the link that wasn't sent is dropped too).
            cache()->delete($cacheKey);
            $resets->where('user_id', (int) $user['id'])->delete();

            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $user
     */
    private function mailResetLink(array $user, string $link): void
    {
        Mailer::send((string) $user['email'], 'Reset your Gogna password', implode("\n", [
            "Hi {$user['name']},",
            '',
            'We received a request to reset the password for your Gogna account (username: ' . $user['username'] . ').',
            'Open this link to choose a new password:',
            '',
            "    {$link}",
            '',
            'The link works once and expires in ' . (self::RESET_LINK_SECONDS / 60) . ' minutes.',
            '',
            "If you didn't ask for this, you can ignore this email: your password has not changed.",
        ]));
    }

    /**
     * Sets a new password with a token from a reset link. The link then stops working, and the account is
     * logged out everywhere.
     */
    public function resetPasswordWithToken(string $token, string $password): void
    {
        $invalid = new HttpError(400, 'This reset link is invalid or has expired. Please ask for a new one.');
        if (preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
            throw $invalid;
        }

        $db    = db_connect();
        $reset = $db->table('password_resets')
            ->select('id, user_id')
            ->where('token_hash', hash('sha256', $token))
            ->where('used_at', null)
            ->where('expires_at >', gmdate('Y-m-d H:i:s'))
            ->get()->getRowArray();
        if (! $reset) {
            throw $invalid;
        }
        // Checked before the link is used up, so they can try another password with the same link.
        $user = $this->users->select('username, email')->find((int) $reset['user_id']);
        self::assertPasswordNotGuessable($password, 'password', $user['username'] ?? null, $user['email'] ?? null);

        $db->transException(true)->transStart();
        // Claim the link first; if two requests race, only the one that marks it used goes on.
        $db->table('password_resets')->where('id', (int) $reset['id'])->where('used_at', null)
            ->update(['used_at' => gmdate('Y-m-d H:i:s')]);
        if ($db->affectedRows() !== 1) {
            $db->transComplete();
            throw $invalid;
        }
        $this->setPassword((int) $reset['user_id'], $password);
        $db->table('password_resets')->where('user_id', (int) $reset['user_id'])->where('id !=', (int) $reset['id'])->delete();
        $db->transComplete();

        RateLimit::clearLoginFailures(self::loginKey((int) $reset['user_id']));
    }

    /**
     * A session for any user, without their password: for the super user's "Log in as" (Admin::loginAs).
     *
     * @return array{token: string, user: array<string, mixed>}
     */
    public function sessionFor(int $userId, int $adminId): array
    {
        $user = $this->getUserById($userId);
        if (! $user) {
            throw new HttpError(404, 'User not found.');
        }
        if (! empty($user['isAdmin'])) {
            throw new HttpError(400, "You can't log in as another admin.");
        }

        // Not a login of the user: keep their own device logged in. Short, and marked as the admin's (see AuthFilter).
        return $this->createSession($user, false, $adminId);
    }

    /**
     * Same token as the Node backend: HS256, sub = user id as a string, iat + exp.
     * One device at a time: a new login ($newDevice) gets a new session id, which ends the previous device's session
     * (AuthFilter compares "sid"). "Log in as" reuses the user's current session id instead, so they stay logged in;
     * its token lasts IMPERSONATION_SECONDS and carries the admin's id ("imp").
     *
     * @param array<string, mixed> $user
     *
     * @return array{token: string, user: array<string, mixed>}
     */
    private function createSession(array $user, bool $newDevice = true, ?int $impersonatorId = null): array
    {
        $jwt   = config('Jwt');
        $now   = time();
        $users = db_connect()->table('users');
        $row   = $users->select('token_version, session_id')->where('id', (int) $user['id'])->get()->getRowArray();
        $sid   = $row['session_id'] ?? null;
        // "Log in as" on an account with no session id yet (no login since one-device-at-a-time) doesn't give it
        // one: that would end the user's own older token.
        if ($newDevice || ($sid === null && $impersonatorId === null)) {
            $sid = bin2hex(random_bytes(16));
            $users->where('id', (int) $user['id'])->update(['session_id' => $sid]);
        }
        $claims = [
            'sub' => (string) $user['id'],
            // Checked by AuthFilter: a password change / reset raises the user's version, ending older tokens.
            'ver' => (int) ($row['token_version'] ?? 0),
            // Checked by AuthFilter: only the latest login's token works (one device at a time).
            'sid' => $sid,
            'iat' => $now,
            'exp' => $now + ($impersonatorId === null ? $jwt->expiresIn : self::IMPERSONATION_SECONDS),
        ];
        if ($impersonatorId !== null) {
            $claims['imp'] = $impersonatorId;
            // Its own id, so logging out of it ends just this token (Auth::logout), and the admin's own session:
            // when the admin logs out (or logs in elsewhere), the "Log in as" tokens they made end too (AuthFilter).
            $claims['jti']  = bin2hex(random_bytes(16));
            $claims['asid'] = $users->select('session_id')->where('id', $impersonatorId)->get()->getRow()?->session_id;
        }
        $token = JWT::encode($claims, $jwt->secret, 'HS256');

        return ['token' => $token, 'user' => $user];
    }

    /**
     * Saves a new password and ends every existing session of the account. Unused "Forgot password" links stop
     * working too: one sent before the change must not be able to undo it.
     */
    private function setPassword(int $userId, string $password): void
    {
        $db = db_connect();
        $db->table('users')->where('id', $userId)
            ->set('password_hash', self::hash($password))
            ->set('token_version', 'token_version + 1', false)
            ->update();
        $db->table('password_resets')->where('user_id', $userId)->where('used_at', null)->delete();
    }

    /**
     * Where the app is opened, for links in emails: FRONTEND_URL, else app.baseURL. Never taken from the
     * request's Host header, which a client could fake to send reset links to their own site.
     */
    private static function appUrl(): string
    {
        $url = (string) (env('FRONTEND_URL') ?: config('App')->baseURL);

        return rtrim($url, '/') . '/';
    }

    /**
     * Names people could mistake for the app's own staff, or that look like system accounts. Existing accounts
     * keep theirs (the seeded super user is "admin"); only new or changed usernames are checked.
     */
    private const RESERVED_USERNAMES = ['admin', 'administrator', 'root', 'superuser', 'system', 'support', 'help',
        'helpdesk', 'billing', 'security', 'staff', 'team', 'official', 'gogna', 'ledgerly', 'api', 'www', 'mail',
        'noreply', 'no_reply', 'postmaster', 'webmaster', 'null', 'undefined'];

    // Words that make any username look official ("admin_", "gogna_support", "admin.team").
    private const RESERVED_USERNAME_WORDS = ['admin', 'support', 'gogna', 'ledgerly', 'official', 'helpdesk',
        'noreply', 'postmaster', 'webmaster', 'superuser'];

    private static function assertUsernameAllowed(string $username): void
    {
        // Also as read with numbers for look-alike letters ("adm1n", "g0gna", "supp0rt") and l / i swapped ("admln").
        $lower    = strtolower($username);
        $mapped   = strtr($lower, ['0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '8' => 'b', '@' => 'a', '$' => 's']);
        $variants = array_unique([
            preg_replace('/[^a-z]/', '', $lower),
            preg_replace('/[^a-z]/', '', $mapped),
            preg_replace('/[^a-z]/', '', strtr($mapped, ['l' => 'i'])),
            preg_replace('/[^a-z]/', '', strtr($mapped, ['i' => 'l'])),
        ]);
        $reserved = in_array($lower, self::RESERVED_USERNAMES, true);
        foreach ($variants as $letters) {
            $reserved = $reserved || in_array($letters, self::RESERVED_USERNAMES, true);
            foreach (self::RESERVED_USERNAME_WORDS as $word) {
                $reserved = $reserved || str_contains($letters, $word);
            }
        }
        if ($reserved) {
            throw new HttpError(409, 'That username is already taken.', ['username' => 'That username is already taken.']);
        }
    }

    /**
     * Words that make a password easy to guess even with a number and a symbol added ("Password1!", "Welcome@123").
     */
    private const COMMON_PASSWORD_WORDS = ['password', 'passw', 'pass', 'qwerty', 'qwertyuiop', 'asdf', 'asdfgh',
        'zxcvbn', 'abc', 'abcd', 'abcdef', 'admin', 'welcome', 'letmein', 'iloveyou', 'india', 'bharat', 'login',
        'user', 'test', 'secret', 'monkey', 'dragon', 'sunshine', 'princess', 'football', 'cricket', 'master',
        'gogna', 'ledgerly', 'invoice', 'changeme', 'aa', 'a', 'x', 'p'];

    /**
     * Refuses a new password that is easy to guess: a common word with only numbers and symbols added, or one that
     * contains the username or the name part of the email. (Format rules are in Config\Validation.)
     */
    private static function assertPasswordNotGuessable(string $password, string $field, ?string $username, ?string $email): void
    {
        $lower   = mb_strtolower($password);
        $letters = preg_replace('/[^a-z]/', '', $lower);
        // The same with look-alike swaps undone (P@ssw0rd, Adm1n), after dropping numbers / symbols at either end.
        $core    = strtr(preg_replace('/^[^a-z]+|[^a-z]+$/', '', $lower) ?? '', ['0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '@' => 'a', '$' => 's', '!' => 'i']);
        $local   = strtolower((string) strstr((string) $email, '@', true));
        $message = match (true) {
            in_array($letters, self::COMMON_PASSWORD_WORDS, true),
            in_array(preg_replace('/[^a-z]/', '', $core), self::COMMON_PASSWORD_WORDS, true),
            in_array(strtr($core, ['i' => 'l']), self::COMMON_PASSWORD_WORDS, true)
                => 'This password is too easy to guess. Try a few unrelated words.',
            $username !== null && strlen($username) >= 3 && str_contains($lower, strtolower($username)),
            strlen($local) >= 4 && str_contains($lower, $local)
                => "Password can't contain your username or email.",
            default => null,
        };
        if ($message !== null) {
            throw new HttpError(400, 'Please fix the highlighted fields.', [$field => $message]);
        }
    }

    /**
     * Logs the account out on the server: a new session id makes every token issued so far stop working.
     */
    // Session id after a logout: AuthFilter tells "you logged out" apart from "logged in on another device".
    public const LOGGED_OUT_PREFIX = 'out-';

    public function endSession(int $userId): void
    {
        db_connect()->table('users')->where('id', $userId)->update(['session_id' => self::LOGGED_OUT_PREFIX . bin2hex(random_bytes(14))]);
    }

    /**
     * Ends one "Log in as" token (its "jti") before it expires, leaving the user's own session alone.
     */
    public static function endImpersonation(string $tokenId): void
    {
        cache()->save('imp_ended_' . $tokenId, 1, self::IMPERSONATION_SECONDS + 60);
    }

    public static function impersonationEnded(string $tokenId): bool
    {
        return (bool) cache()->get('imp_ended_' . $tokenId);
    }

    /**
     * Runs $fn holding a MySQL named lock, so requests for the same $name (an account's login tries, sign-ups)
     * run one at a time across PHP processes. Waits up to 10 s; past that, asks to try again.
     *
     * @template T
     *
     * @param callable(): T $fn
     *
     * @return T
     */
    public static function withLock(string $name, callable $fn): mixed
    {
        $db   = db_connect();
        $lock = 'gogna_' . md5($name); // lock names are limited to 64 characters
        if ((int) ($db->query('SELECT GET_LOCK(?, 10) AS got', [$lock])->getRow()->got ?? 0) !== 1) {
            throw new HttpError(429, 'Too many requests at once. Please try again.');
        }
        try {
            return $fn();
        } finally {
            $db->query('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    /**
     * The failed-login counter of an existing account (RateLimit), whichever of its username or email is typed.
     */
    private static function loginKey(int $userId): string
    {
        return "user:{$userId}";
    }

    private static function hash(string $password): string
    {
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => self::BCRYPT_COST]);
    }

    /**
     * One account per phone number. Compared without spaces, dashes or a +91 / 0 prefix.
     */
    private function assertPhoneFree(string $phone, ?int $exceptUserId = null): void
    {
        $key = self::phoneKey($phone);
        // e.g. 0000000000: no real number, and it would skip this check.
        if (strlen($key) < 10) {
            throw new HttpError(400, 'Please fix the highlighted fields.', ['phone' => 'Enter a valid phone number (10–15 digits).']);
        }
        // Narrow down with SQL (same last 10 digits), then compare the normalised numbers.
        $query = $this->users->select('id, phone')->like('phone', substr($key, -10), 'before');
        if ($exceptUserId !== null) {
            $query->where('id !=', $exceptUserId);
        }
        foreach ($query->findAll() as $row) {
            if (self::phoneKey((string) $row['phone']) === $key) {
                throw new HttpError(409, 'An account with that phone number already exists.', [
                    'phone' => 'An account with that phone number already exists.',
                ]);
            }
        }
    }

    /**
     * Digits only, without a +91 / 0 prefix before a 10-digit number: '+91 98765-43210' → '9876543210'.
     */
    private static function phoneKey(string $phone): string
    {
        // Leading zeros (0, 00 for international) and then a 91 country code are dropped, so 0091…, 091…,
        // +091… and 0… all match the same 10-digit number.
        // A 0 after the 91 (+91 09876543210) is dropped too.
        $digits = ltrim(preg_replace('/\D/', '', $phone), '0');
        if (strlen($digits) > 10 && str_starts_with($digits, '91')) {
            $national = ltrim(substr($digits, 2), '0');
            if (strlen($national) === 10) {
                return $national;
            }
        }

        return $digits;
    }

    /**
     * Username and email are unique; turn a clash into a message on the right field.
     */
    private static function toDuplicateError(DatabaseException $e): \Throwable
    {
        if ($e->getCode() !== 1062) {
            return $e;
        }
        if (str_contains($e->getMessage(), 'users_email_unique')) {
            return new HttpError(409, 'An account with that email already exists.', [
                'email' => 'An account with that email already exists.',
            ]);
        }

        return new HttpError(409, 'That username is already taken.', ['username' => 'That username is already taken.']);
    }
}
