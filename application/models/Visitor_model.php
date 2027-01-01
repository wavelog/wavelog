<?php

class Visitor_model extends CI_Model {

	function get_qsos($num, $StationLocationsArray, $band = '', $continent = '', $orbit = '', $contest = '', $start_date = '', $end_date = '', $day = '') {
		$this->db->select($this->config->item('table_name').'.*, station_profile.*');
		$this->db->from($this->config->item('table_name'));

		$this->db->join('station_profile', 'station_profile.station_id = '.$this->config->item('table_name').'.station_id');
		if ($band == 'SAT') {
			$this->db->join('satellite', 'satellite.name = '.$this->config->item('table_name').'.COL_SAT_NAME', 'left');
		}

		if ($day != '') {
			if ($day == 'today') {
				$this->db->where($this->config->item('table_name').'.COL_TIME_ON >= CURDATE()');
				$this->db->where($this->config->item('table_name').'.COL_TIME_ON < CURDATE() + INTERVAL 1 DAY');
			} elseif ($day == 'yesterday') {
				$this->db->where($this->config->item('table_name').'.COL_TIME_ON >= CURDATE() - INTERVAL 1 DAY');
				$this->db->where($this->config->item('table_name').'.COL_TIME_ON < CURDATE()');
			}
		} else {
			if ($start_date != '') {
				$start_date = date('Y-m-d', strtotime($start_date));
				$this->db->where($this->config->item('table_name').'.COL_TIME_ON >=', $start_date);
			}
			if ($end_date != '') {
				$end_date = date('Y-m-d', strtotime($end_date));
				$this->db->where($this->config->item('table_name').'.COL_TIME_ON <=', $end_date);
			}
		}

		if ($band != '') {
			if ($band == 'SAT') {
				$this->db->where($this->config->item('table_name').'.col_prop_mode', 'SAT');
				if ($orbit == 'LEO') {
					$this->db->where('satellite.orbit', 'LEO');
				} else if ($orbit == 'MEO') {
					$this->db->where('satellite.orbit', 'MEO');
				} else if ($orbit == 'GEO') {
					$this->db->where('satellite.orbit', 'GEO');
				}
			} else {
				$this->db->where($this->config->item('table_name').'.col_prop_mode !="SAT"');
				$this->db->where($this->config->item('table_name').'.col_band', $band);
			}
		}

		if ($continent != '') {
			$this->db->where($this->config->item('table_name').'.COL_CONT', $continent);
		}

		if ($contest != '') {
			$this->db->where($this->config->item('table_name').'.COL_CONTEST_ID', $contest);
		}

		$this->db->group_start();
		$this->db->where("(" . $this->config->item('table_name') . ".COL_GRIDSQUARE != '' AND " . $this->config->item('table_name') . ".COL_GRIDSQUARE IS NOT NULL)");
		$this->db->or_where("(" . $this->config->item('table_name') . ".COL_VUCC_GRIDS != '' AND " . $this->config->item('table_name') . ".COL_VUCC_GRIDS IS NOT NULL)");
		$this->db->group_end();

		$this->db->where_in($this->config->item('table_name').'.station_id', $StationLocationsArray);
		$this->db->order_by(''.$this->config->item('table_name').'.COL_TIME_ON', "desc");

		if ($num == 'all' || $num > 5000) {
			$this->db->limit('5000');
			return $this->db->get();
		} else {
			$this->db->limit($num);
			return $this->db->get();
		}
	}

	/**
	 * Returns the newest QSO time of the logbook's stations, filtered by its export-map band option
	 *
	 * @param string $slug Public slug of the logbook
	 * @return CI_DB_result Single row with column lastqso (NULL when no QSO matches)
	 */
	function getlastqsodate ($slug) {
		$this->load->model('stationsetup_model');
        	$logbook_id = $this->stationsetup_model->public_slug_exists_logbook_id($slug);
		$userid = $this->stationsetup_model->public_slug_exists_userid($slug);
		$band = $this->user_options_model->get_options('ExportMapOptions',array('option_name'=>'band','option_key'=>$slug), $userid)->row()->option_value ?? '';

		$bindings = [];
		$sql = "select max(col_time_on) lastqso from " . $this->config->item('table_name') .
		" join station_profile on station_profile.station_id = " . $this->config->item('table_name') . ".station_id" .
		" where " . $this->config->item('table_name') . ".station_id in (select station_location_id from station_logbooks_relationship where station_logbook_id = ?)";
		$bindings[] = $logbook_id;

		if ($band != '') {
			if ($band == 'SAT') {
				$sql .= " and " . $this->config->item('table_name') . ".col_prop_mode = 'SAT'";
			} else {
				$sql .= " and " . $this->config->item('table_name') . ".col_prop_mode != 'SAT'";
				$sql .= " and " . $this->config->item('table_name') . ".col_band = ?";
				$bindings[] = $band;
			}
		}

		return $this->db->query($sql, $bindings);
	}

	function qso_is_confirmed($qso, $user_default_confirmation) {
		$confirmed = false;
		if (!is_string($user_default_confirmation) || $user_default_confirmation === '') {
			return false;
		}
		$qso = (array) $qso;
		if (strpos($user_default_confirmation, 'Q') !== false) { // QSL
			if (($qso['COL_QSL_RCVD'] ?? null) === 'Y') { $confirmed = true; }
		}
		if (strpos($user_default_confirmation, 'L') !== false) { // LoTW
			if (($qso['COL_LOTW_QSL_RCVD'] ?? null) === 'Y') { $confirmed = true; }
		}
		if (strpos($user_default_confirmation, 'E') !== false) { // eQsl
			if (($qso['COL_EQSL_QSL_RCVD'] ?? null) === 'Y') { $confirmed = true; }
		}
		if (strpos($user_default_confirmation, 'Z') !== false) { // QRZ
			if (($qso['COL_QRZCOM_QSO_DOWNLOAD_STATUS'] ?? null) === 'Y') { $confirmed = true; }
		}
		if (strpos($user_default_confirmation, 'C') !== false) { // Clublog
			if (($qso['COL_CLUBLOG_QSO_DOWNLOAD_STATUS'] ?? null) === 'Y') { $confirmed = true; }
		}
		return $confirmed;
	}

	function get_user_default_confirmation($userid) {
		return $this->user_model->get_by_id($userid)->row()->user_default_confirmation ?? '';
	}
}
