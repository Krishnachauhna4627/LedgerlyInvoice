<?php

namespace App\Filters;

use App\Exceptions\HttpError;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Throwable;

/**
 * Expects "Authorization: Bearer <token>"; fills service('currentUser') with { id, companyId, isAdmin, impersonatorId }.
 */
class AuthFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $parts  = explode(' ', self::authorizationHeader($request));
        $scheme = $parts[0];
        $token  = $parts[1] ?? '';
        if ($scheme !== 'Bearer' || $token === '') {
            throw new HttpError(401, 'Please log in.');
        }

        try {
            $payload = JWT::decode($token, new Key(config('Jwt')->secret, 'HS256'));
        } catch (Throwable) {
            throw new HttpError(401, 'Your session has expired. Please log in again.');
        }

        $user = db_connect()->table('users')
            ->select('id, company_id, is_admin, token_version, session_id')
            ->where('id', (int) ($payload->sub ?? 0))
            ->get()->getRow();
        if (! $user) {
            throw new HttpError(401, 'Please log in.');
        }
        // The password was changed or reset after this token was issued (tokens without "ver" are version 0).
        if ((int) ($payload->ver ?? 0) !== (int) $user->token_version) {
            throw new HttpError(401, 'Your password was changed. Please log in again with your new password.');
        }
        // One device at a time: a newer login (another device or browser) replaced this session.
        // NULL: no login since this check was added, so older tokens keep working until the next login.
        if ($user->session_id !== null && ($payload->sid ?? null) !== $user->session_id) {
            throw new HttpError(401, 'You were logged out because your account was logged in on another device.');
        }

        // A "Log in as" session ends as soon as the admin who started it is no longer an admin (or is gone).
        if (isset($payload->imp)) {
            $admin = db_connect()->table('users')->select('is_admin')->where('id', (int) $payload->imp)->get()->getRow();
            if (! $admin || ! (bool) $admin->is_admin) {
                throw new HttpError(401, 'Please log in.');
            }
        }

        $current            = service('currentUser');
        $current->id        = (int) $user->id;
        $current->companyId = (int) $user->company_id;
        $current->isAdmin   = (bool) $user->is_admin;
        // A "Log in as" token (AuthService::sessionFor) names the admin using it.
        $current->impersonatorId = isset($payload->imp) ? (int) $payload->imp : null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
    }

    /**
     * Behind Apache rewrites (shared hosting) the header can arrive only as REDIRECT_HTTP_AUTHORIZATION
     * (or REDIRECT_REDIRECT_...), which CodeIgniter doesn't read as a header.
     */
    private static function authorizationHeader(RequestInterface $request): string
    {
        $header = $request->getHeaderLine('Authorization');
        if ($header !== '') {
            return $header;
        }
        foreach ($_SERVER as $key => $value) {
            if (is_string($value) && preg_match('/^(REDIRECT_)+HTTP_AUTHORIZATION$/', $key) === 1) {
                return $value;
            }
        }

        return '';
    }
}
