<?php if ( ! defined('BASEPATH')) exit('No direct script access allowed');

use Wavelog\Dxcc\Dxcc;

require_once APPPATH . '../src/Dxcc/Dxcc.php';

class Logbook extends CI_Controller {

	function index() {
		// Check if users logged in
		if($this->user_model->validate_session() == 0) {
			// user is not logged in
			redirect('user/login');
		}
		$this->load->model('stations');

		$this->load->model('logbook_model');

		$this->load->library('pagination');
		$config['base_url'] = base_url().'index.php/logbook/index/';
		$config['total_rows'] = $this->logbook_model->total_qsos();
		$config['per_page'] = 25;
		$config['num_links'] = 6;
		$config['full_tag_open'] = '';
		$config['full_tag_close'] = '';
		$config['cur_tag_open'] = '<strong class="active"><a href="">';
		$config['cur_tag_close'] = '</a></strong>';

		$this->pagination->initialize($config);

		//load the model and get results
		$data['results'] = $this->logbook_model->get_qsos($config['per_page'],$this->uri->segment(3));

		$data['adif_propmodes'] = $this->config->item('adif_propmodes');
		$data['user_map_custom'] = $this->optionslib->get_map_custom();

		if(!$data['results']) {
			$this->session->set_flashdata('notice', __("No logbooks were found. You need to define a logbook under Station Logbooks! Do it here:") . ' <a href="' . site_url('logbooks') . '" title="Station Logbooks">' . __("Station Logbooks") . '</a>');
		}

		// Calculate Lat/Lng from Locator to use on Maps
		if($this->session->userdata('user_locator')) {
				if(!$this->load->is_loaded('Qra')) {
					$this->load->library('Qra');
				}
				$qra_position = $this->qra->qra2latlong($this->session->userdata('user_locator'));
				if (isset($qra_position[0]) and isset($qra_position[1])) {
					$data['qra'] = "set";
					$data['qra_lat'] = $qra_position[0];
					$data['qra_lng'] = $qra_position[1];
				} else {
					$data['qra'] = "none";
				}
		} else {
				$data['qra'] = "none";
		}

		// load the view
		$data['page_title'] = __("Logbook");

		$this->load->view('interface_assets/header', $data);
		$this->load->view('view_log/index');
		$this->load->view('interface_assets/footer');

	}

	function jsonentity($adif) {
		if(!$this->user_model->authorize($this->config->item('auth_mode'))) { return; }

		$return['dxcc'] = $this->getentity($adif);
		header('Content-Type: application/json');
		echo json_encode($return, JSON_PRETTY_PRINT);
	}

	/*
	 * Callsign lookup for the QSO entry form, answered as JSON.
	 *
	 * Besides callbook/logbook data and the DXCC entity the response carries dxcc_bearing:
	 * the ready-to-display bearing and distance to the DXCC reference coordinates (center
	 * of the entity), so the client can show an estimated bearing even when a callbook
	 * grid is known but not prefilled. NULL when it can't be calculated.
	 *
	 * @param string   $tempcallsign   Callsign to look up, '/' encoded as '-'
	 * @param string   $tempband       Band, or 'SAT'
	 * @param string   $tempmode       Mode
	 * @param int|null $tempstation_id Station profile ID (optional)
	 * @param string   $date           QSO date in the user's date format (optional)
	 * @param int      $count          Number of previous QSOs to include (optional, default 5)
	 * @return void                   Outputs the JSON and returns
	 */
	function json($tempcallsign, $tempband, $tempmode, $tempstation_id = null, $date = "", $count = 5) {
		if(!$this->user_model->authorize($this->config->item('auth_mode'))) { return; }
		session_write_close();

		// Normalize the date only if it's not empty
		if (!empty($date)) {
			// Characters '/' and ',' are not URL safe, so we replace
			// them with  '_' and '%'. Switch them back here.
			if (strpos($date, '_') !== false) {
				$date = str_replace('_', '/', $date);
			}
			if (strpos($date, '%') !== false) {
				$date = str_replace('%', ',', $date);
			}
			// Get user-preferred date format
			if ($this->session->userdata('user_date_format')) {
				$date_format = $this->session->userdata('user_date_format');
			} else {
				$date_format = $this->config->item('qso_date_format');
			}
			$date = urldecode($date);
			$dt = DateTime::createFromFormat($date_format, $date);
			if ($dt !== false) {
				$date = $dt->format('Y-m-d'); // or any normalized format
			} else {
				// Invalid date for the expected format, handle gracefully
				$date = null;
			}
		}
		// Cleaning for security purposes
		$callsign = $this->security->xss_clean($tempcallsign);
		$band = $this->security->xss_clean($tempband);
		$mode = $this->security->xss_clean($tempmode);
		$station_id = $this->security->xss_clean($tempstation_id);
		$date = $this->security->xss_clean($date);


		// Convert - in Callsign to / Used for URL processing
		$callsign = str_replace("-","/",$callsign);
		$callsign = str_replace("Ø","0",$callsign);

		// Check if callsign is an LoTW User
		// Check Database for all other data
		$this->load->model('logbook_model');

		$lotw_days = $this->logbook_model->check_last_lotw($callsign);

		if ($lotw_days != null) {
			$lotw_member="active";
		} else {
			$lotw_member="not found";
		}

		$return = [
			"callsign" => strtoupper($callsign),
			"dxcc" => false,
			"callsign_name" => "",
			"callsign_qra"  => "",
			"callsign_distance"  => 0,
			"callsign_qth"  => "",
			"callsign_iota" => "",
			"callsign_state" => "",
			"callsign_us_county" => "",
			"callsign_ituz" => "",
			"callsign_cqz" => "",
			"qsl_manager" => "",
			"bearing" 		=> "",
			"workedBefore" => false,
			"timesWorked" => 0,
			"lotw_member" => $lotw_member,
			"lotw_days" => $lotw_days,
			"image" => "",
		];

		$return['dxcc'] = $this->dxcheck($callsign,$date);

		$this->load->library('callbook');
		$lookupcall = $this->callbook->get_plaincall($callsign);

		$callbook = $this->logbook_model->loadCallBook($callsign, $this->config->item('use_fullname'));

		$return['partial'] = $this->partial($lookupcall, $callbook, $callsign, $return['dxcc'], $lotw_days, $band, $count);

		if ($this->session->userdata('user_measurement_base') == NULL) {
			$measurement_base = $this->config->item('measurement_base');
		} else {
			$measurement_base = $this->session->userdata('user_measurement_base');
		}

		// Get user's lookup priority preference
		$lookup_priority = $this->get_lookup_priority();

		// Consolidated callsign lookup - reduces queries from 11 to 2
		$callsign_info = $this->logbook_model->get_callsign_all_info($callsign);

		// Prefill mode (user setting): 'default' = callbook + previous QSOs, 'logbook' = previous QSOs only, 'none' = no prefill.
		// Only applied for the live lookup while logging (?ctx=live); explicit lookups (edit modal etc.) stay unaffected.
		$prefill_mode = 'default';
		if ($this->input->get('ctx') === 'live') {
			$prefill_mode = $this->user_options_model->get_options('qso', array('option_name' => 'callbook_prefill', 'option_key' => 'setting'))->row()->option_value ?? 'default';
		}
		$_callbook = $callbook;
		if ($prefill_mode !== 'default') { $callbook = []; }
		if ($prefill_mode === 'none') { $callsign_info = array_fill_keys(array_keys($callsign_info), ''); }

		$return['callsign_name'] 		= $this->nval($callsign_info['name'], $callbook['name'] ?? '', $lookup_priority);
		$return['callsign_qra'] 		= $this->nval($callsign_info['qra'], $callbook['gridsquare'] ?? '', $lookup_priority);
		$return['callsign_geoloc'] 		= $callbook['geoloc'] ?? '';
		$return['callsign_distance'] 	= $this->distance($return['callsign_qra'], $station_id);
		$return['callsign_qth'] 		= $this->nval($callsign_info['qth'], $callbook['city'] ?? '', $lookup_priority);
		$return['callsign_iota'] 		= $this->nval($callsign_info['iota'], $callbook['iota'] ?? '', $lookup_priority);
		$return['callsign_email'] 		= $this->nval($callsign_info['email'], $callbook['email'] ?? '', $lookup_priority);
		$return['qsl_manager'] 			= $this->nval($callsign_info['qslvia'], $callbook['qslmgr'] ?? '', $lookup_priority);
		$return['callsign_state'] 		= $this->nval($callsign_info['state'], $callbook['state'] ?? '', $lookup_priority);
		$return['callsign_us_county'] 	= $this->nval($callsign_info['us_county'], $callbook['us_county'] ?? '', $lookup_priority);
		$return['callsign_ituz'] 	= $this->nval($callsign_info['ituz'], $callbook['ituz'] ?? '', $lookup_priority);
		$return['callsign_cqz'] 	= $this->nval($callsign_info['cqz'], $callbook['cqz'] ?? '', $lookup_priority);
		// call_darc_dok remains separate due to different query pattern (uses logbooks_relationships)
		$return['callsign_darc_dok'] 		= $this->nval($this->logbook_model->call_darc_dok($callsign), $callbook['darc_dok'] ?? '', $lookup_priority);

		// Restore original callbook data (used by profile panel below) 
		$callbook = $_callbook;
		if ($prefill_mode === 'none') { $return['callsign_darc_dok'] = ''; }
		$return['workedBefore'] 		= $this->worked_grid_before($return['callsign_qra'], $band, $mode);
		$return['confirmed'] 			= $this->confirmed_grid_before($return['callsign_qra'], $band, $mode);
		$return['timesWorked'] 			= $this->logbook_model->times_worked($lookupcall);

		if ($this->session->userdata('user_show_profile_image')) {
			if (isset($callbook) && isset($callbook['image'])) {
				if ($callbook['image'] == "") {
					$return['image'] = "n/a";
				} else {
					$return['image'] = $callbook['image'];
				}
			} else {
				$return['image'] = "n/a";
			}

			// Additional profile information from QRZ
			$return['profile_url'] = $callbook['url'] ?? '';
			$return['profile_class'] = $callbook['class'] ?? '';
			$return['profile_born'] = $callbook['born'] ?? '';
			$return['profile_eqsl'] = $callbook['eqsl'] ?? '';
			$return['profile_lotw'] = $callbook['lotw'] ?? '';
			$return['profile_mqsl'] = $callbook['mqsl'] ?? '';
			$return['profile_fname'] = $callbook['fname'] ?? '';
			$return['profile_name_last'] = $callbook['name_last'] ?? '';
			$return['profile_nickname'] = $callbook['nickname'] ?? '';
			$return['profile_aliases'] = $callbook['aliases'] ?? '';
			$return['profile_p_call'] = $callbook['p_call'] ?? '';
			$return['profile_addr1'] = $callbook['addr1'] ?? '';
			$return['profile_addr2'] = $callbook['addr2'] ?? '';
			$return['profile_state'] = $callbook['state'] ?? '';
			$return['profile_zip'] = $callbook['zip'] ?? '';
			$return['profile_country'] = $callbook['country'] ?? '';
			$return['profile_dxcc'] = $callbook['dxcc'] ?? '';
			$return['profile_lat'] = $callbook['lat'] ?? '';
			$return['profile_lon'] = $callbook['lon'] ?? '';
			$return['profile_efdate'] = $callbook['efdate'] ?? '';
			$return['profile_expdate'] = $callbook['expdate'] ?? '';
			$return['profile_GMTOffset'] = $callbook['GMTOffset'] ?? '';
			$return['profile_qslmgr'] = $callbook['qslmgr'] ?? '';
		}

		if ($return['callsign_qra'] != "" || $return['callsign_qra'] != null) {
			$return['latlng'] = $this->qralatlng($return['callsign_qra']);
			$return['bearing'] = $this->bearing($return['callsign_qra'], $measurement_base, $station_id);

			// numeric counterpart of 'bearing', used to prefill the antenna azimuth while logging
			if(!$this->load->is_loaded('Qra')) {
				$this->load->library('Qra');
			}
			$mylocator = $this->my_locator($station_id);
			$bearing_deg = ($mylocator === false) ? false : $this->qra->get_bearing($mylocator, $return['callsign_qra']);
			$return['bearing_deg'] = ($bearing_deg === false) ? null : (int)$bearing_deg;

		} elseif (!empty($return['dxcc']['adif']) && !empty($return['dxcc']['lat']) && !empty($return['dxcc']['long'])) {
			// no grid known for this call, fall back to DXCC reference coords (center of the country) so
			// at least an estimate is shown
			if( !$this->load->is_loaded('Qra') ) {
				$this->load->library('Qra');
			}
			$mylocator = $this->my_locator($station_id);
			$mylatlng = ($mylocator === false) ? false : $this->qra->qra2latlong($mylocator);
			if ($mylatlng !== false) {
				$dxcc_lat = (float) $return['dxcc']['lat'];
				$dxcc_long = (float) $return['dxcc']['long'];
				$return['latlng'] = [$dxcc_lat, $dxcc_long];
				$return['bearing'] = bearing($mylatlng[0], $mylatlng[1], $dxcc_lat, $dxcc_long, $measurement_base);
				$bearing_deg = get_bearing($mylatlng[0], $mylatlng[1], $dxcc_lat, $dxcc_long);
				$return['bearing_deg'] = ($bearing_deg === false) ? null : (int)$bearing_deg;
				$return['callsign_distance'] = calc_distance($mylatlng[0], $mylatlng[1], $dxcc_lat, $dxcc_long, 'K');
			}
		}

		$return['dxcc_bearing'] = null;
		if (!empty($return['dxcc']['adif']) && !empty($return['dxcc']['lat']) && !empty($return['dxcc']['long'])) {
			if( !$this->load->is_loaded('Qra') ) {
				$this->load->library('Qra');
			}
			$mylocator = $this->my_locator($station_id);
			$mylatlng = ($mylocator === false) ? false : $this->qra->qra2latlong($mylocator);
			if ($mylatlng !== false) {
				$return['dxcc_bearing'] = bearing($mylatlng[0], $mylatlng[1], (float) $return['dxcc']['lat'], (float) $return['dxcc']['long'], $measurement_base);
			}
		}
		$return['callbook_source'] = $callbook['source'] ?? '';

		header('Content-Type: application/json');
		echo json_encode($return, JSON_PRETTY_PRINT);

		return;
	}

