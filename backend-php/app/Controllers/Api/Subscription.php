<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Exceptions\HttpError;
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
     * @return array<string, mixed>
     */
    private function overview(): array
    {
        $companyId = $this->companyId();
        $plans     = model(PlanModel::class);

        return [
            // Admin accounts use the app without a plan.
            'exempt'       => service('currentUser')->isAdmin,
            'subscription' => (new SubscriptionService())->current($companyId),
            'trialPlan'    => PlanModel::toDto($plans->byCode(PlanModel::TRIAL)),
            'freePlan'     => PlanModel::toDto($plans->byCode(PlanModel::FREE)),
            'plans'        => $plans->purchasable(),
            'payments'     => model(SubscriptionPaymentModel::class)->listForCompany($companyId),
        ];
    }
}
