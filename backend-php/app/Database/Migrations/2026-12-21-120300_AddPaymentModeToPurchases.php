<?php

namespace App\Database\Migrations;

use App\Database\MigrationHelpers;
use CodeIgniter\Database\Migration;

/**
 * How a purchase was paid: 'credit' (pay later, the default), or 'cash' / 'bank' (paid on the spot). A cash or
 * bank purchase gets a vendor payment for its full amount, linked to the purchase (vendor_payments.purchase_id).
 */
class AddPaymentModeToPurchases extends Migration
{
    use MigrationHelpers;

    public function up()
    {
        if ($this->db->fieldExists('payment_mode', 'purchases')) {
            return;
        }

        $this->forge->addColumn('purchases', [
            'payment_mode'            => ['type' => 'ENUM', 'constraint' => ['credit', 'cash', 'bank'], 'null' => false, 'default' => 'credit', 'after' => 'purchase_date'],
            'payment_bank_account_id' => [...self::foreignId(true), 'after' => 'payment_mode'],
        ]);
        $this->db->query('ALTER TABLE purchases ADD CONSTRAINT purchases_payment_bank_account_id_foreign
            FOREIGN KEY (payment_bank_account_id) REFERENCES company_bank_accounts (id) ON DELETE SET NULL');
    }

    public function down()
    {
        $this->forge->dropForeignKey('purchases', 'purchases_payment_bank_account_id_foreign');
        $this->forge->dropColumn('purchases', ['payment_mode', 'payment_bank_account_id']);
    }
}
