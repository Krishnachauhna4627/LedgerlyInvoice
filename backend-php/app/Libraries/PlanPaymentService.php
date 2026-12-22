<?php

namespace App\Libraries;

use App\Exceptions\HttpError;
use App\Models\CompanyModel;
use App\Models\PlanModel;
use App\Models\SubscriptionPaymentModel;
use App\Models\UserModel;
use Config\Payu;

/**
 * Buying a plan online with PayU Hosted Checkout:
 * 1. checkout(): records a 'created' payment and returns the signed form the browser posts to PayU.
 * 2. PayU posts the result to /api/subscription/payu/callback (the browser coming back) and, if set up in the
 *    PayU dashboard, to /api/subscription/payu/webhook. Both go through handleResult(): the hash is checked,
 *    then the payment becomes 'paid' (and the plan period starts) or 'failed'.
 * A payment is marked paid only once (conditional UPDATE in a transaction), so the callback and the webhook
 * arriving together never start two periods.
 */
class PlanPaymentService
{
    /** Plan prices include GST at 18%. */
    private const GST_RATE = 0.18;

    /** Gateway name stored for demo payments (no real charge). */
    public const DEMO_GATEWAY = 'demo';

    private readonly Payu $config;
    private readonly PayuGateway $gateway;

    public function __construct()
    {
        $this->config  = config(Payu::class);
        $this->gateway = new PayuGateway($this->config);
    }

    public function enabled(): bool
    {
        return $this->config->enabled();
    }

    /**
     * Demo payments (PayU not set up and PAYMENT_DEMO on): a plan is "bought" with no real charge.
     */
    public function demoEnabled(): bool
    {
        return $this->config->demoEnabled();
    }

    /**
     * How plans are bought: 'payu', 'demo', or null (online payment is off).
     */
    public function mode(): ?string
    {
        return $this->enabled() ? 'payu' : ($this->demoEnabled() ? 'demo' : null);
    }

    /**
     * PayU: records a 'created' payment and returns { mode: 'payu', action, fields }, the signed form to post.
     * Demo: records a 'created' payment and returns { mode: 'demo', paymentId }; completeDemo() then pays it.
     *
     * @return array<string, mixed>
     */
    public function checkout(int $companyId, int $userId, string $planCode): array
    {
        $mode = $this->mode();
        if ($mode === null) {
            throw new HttpError(503, 'Online payment is not available yet. Please try again later.');
        }
        $plan = model(PlanModel::class)->where('code', $planCode)->where('is_purchasable', 1)->first();
        if (! $plan) {
            throw new HttpError(400, 'This plan cannot be bought.');
        }

        if ($mode === 'demo') {
            $id = $this->createPayment($companyId, $plan, self::DEMO_GATEWAY);
            model(SubscriptionPaymentModel::class)->update($id, ['gateway_order_id' => 'DEMO' . $id . 'T' . strtoupper(bin2hex(random_bytes(4)))]);

            return ['mode' => 'demo', 'paymentId' => $id];
        }

        $user    = model(UserModel::class)->select('name, email, phone')->find($userId) ?? [];
        $company = model(CompanyModel::class)->select('name, email, phone')->find($companyId) ?? [];
        $email   = trim((string) (($user['email'] ?? '') ?: ($company['email'] ?? '')));
        $phone   = preg_replace('/\D/', '', (string) (($user['phone'] ?? '') ?: ($company['phone'] ?? '')));
        if ($email === '') {
            throw new HttpError(400, 'Add your email address in Settings before paying, so we can send your receipt.');
        }
        if (strlen($phone) < 10) {
            throw new HttpError(400, 'Add your phone number in Settings before paying.');
        }

        $id = $this->createPayment($companyId, $plan, PayuGateway::NAME);
        // Unique per attempt, letters and digits only, at most 25 characters.
        $txnid = 'LGP' . $id . 'T' . strtoupper(bin2hex(random_bytes(4)));
        model(SubscriptionPaymentModel::class)->update($id, ['gateway_order_id' => $txnid]);

        $callback = self::appUrl() . 'api/subscription/payu/callback';

        return [
            'mode'   => 'payu',
            'action' => $this->gateway->paymentUrl(),
            'fields' => $this->gateway->formFields([
                'txnid'       => $txnid,
                'amount'      => self::money((float) $plan['price']),
                'productinfo' => self::clean('Gogna Books ' . $plan['name'] . ' plan', 100),
                'firstname'   => self::clean((string) (($user['name'] ?? '') ?: ($company['name'] ?? '')), 60) ?: 'Customer',
                'email'       => self::clean($email, 254),
                'phone'       => substr($phone, -10),
                'surl'        => $callback,
                'furl'        => $callback,
            ]),
        ];
    }

