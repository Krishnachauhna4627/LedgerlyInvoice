<?php

namespace App\Database\Migrations;

use App\Database\MigrationHelpers;
use CodeIgniter\Database\Migration;

/**
 * The cash / bank purchase a vendor payment was made for (null for ordinary payments). At most one payment per
 * purchase; deleting the purchase deletes its payment.
 */
class AddPurchaseIdToVendorPayments extends Migration
{
    use MigrationHelpers;

    public function up()
    {
        if ($this->db->fieldExists('purchase_id', 'vendor_payments')) {
            return;
        }

        $this->forge->addColumn('vendor_payments', [
            'purchase_id' => [...self::foreignId(true), 'after' => 'client_id'],
        ]);
        $this->db->query('ALTER TABLE vendor_payments ADD UNIQUE KEY vendor_payments_purchase_id_unique (purchase_id)');
        $this->db->query('ALTER TABLE vendor_payments ADD CONSTRAINT vendor_payments_purchase_id_foreign
            FOREIGN KEY (purchase_id) REFERENCES purchases (id) ON DELETE CASCADE');
    }

    public function down()
    {
        $this->forge->dropForeignKey('vendor_payments', 'vendor_payments_purchase_id_foreign');
        $this->forge->dropKey('vendor_payments', 'vendor_payments_purchase_id_unique', false);
        $this->forge->dropColumn('vendor_payments', 'purchase_id');
    }
}