	// Helper function to get user's lookup priority setting
	// Returns 1 for database priority, 2 for external lookup priority (default)
	function get_lookup_priority() {
		if(!$this->user_model->authorize($this->config->item('auth_mode'))) { return; }
		$this->load->model('user_options_model');
		$priority = $this->user_options_model->get_options('qso_db_search_priority', array('option_name'=>'enable', 'option_key'=>'boolean'))->row();
		// If setting is 'Y' (Yes), prioritize database (return 1), otherwise prioritize external lookup (return 2)
		return (isset($priority->option_value) && $priority->option_value == 'Y') ? 1 : 2;
	}

	// Returns $val2 first if it has value, even if it is null or empty string, if not return $val1.
	// When $priority is set to 1, returns $val1 first if it has value, if not return $val2.
	private function nval($val1, $val2, $priority = 2) {
		if ($priority == 1) {
			return (($val1 ?? "") === "" ? ($val2 ?? "") : ($val1 ?? ""));
		}
		return (($val2 ?? "") === "" ? ($val1 ?? "") : ($val2 ?? ""));
	}

	private function confirmed_grid_before($gridsquare, $band, $mode) {
		if (strlen($gridsquare) < 4)
			return false;

		$this->load->model('logbooks_model');
		$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));
		$user_default_confirmation = $this->session->userdata('user_default_confirmation');

		if($logbooks_locations_array[0] !== -1) {
			$extrawhere='';
			if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'Q') !== false) {
				$extrawhere="COL_QSL_RCVD='Y'";
			}
			if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'L') !== false) {
				if ($extrawhere!='') {
					$extrawhere.=" OR";
				}
				$extrawhere.=" COL_LOTW_QSL_RCVD='Y'";
			}
			if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'E') !== false) {
				if ($extrawhere!='') {
					$extrawhere.=" OR";
				}
				$extrawhere.=" COL_EQSL_QSL_RCVD='Y'";
			}

			if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'Z') !== false) {
				if ($extrawhere!='') {
					$extrawhere.=" OR";
				}
				$extrawhere.=" COL_QRZCOM_QSO_DOWNLOAD_STATUS='Y'";
			}

			if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'C') !== false) {
				if ($extrawhere!='') {
					$extrawhere.=" OR";
				}
				$extrawhere.=" COL_CLUBLOG_QSO_DOWNLOAD_STATUS='Y'";
			}


			if($band == "SAT") {
				$this->db->where('COL_PROP_MODE', 'SAT');
				if ($extrawhere != '') {
					$this->db->where('('.$extrawhere.')');
				} else {
					$this->db->where("1=0");
				}
			} else {
				$this->load->model('logbook_model');
				$this->db->where('COL_MODE', $this->logbook_model->get_main_mode_from_mode($mode));
				$this->db->where('COL_BAND', $band);
				$this->db->where("(COL_PROP_MODE != 'SAT' OR COL_PROP_MODE IS NULL)");
				if ($extrawhere != '') {
					$this->db->where('('.$extrawhere.')');
				} else {
					$this->db->where("1=0");
				}
			}

			$this->db->where_in('station_id', $logbooks_locations_array);
			$this->db->like('SUBSTRING(COL_GRIDSQUARE, 1, 4)', substr($gridsquare, 0, 4));
			$this->db->order_by($this->config->item('table_name').".COL_TIME_ON", "desc");
			$this->db->limit(1);


			$query = $this->db->get($this->config->item('table_name'));


			foreach ($query->result() as $workedBeforeRow) {
				return true;
			}
		}
		return false;
	}

	private function worked_grid_before($gridsquare, $band, $mode) {
		if (strlen($gridsquare) < 4)
			return false;

		$this->load->model('logbooks_model');
		$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));

		if($logbooks_locations_array[0] !== -1) {
			if($band == "SAT") {
				$this->db->where('COL_PROP_MODE', 'SAT');
			} else {
				$this->db->where('COL_MODE', $this->logbook_model->get_main_mode_from_mode($mode));
				$this->db->where('COL_BAND', $band);
				$this->db->where("(COL_PROP_MODE != 'SAT' OR COL_PROP_MODE IS NULL)");

			}
			$this->db->where_in('station_id', $logbooks_locations_array);
			$this->db->like('SUBSTRING(COL_GRIDSQUARE, 1, 4)', substr($gridsquare, 0, 4));
			$this->db->order_by($this->config->item('table_name').".COL_TIME_ON", "desc");
			$this->db->limit(1);


			$query = $this->db->get($this->config->item('table_name'));


			foreach ($query->result() as $workedBeforeRow)
			{
				return true;
			}
		}
		return false;
	}

	/*
	*	Function: jsonlookupgrid
	*
	* 	Usage: Used to look up gridsquares when creating a QSO to check whether its needed or not
	*	the $type variable is only used for satellites, set this to SAT.
	*
	*/
	function jsonlookupgrid($gridsquare, $type, $band, $mode) {
		if(!$this->user_model->authorize($this->config->item('auth_mode'))) { return; }

		session_write_close();
		$return = [
			"workedBefore" => false,
			"confirmed" => false,
		];
		$user_default_confirmation = $this->session->userdata('user_default_confirmation');
		$this->load->model('logbooks_model');
		$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));

		if($type == "SAT") {
			$this->db->where('COL_PROP_MODE', 'SAT');
		} else {
			$this->load->model('logbook_model');
			$this->db->where('COL_MODE', $this->logbook_model->get_main_mode_from_mode($mode));
			$this->db->where('COL_BAND', $band);
			$this->db->where("(COL_PROP_MODE != 'SAT' OR COL_PROP_MODE IS NULL)");

		}

		$this->db->where_in('station_id', $logbooks_locations_array);

		$this->db->like('SUBSTRING(COL_GRIDSQUARE, 1, 4)', substr($gridsquare, 0, 4));
		$query = $this->db->get($this->config->item('table_name'), 1, 0);
		foreach ($query->result() as $workedBeforeRow)
		{
			$return['workedBefore'] = true;
		}


		$extrawhere='';
		if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'Q') !== false) {
			$extrawhere="COL_QSL_RCVD='Y'";
		}
		if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'L') !== false) {
			if ($extrawhere!='') {
				$extrawhere.=" OR";
			}
			$extrawhere.=" COL_LOTW_QSL_RCVD='Y'";
		}
		if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'E') !== false) {
			if ($extrawhere!='') {
				$extrawhere.=" OR";
			}
			$extrawhere.=" COL_EQSL_QSL_RCVD='Y'";
		}

		if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'Z') !== false) {
			if ($extrawhere!='') {
				$extrawhere.=" OR";
			}
			$extrawhere.=" COL_QRZCOM_QSO_DOWNLOAD_STATUS='Y'";
		}
		if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'C') !== false) {
			if ($extrawhere!='') {
				$extrawhere.=" OR";
			}
			$extrawhere.=" COL_CLUBLOG_QSO_DOWNLOAD_STATUS='Y'";
		}

		if($type == "SAT") {
			$this->db->where('COL_PROP_MODE', 'SAT');
			if ($extrawhere != '') {
				$this->db->where('('.$extrawhere.')');
			} else {
				$this->db->where("1=0");
			}
		} else {
			$this->load->model('logbook_model');
			$this->db->where('COL_MODE', $this->logbook_model->get_main_mode_from_mode($mode));
			$this->db->where('COL_BAND', $band);
			$this->db->where("(COL_PROP_MODE != 'SAT' OR COL_PROP_MODE IS NULL)");
			if ($extrawhere != '') {
				$this->db->where('('.$extrawhere.')');
			} else {
				$this->db->where("1=0");
			}
		}

		$this->db->where_in('station_id', $logbooks_locations_array);

		$this->db->like('SUBSTRING(COL_GRIDSQUARE, 1, 4)', substr($gridsquare, 0, 4));
		$query = $this->db->get($this->config->item('table_name'), 1, 0);
		foreach ($query->result() as $workedBeforeRow) {
			$return['confirmed']=true;
		}

		header('Content-Type: application/json');
		echo json_encode($return, JSON_PRETTY_PRINT);

		return;
	}

	function jsonlookupdxcc($country, $type, $band, $mode) {
		if(!$this->user_model->authorize($this->config->item('auth_mode'))) { return; }
		session_write_close();

		$return = [
			"workedBefore" => false,
			"confirmed" => false,
		];

		$user_default_confirmation = $this->session->userdata('user_default_confirmation');
		$this->load->model('logbooks_model');
		$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));
		$this->load->model('logbook_model');

		if($logbooks_locations_array[0] !== -1) {
			if($type == "SAT") {
				$this->db->where('COL_PROP_MODE', 'SAT');
			} else {
				$this->db->where('COL_MODE', $this->logbook_model->get_main_mode_from_mode($mode));
				$this->db->where('COL_BAND', $band);
				$this->db->where("(COL_PROP_MODE != 'SAT' OR COL_PROP_MODE IS NULL)");

			}

			$this->db->where_in('station_id', $logbooks_locations_array);
			$this->db->where('COL_DXCC', urldecode($country));

			$query = $this->db->get($this->config->item('table_name'), 1, 0);
			foreach ($query->result() as $workedBeforeRow)
			{
				$return['workedBefore'] = true;
			}

			$extrawhere='';
			if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'Q') !== false) {
				$extrawhere="COL_QSL_RCVD='Y'";
			}
			if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'L') !== false) {
				if ($extrawhere!='') {
					$extrawhere.=" OR";
				}
				$extrawhere.=" COL_LOTW_QSL_RCVD='Y'";
			}
			if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'E') !== false) {
				if ($extrawhere!='') {
					$extrawhere.=" OR";
				}
				$extrawhere.=" COL_EQSL_QSL_RCVD='Y'";
			}

			if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'Z') !== false) {
				if ($extrawhere!='') {
					$extrawhere.=" OR";
				}
				$extrawhere.=" COL_QRZCOM_QSO_DOWNLOAD_STATUS='Y'";
			}
			if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'C') !== false) {
				if ($extrawhere!='') {
					$extrawhere.=" OR";
				}
				$extrawhere.=" COL_CLUBLOG_QSO_DOWNLOAD_STATUS='Y'";
			}


			if($type == "SAT") {
				$this->db->where('COL_PROP_MODE', 'SAT');
				if ($extrawhere != '') {
					$this->db->where('('.$extrawhere.')');
				} else {
					$this->db->where("1=0");
				}
			} else {
				$this->load->model('logbook_model');
				$this->db->where('COL_MODE', $this->logbook_model->get_main_mode_from_mode($mode));
				$this->db->where('COL_BAND', $band);
				$this->db->where("(COL_PROP_MODE != 'SAT' OR COL_PROP_MODE IS NULL)");
				if ($extrawhere != '') {
					$this->db->where('('.$extrawhere.')');
				} else {
					$this->db->where("1=0");
				}
			}

			$this->db->where_in('station_id', $logbooks_locations_array);
			$this->db->where('COL_DXCC', urldecode($country));

			$query = $this->db->get($this->config->item('table_name'), 1, 0);
			foreach ($query->result() as $workedBeforeRow) {
				$return['confirmed']=true;
			}


			header('Content-Type: application/json');
			echo json_encode($return, JSON_PRETTY_PRINT);

			return;
		} else {
			$return['workedBefore'] = false;
			$return['confirmed'] = false;

			header('Content-Type: application/json');
			echo json_encode($return, JSON_PRETTY_PRINT);
			return;
		}
	}

	function jsonlookupcallsign($callsign, $type, $band, $mode) {
		if(!$this->user_model->authorize($this->config->item('auth_mode'))) { return; }
		session_write_close();

		// Convert - in Callsign to / Used for URL processing
		$callsign = str_replace("-","/",$callsign);

		$return = [
			"workedBefore" => false,
			"confirmed" => false,
		];

		$user_default_confirmation = $this->session->userdata('user_default_confirmation');
		$this->load->model('logbooks_model');
		$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));
		$this->load->model('logbook_model');

		if($logbooks_locations_array[0] !== -1) {
			if($type == "SAT") {
				$this->db->where('COL_PROP_MODE', 'SAT');
			} else {
				$this->db->where('COL_MODE', $this->logbook_model->get_main_mode_from_mode($mode));
				$this->db->where('COL_BAND', $band);
				$this->db->where("(COL_PROP_MODE != 'SAT' OR COL_PROP_MODE IS NULL)");

			}

			$this->db->where_in('station_id', $logbooks_locations_array);
			$this->db->where('COL_CALL', strtoupper($callsign));

			$query = $this->db->get($this->config->item('table_name'), 1, 0);
			foreach ($query->result() as $workedBeforeRow)
			{
				$return['workedBefore'] = true;
			}

			$extrawhere='';
			if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'Q') !== false) {
				$extrawhere="COL_QSL_RCVD='Y'";
			}
			if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'L') !== false) {
				if ($extrawhere!='') {
					$extrawhere.=" OR";
				}
				$extrawhere.=" COL_LOTW_QSL_RCVD='Y'";
			}
			if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'E') !== false) {
				if ($extrawhere!='') {
					$extrawhere.=" OR";
				}
				$extrawhere.=" COL_EQSL_QSL_RCVD='Y'";
			}
			if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'Z') !== false) {
				if ($extrawhere!='') {
					$extrawhere.=" OR";
				}
				$extrawhere.=" COL_QRZCOM_QSO_DOWNLOAD_STATUS='Y'";
			}
			if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'C') !== false) {
				if ($extrawhere!='') {
					$extrawhere.=" OR";
				}
				$extrawhere.=" COL_CLUBLOG_QSO_DOWNLOAD_STATUS='Y'";
			}



			if($type == "SAT") {
				$this->db->where('COL_PROP_MODE', 'SAT');
				if ($extrawhere != '') {
					$this->db->where('('.$extrawhere.')');
				} else {
					$this->db->where("1=0");
				}
			} else {
				$this->load->model('logbook_model');
				$this->db->where('COL_MODE', $this->logbook_model->get_main_mode_from_mode($mode));
				$this->db->where('COL_BAND', $band);
				$this->db->where("(COL_PROP_MODE != 'SAT' OR COL_PROP_MODE IS NULL)");
				if ($extrawhere != '') {
					$this->db->where('('.$extrawhere.')');
				} else {
					$this->db->where("1=0");
				}
			}
			$this->db->where_in('station_id', $logbooks_locations_array);
			$this->db->where('COL_CALL', strtoupper($callsign));

			$query = $this->db->get($this->config->item('table_name'), 1, 0);
			foreach ($query->result() as $workedBeforeRow) {
				$return['confirmed'] = true;
			}

			header('Content-Type: application/json');
			echo json_encode($return, JSON_PRETTY_PRINT);
			return;
		} else {
			$return['workedBefore'] = false;
			$return['confirmed'] = false;
			header('Content-Type: application/json');
			echo json_encode($return, JSON_PRETTY_PRINT);
			return;
		}
	}

	function view($id) {
		if(!$this->user_model->authorize($this->config->item('auth_mode'))) { return; }

		$this->load->library('DxccFlag');

		if(!$this->load->is_loaded('Qra')) {
			$this->load->library('Qra');
		}
		$this->load->library('subdivisions');

		$this->load->model('logbook_model');
		$data['query'] = $this->logbook_model->get_qso($id);
		if ($data['query']) {	// QSO not found // Skip fetching details
			$data['dxccFlag'] = $this->dxccflag->get($data['query']->result()[0]->COL_DXCC);
			$data['adif_propmodes'] = $this->config->item('adif_propmodes');

			// Check for note for this callsign and current user
			$callsign = $data['query']->result()[0]->COL_CALL;
			$user_id = $this->session->userdata('user_id');
			$this->load->model('note');
			$data['contacts_note_id'] = $this->note->get_note_id_by_category($user_id, 'Contacts', $callsign);

			if ($this->session->userdata('user_measurement_base') == NULL) {
				$data['measurement_base'] = $this->config->item('measurement_base');
			}
			else {
				$data['measurement_base'] = $this->session->userdata('user_measurement_base');
			}

			$this->load->model('Qsl_model');
			$data['qslimages'] = $this->Qsl_model->getQslForQsoId($id);
			$data['primary_subdivision'] = $this->subdivisions->get_primary_subdivision_name($data['query']->result()[0]->COL_DXCC);
			$data['secondary_subdivision'] = $this->subdivisions->get_secondary_subdivision_name($data['query']->result()[0]->COL_DXCC);
			$data['max_upload'] = ini_get('upload_max_filesize');
		}

		$map_custom = json_decode($this->optionslib->get_map_custom());
		$data['grid_show'] = $map_custom->{'gridsquare_show'} ?? 0;

		$this->load->view('interface_assets/mini_header', $data);
		$this->load->view('view_log/qso');
		$this->load->view('interface_assets/footer');
	}

	function partial($lookupcall, $callbook, $callsign, $dxcc, $lotw_days, $band = null, $count = 5) {
		if(!$this->user_model->authorize($this->config->item('auth_mode'))) { return; }

		$this->load->model('logbooks_model');
		$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));

		$html = "";

		// Load all satellites once for PHP-side join (much faster than SQL join)
		$satellites = [];
		$sat_query = $this->db->query('SELECT name, displayname FROM satellite');
		foreach ($sat_query->result() as $sat) {
			$satellites[$sat->name] = $sat->displayname;
		}

		if($logbooks_locations_array[0] !== -1) {
			$station_ids = implode(',', array_map(function($id) { return (int)$id; }, $logbooks_locations_array));

			$bindings = [
				$lookupcall,                    // Exact match: COL_CALL = ?
				'%/' . $lookupcall,              // Starts with /: COL_CALL LIKE '/ABC'
				$lookupcall . '/%',              // Ends with /: COL_CALL LIKE 'ABC/'
				'%/' . $lookupcall . '/%',        // Both sides: COL_CALL LIKE '/ABC/'
				(int)$count                     // LIMIT
			];

			$sql = "SELECT
				qsos.COL_CALL, qsos.COL_BAND, qsos.COL_FREQ, qsos.COL_TIME_ON,
				qsos.COL_RST_RCVD, qsos.COL_RST_SENT, qsos.COL_MODE, qsos.COL_SUBMODE,
				qsos.COL_PRIMARY_KEY, qsos.COL_SAT_NAME, qsos.COL_GRIDSQUARE,
				qsos.COL_QSL_RCVD, qsos.COL_EQSL_QSL_RCVD, qsos.COL_EQSL_QSL_SENT,
				qsos.COL_QSL_SENT, qsos.COL_STX, qsos.COL_STX_STRING, qsos.COL_SRX,
				qsos.COL_SRX_STRING, qsos.COL_LOTW_QSL_SENT, qsos.COL_LOTW_QSL_RCVD,
				qsos.COL_VUCC_GRIDS, qsos.COL_MY_GRIDSQUARE, qsos.COL_CONTEST_ID,
				qsos.COL_STATE, qsos.COL_QRZCOM_QSO_UPLOAD_STATUS,
				qsos.COL_QRZCOM_QSO_DOWNLOAD_STATUS, qsos.COL_CLUBLOG_QSO_UPLOAD_STATUS,
				qsos.COL_CLUBLOG_QSO_DOWNLOAD_STATUS, qsos.COL_POTA_REF, qsos.COL_IOTA,
				qsos.COL_SOTA_REF, qsos.COL_WWFF_REF, qsos.COL_OPERATOR, qsos.COL_COUNTRY, qsos.COL_DARC_DOK,
				station_profile.*
				FROM " . $this->config->item('table_name') . " qsos
				JOIN station_profile ON station_profile.station_id = qsos.station_id
				WHERE station_profile.station_id IN ($station_ids)
				AND (
					qsos.COL_CALL = ?
					OR qsos.COL_CALL LIKE ?
					OR qsos.COL_CALL LIKE ?
					OR qsos.COL_CALL LIKE ?
				)
				ORDER BY qsos.COL_TIME_ON DESC, qsos.COL_PRIMARY_KEY DESC
				LIMIT ?";

			$query = $this->db->query($sql, $bindings);

			// Add satellite data via PHP-side join
			$results = $query->result();
			foreach ($results as &$row) {
				$row->sat_name = $row->COL_SAT_NAME ?? null;
				$row->sat_displayname = null;
				if (!empty($row->COL_SAT_NAME) && isset($satellites[$row->COL_SAT_NAME])) {
					$row->sat_displayname = $satellites[$row->COL_SAT_NAME];
				}
			}
			unset($row);
		} else {
			$results = [];
		}

		if (!empty($results)) {
			$html .= "<div class=\"table-responsive\">";
			$html .= "<table class=\"table table-striped\">";
				$html .= "<tr>";
					$html .= "<th>Date</th>";
					$html .= "<th>Callsign</th>";
					$html .= $this->part_table_header_col($this, $this->session->userdata('user_column1')==""?'Mode':$this->session->userdata('user_column1'));
					$html .= $this->part_table_header_col($this, $this->session->userdata('user_column2')==""?'RSTS':$this->session->userdata('user_column2'));
					$html .= $this->part_table_header_col($this, $this->session->userdata('user_column3')==""?'RSTR':$this->session->userdata('user_column3'));
					$html .= $this->part_table_header_col($this, $this->session->userdata('user_column4')==""?'Band':$this->session->userdata('user_column4'));
					switch($this->session->userdata('user_previous_qsl_type')) {
						case 0:
							$html .= "<th>".__("QSL")."</th>";
							break;
						case 1:
							$html .= "<th>".__("LoTW")."</th>";
							break;
						case 2:
							$html .= "<th>".__("eQSL")."</th>";
							break;
						case 4:
							$html .= "<th>QRZ</th>";
							break;
						case 8:
							$html .= "<th>".__("Clublog") ."</th>";
							break;
						default:
							$html .= "<th>".__("QSL")."</th>";
							break;
					}
					$html .= "<th></th>";
				$html .= "</tr>";

			// Get Date format
			if($this->session->userdata('user_date_format')) {
				// If Logged in and session exists
				$custom_date_format = $this->session->userdata('user_date_format');
			} else {
				// Get Default date format from /config/wavelog.php
				$custom_date_format = $this->config->item('qso_date_format');
			}

			foreach ($results as $row) {
				$timestamp = strtotime($row->COL_TIME_ON ?? '1970-01-01 00:00:00');
				$html .= "<tr>";
					$html .= "<td>".date($custom_date_format, $timestamp). date(' H:i',strtotime($row->COL_TIME_ON ?? '1970-01-01 00:00:00')) . "</td>";
					$html .= "<td><a id='edit_qso' class='callsign' href='javascript:displayQso(" . (int) $row->COL_PRIMARY_KEY . ");'>" . html_escape(strtoupper($row->COL_CALL)) . "</a></td>";
					$html .= $this->part_table_col($row, $this->session->userdata('user_column1')==""?'Mode':$this->session->userdata('user_column1'));
					$html .= $this->part_table_col($row, $this->session->userdata('user_column2')==""?'RSTS':$this->session->userdata('user_column2'));
					$html .= $this->part_table_col($row, $this->session->userdata('user_column3')==""?'RSTR':$this->session->userdata('user_column3'));
					$html .= $this->part_table_col($row, $this->session->userdata('user_column4')==""?'Band':$this->session->userdata('user_column4'));
					if ($this->session->userdata('user_previous_qsl_type') == 1) {
						$html .= "<td class=\"lotw\">";
						$html .= "<span class=\"lotw-";
						switch ($row->COL_LOTW_QSL_SENT) {
							case "Y":
								$html .= "green";
								break;
							case "I":
								$html .= "grey";
								break;
							default:
								$html .= "red";
						}
						$html .= "\">&#9650;</span>";
						$html .= "<span class=\"lotw-";
						switch ($row->COL_LOTW_QSL_RCVD) {
							case "Y":
								$html .= "green";
								break;
							case "I":
								$html .= "grey";
								break;
							default:
								$html .= "red";
						}
						$html .= "\">&#9660;</span>";
						$html .= "</td>";
					} else if ($this->session->userdata('user_previous_qsl_type') == 2) {
						$html .= "<td class=\"eqsl\">";
						$html .= "<span class=\"eqsl-";
						switch ($row->COL_EQSL_QSL_SENT) {
							case "Y":
								$html .= "green";
								break;
							case "I":
								$html .= "grey";
								break;
							default:
								$html .= "red";
						}
						$html .= "\">&#9650;</span>";
						$html .= "<span class=\"eqsl-";
						switch ($row->COL_EQSL_QSL_RCVD) {
							case "Y":
								$html .= "green";
								break;
							case "I":
								$html .= "grey";
								break;
							default:
								$html .= "red";
						}
						$html .= "\">&#9660;</span>";
						$html .= "</td>";
					} else if ($this->session->userdata('user_previous_qsl_type') == 4) {
						$html .= "<td class=\"qrz\">";
						$html .= "<span class=\"qrz-";
						switch ($row->COL_QRZCOM_QSO_UPLOAD_STATUS) {
							case "Y":
								$html .= "green";
								break;
							case "I":
								$html .= "grey";
								break;
							default:
								$html .= "red";
						}
						$html .= "\">&#9650;</span>";
						$html .= "<span class=\"qrz-";
						switch ($row->COL_QRZCOM_QSO_DOWNLOAD_STATUS) {
							case "Y":
								$html .= "green";
								break;
							case "I":
								$html .= "grey";
								break;
							default:
								$html .= "red";
						}
						$html .= "\">&#9660;</span>";
						$html .= "</td>";
					} else if ($this->session->userdata('user_previous_qsl_type') == 8) {
						$html .= "<td class=\"clublog\">";
						$html .= "<span class=\"clublog-";
						switch ($row->COL_CLUBLOG_QSO_UPLOAD_STATUS) {
							case "Y":
								$html .= "green";
								break;
							case "I":
								$html .= "grey";
								break;
							default:
								$html .= "red";
						}
						$html .= "\">&#9650;</span>";
						$html .= "<span class=\"clublog-";
						switch ($row->COL_CLUBLOG_QSO_DOWNLOAD_STATUS) {
							case "Y":
								$html .= "green";
								break;
							case "I":
								$html .= "grey";
								break;
							default:
								$html .= "red";
						}
						$html .= "\">&#9660;</span>";
						$html .= "</td>";
					} else {
						$html .= "<td class=\"qsl\">";
						$html .= "<span class=\"qsl-";
						switch ($row->COL_QSL_SENT) {
							case "Y":
								$html .= "green";
								break;
							case "Q":
								$html .= "yellow";
								break;
							case "R":
								$html .= "yellow";
								break;
							case "I":
								$html .= "grey";
								break;
							default:
								$html .= "red";
						}
						$html .= "\">&#9650;</span>";
						$html .= "<span class=\"qsl-";
						switch ($row->COL_QSL_RCVD) {
							case "Y":
								$html .= "green";
								break;
							case "Q":
								$html .= "yellow";
								break;
							case "R":
								$html .= "yellow";
								break;
							case "I":
								$html .= "grey";
								break;
							default:
								$html .= "red";
						}
						$html .= "\">&#9660;</span>";
						$html .= "</td>";
					}
					$html .= "<td><span class=\"badge bg-info\">".html_escape($row->station_callsign)."</span></td>";
				$html .= "</tr>";
			}
			$html .= "</table>";
			$html .= "</div>";
			return $html;
		} else {
			$callsigninfo['callsign'] = $callbook;

			if ($dxcc['adif'] !== 0) {
				$this->load->model('logbook_model');
				$callsigninfo['callsign']['dxcc_name'] = $dxcc['entity'];
				$callsigninfo['dxcc_worked'] = $this->logbook_model->check_if_dxcc_worked_in_logbook($dxcc['adif'], null, $this->session->userdata('user_default_band'));
				$callsigninfo['dxcc_confirmed'] = $this->logbook_model->check_if_dxcc_cnfmd_in_logbook($dxcc['adif'], null, $this->session->userdata('user_default_band'));
			}

			if (isset($callsigninfo['callsign']['gridsquare'])) {
				$this->load->model('logbook_model');
				$callsigninfo['grid_worked'] = $this->logbook_model->check_if_grid_worked_in_logbook(strtoupper(substr($callsigninfo['callsign']['gridsquare'],0,4)), null, $band)->num_rows();
			}
			$source_callbooks = $this->config->item('callbook');
			if (is_array($source_callbooks)) {
				$callsigninfo['error'] = '<b>'.__('All callbook lookups failed or provided no results.').'</b>';
				foreach($source_callbooks as $source) {
					if (isset($callsigninfo['callsign']['error_'.$source]) && isset($callsigninfo['callsign']['error_'.$source.'_name'])) {
						$callsigninfo['error'] .= "<br />".$callsigninfo['callsign']['error_'.$source.'_name'].': '.$callsigninfo['callsign']['error_'.$source];
					}
				}
			} else {
				if (isset($callsigninfo['callsign']['error'])) {
					$callsigninfo['error'] = $callsigninfo['callsign']['error'];
				}
			}

			$callsigninfo['lookupcall'] = strtoupper($lookupcall);
			$callsigninfo['realcall'] = strtoupper($callsign);
			$callsigninfo['lotw_lastupload'] = $lotw_days;
			return $this->load->view('search/result', $callsigninfo, true);
		}
	}

	function search_result($id="", $id2="") {
		if(!$this->user_model->authorize($this->config->item('auth_mode'))) { return; }

		$this->load->model('logbook_model');

		$id = str_replace('Ø', "0", $id);
		$id2 = str_replace('Ø', "0", $id2);
		$fixedid = $id;

		if ($id2 != "") {
			if (strlen($id2)>3) {	// Last Element longer than 3 chars? Take that as call
				$fixedid = $id2;
			} else {		// Last Element up to 3 Chars? Take first element as Call
				$fixedid = $id;
			}
		}

		$query = $this->querydb($fixedid);

		if ($query->num_rows() == 0) {
			$query = $this->querydb($id);

			if ($query->num_rows() > 0) {
				$data['results'] = $query;
					$data['adif_propmodes'] = $this->config->item('adif_propmodes');
				$this->load->view('view_log/partial/log_ajax.php', $data);
			} else {
				$this->load->model('search');

				$iota_search = $this->search->callsign_iota($id);

				if ($iota_search->num_rows() > 0) {
					$data['results'] = $iota_search;
					$data['adif_propmodes'] = $this->config->item('adif_propmodes');
					$this->load->view('view_log/partial/log_ajax.php', $data);
				} else {
					if (!$this->load->is_loaded('callbook')) {
						$this->load->library('callbook');
					}

					$data['callsign'] = $this->callbook->getCallbookData($id);

					if (isset($data['callsign']['gridsquare'])) {
						$data['grid_worked'] = $this->logbook_model->check_if_grid_worked_in_logbook(strtoupper(substr($data['callsign']['gridsquare'],0,4)), null, $this->session->userdata('user_default_band'))->num_rows();
					}
					if (isset($data['callsign']['dxcc'])) {
						//if Callbook lookup does not result in any DXCC, try to resolve it ourselves
						if($data['callsign']['dxcc'] == ""){
							$data['callsign']['dxcc'] = $this->dxcheck($data['callsign']['callsign'], "")['adif'];
						}
						$entity = $this->logbook_model->get_entity($data['callsign']['dxcc']);
						$data['callsign']['dxcc_name'] = $entity['name'];
						$data['dxcc_worked'] = $this->logbook_model->check_if_dxcc_worked_in_logbook($data['callsign']['dxcc'], null, $this->session->userdata('user_default_band'));
						$data['dxcc_confirmed'] = $this->logbook_model->check_if_dxcc_cnfmd_in_logbook($data['callsign']['dxcc'], null, $this->session->userdata('user_default_band'));
					}
					if (isset($data['callsign']['error'])) {
						$data['error'] = $data['callsign']['error'];
					}

					$data['lookupcall'] = strtoupper($id);
					$data['realcall'] = strtoupper($id);
					$data['lotw_lastupload'] = $this->logbook_model->check_last_lotw($id);

					$this->load->view('search/result', $data);
				}
			}
		} else {
			$data['results'] = $query;
			$data['adif_propmodes'] = $this->config->item('adif_propmodes');
			$this->load->view('view_log/partial/log_ajax.php', $data);
		}
	}

	private function querydb($id) {
		if(!$this->user_model->authorize($this->config->item('auth_mode'))) { return; }

		$stationsactivelogonly_sql = '';
		if (!empty($this->session->userdata('user_stations_active_log_only'))) {
			$stationid_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));
			$station_id_list = "'" . implode("','", $stationid_array) . "'";
			$stationsactivelogonly_sql = " AND `station_profile`.`station_id` IN (" . $station_id_list .") ";
		}

		$binding = array();
		$sql = "SELECT dxcc_entities.adif, lotw_users.callsign, COL_BAND, COL_CALL, COL_CLUBLOG_QSO_DOWNLOAD_DATE, COL_DCL_QSLRDATE, COL_DCL_QSLSDATE, COL_DCL_QSL_SENT, COL_DCL_QSL_RCVD,
			COL_PROP_MODE,
			COL_CLUBLOG_QSO_DOWNLOAD_STATUS, COL_CLUBLOG_QSO_UPLOAD_DATE, COL_CLUBLOG_QSO_UPLOAD_STATUS,
			COL_CONTEST_ID, COL_DISTANCE, COL_EQSL_QSL_RCVD, COL_EQSL_QSLRDATE, COL_EQSL_QSLSDATE, COL_EQSL_QSL_SENT,
			COL_FREQ, COL_GRIDSQUARE, COL_IOTA, COL_LOTW_QSL_RCVD, COL_LOTW_QSLRDATE, COL_LOTW_QSLSDATE,
			COL_LOTW_QSL_SENT, COL_MODE, COL_NAME, COL_OPERATOR, COL_POTA_REF, COL_PRIMARY_KEY,
			COL_QRZCOM_QSO_DOWNLOAD_DATE, COL_QRZCOM_QSO_DOWNLOAD_STATUS, COL_QRZCOM_QSO_UPLOAD_DATE,
			COL_QRZCOM_QSO_UPLOAD_STATUS, COL_QSL_RCVD, COL_QSL_RCVD_VIA, COL_QSLRDATE, COL_QSLSDATE, COL_QSL_SENT,
			COL_QSL_SENT_VIA, COL_QSL_VIA, COL_RST_RCVD, COL_RST_SENT, COL_SAT_NAME, COL_SOTA_REF, COL_SRX,
			COL_SRX_STRING, COL_STATE, COL_STX, COL_STX_STRING, COL_SUBMODE, COL_TIME_ON, COL_VUCC_GRIDS, COL_WWFF_REF, COL_DARC_DOK,
			dxcc_entities.end, lotw_users.lastupload, satellite.name AS sat_name, satellite.displayname AS sat_displayname,
			station_profile.station_callsign, station_profile.station_gridsquare, station_profile.station_profile_name,
			dxcc_entities.name
			FROM ".$this->config->item('table_name')." qsos
			JOIN `station_profile` ON `station_profile`.`station_id` = qsos.`station_id`
			LEFT OUTER JOIN `dxcc_entities` ON qsos.`col_dxcc` = `dxcc_entities`.`adif`
			LEFT OUTER JOIN `lotw_users` ON `lotw_users`.`callsign` = qsos.`col_call`
			LEFT OUTER JOIN satellite ON qsos.col_prop_mode='SAT' and qsos.COL_SAT_NAME = COALESCE(NULLIF(satellite.name, ''), NULLIF(satellite.displayname, ''))
			WHERE ( qsos.COL_CALL LIKE ? ESCAPE '!' OR qsos.COL_GRIDSQUARE LIKE ? ESCAPE '!' OR qsos.COL_VUCC_GRIDS LIKE ? ESCAPE '!')
			AND station_profile.user_id = ?
			" . $stationsactivelogonly_sql . "
			ORDER BY COL_TIME_ON DESC;";
		$binding[] = '%'.$id.'%';
		$binding[] = '%'.$id.'%';
		$binding[] = '%'.$id.'%';
		$binding[] = $this->session->userdata('user_id');
		return $this->db->query($sql, $binding);
	}

	function search_lotw_unconfirmed($station_id) {
		if(!$this->user_model->authorize($this->config->item('auth_mode'))) { return; }

		$clean_station_id = $this->security->xss_clean($station_id);

		if (!is_numeric($clean_station_id) && $clean_station_id !== 'All') {
			show_404();
			return;
		}

		$this->load->model('stations');
		if (!empty($this->session->userdata('user_stations_active_log_only'))) {
			$station_ids = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));
			if ($station_ids == array(-1)) {
				return null;
			}
		} else {
			$logbooks_locations_array = $this->stations->all_of_user();

			$station_ids = array();

			if ($logbooks_locations_array->num_rows() > 0){
				foreach ($logbooks_locations_array->result() as $row) {
					array_push($station_ids, $row->station_id);
				}
			} else {
				return null;
			}
		}

		$location_list = "'".implode("','",$station_ids)."'";

		$binding = array();
		$sql = 'select COL_CALL, COL_MODE, COL_SUBMODE, station_callsign, COL_SAT_NAME, COL_BAND, COL_TIME_ON, lotw_users.lastupload from ' . $this->config->item('table_name') .
			' join station_profile on ' . $this->config->item('table_name') . '.station_id = station_profile.station_id
			join lotw_users on ' . $this->config->item('table_name') . '.col_call = lotw_users.callsign
			where ' . $this->config->item('table_name') .'.station_id in ('. $location_list . ')';

		if ($clean_station_id != 'All') {
			$sql .= ' and station_profile.station_id = ?';
			$binding[] = (int)$clean_station_id;
		}

		$sql .= " and COL_LOTW_QSL_RCVD <> 'Y' and " . $this->config->item('table_name') . ".COL_TIME_ON < lotw_users.lastupload";

		$query = $this->db->query($sql, $binding);

		$data['qsos'] = $query;

		$this->load->view('search/lotw_unconfirmed_result.php', $data);

	}

	function search_incorrect_cq_zones($station_id) {
		if(!$this->user_model->authorize($this->config->item('auth_mode'))) { return; }

		$clean_station_id = $this->security->xss_clean($station_id);

		if (!is_numeric($clean_station_id) && $clean_station_id !== 'All') {
			show_404();
		}

		$this->load->model('stations');
		$logbooks_locations_array = $this->stations->all_of_user();

		$station_ids = array();

		if ($logbooks_locations_array->num_rows() > 0){
			foreach ($logbooks_locations_array->result() as $row) {
				array_push($station_ids, $row->station_id);
			}
		} else {
			return null;
		}

		$location_list = "'".implode("','",$station_ids)."'";

		$sql = 'select *, (select group_concat(distinct cqzone order by cqzone) from dxcc_master where countrycode = thcv.col_dxcc and cqzone <> \'\' order by cqzone asc) as correctcqzone from ' . $this->config->item('table_name') .
		' thcv join station_profile on thcv.station_id = station_profile.station_id where thcv.station_id in ('. $location_list . ')
		and not exists (select 1 from dxcc_master where countrycode = thcv.col_dxcc and cqzone = col_cqz) and col_dxcc > 0
		';

		$params = [];

		if ($clean_station_id != 'All') {
			$sql .= ' and station_profile.station_id = ?';
			$params[] = $clean_station_id;
		}

		$sql .= " order by thcv.col_time_on desc
		limit 5000";

		$query = $this->db->query($sql, $params);

		$data['qsos'] = $query;

		$this->load->view('search/cqzones_result.php', $data);
	}

	function search_incorrect_itu_zones($station_id) {
		if(!$this->user_model->authorize($this->config->item('auth_mode'))) { return; }

		$clean_station_id = $this->security->xss_clean($station_id);

		if (!is_numeric($clean_station_id) && $clean_station_id !== 'All') {
			show_404();
		}

		$this->load->model('stations');
		$logbooks_locations_array = $this->stations->all_of_user();

		$station_ids = array();

		if ($logbooks_locations_array->num_rows() > 0){
			foreach ($logbooks_locations_array->result() as $row) {
				array_push($station_ids, $row->station_id);
			}
		} else {
			return null;
		}

		$location_list = "'".implode("','",$station_ids)."'";

		$sql = "select *, (select group_concat(distinct ituzone order by ituzone) from dxcc_master where countrycode = thcv.col_dxcc and ituzone <> '' order by ituzone asc) as correctituzone from " . $this->config->item('table_name') .
		" thcv join station_profile on thcv.station_id = station_profile.station_id where thcv.station_id in (". $location_list . ")
		and not exists (select 1 from dxcc_master where countrycode = thcv.col_dxcc and ituzone = col_ituz) and col_dxcc > 0
		";

		$params = [];

		if ($clean_station_id != 'All') {
			$sql .= ' and station_profile.station_id = ?';
			$params[] = $clean_station_id;
		}

		$sql .= " order by thcv.col_time_on desc
		limit 5000";

		$query = $this->db->query($sql, $params);

		$data['qsos'] = $query;

		$this->load->view('search/ituzones_result.php', $data);
	}

	/*
	 * Provide a dxcc search, returning results json encoded
	 */
	private function dxcheck($call = "", $date = "") {
		if(!$this->user_model->authorize($this->config->item('auth_mode'))) { return; }

		if ($date == ''){
			$date = date("Y-m-d");
		}
		$dxccobj = new Dxcc();

		$ans = $dxccobj->dxcc_lookup($call, $date);
		return $ans;
	}

	private function getentity($adif) {
		if(!$this->user_model->authorize($this->config->item('auth_mode'))) { return; }
		$this->load->model("logbook_model");

		$entity = $this->logbook_model->get_entity($adif);
		return $entity;
	}


	/*
	 * Resolve the operator's own locator.
	 * Returns FALSE if a station profile was given which isn't accessible to the user.
	 */
	private function my_locator($station_id = null) {
		if (isset($station_id)) {
			// be sure that station belongs to user
			$this->load->model('Stations');
			if (!$this->Stations->check_station_is_accessible($station_id)) {
				return false;
			}

			// get locator from station profile
			return $this->Stations->profile_clean($station_id)->station_gridsquare;
		}

		if($this->session->userdata('user_locator') != null){
			return $this->session->userdata('user_locator');
		}
		return $this->config->item('locator');
	}

	/*
	 * Bearing to a grid, as JSON:
	 *   bearing     => int degrees (long path already applied), NULL if not calculable
	 *   distance_km => distance in km, regardless of the user's measurement base
	 *   text        => ready-to-display string in the user's measurement base
	 */
	function searchbearing() {
		if(!$this->user_model->authorize($this->config->item('auth_mode'))) { return; }

		$locator = xss_clean($this->input->post('grid'));
		$ant_path = xss_clean($this->input->post('ant_path')) == '' ? NULL : xss_clean($this->input->post('ant_path'));
		$station_id = xss_clean($this->input->post('stationProfile'));
		if(!$this->load->is_loaded('Qra')) {
			$this->load->library('Qra');
		}

		$payload = array('bearing' => null, 'distance_km' => null, 'text' => '');

		if($locator != null) {
			$mylocator = $this->my_locator($station_id);

			if ($mylocator !== false) {
				if ($this->session->userdata('user_measurement_base') == NULL) {
					$measurement_base = $this->config->item('measurement_base');
				}
				else {
					$measurement_base = $this->session->userdata('user_measurement_base');
				}

				$bearing = $this->qra->get_bearing($mylocator, $locator, $ant_path);
				$text = $this->qra->bearing($mylocator, $locator, $measurement_base, $ant_path);

				$payload = array(
					'bearing' => ($bearing === false) ? null : (int)$bearing,
					'distance_km' => $this->qra->distance($mylocator, $locator, 'K', $ant_path),
					'text' => ($text === false) ? '' : $text,
				);
			}
		}

		$this->output->set_content_type('application/json')->set_output(json_encode($payload));
	}

	/* return distance */
	function searchdistance() {
		if(!$this->user_model->authorize($this->config->item('auth_mode'))) { return; }

		$locator = xss_clean($this->input->post('grid'));
		$ant_path = xss_clean($this->input->post('ant_path')) == '' ? NULL : xss_clean($this->input->post('ant_path'));
		$station_id = xss_clean($this->input->post('stationProfile'));
		if(!$this->load->is_loaded('Qra')) {
			$this->load->library('Qra');
		}

		if($locator != null) {
			$mylocator = $this->my_locator($station_id);
			if ($mylocator === false) {
				return 0;
			}

			$distance = $this->qra->distance($mylocator, $locator, 'K', $ant_path);

			echo $distance;
		}
		return 0;
	}

	/* return station bearing */
	function bearing($locator, $unit = 'M', $station_id = null, $ant_path = null) {
		if(!$this->user_model->authorize($this->config->item('auth_mode'))) { return; }

		if(!$this->load->is_loaded('Qra')) {
			$this->load->library('Qra');
		}

		if($locator != null) {
			$mylocator = $this->my_locator($station_id);
			if ($mylocator === false) {
				return "";
			}

			$bearing = $this->qra->bearing($mylocator, $locator, $unit, $ant_path);

			return $bearing;
		}
		return "";
	}

	/* return distance */
	function distance($locator, $station_id = null, $ant_path = null) {
		if(!$this->user_model->authorize($this->config->item('auth_mode'))) { return; }

		$distance = 0;
		if(!$this->load->is_loaded('Qra')) {
			$this->load->library('Qra');
		}

		if($locator != null) {
			$mylocator = $this->my_locator($station_id);
			if ($mylocator === false) {
				return 0;
			}

			$distance = $this->qra->distance($mylocator, $locator, 'K', $ant_path);

		}
		return $distance;
	}

	function qralatlng($qra) {
		if(!$this->user_model->authorize($this->config->item('auth_mode'))) { return; }

		if(!$this->load->is_loaded('Qra')) {
			$this->load->library('Qra');
		}
		$latlng = $this->qra->qra2latlong($qra);
		return $latlng;
	}

	function qralatlngjson() {
		if(!$this->user_model->authorize($this->config->item('auth_mode'))) { return; }

		session_write_close();

		$qra = xss_clean($this->input->post('qra'));
		if(!$this->load->is_loaded('Qra')) {
			$this->load->library('Qra');
		}
		$latlng = $this->qra->qra2latlong($qra);
		print json_encode($latlng);
	}

	function part_table_header_col($ctx, $name) {
		$ret='';
		switch($name) {
		case 'Mode': $ret.= '<th>'.__("Mode").'</th>'; break;
		case 'RSTS': $ret.= '<th class="d-none d-sm-table-cell">'.__("RST (S)").'</th>'; break;
		case 'RSTR': $ret.= '<th class="d-none d-sm-table-cell">'.__("RST (R)").'</th>'; break;
		case 'Country': $ret.= '<th>'.__("Country").'</th>'; break;
		case 'IOTA': $ret.= '<th>'.__("IOTA").'</th>'; break;
		case 'SOTA': $ret.= '<th>'.__("SOTA").'</th>'; break;
		case 'WWFF': $ret.= '<th>'.__("WWFF").'</th>'; break;
		case 'POTA': $ret.= '<th>'.__("POTA").'</th>'; break;
		case 'DOK': $ret.= '<th>'.__("DOK").'</th>'; break;
		case 'State': $ret.= '<th>'.__("State").'</th>'; break;
		case 'Grid': $ret.= '<th>'.__("Gridsquare").'</th>'; break;
		case 'Distance': $ret.= '<th>'.__("Distance").'</th>'; break;
		case 'Band': $ret.= '<th>'.__("Band").'</th>'; break;
		case 'Frequency': $ret.= '<th>'.__("Frequency").'</th>'; break;
		case 'Operator': $ret.= '<th>'.__("Operator").'</th>'; break;
		}
		return $ret;
	}

	function part_QrbCalcLink($mygrid, $grid, $vucc) {
		$ret='';
		if (!empty($grid)) {
			$ret.= html_escape($grid) . ' <a href=\'javascript:spawnQrbCalculator(' . js_escape($mygrid) . ',' . js_escape($grid) . ')\'><i class="fas fa-globe"></i></a>';
		} else if (!empty($vucc)) {
			$ret.= html_escape($vucc) .' <a href=\'javascript:spawnQrbCalculator(' . js_escape($mygrid) . ',' . js_escape($vucc) . ')\'><i class="fas fa-globe"></i></a>';
		}
		return $ret;
	}

	function part_table_col($row, $name) {
		$ret='';
		switch($name) {
		case 'Mode':    $ret.= '<td>'; $ret.= html_escape($row->COL_SUBMODE==null?$row->COL_MODE:$row->COL_SUBMODE) . '</td>'; break;
		case 'RSTS':    $ret.= '<td class="d-none d-sm-table-cell">' . html_escape($row->COL_RST_SENT); if ($row->COL_STX) { $ret.= ' <span data-bs-toggle="tooltip" title="'.html_escape($row->COL_CONTEST_ID!=""?$row->COL_CONTEST_ID:"n/a").'" class="badge text-bg-light">'; $ret.=sprintf("%03d", $row->COL_STX); $ret.= '</span>';} if ($row->COL_STX_STRING) { $ret.= ' <span data-bs-toggle="tooltip" title="'.html_escape($row->COL_CONTEST_ID!=""?$row->COL_CONTEST_ID:"n/a").'" class="badge text-bg-light">' . html_escape($row->COL_STX_STRING) . '</span>';} $ret.= '</td>'; break;
		case 'RSTR':    $ret.= '<td class="d-none d-sm-table-cell">' . html_escape($row->COL_RST_RCVD); if ($row->COL_SRX) { $ret.= ' <span data-bs-toggle="tooltip" title="'.html_escape($row->COL_CONTEST_ID!=""?$row->COL_CONTEST_ID:"n/a").'" class="badge text-bg-light">'; $ret.=sprintf("%03d", $row->COL_SRX); $ret.= '</span>';} if ($row->COL_SRX_STRING) { $ret.= ' <span data-bs-toggle="tooltip" title="'.html_escape($row->COL_CONTEST_ID!=""?$row->COL_CONTEST_ID:"n/a").'" class="badge text-bg-light">' . html_escape($row->COL_SRX_STRING) . '</span>';} $ret.= '</td>'; break;
		case 'Country': $ret.= '<td>' . html_escape(ucwords(strtolower(($row->COL_COUNTRY ?? '')))); if ($row->end ?? '' != '') $ret.= ' <span class="badge text-bg-danger">'.__("Deleted DXCC").'</span>'  . '</td>'; break;
		case 'IOTA':    $ret.= '<td>' . html_escape($row->COL_IOTA) . '</td>'; break;
		case 'SOTA':    $ret.= '<td>' . html_escape($row->COL_SOTA_REF) . '</td>'; break;
		case 'WWFF':    $ret.= '<td>' . html_escape($row->COL_WWFF_REF) . '</td>'; break;
		case 'POTA':    $ret.= '<td>' . html_escape($row->COL_POTA_REF) . '</td>'; break;
		case 'DOK':    $dok = $row->COL_DARC_DOK ?? ''; $ret.= '<td>' . (preg_match('/^[A-Y]\d{2}$/', $dok) ? '<a href="https://www.darc.de/' . $dok . '" target="_blank">' . $dok . '</a>' : (preg_match('/^Z\d{2}$/', $dok) ? '<a href="https://' . $dok . '.vfdb.org" target="_blank">' . $dok . '</a>' : html_escape($dok))) . '</td>'; break;
		case 'Grid':    $ret.= '<td>' . $this->part_QrbCalcLink($row->COL_MY_GRIDSQUARE, $row->COL_VUCC_GRIDS, $row->COL_GRIDSQUARE) . '</td>'; break;
		case 'Distance':    $ret.= '<td>' . (($row->COL_DISTANCE ?? '' != '') ? $row->COL_DISTANCE . '&nbsp;km' : '') . '</td>'; break;
      case 'Band':    $ret.= '<td>'; if($row->COL_SAT_NAME != null) { $ret.= '<a href="https://db.satnogs.org/search/?q='.html_escape($row->COL_SAT_NAME).'" target="_blank">'.html_escape($row->sat_displayname != null ? $row->sat_displayname." (".$row->COL_SAT_NAME.")" : $row->COL_SAT_NAME).'</a></td>'; } else { $ret.= html_escape(strtolower($row->COL_BAND)); } $ret.= '</td>'; break;
      case 'Frequency':    $ret.= '<td>'; if($row->COL_SAT_NAME != null) { $ret.= '<a href="https://db.satnogs.org/search/?q='.html_escape($row->COL_SAT_NAME).'" target="_blank">'.html_escape($row->sat_displayname != null ? $row->sat_displayname." (".$row->COL_SAT_NAME.")" : $row->COL_SAT_NAME).'</a></td>'; } else { if($row->COL_FREQ != null) { $ret.= $this->frequency->qrg_conversion($row->COL_FREQ); } else { $ret.= html_escape(strtolower($row->COL_BAND)); } } $ret.= '</td>'; break;
		case 'State':   $ret.= '<td>' . html_escape($row->COL_STATE) . '</td>'; break;
		case 'Operator': $ret.= '<td>' . html_escape($row->COL_OPERATOR) . '</td>'; break;
		}
		return $ret;
	}
}
