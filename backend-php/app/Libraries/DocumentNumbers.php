<?php

namespace App\Libraries;

use RuntimeException;

/**
 * The next plain number (1, 2, 3...) for a company's invoices, receipts, purchases, payments or transfers.
 *
 * - Worked out in SQL on DECIMAL(65,0), never through a PHP float, which loses digits past ~15 (a 16-digit number
 *   was suggested again, already taken).
 * - A number already in use is skipped. The number columns compare case- and width-insensitively, so '２'
 *   (full-width) is the same number as '2' even though the digit pattern only sees ASCII digits.
 * - When one more than the highest number no longer fits the column, numbering starts again from the count of
 *   rows, so an automatic receipt or payment never gets a number cut short (and taken).
 */
class DocumentNumbers
{
    // How many taken numbers are skipped before giving up (only reached with deliberately odd numbering).
    private const MAX_TRIES = 1000;

    /**
     * @param string $highest SQL for each matching row's number as DECIMAL(65,0), e.g. CAST(receipt_number AS DECIMAL(65,0))
     * @param string $matches SQL condition picking the rows whose number counts towards the sequence
     */
    public static function next(string $table, string $column, int $companyId, string $highest, string $matches, int $maxLength = 40): string
    {
        $db  = db_connect();
        $row = $db->table($table)
            ->select("CAST(COALESCE(MAX({$highest}), 0) + 1 AS CHAR) AS next_number, COUNT(*) AS n", false)
            ->where('company_id', $companyId)
            ->where($matches, null, false)
            ->get()->getRowArray();
        $candidate = (string) ($row['next_number'] ?? '1');

        for ($try = 0; $try < self::MAX_TRIES; $try++) {
            if (strlen($candidate) > $maxLength) {
                $total     = $db->table($table)->where('company_id', $companyId)->countAllResults();
                $candidate = (string) ($total + 1);
            }
            $taken = $db->table($table)->where('company_id', $companyId)->where($column, $candidate)->countAllResults() > 0;
            if (! $taken) {
                return $candidate;
            }
            $candidate = self::increment($candidate);
        }
        // A long run of taken numbers (numbers that only look like digits to the database's comparison): fall back
        // to a date-time number, which is free in practice, rather than failing every save that needs one.
        for ($try = 0; $try < 5; $try++) {
            $candidate = gmdate('YmdHis') . random_int(100, 999);
            if ($db->table($table)->where('company_id', $companyId)->where($column, $candidate)->countAllResults() === 0) {
                return $candidate;
            }
        }

        throw new RuntimeException("No free number found for {$table}.");
    }

    /**
     * Adds one to a string of digits of any length ('999' → '1000').
     */
    public static function increment(string $digits): string
    {
        $i = strlen($digits) - 1;
        while ($i >= 0 && $digits[$i] === '9') {
            $digits[$i] = '0';
            $i--;
        }

        return $i < 0 ? '1' . $digits : substr_replace($digits, (string) ((int) $digits[$i] + 1), $i, 1);
    }
}
