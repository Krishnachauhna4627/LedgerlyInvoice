<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Exceptions\HttpError;
use App\Libraries\AuthService;
use App\Libraries\RateLimit;
use App\Libraries\SignupCodes;
use Throwable;

/**
 * /api/auth — port of backend/src/modules/auth/auth.routes.js.
 */
class Auth extends BaseController
{
    private const PROFILE_CLEANERS = [
        'name'     => ['trim'],
        'username' => ['trim', 'lower'],
        'email'    => ['trim', 'lower'],
        'phone'    => ['no_spaces_dashes'],
    ];

    // Profile edits may also carry the code for an email being added.
    private const PROFILE_EDIT_CLEANERS = self::PROFILE_CLEANERS + ['emailCode' => ['trim', 'empty_to_null']];

    private AuthService $auth;

    public function __construct()
    {
        $this->auth = new AuthService();
    }

    /**
     * Sign-up step 1: the whole form is checked (and username / email / phone must be free), then a 6-digit code
     * is emailed. Nothing is created yet.
     */
    public function signupCode()
    {
        RateLimit::perIp('signup-code', client_ip(), 10, 15 * MINUTE);
        $data = $this->validated('signupDetails', self::PROFILE_CLEANERS + ['company' => ['trim']]);
        $this->auth->sendSignupCode($data);

        return $this->response->setJSON([
            'message'          => "We've emailed a 6-digit code to {$data['email']}.",
            'expiresInMinutes' => SignupCodes::VALID_SECONDS / 60,
        ]);
    }

    /**
     * Sign-up step 2: the same details plus the emailed code; creates the account and logs in.
     */
    public function signup()
    {
        RateLimit::perIp('signup', client_ip(), 30, HOUR);
        $data = $this->validated('signup', self::PROFILE_CLEANERS + ['company' => ['trim'], 'code' => ['trim']]);

        return $this->response->setStatusCode(201)->setJSON($this->auth->signup($data));
    }

    public function login()
    {
        RateLimit::perIp('login', client_ip(), 60, MINUTE);
        $data = $this->validated('login', ['login' => ['trim', 'lower']]);

        return $this->response->setJSON($this->auth->login($data));
    }

    /**
     * Emails a one-time link to set a new password (nothing changes until it is used).
     * Same answer whether or not the email has an account. The email is sent after the response
     * goes out where the server allows it (PHP-FPM / LiteSpeed); otherwise before.
     */
    public function forgotPassword()
    {
        RateLimit::perIp('forgot', client_ip(), 10, 15 * MINUTE);
        $email = $this->validated('forgotPassword', ['email' => ['trim', 'lower']])['email'];

        register_shutdown_function(function () use ($email) {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                litespeed_finish_request();
            }

            try {
                $this->auth->sendPasswordResetLink($email);
            } catch (Throwable $e) {
                log_message('error', 'Password reset failed: ' . $e);
            }
        });

        return $this->response->setJSON(['message' => 'If an account exists for that email, we have sent it a link to reset the password. The link expires in 30 minutes.']);
    }

    /**
     * Sets a new password with the token from a "Forgot password" email. 204 on success.
     */
    public function resetPassword()
    {
        RateLimit::perIp('reset', client_ip(), 10, 15 * MINUTE);
        $data = $this->validated('passwordReset', ['token' => ['trim']]);
        $this->auth->resetPasswordWithToken($data['token'], $data['password']);

        return $this->response->setStatusCode(204);
    }

    public function me()
    {
        return $this->response->setJSON(['user' => $this->auth->getUserById(service('currentUser')->id)]);
    }

    /**
     * POST /api/auth/me/email-code — an older account without an email gets a code at the address it wants to add;
     * PUT /api/auth/me then saves the address with that code (emailCode).
     */
    public function emailCode()
    {
        RateLimit::perIp('email-code', client_ip(), 10, 15 * MINUTE);
        $data    = $this->validated('emailCode', ['email' => ['trim', 'lower']]);
        $current = service('currentUser');
        $this->auth->sendEmailCode($current->id, $data['email'], $current->impersonatorId !== null);

        return $this->response->setJSON([
            'message'          => "We've emailed a 6-digit code to {$data['email']}.",
            'expiresInMinutes' => SignupCodes::VALID_SECONDS / 60,
        ]);
    }

    public function updateMe()
    {
        $data    = $this->validated('profile', self::PROFILE_EDIT_CLEANERS);
        $current = service('currentUser');

        // An admin using "Log in as" must not add an email of their own and then reset the password with it.
        return $this->response->setJSON(['user' => $this->auth->updateProfile($current->id, $data, $current->impersonatorId !== null)]);
    }

    /**
     * POST /api/auth/logout — ends this session on the server too: a copy of the token stops working.
     * A "Log in as" session shares the user's own session: ending it ends only that token, and the user stays logged in.
     */
    public function logout()
    {
        $current = service('currentUser');
        if ($current->impersonatorId === null) {
            $this->auth->endSession($current->id);
        } elseif ($current->impersonationTokenId !== null) {
            AuthService::endImpersonation($current->impersonationTokenId);
        }

        return $this->response->setStatusCode(204);
    }

    public function changePassword()
    {
        $current = service('currentUser');
        if ($current->impersonatorId !== null) {
            throw new HttpError(403, "You can't change this user's password while logged in as them.");
        }
        // Someone holding a session must not be able to guess the current password without limit
        // (login has its own per-account limit).
        RateLimit::perIp('password_change', (string) $current->id, 10, 15 * MINUTE);
        $this->auth->changePassword($current->id, $this->validated('passwordChange'));

        return $this->response->setStatusCode(204);
    }
}
