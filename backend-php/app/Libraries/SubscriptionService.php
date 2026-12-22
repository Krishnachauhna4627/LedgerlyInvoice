<?php

namespace App\Libraries;

use App\Exceptions\HttpError;
use App\Models\PlanModel;
use App\Models\SubscriptionModel;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Which plan a company is on. Statuses:
 * - none:   never chose a plan. Same access as Free (SubscriptionFilter) until it starts the free month or buys a plan.
 * - trial:  the free month, full access.
 * - active: a paid period, full access.
 * - free:   trial or paid period over: create and view only, no Excel/PDF downloads and no sending PDFs.
 * Expiry is worked out from ends_at on each call, so no cron job is needed. Admin accounts need no plan.
 */
class SubscriptionService
{
    public const NONE   = 'none';
    public const TRIAL  = 'trial';
    public const ACTIVE = 'active';
    public const FREE   = 'free';

    /**
     * The company's plan right now.
     *
     * @return array{status: string, plan: array<string, mixed>|null, startsAt: ?string, endsAt: ?string, canExport: bool}
     */
    public function current(int $companyId): array
    {
        return $this->currentForCompanies([$companyId])[$companyId];
    }

    /**
     * current() for several companies at once (admin user list).
     *
     * @param list<int> $companyIds
     *
     * @return array<int, array{status: string, plan: array<string, mixed>|null, startsAt: ?string, endsAt: ?string, canExport: bool}>
     */
    public function currentForCompanies(array $companyIds): array
    {
        $rows   = model(SubscriptionModel::class)->rowsByCompany($companyIds);
        $result = [];
        $free   = null;
        foreach ($companyIds as $companyId) {
            $companyRows = $rows[$companyId] ?? [];
            if ($companyRows === []) {
                $result[$companyId] = ['status' => self::NONE, 'plan' => null, 'startsAt' => null, 'endsAt' => null, 'canExport' => false];

                continue;
            }
            $live = self::pickLive($companyRows);
            if ($live === null) {
                $free ??= PlanModel::toDto(model(PlanModel::class)->byCode(PlanModel::FREE));
                $result[$companyId] = ['status' => self::FREE, 'plan' => $free, 'startsAt' => null, 'endsAt' => null, 'canExport' => $free['canExport']];

                continue;
            }
            $plan               = PlanModel::toDto(['id' => $live['plan_id']] + $live);
            $result[$companyId] = [
                'status'    => $live['code'] === PlanModel::TRIAL ? self::TRIAL : self::ACTIVE,
                'plan'      => $plan,
                'startsAt'  => iso_timestamp($live['starts_at']),
                'endsAt'    => iso_timestamp($live['ends_at']),
                'canExport' => $plan['canExport'],
            ];
        }

        return $result;
    }

    public function canExport(int $companyId): bool
    {
        return $this->current($companyId)['canExport'];
    }

    /**
     * Starts the free month (full access, then the Free plan). Only once per company: a company that
     * already had any plan can't start it again.
     */
    public function startTrial(int $companyId): int
    {
        $db = db_connect();
        $db->transException(true)->transStart();
        // Lock the company row: two clicks at the same moment wait for each other, so only one free month starts.
        $db->query('SELECT id FROM companies WHERE id = ? FOR UPDATE', [$companyId]);
        if (model(SubscriptionModel::class)->existsFor($companyId)) {
            $db->transComplete();

            throw new HttpError(409, "You've already used your free month.");
        }
        $trial = model(PlanModel::class)->byCode(PlanModel::TRIAL);
        $id    = $this->insertPeriod($companyId, $trial, new DateTimeImmutable('now', new DateTimeZone('UTC')));
        $db->transComplete();

        return $id;
    }

    /**
     * Starts a paid period of a plan (after a successful payment; whether the plan can be bought was checked
     * when the payment was made). It begins when the company's current period ends, or now if that is
     * already over, so renewing early keeps the days left. Returns the new subscription's id.
     */
    public function startPaidPeriod(int $companyId, int $planId): int
    {
        $plan = model(PlanModel::class)->find($planId);
        if (! $plan) {
            throw new HttpError(500, "Plan {$planId} is missing.");
        }

        $db = db_connect();
        $db->transException(true)->transStart();
        // Two payments settling at the same moment (two tabs, callback + webhook) wait for each other here, so the
        // second period starts where the first ends instead of both covering the same month.
        $db->query('SELECT id FROM companies WHERE id = ? FOR UPDATE', [$companyId]);
        $utc   = new DateTimeZone('UTC');
        $now   = new DateTimeImmutable('now', $utc);
        $end   = model(SubscriptionModel::class)->latestEndFor($companyId);
        $start = $end !== null && ($endAt = new DateTimeImmutable($end, $utc)) > $now ? $endAt : $now;
        $id    = $this->insertPeriod($companyId, $plan, $start);
        $db->transComplete();

        return $id;
    }

    /**
     * The live period among a company's subscriptions (when periods overlap, the one that ends last), or null.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, mixed>|null
     */
    private static function pickLive(array $rows): ?array
    {
        $now  = gmdate('Y-m-d H:i:s');
        $best = null;
        foreach ($rows as $row) {
            $live = $row['status'] === SubscriptionModel::ACTIVE
                && $row['starts_at'] <= $now
                && ($row['ends_at'] === null || $row['ends_at'] > $now);
            if (! $live) {
                continue;
            }
            if ($best === null || self::endsLater($row, $best)) {
                $best = $row;
            }
        }

        return $best;
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private static function endsLater(array $a, array $b): bool
    {
        if ($a['ends_at'] === $b['ends_at']) {
            return (int) $a['id'] > (int) $b['id'];
        }
        if ($a['ends_at'] === null || $b['ends_at'] === null) {
            return $a['ends_at'] === null;
        }

        return $a['ends_at'] > $b['ends_at'];
    }

    /**
     * @param array<string, mixed> $plan
     */
    private function insertPeriod(int $companyId, array $plan, DateTimeImmutable $start): int
    {
        $months = (int) $plan['duration_months'];

        return (int) model(SubscriptionModel::class)->insert([
            'company_id' => $companyId,
            'plan_id'    => (int) $plan['id'],
            'status'     => SubscriptionModel::ACTIVE,
            'starts_at'  => $start->format('Y-m-d H:i:s'),
            'ends_at'    => $months > 0 ? self::addMonths($start, $months)->format('Y-m-d H:i:s') : null,
        ]);
    }

    /**
     * $date plus $months calendar months, kept within the target month (31 Jan + 1 month = 28/29 Feb, not 3 Mar).
     * From the last day of a month it goes to the last day of the target month (28 Feb + 1 month = 31 Mar), so
     * renewals chained from a month-end don't get stuck on the 28th and lose days.
     */
    private static function addMonths(DateTimeImmutable $date, int $months): DateTimeImmutable
    {
        $firstOfTarget = $date->modify('first day of this month')->modify("+{$months} months");
        $lastOfTarget  = (int) $firstOfTarget->format('t');
        $day           = (int) $date->format('j') === (int) $date->format('t') ? $lastOfTarget : min((int) $date->format('j'), $lastOfTarget);

        return $firstOfTarget->setDate((int) $firstOfTarget->format('Y'), (int) $firstOfTarget->format('n'), $day);
    }
}
