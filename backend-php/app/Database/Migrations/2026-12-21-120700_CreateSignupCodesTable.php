<?php

namespace App\Database\Migrations;

use App\Database\MigrationHelpers;
use CodeIgniter\Database\Migration;

/**
 * Email codes for sign-up: a 6-digit code is emailed before an account is created, and the account is only
 * created with the right code. One row per email (a new code replaces the old); only a hash of the code is kept.
 */
class CreateSignupCodesTable extends Migration
{
    use MigrationHelpers;

    public function up()
    {
        if ($this->db->tableExists('signup_codes')) {
            return;
        }

        $this->forge->addField([
            'id'         => self::id(),
            'email'      => self::string(254),
            'code_hash'  => ['type' => 'CHAR', 'constraint' => 64, 'null' => false],
            // Wrong codes entered; the code stops working after a few.
            'attempts'   => ['type' => 'TINYINT', 'unsigned' => true, 'null' => false, 'default' => 0],
            'sent_at'    => ['type' => 'DATETIME', 'null' => false],
            'expires_at' => ['type' => 'DATETIME', 'null' => false],
            ...self::timestamps(),
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('email', 'signup_codes_email_unique');
        $this->forge->createTable('signup_codes', false, ['ENGINE' => 'InnoDB']);
    }

    public function down()
    {
        $this->forge->dropTable('signup_codes', true);
    }
}
