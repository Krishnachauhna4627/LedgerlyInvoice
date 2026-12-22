<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Bank receipts, payments, sales and purchases saved without a bank account ("Not specified") were counted in
 * whichever account was primary at the time of viewing, so making another account primary (or removing one) moved
 * them between bank books. This gives each of them the company's current primary account. Data only; from now on
 * the API asks for an account (BankAccountModel::resolveFor) and pins any left over before accounts change.
 */
class PinBankEntriesToAnAccount extends Migration
{
    // table => [mode column, account column]
    private const ENTRIES = [
        'receipts'        => ['mode', 'bank_account_id'],
        'vendor_payments' => ['mode', 'bank_account_id'],
        'invoices'        => ['payment_mode', 'payment_bank_account_id'],
        'purchases'       => ['payment_mode', 'payment_bank_account_id'],
    ];

    public function up()
    {
        foreach (self::ENTRIES as $table => [$mode, $account]) {
            if (! $this->db->tableExists($table) || ! $this->db->fieldExists($account, $table)) {
                continue;
            }
            // The primary account is the company's first by position, then id.
            $this->db->query(
                "UPDATE {$table} t
                 JOIN (SELECT b.company_id, b.id FROM company_bank_accounts b
                       WHERE NOT EXISTS (SELECT 1 FROM company_bank_accounts o WHERE o.company_id = b.company_id
                         AND (o.position < b.position OR (o.position = b.position AND o.id < b.id)))) p
                   ON p.company_id = t.company_id
                 SET t.{$account} = p.id
                 WHERE t.{$mode} = 'bank' AND t.{$account} IS NULL",
            );
        }
    }

    public function down()
    {
        // Which entries had no account isn't kept; leaving them pinned is harmless.
    }
}
