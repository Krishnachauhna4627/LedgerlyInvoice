<?php

namespace App\Database\Migrations;

use App\Database\MigrationHelpers;
use CodeIgniter\Database\Migration;

/**
 * How a sale was paid: 'credit' (pay later, the default), or 'cash' / 'bank' (paid on the spot). A cash or bank
 * sale gets a receipt for its full amount, linked to the invoice (receipts.invoice_id).
 */
class AddPaymentModeToInvoices extends Migration
{
    use MigrationHelpers;

    public function up()
    {
        if ($this->db->fieldExists('payment_mode', 'invoices')) {
            return;
        }

        $this->forge->addColumn('invoices', [
            'payment_mode'            => ['type' => 'ENUM', 'constraint' => ['credit', 'cash', 'bank'], 'null' => false, 'default' => 'credit', 'after' => 'status'],
            'payment_bank_account_id' => [...self::foreignId(true), 'after' => 'payment_mode'],
        ]);
        $this->db->query('ALTER TABLE invoices ADD CONSTRAINT invoices_payment_bank_account_id_foreign
            FOREIGN KEY (payment_bank_account_id) REFERENCES company_bank_accounts (id) ON DELETE SET NULL');
    }

    public function down()
    {
        $this->forge->dropForeignKey('invoices', 'invoices_payment_bank_account_id_foreign');
        $this->forge->dropColumn('invoices', ['payment_mode', 'payment_bank_account_id']);
    }
}
