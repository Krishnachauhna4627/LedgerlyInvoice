<?php

namespace App\Database\Migrations;

use App\Database\MigrationHelpers;
use CodeIgniter\Database\Migration;

/**
 * Contra entries: money moved between the business's own accounts — cash deposited into a bank, cash withdrawn
 * from a bank, or a transfer between two bank accounts. Each one is money out of one account and into the other
 * in the cash and bank books; it doesn't touch any party.
 */
class CreateCashTransfersTable extends Migration
{
    use MigrationHelpers;

    public function up()
    {
        if ($this->db->tableExists('cash_transfers')) {
            return;
        }

        $this->forge->addField([
            'id'                   => self::id(),
            'company_id'           => self::foreignId(),
            'transfer_number'      => self::string(40),
            'transfer_date'        => ['type' => 'DATE', 'null' => false],
            'from_mode'            => ['type' => 'ENUM', 'constraint' => ['cash', 'bank'], 'null' => false],
            'from_bank_account_id' => self::foreignId(true),
            'to_mode'              => ['type' => 'ENUM', 'constraint' => ['cash', 'bank'], 'null' => false],
            'to_bank_account_id'   => self::foreignId(true),
            'amount'               => self::decimal('14,2'),
            'reference'            => self::string(100, true),
            ...self::timestamps(),
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['company_id', 'transfer_number'], 'cash_transfers_company_id_transfer_number_unique');
        $this->forge->addKey(['company_id', 'transfer_date'], false, false, 'cash_transfers_company_id_transfer_date_index');
        $this->forge->addForeignKey('company_id', 'companies', 'id', '', 'CASCADE', 'cash_transfers_company_id_foreign');
        $this->forge->addForeignKey('from_bank_account_id', 'company_bank_accounts', 'id', '', 'SET NULL', 'cash_transfers_from_bank_account_id_foreign');
        $this->forge->addForeignKey('to_bank_account_id', 'company_bank_accounts', 'id', '', 'SET NULL', 'cash_transfers_to_bank_account_id_foreign');
        $this->forge->createTable('cash_transfers', false, ['ENGINE' => 'InnoDB']);
    }

    public function down()
    {
        $this->forge->dropTable('cash_transfers', true);
    }
}
