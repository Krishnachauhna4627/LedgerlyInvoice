<?php

namespace App\Database\Migrations;

use App\Database\MigrationHelpers;
use CodeIgniter\Database\Migration;

/**
 * The plans a company can be on. Prices are in INR and include GST.
 *
 * - trial: one month of full access for every new company (not purchasable).
 * - free:  what a company falls back to when it has no live subscription: create and view only,
 *          no Excel/PDF downloads and no sending PDFs (can_export = 0). Never ends (duration_months = 0).
 * - monthly / half_yearly / yearly: paid plans with full access.
 */
class CreatePlansTable extends Migration
{
    use MigrationHelpers;

    public function up()
    {
        if ($this->db->tableExists('plans')) {
            return;
        }

        $this->forge->addField([
            'id'              => self::id(),
            'code'            => self::string(30),
            'name'            => self::string(60),
            'price'           => self::decimal('10,2', 0),
            'duration_months' => ['type' => 'INT', 'unsigned' => true, 'null' => false, 'default' => 0],
            'can_export'      => self::boolean(false),
            'is_purchasable'  => self::boolean(false),
            'sort_order'      => ['type' => 'INT', 'unsigned' => true, 'null' => false, 'default' => 0],
            ...self::timestamps(),
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('code', 'plans_code_unique');
        $this->forge->createTable('plans', false, ['ENGINE' => 'InnoDB']);

        $this->db->table('plans')->insertBatch([
            ['code' => 'trial', 'name' => 'Free trial', 'price' => 0, 'duration_months' => 1, 'can_export' => 1, 'is_purchasable' => 0, 'sort_order' => 0],
            ['code' => 'free', 'name' => 'Free', 'price' => 0, 'duration_months' => 0, 'can_export' => 0, 'is_purchasable' => 0, 'sort_order' => 1],
            ['code' => 'monthly', 'name' => '1 Month', 'price' => 49, 'duration_months' => 1, 'can_export' => 1, 'is_purchasable' => 1, 'sort_order' => 2],
            ['code' => 'half_yearly', 'name' => '6 Months', 'price' => 269, 'duration_months' => 6, 'can_export' => 1, 'is_purchasable' => 1, 'sort_order' => 3],
            ['code' => 'yearly', 'name' => '1 Year', 'price' => 499, 'duration_months' => 12, 'can_export' => 1, 'is_purchasable' => 1, 'sort_order' => 4],
        ]);
    }

    public function down()
    {
        $this->forge->dropTable('plans', true);
    }
}
