<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Exceptions\HttpError;
use App\Libraries\PlanPaymentService;
use App\Libraries\RateLimit;
use App\Libraries\SubscriptionService;
use App\Models\PlanModel;
use App\Models\SubscriptionPaymentModel;

/**
 * /api/subscription — the logged-in company's plan, the plans it can buy, and its plan payments.
 * Not behind SubscriptionFilter: a company without a plan needs these to choose one.
 */
class Subscription extends BaseController
{
    public function show()
    {
        return $this->json($this->overview());
    }

    /**
     * POST /api/subscription/free — starts the free month (once per company).
     */
    public function startFree()
    {
        if (service('currentUser')->isAdmin) {
            throw new HttpError(400, "Admin accounts don't need a plan.");
        }
        (new SubscriptionService())->startTrial($this->companyId());

        return $this->json($this->overview(), 201);
    }

    /**
     * POST /api/subscription/checkout { planCode } — records the payment and returns the signed PayU form
     * ({ mode: 'payu', action, fields }) for the browser to post; PayU then sends the browser to payuCallback.
     * In demo mode returns { mode: 'demo', paymentId } for demoPay.
     */
    public function checkout()
    {
        $user = service('currentUser');
        if ($user->isAdmin) {
            throw new HttpError(400, "Admin accounts don't need a plan.");
        }
        // Each checkout records a pending payment: 20 an hour is plenty for a person retrying.
        RateLimit::perIp('checkout', (string) $user->companyId, 20, HOUR);
        $planCode = $this->body()['planCode'] ?? null;
        if (! is_string($planCode) || $planCode === '') {
            throw new HttpError(400, 'Please fix the highlighted fields.', ['planCode' => 'Choose a plan.']);
        }

        return $this->json((new PlanPaymentService())->checkout($user->companyId, $user->id, $planCode), 201);
    }

    /**
     * POST /api/subscription/demo-pay { paymentId } — demo mode only: "pays" a demo checkout with no real
     * charge and starts the plan period. Answers with the updated overview.
     */
    public function demoPay()
    {
        $user = service('currentUser');
        if ($user->isAdmin) {
            throw new HttpError(400, "Admin accounts don't need a plan.");
        }
        $paymentId = $this->body()['paymentId'] ?? null;
        if (! is_int($paymentId) || $paymentId <= 0) {
            throw new HttpError(400, 'Payment not found.');
        }
        (new PlanPaymentService())->completeDemo($user->companyId, $paymentId);

        return $this->json($this->overview());
    }

    /**
     * POST /api/subscription/payu/callback — PayU sends the browser here (form post) after paying.
     * No login: trust comes from PayU's hash. Answers with a redirect to /plans?payment=paid|failed|pending.
     */
    public function payuCallback()
    {
        try {
            $result = (new PlanPaymentService())->handleResult($this->request->getPost());
            $result = $result === 'invalid' ? 'failed' : $result;
        } catch (\Throwable $e) {
            // The webhook (or support) can still settle it; don't show the customer an error page.
            log_message('error', 'PayU callback failed: {message}', ['message' => $e->getMessage()]);
            $result = 'pending';
        }

        return $this->response->redirect(PlanPaymentService::appUrl() . 'plans?payment=' . $result, 'auto', 303);
    }

    /**
     * POST /api/subscription/payu/webhook — PayU's server-to-server notice (set it in the PayU dashboard
     * for successful and failed payments), so a payment counts even if the browser never comes back.
     */
    public function payuWebhook()
    {
        $result = (new PlanPaymentService())->handleResult($this->request->getPost());

        return $this->response->setStatusCode($result === 'invalid' ? 400 : 200)->setBody($result);
    }

    /**
     * @return array<string, mixed>
     */
    private function overview(): array
    {
        $companyId = $this->companyId();
        $plans     = model(PlanModel::class);
        $payments  = new PlanPaymentService();

        return [
            // Admin accounts use the app without a plan.
            'exempt'       => service('currentUser')->isAdmin,
            // Plans can be bought online: with PayU, or in demo mode (no real charge).
            'canPayOnline' => $payments->mode() !== null,
            'paymentMode'  => $payments->mode(),
            'subscription' => (new SubscriptionService())->current($companyId),
            'trialPlan'    => PlanModel::toDto($plans->byCode(PlanModel::TRIAL)),
            'freePlan'     => PlanModel::toDto($plans->byCode(PlanModel::FREE)),
            'plans'        => $plans->purchasable(),
            'payments'     => model(SubscriptionPaymentModel::class)->listForCompany($companyId),
        ];
    }
}
