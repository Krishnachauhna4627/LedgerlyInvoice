<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Exceptions\HttpError;
use App\Libraries\CashBankService;
use App\Libraries\Gst;
use App\Libraries\InvoiceService;
use CodeIgniter\Database\BaseBuilder;

/**
 * /api/reports — port of modules/reports/reports.js. Drafts are not sales, so every report leaves them out.
 * The purchases report is PHP-only (the Node backend has no purchases).
 */
class Reports extends BaseController
{
    private const SUM_COLUMNS = 'COUNT(*) AS count, SUM(sub_total) AS subTotal, SUM(total_cgst) AS cgst, SUM(total_sgst) AS sgst,'
        . ' SUM(total_igst) AS igst, SUM(total_tax) AS tax, SUM(grand_total) AS total';

    /**
     * Dashboard for ?period= (this_month — the default — last_month, this_quarter, last_6_months, this_year = financial
     * year, or custom with ?from & ?to):
     * money in and out over the period, receivable/payable balances at its end, each with the same figure for the
     * previous period (for the % change), plus month-by-month trend for the charts and sparklines.
     */
    public function dashboard()
    {
        $companyId = $this->companyId();
        $db        = db_connect();
        $period    = $this->request->getGet('period') ?? 'this_month';
        if (! is_string($period) || ! in_array($period, self::DASHBOARD_PERIODS, true)) {
            throw new HttpError(404, 'Not found.');
        }
        // Custom period: ?from and ?to (both 'YYYY-MM-DD').
        $range = $period === 'custom' ? $this->range() : [];
        if ($period === 'custom' && (! isset($range['from'], $range['to']) || $range['from'] > $range['to'])) {
            throw new HttpError(400, 'Please fix the highlighted fields.', ['from' => 'Choose a "From" date on or before the "To" date.']);
        }
        ['from' => $from, 'to' => $to, 'prevFrom' => $prevFrom, 'prevTo' => $prevTo, 'months' => $months]
            = self::dashboardPeriod($period, today(), $range['from'] ?? null, $range['to'] ?? null);

        $flows = function (string $f, string $t) use ($companyId): array {
            $sales     = $this->issuedInvoices($companyId, ['from' => $f, 'to' => $t])->select('COUNT(*) AS count, SUM(grand_total) AS amount', false)->get()->getRowArray();
            $purchases = $this->purchasesIn($companyId, ['from' => $f, 'to' => $t])->select('COUNT(*) AS count, SUM(grand_total) AS amount', false)->get()->getRowArray();
            $received  = self::sumIn('receipts', 'receipt_date', $companyId, $f, $t);
            $paid      = self::sumIn('vendor_payments', 'payment_date', $companyId, $f, $t);

            return array_map(static fn (array $r): array => ['amount' => (float) ($r['amount'] ?? 0), 'count' => (int) $r['count']],
                compact('sales', 'purchases', 'received', 'paid'));
        };
        $now  = $flows($from, $to);
        $prev = $flows($prevFrom, $prevTo);
        ['receivable' => $receivable, 'payable' => $payable]         = self::balancesAt($companyId, $to);
        ['receivable' => $prevReceivable, 'payable' => $prevPayable] = self::balancesAt($companyId, $prevTo);

        // Vendors: saved parties with purchases / payments, plus vendor names on old purchases / payments that aren't
        // linked to a party and match none. Customers: every other saved party (each party is counted once).
        // Explicit collation: the purchases tables and clients were created with different defaults on some servers.
        // Expense / income heads aren't customers or vendors.
        $partyCount  = $db->table('clients')->where('company_id', $companyId)->where('party_type', 'party')->countAllResults();
        $vendorParty = $db->query(
            "SELECT COUNT(*) AS n FROM clients c WHERE c.company_id = ? AND c.party_type = 'party' AND (
               EXISTS (SELECT 1 FROM purchases p WHERE p.client_id = c.id)
               OR EXISTS (SELECT 1 FROM vendor_payments vp WHERE vp.client_id = c.id))",
            [$companyId],
        )->getRowArray();
        $vendorNames = $db->query(
            'SELECT COUNT(*) AS n FROM (
               SELECT vendor_name FROM purchases WHERE company_id = ? AND client_id IS NULL
               UNION SELECT vendor_name FROM vendor_payments WHERE company_id = ? AND client_id IS NULL) v
             WHERE NOT EXISTS (SELECT 1 FROM clients c WHERE c.company_id = ? AND c.name COLLATE utf8mb4_unicode_ci = v.vendor_name COLLATE utf8mb4_unicode_ci)',
            [$companyId, $companyId, $companyId],
        )->getRowArray();

        $stat = static fn (array $cur, array $old): array => [...$cur, 'previous' => $old['amount']];

        return $this->json([
            'period'         => ['key' => $period, 'from' => $from, 'to' => $to],
            'sales'          => $stat($now['sales'], $prev['sales']),
            'purchases'      => $stat($now['purchases'], $prev['purchases']),
            'received'       => $stat($now['received'], $prev['received']),
            'paid'           => $stat($now['paid'], $prev['paid']),
            // Balances at the end of the period; count = customers / vendors with dues.
            'receivable'     => $stat($receivable, $prevReceivable),
            'payable'        => $stat($payable, $prevPayable),
            'clientCount'    => $partyCount - (int) $vendorParty['n'],
            'vendorCount'    => (int) $vendorParty['n'] + (int) $vendorNames['n'],
            'itemCount'      => $db->table('items')->where('company_id', $companyId)->countAllResults(),
            'trend'          => $this->monthlyTrend($companyId, $to, $months),
            'recentInvoices' => (new InvoiceService())->listInvoices($companyId, ['sort' => 'date_desc', 'limit' => 6]),
        ]);
    }

    // MySQL's earliest supported DATE.
    private const EARLIEST_DATE = '1000-01-01';

    private const DASHBOARD_PERIODS = ['this_month', 'last_month', 'this_quarter', 'last_6_months', 'this_year', 'custom'];

    /**
     * The period's dates, and the previous period of the same kind cut to the same length (so month-to-date is
     * compared with the same days of last month). months = how many months the trend charts show.
     * 'custom' uses $customFrom – $customTo and compares with the same number of days just before it.
     *
     * @return array{from: string, to: string, prevFrom: string, prevTo: string, months: int}
     */
    public static function dashboardPeriod(string $period, string $today, ?string $customFrom = null, ?string $customTo = null): array
    {
        if ($period === 'custom' && $customFrom !== null && $customTo !== null) {
            $days    = (int) ((strtotime($customTo) - strtotime($customFrom)) / 86400) + 1;
            // The previous period never starts before MySQL's earliest DATE: a range from year 0001 would
            // otherwise give a negative year, which MySQL refuses (a 500). With no room before $customFrom
            // at all, the previous period is empty (from after to).
            $min      = strtotime(self::EARLIEST_DATE);
            $prevTo   = strtotime($customFrom . ' -1 day');
            if ($prevTo < $min) {
                $prevTo   = $min;
                $prevFrom = $min + 86400;
            } else {
                $prevFrom = max($min, strtotime(date('Y-m-d', $prevTo) . ' -' . ($days - 1) . ' days'));
            }
            [$fy, $fm] = array_map('intval', explode('-', $customFrom));
            [$ty, $tm] = array_map('intval', explode('-', $customTo));

            return [
                'from'     => $customFrom,
                'to'       => $customTo,
                'prevFrom' => date('Y-m-d', $prevFrom),
                'prevTo'   => date('Y-m-d', $prevTo),
                // The trend charts show the months the period covers (at least 6, at most 24).
                'months'   => min(24, max(6, ($ty * 12 + $tm) - ($fy * 12 + $fm) + 1)),
            ];
        }
        [$y, $m] = array_map('intval', explode('-', $today));
        [$from, $to, $length] = match ($period) {
            'last_month'   => [self::monthStart($y, $m - 1), self::monthEnd($y, $m - 1), 1],
            'this_quarter' => [self::monthStart($y, $m - ($m - 1) % 3), $today, 3],
            // This month and the 5 before it.
            'last_6_months' => [self::monthStart($y, $m - 5), $today, 6],
            // Indian financial year: 1 April – 31 March.
            'this_year'    => [($m >= 4 ? $y : $y - 1) . '-04-01', $today, 12],
            default        => [self::monthStart($y, $m), $today, 1],
        };
        [$ty, $tm, $td] = array_map('intval', explode('-', $to));
        $prevEnd = self::monthEnd($ty, $tm - $length);
        // Same day of the month, clamped to that month's last day (and the whole month when $to is a month end).
        $prevTo  = $to === self::monthEnd($ty, $tm) ? $prevEnd : min($prevEnd, substr($prevEnd, 0, 8) . sprintf('%02d', $td));
        [$fy, $fm] = array_map('intval', explode('-', $from));

        return [
            'from'     => $from,
            'to'       => $to,
            'prevFrom' => self::monthStart($fy, $fm - $length),
            'prevTo'   => $prevTo,
            'months'   => max(6, $length === 12 ? ($ty * 12 + $tm) - ($fy * 12 + $fm) + 1 : 6),
        ];
    }

    // Month arithmetic by hand: mktime() reads years 0–100 as 1970–2069, which mislabelled early custom periods.
    // $m may be out of 1–12 (e.g. 0 is December of the year before).
    private static function monthStart(int $y, int $m): string
    {
        $index = $y * 12 + ($m - 1);

        return sprintf('%04d-%02d-01', intdiv($index, 12), $index % 12 + 1);
    }

    private static function monthEnd(int $y, int $m): string
    {
        $start = self::monthStart($y, $m);

        return substr($start, 0, 8) . (new \DateTimeImmutable($start))->format('t');
    }

    /**
     * @return array{count: int|string, amount: mixed}
     */
    private static function sumIn(string $table, string $dateColumn, int $companyId, string $from, string $to): array
    {
        return db_connect()->table($table)->select('COUNT(*) AS count, SUM(amount) AS amount', false)
            ->where('company_id', $companyId)->where("{$dateColumn} >=", $from)->where("{$dateColumn} <=", $to)
            ->get()->getRowArray();
    }

    /**
     * Receivable and payable at the end of $date, the way Ledgers shows them: each party's closing balance
     * (opening balance + sales + payments to them − receipts from them − purchases from them) counts once, as
     * receivable when Dr (positive) or payable when Cr (negative). So a party you both sell to and buy from shows
     * its net balance, and opening balances and advances count. Old purchases / payments not linked to a party
     * are added per vendor name (bills − payments) when more was billed than paid.
     *
     * @return array{receivable: array{amount: float, count: int}, payable: array{amount: float, count: int}}
     */
    private static function balancesAt(int $companyId, string $date): array
    {
        return self::balancesAtDates($companyId, [$date])[$date];
    }

    /**
     * balancesAt() for several dates in one query (the dashboard trend asks for every month's end): each party's
     * movements are summed per date bucket (up to the first date, then up to each next one) and added up in order.
     *
     * @param list<string> $dates 'YYYY-MM-DD'
     *
     * @return array<string, array{receivable: array{amount: float, count: int}, payable: array{amount: float, count: int}}>
     */
    private static function balancesAtDates(int $companyId, array $dates): array
    {
        $dates = array_values(array_unique(array_filter($dates, static fn (string $d): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1)));
        sort($dates);
        $db     = db_connect();
        $bucket = static function (string $column) use ($dates, $db): string {
            $cases = '';
            foreach ($dates as $index => $date) {
                $cases .= " WHEN {$column} <= " . $db->escape($date) . " THEN {$index}";
            }

            return "CASE{$cases} END";
        };
        $last    = $db->escape(end($dates));
        $company = (int) $companyId;
        $party   = "JOIN clients c ON c.id = t.client_id AND c.party_type = 'party'";
        // Party balances are Dr-positive; unlinked vendors ("v" keys) too: bills count minus, payments plus.
        $rows = $db->query(
            "SELECT k, b, SUM(amt) AS amt FROM (
               SELECT CONCAT('c', id) AS k, 0 AS b, opening_balance AS amt FROM clients WHERE company_id = {$company} AND party_type = 'party'
               UNION ALL SELECT CONCAT('c', t.client_id), {$bucket('t.invoice_date')}, t.grand_total FROM invoices t {$party}
                 WHERE t.company_id = {$company} AND t.status <> 'draft' AND t.invoice_date <= {$last}
               UNION ALL SELECT CONCAT('c', t.client_id), {$bucket('t.payment_date')}, t.amount FROM vendor_payments t {$party}
                 WHERE t.company_id = {$company} AND t.payment_date <= {$last}
               UNION ALL SELECT CONCAT('c', t.client_id), {$bucket('t.receipt_date')}, -t.amount FROM receipts t {$party}
                 WHERE t.company_id = {$company} AND t.receipt_date <= {$last}
               UNION ALL SELECT CONCAT('c', t.client_id), {$bucket('t.purchase_date')}, -t.grand_total FROM purchases t {$party}
                 WHERE t.company_id = {$company} AND t.purchase_date <= {$last}
               UNION ALL SELECT CONCAT('v', COALESCE(vendor_name, '')), {$bucket('purchase_date')}, -grand_total FROM purchases
                 WHERE company_id = {$company} AND client_id IS NULL AND purchase_date <= {$last}
               UNION ALL SELECT CONCAT('v', COALESCE(vendor_name, '')), {$bucket('payment_date')}, amount FROM vendor_payments
                 WHERE company_id = {$company} AND client_id IS NULL AND payment_date <= {$last}
             ) u GROUP BY k, b",
        )->getResultArray();

        $byKey = [];
        foreach ($rows as $row) {
            $byKey[$row['k']][(int) $row['b']] = (float) $row['amt'];
        }
        $empty  = ['amount' => 0.0, 'count' => 0];
        $result = [];
        foreach ($dates as $index => $date) {
            $receivable = $empty;
            $payable    = $empty;
            foreach ($byKey as $key => $buckets) {
                $sum = 0.0;
                foreach ($buckets as $b => $amount) {
                    if ($b <= $index) {
                        $sum += $amount;
                    }
                }
                $bal = Gst::round2($sum);
                if ($key[0] === 'c' && $bal > 0) {
                    $receivable = ['amount' => $receivable['amount'] + $bal, 'count' => $receivable['count'] + 1];
                } elseif ($bal < 0) {
                    // A party in credit, or an unlinked vendor billed more than paid (overpaid ones don't count).
                    $payable = ['amount' => $payable['amount'] - $bal, 'count' => $payable['count'] + 1];
                }
            }
            $receivable['amount'] = Gst::round2($receivable['amount']);
            $payable['amount']    = Gst::round2($payable['amount']);
            $result[$date]        = ['receivable' => $receivable, 'payable' => $payable];
        }

        return $result;
    }

    /**
     * The last $months months up to $to's month: sales, purchases, received and paid in each, and the
     * receivable / payable balances at each month's end (or at $to for its own month).
     *
     * @return list<array<string, mixed>>
     */
    private function monthlyTrend(int $companyId, string $to, int $months): array
    {
        [$ty, $tm] = array_map('intval', explode('-', $to));
        $first = self::monthStart($ty, $tm - $months + 1);
        $db    = db_connect();
        $byMonth = static fn (BaseBuilder $q, string $dateColumn, string $sumColumn): array => array_column(
            $q->select("DATE_FORMAT({$dateColumn}, '%Y-%m') AS month, SUM({$sumColumn}) AS amount", false)
                ->where("{$dateColumn} >=", $first)->where("{$dateColumn} <=", $to)
                ->groupBy('month')->get()->getResultArray(),
            'amount',
            'month',
        );
        $sales     = $byMonth($this->issuedInvoices($companyId, []), 'invoice_date', 'grand_total');
        $purchases = $byMonth($this->purchasesIn($companyId, []), 'purchase_date', 'grand_total');
        $received  = $byMonth($db->table('receipts')->where('company_id', $companyId), 'receipt_date', 'amount');
        $paid      = $byMonth($db->table('vendor_payments')->where('company_id', $companyId), 'payment_date', 'amount');

        $ends = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $ends[$i] = min(self::monthEnd($ty, $tm - $i), $to);
        }
        $balancesAt = self::balancesAtDates($companyId, array_values($ends));

        $trend = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $month    = substr(self::monthStart($ty, $tm - $i), 0, 7);
            $balances = $balancesAt[$ends[$i]];
            $trend[]  = [
                'month'      => $month,
                'sales'      => (float) ($sales[$month] ?? 0),
                'purchases'  => (float) ($purchases[$month] ?? 0),
                'received'   => (float) ($received[$month] ?? 0),
                'paid'       => (float) ($paid[$month] ?? 0),
                'receivable' => $balances['receivable']['amount'],
                'payable'    => $balances['payable']['amount'],
            ];
        }

        return $trend;
    }

    /**
     * Totals, month-by-month and HSN/SAC summary for a date range.
     */
    public function sales()
    {
        $range     = $this->range();
        $companyId = $this->companyId();

        $totals = $this->issuedInvoices($companyId, $range)->select(self::SUM_COLUMNS, false)->get()->getRowArray();
        $byMonth = $this->issuedInvoices($companyId, $range)
            ->select(self::SUM_COLUMNS, false)
            ->select("DATE_FORMAT(invoice_date, '%Y-%m') AS month", false)
            ->groupBy('month')
            ->orderBy('month')
            ->get()->getResultArray();
        $byHsn = $this->issuedInvoices($companyId, $range)
            ->join('invoice_items', 'invoice_items.invoice_id = invoices.id')
            ->select('invoice_items.hsn_sac AS hsnSac, invoice_items.gst_rate AS gstRate')
            ->select('SUM(invoice_items.taxable_amount) AS taxable, SUM(invoice_items.cgst) AS cgst, SUM(invoice_items.sgst) AS sgst,'
                . ' SUM(invoice_items.igst) AS igst, SUM(invoice_items.total_tax) AS tax', false)
            ->groupBy(['invoice_items.hsn_sac', 'invoice_items.gst_rate'])
            ->orderBy('invoice_items.hsn_sac')
            ->get()->getResultArray();

        return $this->json([
            'totals'  => self::toNumbers($totals),
            'byMonth' => array_map(self::toNumbers(...), $byMonth),
            'byHsn'   => array_map(self::toNumbers(...), $byHsn),
        ]);
    }

    /**
     * Purchase bills for a date range: totals, month-by-month and HSN/SAC summary, with the CGST/SGST/IGST split like sales.
     */
    public function purchases()
    {
        $range     = $this->range();
        $companyId = $this->companyId();
        $sums      = 'COUNT(*) AS count, SUM(sub_total) AS subTotal, SUM(total_cgst) AS cgst, SUM(total_sgst) AS sgst,'
            . ' SUM(total_igst) AS igst, SUM(total_tax) AS tax, SUM(grand_total) AS total';

        $totals  = $this->purchasesIn($companyId, $range)->select($sums, false)->get()->getRowArray();
        $byMonth = $this->purchasesIn($companyId, $range)
            ->select($sums, false)
            ->select("DATE_FORMAT(purchase_date, '%Y-%m') AS month", false)
            ->groupBy('month')
            ->orderBy('month')
            ->get()->getResultArray();
        $byHsn = $this->purchasesIn($companyId, $range)
            ->join('purchase_items', 'purchase_items.purchase_id = purchases.id')
            ->select('purchase_items.hsn_sac AS hsnSac, purchase_items.gst_rate AS gstRate')
            ->select('SUM(purchase_items.taxable_amount) AS taxable, SUM(purchase_items.cgst) AS cgst, SUM(purchase_items.sgst) AS sgst,'
                . ' SUM(purchase_items.igst) AS igst, SUM(purchase_items.total_tax) AS tax', false)
            ->groupBy(['purchase_items.hsn_sac', 'purchase_items.gst_rate'])
            ->orderBy('purchase_items.hsn_sac')
            ->get()->getResultArray();

        return $this->json([
            'totals'  => self::toNumbers($totals),
            'byMonth' => array_map(self::toNumbers(...), $byMonth),
            'byHsn'   => array_map(self::toNumbers(...), $byHsn),
        ]);
    }

    /**
     * Cash and every bank account for a date range: opening balance, money in, money out and closing balance.
     */
    public function cashBank()
    {
        $range = $this->range();

        return $this->json((new CashBankService())->summary($this->companyId(), $range['from'] ?? null, $range['to'] ?? null));
    }

    /**
     * Expenses & Income: every expense head (with what was paid to it) and income head (with what was received
     * from it) in the date range, plus totals. Heads with nothing in the period are listed with 0.
     */
    public function heads()
    {
        $range     = $this->range();
        $companyId = $this->companyId();
        $period    = static function (string $dateColumn) use ($range): array {
            $sql  = '';
            $args = [];
            foreach (['from' => '>=', 'to' => '<='] as $key => $op) {
                if (isset($range[$key])) {
                    $sql .= " AND {$dateColumn} {$op} ?";
                    $args[] = $range[$key];
                }
            }

            return [$sql, $args];
        };
        [$paidSql, $paidArgs]         = $period('vp.payment_date');
        [$receivedSql, $receivedArgs] = $period('r.receipt_date');

        $rows = db_connect()->query(
            "SELECT c.id, c.name, c.party_type,
               CASE c.party_type
                 WHEN 'expense' THEN (SELECT COUNT(*) FROM vendor_payments vp WHERE vp.client_id = c.id{$paidSql})
                 ELSE (SELECT COUNT(*) FROM receipts r WHERE r.client_id = c.id{$receivedSql}) END AS entries,
               CASE c.party_type
                 WHEN 'expense' THEN (SELECT COALESCE(SUM(vp.amount), 0) FROM vendor_payments vp WHERE vp.client_id = c.id{$paidSql})
                 ELSE (SELECT COALESCE(SUM(r.amount), 0) FROM receipts r WHERE r.client_id = c.id{$receivedSql}) END AS amount
             FROM clients c
             WHERE c.company_id = ? AND c.party_type IN ('expense', 'income')
             ORDER BY c.name, c.id",
            [...$paidArgs, ...$receivedArgs, ...$paidArgs, ...$receivedArgs, $companyId],
        )->getResultArray();

        $heads = ['expense' => [], 'income' => []];
        foreach ($rows as $row) {
            $heads[$row['party_type']][] = ['id' => (int) $row['id'], 'name' => $row['name'], 'count' => (int) $row['entries'], 'amount' => Gst::round2((float) $row['amount'])];
        }
        $total   = static fn (array $list): float => Gst::round2(array_sum(array_column($list, 'amount')));
        $expense = $total($heads['expense']);
        $income  = $total($heads['income']);

        return $this->json([
            'from'     => $range['from'] ?? null,
            'to'       => $range['to'] ?? null,
            'expenses' => $heads['expense'],
            'income'   => $heads['income'],
            // Net = income − expenses (negative when more was spent).
            'totals'   => ['expenses' => $expense, 'income' => $income, 'net' => Gst::round2($income - $expense)],
        ]);
    }

    /**
     * Cash book or one bank book ('cash', 'bank-<id>', 'bank') for a date range, with a running balance.
     */
    public function cashBankLedger(string $key)
    {
        if (preg_match('/^(cash|bank|bank-\d+)$/', $key) !== 1) {
            throw new HttpError(404, 'Account not found.');
        }
        $range = $this->range();

        return $this->json((new CashBankService())->ledger($this->companyId(), $key, $range['from'] ?? null, $range['to'] ?? null));
    }

    /**
     * Every issued invoice in the range with its lines, for the CSV exports.
     */
    public function salesExport()
    {
        $range    = $this->range();
        $db       = db_connect();
        $invoices = $this->issuedInvoices($this->companyId(), $range)->orderBy('invoice_date')->orderBy('id')->get()->getResultArray();

        $linesByInvoice = [];
        if ($invoices !== []) {
            $lines = $db->table('invoice_items')
                ->whereIn('invoice_id', array_column($invoices, 'id'))
                ->orderBy('invoice_id')->orderBy('position')
                ->get()->getResultArray();
            foreach ($lines as $line) {
                $linesByInvoice[$line['invoice_id']][] = $line;
            }
        }

        return $this->json(array_map(static fn (array $inv): array => [
            'invoiceNumber'     => $inv['invoice_number'],
            'invoiceDate'       => $inv['invoice_date'],
            'status'            => $inv['status'],
            'sellerName'        => $inv['seller_name'],
            'sellerGstin'       => $inv['seller_gstin'],
            'clientName'        => $inv['client_name'],
            'clientAddress'     => $inv['client_address'],
            'clientStateCode'   => $inv['client_state_code'],
            'clientGstin'       => $inv['client_gstin'],
            'placeOfSupplyCode' => $inv['place_of_supply_code'],
            'reverseCharge'     => (bool) $inv['reverse_charge'],
            'subTotal'          => (float) $inv['sub_total'],
            'totalCgst'         => (float) $inv['total_cgst'],
            'totalSgst'         => (float) $inv['total_sgst'],
            'totalIgst'         => (float) $inv['total_igst'],
            'totalTax'          => (float) $inv['total_tax'],
            'grandTotal'        => (float) $inv['grand_total'],
            'lines'             => array_map(static fn (array $l): array => [
                'description'   => $l['description'],
                'narration'     => $l['narration'],
                'hsnSac'        => $l['hsn_sac'],
                'quantity'      => (float) $l['quantity'],
                'unit'          => $l['unit'],
                'unitPrice'     => (float) $l['unit_price'],
                'discountAmount' => (float) ($l['discount_amount'] ?? 0),
                'gstRate'       => (float) $l['gst_rate'],
                'taxableAmount' => (float) $l['taxable_amount'],
                'cgst'          => (float) $l['cgst'],
                'sgst'          => (float) $l['sgst'],
                'igst'          => (float) $l['igst'],
                'totalTax'      => (float) $l['total_tax'],
                'lineTotal'     => (float) $l['line_total'],
            ], $linesByInvoice[$inv['id']] ?? []),
        ], $invoices));
    }

    /**
     * @param array{from?: string, to?: string} $range
     */
    private function issuedInvoices(int $companyId, array $range): BaseBuilder
    {
        $q = db_connect()->table('invoices')->where('invoices.company_id', $companyId)->where('invoices.status !=', 'draft');
        if (isset($range['from'])) {
            $q->where('invoice_date >=', $range['from']);
        }
        if (isset($range['to'])) {
            $q->where('invoice_date <=', $range['to']);
        }

        return $q;
    }

    /**
     * @param array{from?: string, to?: string} $range
     */
    private function purchasesIn(int $companyId, array $range): BaseBuilder
    {
        $q = db_connect()->table('purchases')->where('purchases.company_id', $companyId);
        if (isset($range['from'])) {
            $q->where('purchase_date >=', $range['from']);
        }
        if (isset($range['to'])) {
            $q->where('purchase_date <=', $range['to']);
        }

        return $q;
    }

    /**
     * ?from / ?to as real 'YYYY-MM-DD' days; anything else (including 2026-02-30) answers 404 like the Node rangeSchema.
     *
     * @return array{from?: string, to?: string}
     */
    private function range(): array
    {
        $range = [];
        foreach (['from', 'to'] as $key) {
            $value = $this->request->getGet($key);
            if ($value === null) {
                continue;
            }
            if (! is_iso_date($value)) {
                throw new HttpError(404, 'Not found.');
            }
            $range[$key] = $value;
        }

        return $range;
    }

    /**
     * Sums as numbers (0 when there are no rows); month and hsnSac stay as they are.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function toNumbers(array $row): array
    {
        foreach ($row as $key => $value) {
            if ($key !== 'month' && $key !== 'hsnSac') {
                $row[$key] = (float) ($value ?? 0);
            }
        }

        return $row;
    }
}
