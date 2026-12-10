<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * A company's plan periods. Dates are UTC DATETIMEs; ends_at NULL never ends.
 */
class SubscriptionModel extends Model
{
    public const ACTIVE    = 'active';
    public const CANCELLED = 'cancelled';

    protected $table         = 'subscriptions';
    protected $returnType    = 'array';
    protected $allowedFields = ['company_id', 'plan_id', 'status', 'starts_at', 'ends_at'];

    /**
     * Every subscription of these companies, with its plan's columns, grouped by company id.
     *
     * @param list<int> $companyIds
     *
     * @return array<int, list<array<string, mixed>>>
     */
    public function rowsByCompany(array $companyIds): array
    {
        if ($companyIds === []) {
            return [];
        }
        $rows = $this->db->table('subscriptions')
            ->select('subscriptions.*, plans.code, plans.name, plans.price, plans.duration_months, plans.can_export')
            ->join('plans', 'plans.id = subscriptions.plan_id')
            ->whereIn('subscriptions.company_id', $companyIds)
            ->get()->getResultArray();

        $byCompany = [];
        foreach ($rows as $row) {
            $byCompany[(int) $row['company_id']][] = $row;
        }

        return $byCompany;
    }

    /**
     * When the company's latest active period ends (UTC), or null if it has none. A new paid period starts
     * there, so buying early doesn't waste the days left.
     */
    public function latestEndFor(int $companyId): ?string
    {
        $row = $this->select('MAX(ends_at) AS ends_at')
            ->where('company_id', $companyId)
            ->where('status', self::ACTIVE)
            ->first();

        return $row['ends_at'] ?? null;
    }

    public function existsFor(int $companyId): bool
    {
        return $this->where('company_id', $companyId)->countAllResults() > 0;
    }
}
