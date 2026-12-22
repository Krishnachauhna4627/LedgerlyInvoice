<?php

namespace App\Libraries;

use App\Exceptions\HttpError;
use CodeIgniter\Database\BaseConnection;

/**
 * Email check at sign-up: a 6-digit code is emailed to the address being signed up, and the account is only
 * created with that code (no fake or mistyped emails). A code works for 10 minutes and for a few tries; asking
 * again sends a new code (at most once a minute). Only a hash of the code is stored.
 */
class SignupCodes
{
    public const VALID_SECONDS  = 10 * 60;
    public const RESEND_SECONDS = 60;
    public const MAX_ATTEMPTS   = 5;

    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    /**
     * Emails a new code to $email. The caller has already checked that the sign-up details are free.
     */
    /**
     * @param 'signup'|'email' $purpose a sign-up, or adding an email to an older account (only the wording differs)
     */
    public function send(string $email, string $purpose = 'signup'): void
    {
        // An address that isn't verified yet gets a few codes an hour / day, whoever asks (every minute from
        // several IPs would mail it 1,440 times a day; each new code also resets the 5 tries).
        $message = 'Too many codes were sent to this email. Please try again in %s.';
        RateLimit::perKey('signup-code-email-hour', $email, 5, HOUR, $message);
        RateLimit::perKey('signup-code-email-day', $email, 15, DAY, $message);
        // One request per address at a time: two at once would both insert (a duplicate-key error). The email
        // itself is sent after the lock is let go, so a slow mail server doesn't hold up this address's sign-up.
        $code = AuthService::withLock('signup-code:' . $email, fn (): string => $this->storeNewCode($email));
        $this->mailCode($email, $code, $purpose);
    }

    private function storeNewCode(string $email): string
    {
        $row = $this->db->table('signup_codes')->select('sent_at')->where('email', $email)->get()->getRowArray();
        if ($row && strtotime($row['sent_at'] . ' UTC') > time() - self::RESEND_SECONDS) {
            throw new HttpError(429, 'A code was just sent. Please wait a minute before asking for another.');
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $now  = gmdate('Y-m-d H:i:s');
        $data = [
            'code_hash'  => self::hash($email, $code),
            'attempts'   => 0,
            'sent_at'    => $now,
            'expires_at' => gmdate('Y-m-d H:i:s', time() + self::VALID_SECONDS),
        ];
        if ($row) {
            $this->db->table('signup_codes')->where('email', $email)->update($data);
        } else {
            $this->db->table('signup_codes')->insert(['email' => $email, ...$data]);
        }

        return $code;
    }

    private function mailCode(string $email, string $code, string $purpose): void
    {
        // The address isn't verified yet, so the email carries nothing the person typed (a "name" could be a
        // scam message sent from our address to anyone).
        try {
            Mailer::send($email, $purpose === 'email' ? "{$code} is your Gogna email code" : "{$code} is your Gogna sign-up code", implode("\n", [
                'Hello,',
                '',
                $purpose === 'email' ? 'Your code to add this email to your Gogna account is:' : 'Your code to finish creating your Gogna account is:',
                '',
                "    {$code}",
                '',
                'It works for ' . (self::VALID_SECONDS / 60) . ' minutes.',
                '',
                $purpose === 'email'
                    ? "If you didn't ask for this, you can ignore this email: the address isn't added without this code."
                    : "If you didn't try to sign up, you can ignore this email: no account is created without this code.",
            ]));
        } catch (\Throwable $e) {
            // Not sent: the code can't be used, and asking again straight away is allowed.
            $this->db->table('signup_codes')->where('email', $email)
                ->update(['sent_at' => '2000-01-01 00:00:00', 'expires_at' => '2000-01-01 00:00:00']);
            log_message('error', 'Sign-up code email failed: ' . $e->getMessage());

            throw new HttpError(503, "We couldn't send the email just now. Please try again in a minute.");
        }
    }

    /**
     * Checks the code for $email and uses it up. A wrong code counts against the code's tries.
     */
    public function consume(string $email, string $code): void
    {
        // Tries for one address run one at a time, so many sent at once can't get past the try limit.
        AuthService::withLock('signup-code:' . $email, fn () => $this->consumeLocked($email, $code));
    }

    /**
     * consume() for a caller that already holds this address's lock (AuthService::signup takes it first, before
     * the sign-up lock, so waiting on one address never holds up everyone else's sign-up).
     */
    public function consumeLocked(string $email, string $code): void
    {
        $row = $this->db->table('signup_codes')->where('email', $email)->get()->getRowArray();
        if (! $row) {
            throw self::error('Ask for a code first: we email it to you.');
        }
        if (strtotime($row['expires_at'] . ' UTC') <= time()) {
            throw self::error('This code has expired. Ask for a new one.');
        }
        if ((int) $row['attempts'] >= self::MAX_ATTEMPTS) {
            throw self::error('Too many wrong codes. Ask for a new one.');
        }
        if (! hash_equals($row['code_hash'], self::hash($email, $code))) {
            $this->db->table('signup_codes')->where('id', (int) $row['id'])->set('attempts', 'attempts + 1', false)->update();
            $left = self::MAX_ATTEMPTS - (int) $row['attempts'] - 1;

            throw self::error($left > 0 ? "Wrong code. {$left} " . ($left === 1 ? 'try' : 'tries') . ' left.' : 'Too many wrong codes. Ask for a new one.');
        }

        // Use it up; if two sign-ups race with the same code, only the one that deletes it goes on.
        $this->db->table('signup_codes')->where('id', (int) $row['id'])->delete();
        if ($this->db->affectedRows() !== 1) {
            throw self::error('Ask for a code first: we email it to you.');
        }
    }

    private static function hash(string $email, string $code): string
    {
        return hash('sha256', $email . '|' . $code);
    }

    private static function error(string $message): HttpError
    {
        return new HttpError(400, 'Please fix the highlighted fields.', ['code' => $message]);
    }
}
