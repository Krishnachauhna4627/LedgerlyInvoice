<?php

namespace App\Database\Migrations;

use App\Database\MigrationHelpers;
use CodeIgniter\Database\Migration;

/**
 * What a saved party is: 'party' (customer / vendor: sales, purchases, receipts, payments), 'expense' (an expense
 * head such as Salary or Rent paid: payments only) or 'income' (an income head such as Rent received: receipts only).
 */
class AddPartyTypeToClients extends Migration
{
    use MigrationHelpers;

    public function up()
    {
        if ($this->db->fieldExists('party_type', 'clients')) {
            return;
        }

        $this->forge->addColumn('clients', [
            'party_type' => ['type' => 'ENUM', 'constraint' => ['party', 'expense', 'income'], 'null' => false, 'default' => 'party', 'after' => 'name'],
        ]);
        $this->db->query('ALTER TABLE clients ADD INDEX clients_company_id_party_type_index (company_id, party_type)');
    }

    public function down()
    {
        $this->forge->dropKey('clients', 'clients_company_id_party_type_index', false);
        $this->forge->dropColumn('clients', 'party_type');
    }
}
