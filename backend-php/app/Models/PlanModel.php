<?php

namespace App\Models;

use App\Exceptions\HttpError;
use CodeIgniter\Model;

/**
 * Subscription plans (seeded by CreatePlansTable). Prices are INR, GST included.
 */
class PlanModel extends Model
{
    public const TRIAL = 'trial';
    public const FREE  = 'free';

    protected $table         = 'plans';
    protected $returnType    = 'array';
    protected $allowedFields = ['code', 'name', 'price', 'duration_months', 'can_export', 'is_purchasable', 'sort_order'];

    /**
     * @return array<string, mixed>
     */
    public function byCode(string $code): array
    {
        $plan = $this->where('code', $code)->first();
        if (! $plan) {
            throw new HttpError(500, "Plan '{$code}' is missing. Run the migrations.");
        }

        return $plan;
    }

    /**
     * The plans a company can buy, in display order.
     *
     * @return list<array<string, mixed>>
     */
    public function purchasable(): array
    {
        return array_map(self::toDto(...), $this->where('is_purchasable', 1)->orderBy('sort_order')->findAll());
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function toDto(array $row): array
    {
        return [
            'id'             => (int) $row['id'],
            'code'           => $row['code'],
            'name'           => $row['name'],
            'price'          => (float) $row['price'],
            'durationMonths' => (int) $row['duration_months'],
            // Excel/PDF downloads and sending PDFs.
            'canExport' => (bool) $row['can_export'],
        ];
    }
}
