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
        RateLimit::perIp('signup-code', $this->request->getIPAddress(), 10, 15 * MINUTE);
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
        RateLimit::perIp('signup', $this->request->getIPAddress(), 30, HOUR);
        $data = $this->validated('signup', self::PROFILE_CLEANERS + ['company' => ['trim'], 'code' => ['trim']]);

        return $this->response->setStatusCode(201)->setJSON($this->auth->signup($data));
    }

    public function login()
    {
        RateLimit::perIp('login', $this->request->getIPAddress(), 60, MINUTE);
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
        RateLimit::perIp('forgot', $this->request->getIPAddress(), 10, 15 * MINUTE);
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
        RateLimit::perIp('reset', $this->request->getIPAddress(), 10, 15 * MINUTE);
        $data = $this->validated('passwordReset', ['token' => ['trim']]);
        $this->auth->resetPasswordWithToken($data['token'], $data['password']);

        return $this->response->setStatusCode(204);
    }

    public function me()
    {
        return $this->response->setJSON(['user' => $this->auth->getUserById(service('currentUser')->id)]);
    }

    public function updateMe()
    {
        $data = $this->validated('profile', self::PROFILE_CLEANERS);

        return $this->response->setJSON(['user' => $this->auth->updateProfile(service('currentUser')->id, $data)]);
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
