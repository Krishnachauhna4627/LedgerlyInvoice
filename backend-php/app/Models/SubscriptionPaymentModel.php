<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * Payments for paid plans. amount includes GST; gst_amount is the GST part of it.
 */
class SubscriptionPaymentModel extends Model
{
    public const CREATED  = 'created';
    public const PAID     = 'paid';
    public const FAILED   = 'failed';
    public const REFUNDED = 'refunded';

    protected $table         = 'subscription_payments';
    protected $returnType    = 'array';
    protected $allowedFields = [
        'company_id', 'plan_id', 'subscription_id', 'amount', 'gst_amount', 'currency', 'status',
        'gateway', 'gateway_order_id', 'gateway_payment_id', 'paid_at',
    ];

    /**
     * @return list<array<string, mixed>>
     */
    public function listForCompany(int $companyId): array
    {
        $rows = $this->db->table('subscription_payments')
            ->select('subscription_payments.*, plans.name AS plan_name')
            ->join('plans', 'plans.id = subscription_payments.plan_id')
            ->where('subscription_payments.company_id', $companyId)
            ->orderBy('subscription_payments.id', 'desc')
            ->get()->getResultArray();

        return array_map(self::toDto(...), $rows);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function toDto(array $row): array
    {
        return [
            'id'        => (int) $row['id'],
            'planName'  => $row['plan_name'] ?? null,
            'amount'    => (float) $row['amount'],
            'gstAmount' => (float) $row['gst_amount'],
            'currency'  => $row['currency'],
            'status'    => $row['status'],
            'paidAt'    => iso_timestamp($row['paid_at']),
            'createdAt' => iso_timestamp($row['created_at']),
        ];
    }
}
