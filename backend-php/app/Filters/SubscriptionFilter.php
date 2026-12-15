<?php

namespace App\Filters;

use App\Exceptions\HttpError;
use App\Libraries\SubscriptionService;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Use after 'auth' on business routes. Admin accounts need no plan.
 *
 * Plain 'subscription' lets every company in, with or without a plan: a company that has never chosen a plan
 * gets the same access as the Free plan (dashboard, sale invoices, receipts, parties and products).
 *
 * 'subscription:paid' also needs full access (the free month or a paid plan): purchases, payments, reports and the
 * party / stock ledgers are not on the Free plan, nor for a company without a plan. Those get 402.
 */
class SubscriptionFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $user = service('currentUser');
        if ($user->isAdmin || ! in_array('paid', (array) $arguments, true)) {
            return;
        }
        $status = (new SubscriptionService())->current($user->companyId)['status'];
        if ($status === SubscriptionService::NONE || $status === SubscriptionService::FREE) {
            throw new HttpError(402, 'This feature is available on paid plans. Start your free month or buy a plan to use it.');
        }
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
    }
}
