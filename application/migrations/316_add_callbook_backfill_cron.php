<?php

defined('BASEPATH') OR exit('No direct script access allowed');

/*
	Add a cronjob which fills missing QSO station details (name, gridsquare, QTH)
	from the configured callbook(s).
*/

class Migration_add_callbook_backfill_cron extends CI_Migration {

	public function up() {
		if (!$this->db->table_exists('cron')) {
			return;
		}

		$exists = $this->db->where('id', 'callbook_backfill')->get('cron')->num_rows() > 0;
		if (!$exists) {
			$data = array(
				'id' => 'callbook_backfill',
				'enabled' => '1',
				'status' => 'pending',
				'description' => 'Fill missing QSO station details from callbook',
				'function' => 'index.php/callbook_update/backfill',
				'expression' => '23 */2 * * *',
				'last_run' => null,
				'next_run' => null
			);
			$this->db->insert('cron', $data);
		}
	}

	public function down() {
		if (!$this->db->table_exists('cron')) {
			return;
		}
		$this->db->where('id', 'callbook_backfill')->delete('cron');
	}

}
