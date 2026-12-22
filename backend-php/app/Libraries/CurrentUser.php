<?php

namespace App\Libraries;

/**
 * The logged-in user for this request (service('currentUser')), set by AuthFilter.
 * Every query for business data must be scoped by $companyId.
 */
class CurrentUser
{
    public int $id = 0;
    public int $companyId = 0;
    public bool $isAdmin = false;
    // The admin using "Log in as" for this session (null for the user's own login).
    public ?int $impersonatorId = null;
    // That "Log in as" token's own id ("jti"), so logging out of it ends just that token.
    public ?string $impersonationTokenId = null;
}
