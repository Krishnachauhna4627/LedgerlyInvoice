<?php

namespace App\Database\Migrations;

use App\Database\MigrationHelpers;
use CodeIgniter\Database\Migration;

/**
 * One device at a time: every login stores a new random session_id and puts it in the token ("sid").
 * AuthFilter only accepts a token whose sid matches, so logging in on another device logs out the previous one.
 * NULL (nobody has logged in since this was deployed) accepts any token, so current sessions keep working
 * until the user's next login.
 */
class AddSessionIdToUsers extends Migration
{
    use MigrationHelpers;

    public function up()
    {
        if ($this->db->fieldExists('session_id', 'users')) {
            return;
        }

        $this->forge->addColumn('users', [
            'session_id' => ['type' => 'CHAR', 'constraint' => 32, 'null' => true, 'after' => 'token_version'],
        ]);
    }

    public function down()
    {
        $this->forge->dropColumn('users', 'session_id');
    }
}
