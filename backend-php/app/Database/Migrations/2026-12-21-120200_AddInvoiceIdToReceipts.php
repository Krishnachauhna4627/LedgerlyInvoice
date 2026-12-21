<?php

namespace App\Database\Migrations;

use App\Database\MigrationHelpers;
use CodeIgniter\Database\Migration;

/**
 * The cash / bank sale a receipt was made for (null for ordinary receipts). At most one receipt per invoice;
 * deleting the invoice deletes its receipt.
 */
class AddInvoiceIdToReceipts extends Migration
{
    use MigrationHelpers;

    public function up()
    {
        if ($this->db->fieldExists('invoice_id', 'receipts')) {
            return;
        }

        $this->forge->addColumn('receipts', [
            'invoice_id' => [...self::foreignId(true), 'after' => 'client_id'],
        ]);
        $this->db->query('ALTER TABLE receipts ADD UNIQUE KEY receipts_invoice_id_unique (invoice_id)');
        $this->db->query('ALTER TABLE receipts ADD CONSTRAINT receipts_invoice_id_foreign
            FOREIGN KEY (invoice_id) REFERENCES invoices (id) ON DELETE CASCADE');
    }

    public function down()
    {
        $this->forge->dropForeignKey('receipts', 'receipts_invoice_id_foreign');
        $this->forge->dropKey('receipts', 'receipts_invoice_id_unique', false);
        $this->forge->dropColumn('receipts', 'invoice_id');
    }
}
