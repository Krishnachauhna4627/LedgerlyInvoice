<?php

namespace App\Database\Migrations;

use App\Database\MigrationHelpers;
use CodeIgniter\Database\Migration;

/**
 * Per-line discount on invoices: a percentage of quantity × rate, or rupees off the line. discount_amount is the
 * rupees taken off; taxable_amount is what is left, and GST is worked out on that.
 */
class AddDiscountToInvoiceItems extends Migration
{
    use MigrationHelpers;

    public function up()
    {
        if ($this->db->fieldExists('discount_amount', 'invoice_items')) {
            return;
        }

        $this->forge->addColumn('invoice_items', [
            'discount_type'   => ['type' => 'ENUM', 'constraint' => ['percent', 'amount'], 'null' => false, 'default' => 'percent', 'after' => 'unit_price'],
            'discount_value'  => [...self::decimal('14,2', 0), 'after' => 'discount_type'],
            'discount_amount' => [...self::decimal('14,2', 0), 'after' => 'discount_value'],
        ]);
    }

    public function down()
    {
        $this->forge->dropColumn('invoice_items', ['discount_type', 'discount_value', 'discount_amount']);
    }
}
