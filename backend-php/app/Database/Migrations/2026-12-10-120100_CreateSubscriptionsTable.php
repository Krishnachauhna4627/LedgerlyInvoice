<?php

namespace App\Database\Migrations;

use App\Database\MigrationHelpers;
use CodeIgniter\Database\Migration;

/**
 * A company's plan periods (trial, then each paid period). starts_at / ends_at are UTC; ends_at NULL never ends.
 * A subscription is live while status = 'active' and starts_at <= now < ends_at, so expiry needs no cron job.
 * With no live subscription the company is on the Free plan (see App\Libraries\SubscriptionService).
 */
class CreateSubscriptionsTable extends Migration
{
    use MigrationHelpers;

    public function up()
    {
        if ($this->db->tableExists('subscriptions')) {
            return;
        }

        $this->forge->addField([
            'id'         => self::id(),
            'company_id' => self::foreignId(),
            'plan_id'    => self::foreignId(),
            // active | cancelled
            'status'    => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => false, 'default' => 'active'],
            'starts_at' => ['type' => 'DATETIME', 'null' => false],
            'ends_at'   => ['type' => 'DATETIME', 'null' => true],
            ...self::timestamps(),
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey(['company_id', 'ends_at'], false, false, 'subscriptions_company_id_ends_at_index');
        $this->forge->addKey('plan_id', false, false, 'subscriptions_plan_id_index');
        $this->forge->addForeignKey('company_id', 'companies', 'id', '', 'CASCADE', 'subscriptions_company_id_foreign');
        $this->forge->addForeignKey('plan_id', 'plans', 'id', '', 'RESTRICT', 'subscriptions_plan_id_foreign');
        $this->forge->createTable('subscriptions', false, ['ENGINE' => 'InnoDB']);
    }

    public function down()
    {
        $this->forge->dropTable('subscriptions', true);
    }
}
