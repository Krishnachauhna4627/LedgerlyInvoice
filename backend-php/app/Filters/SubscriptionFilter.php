<?php

namespace App\Filters;

use App\Exceptions\HttpError;
use App\Libraries\SubscriptionService;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Use after 'auth' on business routes. A company that has never chosen a plan (no free month started, nothing bought)
 * gets 402 until it does; the frontend then opens /plans. Admin accounts need no plan.
 */
class SubscriptionFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $user = service('currentUser');
        if ($user->isAdmin) {
            return;
        }
        if ((new SubscriptionService())->current($user->companyId)['status'] === SubscriptionService::NONE) {
            throw new HttpError(402, 'Please choose a plan to continue: start your free month or buy a plan.');
        }
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
    }
}
