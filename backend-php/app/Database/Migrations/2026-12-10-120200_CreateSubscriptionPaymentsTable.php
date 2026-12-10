<?php

namespace App\Database\Migrations;

use App\Database\MigrationHelpers;
use CodeIgniter\Database\Migration;

/**
 * Payments for paid plans. amount is what the customer pays (GST included); gst_amount is the GST part of it.
 * A payment starts as 'created' (order made at the gateway), then becomes 'paid', 'failed' or 'refunded'.
 * subscription_id is set once a paid payment has started its subscription period.
 */
class CreateSubscriptionPaymentsTable extends Migration
{
    use MigrationHelpers;

    public function up()
    {
        if ($this->db->tableExists('subscription_payments')) {
            return;
        }

        $this->forge->addField([
            'id'              => self::id(),
            'company_id'      => self::foreignId(),
            'plan_id'         => self::foreignId(),
            'subscription_id' => self::foreignId(true),
            'amount'          => self::decimal('10,2'),
            'gst_amount'      => self::decimal('10,2', 0),
            'currency'        => ['type' => 'CHAR', 'constraint' => 3, 'null' => false, 'default' => 'INR'],
            // created | paid | failed | refunded
            'status'             => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => false, 'default' => 'created'],
            'gateway'            => self::string(30, true),
            'gateway_order_id'   => self::string(100, true),
            'gateway_payment_id' => self::string(100, true),
            'paid_at'            => ['type' => 'DATETIME', 'null' => true],
            ...self::timestamps(),
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('company_id', false, false, 'subscription_payments_company_id_index');
        $this->forge->addKey('plan_id', false, false, 'subscription_payments_plan_id_index');
        $this->forge->addKey('subscription_id', false, false, 'subscription_payments_subscription_id_index');
        $this->forge->addUniqueKey(['gateway', 'gateway_order_id'], 'subscription_payments_gateway_gateway_order_id_unique');
        $this->forge->addUniqueKey(['gateway', 'gateway_payment_id'], 'subscription_payments_gateway_gateway_payment_id_unique');
        $this->forge->addForeignKey('company_id', 'companies', 'id', '', 'CASCADE', 'subscription_payments_company_id_foreign');
        $this->forge->addForeignKey('plan_id', 'plans', 'id', '', 'RESTRICT', 'subscription_payments_plan_id_foreign');
        $this->forge->addForeignKey('subscription_id', 'subscriptions', 'id', '', 'SET NULL', 'subscription_payments_subscription_id_foreign');
        $this->forge->createTable('subscription_payments', false, ['ENGINE' => 'InnoDB']);
    }

    public function down()
    {
        $this->forge->dropTable('subscription_payments', true);
    }
}