    /**
     * Demo mode: marks the company's demo payment paid and starts the plan period. No money moves; the card
     * details the customer typed never leave the browser.
     */
    public function completeDemo(int $companyId, int $paymentId): void
    {
        if (! $this->demoEnabled()) {
            throw new HttpError(503, 'Demo payments are turned off.');
        }
        $payment = model(SubscriptionPaymentModel::class)
            ->where('id', $paymentId)
            ->where('company_id', $companyId)
            ->where('gateway', self::DEMO_GATEWAY)
            ->first();
        if (! $payment) {
            throw new HttpError(404, 'Payment not found.');
        }
        if ($payment['status'] === SubscriptionPaymentModel::PAID) {
            return;
        }
        $this->markPaid($payment, 'DEMO' . $paymentId);
    }

    /**
     * @param array<string, mixed> $plan
     */
    private function createPayment(int $companyId, array $plan, string $gateway): int
    {
        $amount = round((float) $plan['price'], 2);

        return (int) model(SubscriptionPaymentModel::class)->insert([
            'company_id' => $companyId,
            'plan_id'    => (int) $plan['id'],
            'amount'     => $amount,
            'gst_amount' => round($amount - $amount / (1 + self::GST_RATE), 2),
            'currency'   => 'INR',
            'status'     => SubscriptionPaymentModel::CREATED,
            'gateway'    => $gateway,
        ]);
    }

    /**
     * Applies a result PayU posted. Returns what happened: 'paid', 'failed', 'pending' or 'invalid'
     * (wrong hash, unknown transaction or amount mismatch: nothing was changed).
     *
     * @param array<string, mixed> $post
     */
    public function handleResult(array $post): string
    {
        // PayU posts plain fields; anything else (e.g. txnid[]=x from someone probing the public URL) is not
        // a real result, and would break the string handling below (a 500).
        foreach ($post as $value) {
            if (! is_scalar($value) && $value !== null) {
                return 'invalid';
            }
        }
        if (! $this->enabled() || ! $this->gateway->verifyResponse($post)) {
            log_message('warning', 'PayU result with a bad hash for txnid {txnid}', ['txnid' => (string) ($post['txnid'] ?? '')]);

            return 'invalid';
        }
        if (! isset($post['txnid'], $post['amount']) || $post['txnid'] === '') {
            return 'invalid';
        }
        $payments = model(SubscriptionPaymentModel::class);
        $payment  = $payments->where('gateway', PayuGateway::NAME)->where('gateway_order_id', (string) $post['txnid'])->first();
        if (! $payment || self::money((float) $payment['amount']) !== self::money((float) $post['amount'])) {
            log_message('warning', 'PayU result for unknown txnid or wrong amount: {txnid}', ['txnid' => (string) $post['txnid']]);

            return 'invalid';
        }

        $status = strtolower((string) ($post['status'] ?? ''));
        if ($status === 'success') {
            $this->markPaid($payment, (string) ($post['mihpayid'] ?? ''));

            return 'paid';
        }
        if ($status === 'failure') {
            // Only a payment still waiting; a later failed retry never undoes a payment that went through.
            db_connect()->table('subscription_payments')
                ->where('id', (int) $payment['id'])
                ->where('status', SubscriptionPaymentModel::CREATED)
                ->update(['status' => SubscriptionPaymentModel::FAILED]);

            return $payment['status'] === SubscriptionPaymentModel::PAID ? 'paid' : 'failed';
        }

        return $payment['status'] === SubscriptionPaymentModel::PAID ? 'paid' : 'pending';
    }

    /**
     * Where the app is opened (FRONTEND_URL, else app.baseURL). Used for the PayU callback (the frontend host
     * passes /api on to this backend) and to send the browser back to the plans page.
     */
    public static function appUrl(): string
    {
        return rtrim((string) (env('FRONTEND_URL') ?: config('App')->baseURL), '/') . '/';
    }

    /**
     * @param array<string, mixed> $payment
     */
    private function markPaid(array $payment, string $gatewayPaymentId): void
    {
        $db = db_connect();
        $db->transException(true)->transStart();
        // Company lock first (see SubscriptionService::startPaidPeriod), before any row of it is touched.
        $db->query('SELECT id FROM companies WHERE id = ? FOR UPDATE', [(int) $payment['company_id']]);
        $db->table('subscription_payments')
            ->where('id', (int) $payment['id'])
            ->whereIn('status', [SubscriptionPaymentModel::CREATED, SubscriptionPaymentModel::FAILED])
            ->update([
                'status'             => SubscriptionPaymentModel::PAID,
                'gateway_payment_id' => $gatewayPaymentId !== '' ? $gatewayPaymentId : null,
                'paid_at'            => gmdate('Y-m-d H:i:s'),
            ]);
        if ($db->affectedRows() === 1) {
            $subscriptionId = (new SubscriptionService())->startPaidPeriod((int) $payment['company_id'], (int) $payment['plan_id']);
            $db->table('subscription_payments')->where('id', (int) $payment['id'])->update(['subscription_id' => $subscriptionId]);
        }
        $db->transComplete();
    }

    private static function money(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }

    /**
     * PayU fields must not contain '|' (the hash separator); keep them short and on one line.
     */
    private static function clean(string $value, int $max): string
    {
        return mb_substr(trim((string) preg_replace('/[|\r\n\t]+/', ' ', $value)), 0, $max);
    }
}
