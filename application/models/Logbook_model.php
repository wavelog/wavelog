<?php

use Wavelog\Dxcc\Dxcc;

require_once APPPATH . '../src/Dxcc/Dxcc.php';

class Logbook_model extends CI_Model {

	private $station_result = [];
	private $spot_status_cache = []; // In-memory cache for DX cluster spot statuses
	private $dxcc_object;
	public $last_export_errors = [];

	// QSL confirmation sources, mapping the public API type name to its received
	// flag and the date that confirmation arrived. Single source of truth for the
	// API v2 QSO filter and the confirmation statistics.
	//
	// HRDLog is deliberately absent: it is upload-only and has no received column.
	const CONFIRMATION_COLUMNS = [
		'lotw'    => ['rcvd' => 'COL_LOTW_QSL_RCVD',                 'date' => 'COL_LOTW_QSLRDATE'],
		'eqsl'    => ['rcvd' => 'COL_EQSL_QSL_RCVD',                 'date' => 'COL_EQSL_QSLRDATE'],
		'qsl'     => ['rcvd' => 'COL_QSL_RCVD',                      'date' => 'COL_QSLRDATE'],
		'qrz'     => ['rcvd' => 'COL_QRZCOM_QSO_DOWNLOAD_STATUS',    'date' => 'COL_QRZCOM_QSO_DOWNLOAD_DATE'],
		'clublog' => ['rcvd' => 'COL_CLUBLOG_QSO_DOWNLOAD_STATUS',   'date' => 'COL_CLUBLOG_QSO_DOWNLOAD_DATE'],
	];

	// Human-readable label for each confirmation source, surfaced verbatim in
	// the API v2 confirmation list ("type" field). Mirrors the labels the web
	// UI's Confirmations page uses, so an API client and the UI describe the
	// same row with the same word.
	const CONFIRMATION_TYPE_LABELS = [
		'lotw'    => 'LoTW',
		'eqsl'    => 'eQSL',
		'qsl'     => 'QSL Card',
		'qrz'     => 'QRZ.com',
		'clublog' => 'Clublog',
	];

	public function __construct() {
		$this->oop_populate_modes();
		$this->load->Model('Modes');
		$this->load->library('DxclusterCache');
	}

	private $oop_modes = [];
	private function oop_populate_modes() {
		$r = $this->db->get('adif_modes');
		foreach ($r->result_array() as $row) {
			$this->oop_modes[$row['submode'] ?? ''][] = ($row['mode'] ?? '');
		}
	}

	private function sanitize_utf8(array $data): array {
		return array_map(fn($v) => is_string($v) ? mb_convert_encoding($v, 'UTF-8', 'UTF-8') : $v, $data);
	}

	/**
	 * Load the worker library on demand
	 *
	 * @return bool True if the worker is configured and enabled
	 */
	private function worker_enabled() {
		$this->load->is_loaded('worker') ?: $this->load->library('worker');
		return $this->worker->is_enabled();
	}

	/**
	 * Worker-ready: notify about new qsos for a user
	 *
	 * @param int $user_id User (or clubstation) whose QSO topic is notified, 0 is a no-op
	 * @return void
	 */
	private function notify_qso_change($user_id) {
		if ($user_id && $this->worker_enabled()) {
			$this->worker->publish('qso.' . $user_id, ['type' => 'qso_changed']);
		}
	}

	/**
	 * Worker-ready: resolve the contest session a QSO belongs to
	 *
	 * Skips the lookup when the worker is disabled, nobody could be notified then.
	 *
	 * @param int $qso_id QSO primary key (COL_PRIMARY_KEY)
	 * @return int Contest session id, 0 if the QSO is not in a session or the worker is off
	 */
	private function contest_session_for_notify($qso_id) {
		if (!$this->worker_enabled()) {
			return 0;
		}
		$this->load->model('contesting_model');
		return (int) $this->contesting_model->get_linked_contest($qso_id);
	}

	/**
	 * Worker-ready: tell an open contest logger to sync after a change outside of it
	 *
	 * @param int $contest_session_id From contest_session_for_notify(), 0 is a no-op
	 * @return void
	 */
	private function notify_contest_change($contest_session_id) {
		if ($contest_session_id && $this->worker_enabled()) {
			$this->worker->publish('contest_session.' . $contest_session_id, ['type' => 'sync_required']);
		}
	}

	/**
	 * Normalize a DXCC (ADIF) entity id
	 *
	 * COL_DXCC must be a plain digit string. ADIF ingests can deliver values
	 * with a leading space (e.g. "<DXCC:4> 230" yields " 230"), which breaks
	 * string comparisons and entity lookups. Trims surrounding whitespace and
	 * only returns the value if it is purely numeric.
	 *
	 * @param string|int|null $dxcc Raw DXCC id from any source (ADIF record, POST, LoTW)
	 *
	 * @return string|null Trimmed id if it consists of digits only, NULL otherwise
	 */
	private function normalize_dxcc($dxcc) {
		$dxcc = trim((string)$dxcc);
		return ($dxcc !== '' && ctype_digit($dxcc)) ? $dxcc : NULL;
	}

	/**
	 * Add QSO to Logbook
	 *
	 * Creates a single QSO record from the given input array.
	 *
	 * @param array $qso_data QSO input data (form fields, contest data, etc.)
	 * @param bool $use_custom_date_format TRUE: use user's date format, FALSE: use 'Y-m-d' (contesting)
	 * @param bool $dupe_check TRUE: skip insert and return existing QSO when an exact duplicate
	 *                         (station, callsign, band, mode, time-on) is already logged. Used to make
	 *                         retries/backlog replays idempotent. FALSE (default): always insert.
	 * @return array|false|string Success: array with qso_id, adif, export_errors; false/string on failure
	 */
	function create_qso($qso_data, $use_custom_date_format = true, $dupe_check = false) {
		// Get user-preferred date format
		if ($use_custom_date_format) {
			if ($this->session->userdata('user_date_format')) {
				$date_format = $this->session->userdata('user_date_format');
			} else {
				$date_format = $this->config->item('qso_date_format');
			}
		} else {
			$date_format = 'Y-m-d'; // Default format for contesting
		}

		$get_manual_mode = $qso_data['manual'];
		if ($get_manual_mode == '1') {
			$time_format = 'H:i';
		} else {
			$time_format = 'H:i:s';
		}

		// Get input values
		$start_date = $qso_data['start_date']; // e.g., "14/07/2025"
		$start_time = $qso_data['start_time']; // e.g., "08:11:36"
		$end_time   = $qso_data['end_time'];   // e.g., "00:05:00" (optional)

		$callsign = trim(str_replace('Ø', '0', $qso_data['callsign']));

		if (!$this->is_valid_callsign($callsign)) {
			return __("Invalid callsign");
		}
		// Parse datetime using createFromFormat
		$datetime_obj = DateTime::createFromFormat("$date_format $time_format", "$start_date $start_time");

		if ($datetime_obj === false) {
			// Handle parse error gracefully (optional: log error)
			$datetime = NULL;
			$datetime_off = NULL;
		} else {
			$datetime = $datetime_obj->format('Y-m-d H:i:s'); // Standard format for DB

			// Handle end time
			if (!empty($end_time)) {
				$end_datetime_obj = DateTime::createFromFormat("$date_format H:i:s", "$start_date $end_time");
				if ($end_datetime_obj === false) {
					$end_datetime_obj = DateTime::createFromFormat("$date_format H:i", "$start_date $end_time");	// Try converting as H:i if H:i:s failed b4
				}

				if ($end_datetime_obj === false) {
					$datetime_off = $datetime; // No Luck? Than end = start
				} else {
					// If time-off is before time-on and hour is 00 → add 1 day
					if ($end_datetime_obj < $datetime_obj && str_starts_with($end_time, "00")) {
						$end_datetime_obj->modify('+1 day');
					}
					$datetime_off = $end_datetime_obj->format('Y-m-d H:i:s');
				}
			} else {
				$datetime_off = $datetime;
			}
		}

		$prop_mode = $qso_data['prop_mode'] ?? NULL;
		$email = $qso_data['email'] ?? NULL;
		$region = $qso_data['region'] ?? NULL;

		// In case of a satellite name we force the $prop_mode to SAT
		$prop_mode = ($qso_data['sat_name'] ?? NULL) != NULL ? "SAT" : $prop_mode;

		if ($prop_mode !== NULL && $prop_mode !== '' && !valid_prop_mode($prop_mode, array_keys($this->config->item('adif_propmodes')))) {
			return __("Invalid prop_mode") . ': ' . $prop_mode;
		}

		if (!empty($qso_data['sat_mode']) && !valid_sat_mode($qso_data['sat_mode'])) {
			return __("Invalid sat_mode") . ': ' . $qso_data['sat_mode'];
		}

		// Contest exchange, need to separate between serial and other type of exchange
		$srx_string = $stx_string = $srx = $stx = NULL;
		if ($qso_data['exchangetype'] ?? NULL) {
			switch ($qso_data['exchangetype']) {
				case 'Exchange':
					$srx_string = $qso_data['exch_rcvd'] ?? NULL;
					$stx_string = $qso_data['exch_sent'] ?? NULL;
					break;
				case 'Serial':
				case 'Serialgridsquare':
					$srx = $qso_data['exch_serial_r'] ?? NULL;
					$stx = $qso_data['exch_serial_s'] ?? NULL;
					break;
				case 'Serialexchange':
				case 'SerialGridExchange':
					$srx_string = $qso_data['exch_rcvd'] ?? NULL;
					$stx_string = $qso_data['exch_sent'] ?? NULL;
					$srx = $qso_data['exch_serial_r'] ?? NULL;
					$stx = $qso_data['exch_serial_s'] ?? NULL;
					break;
			}
		}
		foreach (['srx_string', 'stx_string', 'srx', 'stx'] as $var) {
			$$var = $$var ? trim($$var) : NULL;
		}

		$contestid = $qso_data['contestname'] ?? NULL;
		$tx_power = filter_var(($qso_data['transmit_power'] ?? NULL), FILTER_VALIDATE_FLOAT);
		$tx_power = ($tx_power === false) ? NULL : round($tx_power, 3);


		if (($qso_data['radio'] ?? '') == 'ws') {	// WebSocket
			$radio_name = $qso_data['radio_ws_name'];
		} elseif (($qso_data['radio'] ?? 0) != 0) {
			$this->load->model('cat');
			$radio_name = $this->cat->radio_status($qso_data['radio'])->row()->radio ?? '';
		} else {
			$radio_name = '';
		}

		// Sanitize user-supplied DXCC id (leading spaces / non-numeric input); NULL triggers the lookup below
		$qso_data['dxcc_id'] = $this->normalize_dxcc($qso_data['dxcc_id'] ?? NULL);

		// Cache DXCC lookup to avoid calling check_dxcc_table() 4 times if atleast one of these fields is empty
		$dxcc = NULL;
		$needs_dxcc_lookup 	= 	empty($qso_data['country']) ||
								empty($qso_data['cqz']) ||
								empty($qso_data['dxcc_id']) ||
								empty($qso_data['continent']);

		if ($needs_dxcc_lookup) {
			$dxccobj = new Dxcc();
			$dxcc = $dxccobj->dxcc_lookup(strtoupper(trim($callsign)), $datetime);
		}

		$country = $qso_data['country'] ?? ucwords(strtolower($dxcc['entity'] ?? ''), "- (/");
		$cqz = $qso_data['cqz'] ?? ($dxcc['cqz'] ?? NULL);
		$dxcc_id = $qso_data['dxcc_id'] ?? ($dxcc['adif'] ?? NULL);
		$continent = $qso_data['continent'] ?? ($dxcc['cont'] ?? NULL);

		$main_mode = $this->get_main_mode_if_submode($qso_data['mode']);
		$mode = $main_mode ?? $qso_data['mode'];
		$submode = $main_mode ? $qso_data['mode'] : NULL;

		// Represent cnty with "state,cnty" only for USA
		// Others do no need it

		if (!empty($qso_data['county']) && !empty($qso_data['input_state'])) {
			switch ($dxcc_id) {
				case 6:
				case 110:
				case 291:
					$clean_county_input = trim($qso_data['input_state']) . "," . trim($qso_data['county']);
					break;
				default:
					$clean_county_input = trim($qso_data['county']);
			}
		} else {
			$clean_county_input = NULL;
		}

		$ant_az = is_numeric($qso_data['ant_az'] ?? NULL) ? trim($qso_data['ant_az']) : NULL;
		$ant_el = is_numeric($qso_data['ant_el'] ?? NULL) ? trim($qso_data['ant_el']) : NULL;

		$ant_path_input = $qso_data['ant_path'] ?? '';
		$ant_path = in_array($ant_path_input, ['G', 'O', 'S', 'L']) ? trim($ant_path_input) : NULL;

		$darc_dok = trim($qso_data['darc_dok'] ?? '');
		$qso_locator = strtoupper(trim($qso_data['locator'] ?? ''));
		if ($qso_locator !== '' && !valid_grid_list($qso_locator) && !valid_grid($qso_locator)) {
			return __("Invalid locator") . ': ' . $qso_locator;
		}
		$qso_qth = trim($qso_data['qth'] ?? '');
		$qso_name = trim($qso_data['name'] ?? '');
		$qso_age = NULL;
		$qso_state = trim($qso_data['input_state'] ?? '') ?? NULL;
		$qso_rx_power = NULL;

		if ($qso_data['copyexchangeto'] ?? NULL) {
			switch ($qso_data['copyexchangeto']) {
				case 'dok':
					$darc_dok = strtoupper($srx_string);
					break;
				case 'locator':
					// Matching 4-10 character-locator
					if (valid_grid($srx_string, 4)) {
						$qso_locator = strtoupper($srx_string);
					}
					break;
				case 'qth':
					$qso_qth = ucfirst($srx_string);
					break;
				case 'name':
					$qso_name = ucfirst($srx_string);
					break;
				case 'age':
					if (is_numeric($srx_string)) {   // ADIF spec say this has to be a number https://adif.org/314/ADIF_314.htm#QSO_Field_AGE
						$qso_age = intval($srx_string);
					}
					break;
				case 'state':
					if (preg_match('/^[A-Za-z]*$/', $srx_string) && $srx_string != "DX") {
						$qso_state = strtoupper($srx_string);
					}
					break;
				case 'power':
					if (is_numeric($srx_string)) {  		// ADIF spec say this has to be a number https://adif.org/314/ADIF_314.htm#QSO_Field_RX_PWR
						$qso_rx_power = intval($srx_string);
					}
					break;
					// Example for more sophisticated exchanges and their split into the db:
					//case 'name/power':
					//  if (strlen($srx_string) == 0) break;
					//  $exch_pt = explode("/",$srx_string);
					//  $qso_name = $exch_pt[0];
					//  if (count($exch_pt)>1) $qso_rx_power = intval($exch_pt[1]);
					//  break;
				default:
			}
		}

		$qsl_sent = $qso_data['qsl_sent'] ?? 'N';
		// 'V' is a deprecated import-only QSL Rcvd value (ADIF 3.1.6) — never store it
		$qsl_rcvd = strtoupper($t = $qso_data['qsl_rcvd'] ?? 'N') === 'V' ? 'Y' : $t;
		$qslsdate = $qsl_sent == 'N' ? NULL : date('Y-m-d H:i:s');
		$qslrdate = $qsl_rcvd == 'N' ? NULL : date('Y-m-d H:i:s');

		// Make sure a band exists
		if (!isset($qso_data['band'])) {
			$band = $this->frequency->GetBand($qso_data['freq_display']);
		} else {
			$band = $qso_data['band'];
		}

		// Create array with QSO Data
		$data = array(
			'COL_TIME_ON' => $datetime,
			'COL_TIME_OFF' => $datetime_off,
			'COL_CALL' => strtoupper(trim($callsign)),
			'COL_BAND' => $band,
			'COL_BAND_RX' => $qso_data['band_rx'] ?? NULL,
			'COL_FREQ' => $this->parse_frequency($qso_data['freq_display']),
			'COL_MODE' => $mode,
			'COL_SUBMODE' => $submode,
			'COL_RST_RCVD' => $qso_data['rst_rcvd'] ?? NULL,
			'COL_RST_SENT' => $qso_data['rst_sent'] ?? NULL,
			'COL_NAME' => $qso_name,
			'COL_COMMENT' => $qso_data['comment'] ?? NULL,
			'COL_SAT_NAME' => strtoupper($qso_data['sat_name'] ?? '') ?? NULL,
			'COL_SAT_MODE' => strtoupper($qso_data['sat_mode'] ?? '') ?? NULL,
			'COL_COUNTRY' => $country,
			'COL_CONT' => $continent,
			'COL_QSLSDATE' => $qslsdate,
			'COL_QSLRDATE' => $qslrdate,
			'COL_QSL_SENT' => $qsl_sent,
			'COL_QSL_RCVD' => $qsl_rcvd,
			'COL_QSL_SENT_VIA' => $qso_data['qsl_sent_method'] ?? NULL,
			'COL_QSL_RCVD_VIA' => $qso_data['qsl_rcvd_method'] ?? NULL,
			'COL_QSL_VIA' => $qso_data['qsl_via'] ?? NULL,
			'COL_QSLMSG' => $qso_data['qslmsg'] ?? NULL,
			'COL_OPERATOR' => strtoupper(trim($qso_data['operator_callsign'] ?? $this->session->userdata('operator_callsign'))),
			'COL_QTH' => $qso_qth,
			'COL_PROP_MODE' => $prop_mode,
			'COL_IOTA' => trim($qso_data['iota_ref'] ?? '') ?? NULL,
			'COL_FREQ_RX' => $this->parse_frequency($qso_data['freq_display_rx'] ?? NULL),
			'COL_ANT_AZ' => $ant_az,
			'COL_ANT_EL' => $ant_el,
			'COL_ANT_PATH' => $ant_path,
			'COL_A_INDEX' => NULL,
			'COL_AGE' => $qso_age,
			'COL_TEN_TEN' => NULL,
			'COL_TX_PWR' => $tx_power,
			'COL_STX' => $stx,
			'COL_SRX' => $srx,
			'COL_STX_STRING' => strtoupper(trim($stx_string ?? '')) ?? NULL,
			'COL_SRX_STRING' => strtoupper(trim($srx_string ?? '')) ?? NULL,
			'COL_CONTEST_ID' => $contestid,
			'COL_NR_BURSTS' => NULL,
			'COL_NR_PINGS' => NULL,
			'COL_MAX_BURSTS' => NULL,
			'COL_K_INDEX' => NULL,
			'COL_SFI' => NULL,
			'COL_RX_PWR' => $qso_rx_power,
			'COL_LAT' => NULL,
			'COL_LON' => NULL,
			'COL_DXCC' => $dxcc_id,
			'COL_CQZ' => $cqz,
			'COL_ITUZ' => $qso_data['ituz'] ?? NULL,
			'COL_STATE' => $qso_state,
			'COL_CNTY' => $clean_county_input,
			'COL_SOTA_REF' => strtoupper(trim($qso_data['sota_ref'] ?? '')) ?? NULL,
			'COL_WWFF_REF' => strtoupper(trim($qso_data['wwff_ref'] ?? '')) ?? NULL,
			'COL_POTA_REF' => strtoupper(trim($qso_data['pota_ref'] ?? '')) ?? NULL,
			'COL_SIG' => strtoupper(trim($qso_data['sig'] ?? '')) ?? NULL,
			'COL_SIG_INFO' => strtoupper(trim($qso_data['sig_info'] ?? '')) ?? NULL,
			'COL_DARC_DOK' => strtoupper(trim($darc_dok ?? '')) ?? NULL,
			'COL_NOTES' => trim($qso_data['notes'] ?? '') ?: NULL,
			'COL_EMAIL' => $email ?? NULL,
			'COL_REGION' => $region ?? NULL,
		);

		$this->load->model('stations');
		$station_id = $qso_data['station_profile'] ?? $this->stations->find_active();

		// Hard Exit if station_profile not accessible
		if (!$this->stations->check_station_is_accessible($station_id)) {
			return __("Station not accessible");
		}

		// If station profile has been provided fill in the fields
		if ($station_id) {
			$station = $this->check_station($station_id);
			$data['station_id'] = $station_id;

			// [eQSL default msg] add info to QSO for Contest or SFLE //
			if (empty($data['COL_QSLMSG']) && (($qso_data['isSFLE'] ?? false) == true || !empty($data['COL_CONTEST_ID']))) {
				$this->load->model('user_options_model');
				$options_object = $this->user_options_model->get_options('eqsl_default_qslmsg', array('option_name' => 'key_station_id', 'option_key' => $station_id))->result();
				$data['COL_QSLMSG'] = (isset($options_object[0]->option_value)) ? $options_object[0]->option_value : '';
			}

			if (strpos(trim($station['station_gridsquare']), ',') !== false) {
				$data['COL_MY_VUCC_GRIDS'] = strtoupper(trim($station['station_gridsquare']));
			} else {
				$data['COL_MY_GRIDSQUARE'] = strtoupper(trim($station['station_gridsquare']));
			}

			$distance = NULL;
			if (is_numeric($qso_data['distance'] ?? NULL)) {
				$distance = $qso_data['distance'];
			} elseif (!empty($qso_locator)) {
				$this->load->is_loaded('Qra') ?: $this->load->library('Qra');
				$distance = $this->qra->distance(strtoupper(trim($station['station_gridsquare'])), $qso_locator, 'K');
			}
			$data['COL_DISTANCE'] = $distance;

			if ($this->exists_hrdlog_credentials($station_id)) {
				$data['COL_HRDLOG_QSO_UPLOAD_STATUS'] = 'N';
			}

			if ($this->exists_qrz_api_key($station_id)) {
				$data['COL_QRZCOM_QSO_UPLOAD_STATUS'] = 'N';
			}

			$data['COL_MY_IOTA'] = strtoupper(trim($station['station_iota'])) ?? NULL;
			$data['COL_MY_SOTA_REF'] = strtoupper(trim($station['station_sota'])) ?? NULL;
			$data['COL_MY_WWFF_REF'] = strtoupper(trim($station['station_wwff'])) ?? NULL;
			$data['COL_MY_POTA_REF'] = strtoupper(trim($station['station_pota'])) ?? NULL;

			$data['COL_STATION_CALLSIGN'] = strtoupper(trim($station['station_callsign']));
			$data['COL_MY_CITY'] = strtoupper(trim($station['station_city']));
			$data['COL_MY_DXCC'] = strtoupper(trim($station['station_dxcc']));
			$data['COL_MY_COUNTRY'] = strtoupper(trim($station['station_country'] ?? NULL));
			$data['COL_MY_CNTY'] = strtoupper(trim($station['station_cnty']));
			$data['COL_MY_CQ_ZONE'] = strtoupper(trim($station['station_cq']));
			$data['COL_MY_ITU_ZONE'] = strtoupper(trim($station['station_itu']));
			$data['COL_MY_RIG'] = trim($radio_name) ?? NULL;

			// if there are any static map images for this station, remove them so they can be regenerated
			$this->load->is_loaded('staticmap_model') ?: $this->load->model('staticmap_model');
			$this->staticmap_model->remove_static_map_image($station_id);
		}

		// Decide whether its single gridsquare or a multi which makes it vucc_grids
		if (str_contains($qso_locator, ',')) {
			$data['COL_VUCC_GRIDS'] = strtoupper(preg_replace('/\s+/', '', $qso_locator));
		} else {
			$data['COL_GRIDSQUARE'] = $qso_locator;
		}

		// if eQSL username set, default SENT & RCVD to 'N' else leave as NULL
		if ($this->session->userdata('user_eqsl_name')) {
			$data['COL_EQSL_QSL_SENT'] = 'N';
			$data['COL_EQSL_QSL_RCVD'] = 'N';
		}

		// if LoTW username set, default SENT & RCVD to 'N' else leave as NULL
		if ($this->session->userdata('user_lotw_name')) {
			if (in_array($prop_mode, $this->config->item('lotw_unsupported_prop_modes'))) {
				$data['COL_LOTW_QSL_SENT'] = 'I';
				$data['COL_LOTW_QSL_RCVD'] = 'I';
			} else {
				$data['COL_LOTW_QSL_SENT'] = 'N';
				$data['COL_LOTW_QSL_RCVD'] = 'N';
			}
		}

		// Idempotency for retries/backlog replays: if the exact same QSO (station, callsign,
		// band, mode, time-on) is already in the log, return it instead of inserting again.
		if ($dupe_check && !empty($station_id) && !empty($datetime)) {
			$dupe_sql = "SELECT COL_PRIMARY_KEY FROM " . $this->config->item('table_name') . "
				WHERE station_id = ? AND COL_CALL = ? AND COL_TIME_ON = ?
				AND COL_BAND = ? AND COL_MODE = ? AND COL_SUBMODE <=> ?";
			$dupe_query = $this->db->query($dupe_sql, [
				$station_id,
				$data['COL_CALL'],
				$data['COL_TIME_ON'],
				$data['COL_BAND'],
				$data['COL_MODE'],
				$data['COL_SUBMODE'],
			]);
			if ($dupe_query->num_rows() > 0) {
				$dupe_id = $dupe_query->row()->COL_PRIMARY_KEY;
				$dupe_qso = $this->get_qso($dupe_id, true)->result();
				if (empty($dupe_qso)) {
					return false;
				}
				$this->load->is_loaded('AdifHelper') ?: $this->load->library('AdifHelper');
				return [
					'qso_id' => $dupe_id,
					'adif' => $this->adifhelper->getAdifLine($dupe_qso[0]),
					'export_errors' => [],
					'duplicate' => true,
				];
			}
		}

		$qso_id = $this->add_qso($data, $skipexport = false);
		if (($this->config->item('mqtt_server') ?? '') != '') {
			$this->load->model('stations');
			$this->load->library('Mh');
			$h_user = $this->stations->get_user_from_station($station_id);
			$event_data = $data;
			$event_data['user_name'] = $h_user->user_name;
			$event_data['user_id'] = $h_user->user_id;
			$this->mh->wl_event('qso/logged/'.($h_user->user_id ?? ''), json_encode($event_data));
			unset($event_data);
			unset($h_user);
		}
		unset($data);

		// Return qso_id and adif data
		if (!$qso_id) {
			return false;
		}

		$qso = $this->get_qso($qso_id, true)->result();
		if (empty($qso)) {
			return false;
		}

		$this->load->is_loaded('AdifHelper') ?: $this->load->library('AdifHelper');
		$this->notify_qso_change($station['user_id'] ?? $this->session->userdata('user_id'));
		return [
			'qso_id' => $qso_id,
			'adif' => $this->adifhelper->getAdifLine($qso[0]),
			'export_errors' => $this->last_export_errors,
		];
	}

	public $lotw_table_empty = false;	// set by check_last_lotw() when the lotw_users table is empty

	/*
	 * Returns the number of days since last LoTW upload
	 * input: callsign
	 * output: number of days or null if callsign is not a LoTW user
	 */
	public function check_last_lotw($call) {	// Fetch difference in days when $call has last updated LotW

		$sql = "select datediff(now(),lastupload) as DAYS from lotw_users where callsign = ?";	// Use binding to prevent SQL-injection
		$query = $this->db->query($sql, $call);
		$row = $query->row();
		if (isset($row)) {
			return ($row->DAYS);
		}
		// No row for this call: distinguish "table empty" from "not a LoTW user"
		$sql = "SELECT EXISTS (SELECT 1 FROM lotw_users) AS tbl_count;";
		$this->lotw_table_empty = ($this->db->query($sql)->row()->tbl_count == 0);
	}

	public function check_station($id) {

		$this->db->select('station_profile.*, dxcc_entities.name as station_country');
		$this->db->join('dxcc_entities', 'station_profile.station_dxcc = dxcc_entities.adif', 'left outer');
		$this->db->where('station_id', $id);
		$query = $this->db->get('station_profile');

		if ($query->num_rows() > 0) {
			$row = $query->row_array();
			return ($row);
		}
	}

	/*
	 * Used to fetch QSOs from the logbook in the awards
	 */
	public function qso_details($searchphrase, $band, $mode, $type, $qsl, $sat = null, $orbit = null, $searchmode = null, $propagation = null, $datefrom = null, $dateto = null) {
		$this->load->model('logbooks_model');
		$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));
		$binding = [];

		$sql = 'SELECT `'.$this->config->item('table_name').'`.*, `station_profile`.*, `dxcc_entities`.*, `lotw_users`.*, `satellite`.`displayname` AS `sat_displayname`, `satellite`.`name` AS `sat_name`';
		$sql .= ' FROM `'.$this->config->item('table_name').'`';
		$sql .= ' JOIN `station_profile` ON `station_profile`.`station_id` = `'.$this->config->item('table_name').'`.`station_id`';
		$sql .= ' LEFT OUTER JOIN `dxcc_entities` ON `dxcc_entities`.`adif` = `'.$this->config->item('table_name').'`.`COL_DXCC`';
		$sql .= ' LEFT OUTER JOIN `lotw_users` ON `lotw_users`.`callsign` = `'.$this->config->item('table_name').'`.`COL_CALL`';
		if (isset($sat) || strtoupper($band) == 'ALL' || $band == 'SAT' && ($type == 'VUCC' || $type == 'DXCC' || $type == 'DXCC2')) {
			$sql .= ' LEFT OUTER JOIN `satellite` ON `COL_PROP_MODE` = "SAT" AND `COL_SAT_NAME` = COALESCE(NULLIF(satellite.name, ""), NULLIF(satellite.displayname, ""))';
		}
		switch ($type) {
			case 'CALL':
				$sql .= ' WHERE `COL_CALL` = ?';
				$binding[] = $searchphrase;
				break;
			case 'WAE':
				$sql .= ' WHERE (`COL_DXCC` = ? OR `COL_REGION` = ? )';
				$binding[] = $searchphrase;
				$binding[] = $searchphrase;
				break;
			case 'DXMarathon':
				// DX Marathon country: 'D<dxcc>' for a DXCC entity, or the
				// WAE region code for the special DX Marathon countries.
				// The matching (REGION tag, callsigns, prefix, IOTA) is
				// shared with the Dxmarathon award model.
				$this->load->model('dxmarathon');
				$sql .= ' WHERE (' . $this->dxmarathon->entity_key_sql() . ') = ?';
				$binding[] = $searchphrase;
				// Only marathon-eligible contacts (160m - 6m, w/o SAT) score
				$sql .= $this->dxmarathon->marathon_bands_sql($binding, '');
				$sql .= ' AND (`COL_PROP_MODE` != "SAT" OR `COL_PROP_MODE` IS NULL)';
				break;
			case 'DXCC':
				$sql .= ' WHERE `COL_COUNTRY` = ?';
				$binding[] = $searchphrase;
				break;
			case 'DXCC2':
				$sql .= ' WHERE `COL_DXCC` = ?';
				$binding[] = $searchphrase;
				if (($propagation ?? '') == 'None') {
					$sql .= ' AND (`COL_PROP_MODE` = "" OR `COL_PROP_MODE` IS NULL)';
				} elseif ($propagation == 'NoSAT') {
					$sql .= ' AND (`COL_PROP_MODE` != "SAT" OR `COL_PROP_MODE` IS NULL)';
				} elseif ($propagation != '' && $propagation != null) {
					$sql .= ' AND `COL_PROP_MODE` = ?';
					$binding[] = $propagation;
				} elseif (strtoupper($band) == 'ALL') {
					$sql .= ' AND (`COL_PROP_MODE` != "SAT" OR `COL_PROP_MODE` IS NULL)';
				}
				break;
			case 'IOTA':
				$sql .= ' WHERE `COL_IOTA` = ?';
				$binding[] = $searchphrase;
				break;
			case 'VUCC':
				if ($searchmode == 'activated') {
					$sql .= ' WHERE `station_gridsquare` LIKE ? ESCAPE "!"';
					$binding[] = '%'.$searchphrase.'%';
				} else {
					// to avoid unnecessary QSO are returned, when a 2-digit GL is provided
					// see https://github.com/wavelog/wavelog/pull/992
					$sql .= ' WHERE (`COL_GRIDSQUARE` LIKE ? ESCAPE "!"';
					$binding[] = $searchphrase.'%';
					$sql .= ' OR `COL_VUCC_GRIDS` LIKE ? ESCAPE "!"';
					$binding[] = $searchphrase.'%';
					// in case of the CALL has more than one GL
					// see https://github.com/wavelog/wavelog/issues/1055
					$sql .= ' OR `COL_GRIDSQUARE` LIKE ? ESCAPE "!"';
					$binding[] = '%,'.$searchphrase.'%';
					$sql .= ' OR `COL_VUCC_GRIDS` LIKE ? ESCAPE "!")';
					$binding[] = '%,'.$searchphrase.'%';
					if (($propagation ?? '') == 'None') {
						$sql .= ' AND (`COL_PROP_MODE` = "" OR `COL_PROP_MODE` IS NULL)';
					} elseif ($propagation == 'NoSAT') {
						$sql .= ' AND (`COL_PROP_MODE` != "SAT" OR `COL_PROP_MODE` IS NULL)';
					} elseif ($propagation != '' && $propagation != null) {
						$sql .= ' AND `COL_PROP_MODE` = ?';
						$binding[] = $propagation;
					}
				}
				break;
			case 'SAT':
				$sql .= ' WHERE `COL_CALL` = ?';
				$binding[] = $searchphrase;
				$sql .= ' AND `COL_PROP_MODE` = "SAT"';
				$sql .= ' AND `COL_SAT_NAME` = ?';
				$binding[] = $sat;
				break;
			case 'CQZone':
				$sql .= ' WHERE `COL_CQZ` = ?';
				$binding[] = $searchphrase;
				if (strtoupper($band) == 'ALL') {
					$sql .= ' AND (`COL_PROP_MODE` != "SAT" OR `COL_PROP_MODE` IS NULL)';
				}
				break;
			case 'ITUZone':
				$sql .= ' WHERE `COL_ITUZ` = ?';
				$binding[] = $searchphrase;
				if (strtoupper($band) == 'ALL') {
					$sql .= ' AND (`COL_PROP_MODE` != "SAT" OR `COL_PROP_MODE` IS NULL)';
				}
				break;
			case 'WAS':
				$sql .= ' WHERE `COL_STATE` = ?';
				$binding[] = $searchphrase;
				$sql .= ' AND `COL_DXCC` IN (?,?,?)';
				$binding = array_merge($binding, array(291, 6, 110));
				break;
			case 'WAP':
				$sql .= ' WHERE `COL_STATE` = ?';
				$binding[] = $searchphrase;
				$sql .= ' AND `COL_DXCC` = 263';
				break;
			case 'RAC':
				$sql .= ' WHERE `COL_STATE` = ?';
				$binding[] = $searchphrase;
				$sql .= ' AND `COL_DXCC` = 1';
				break;
			case 'helvetia':
				$sql .= ' WHERE `COL_STATE` = ?';
				$binding[] = $searchphrase;
				$sql .= ' AND `COL_DXCC` = 287';
				break;
			case 'POLSKA':
				$sql .= ' WHERE `COL_STATE` = ?';
				$binding[] = $searchphrase;
				$sql .= ' AND `COL_DXCC` = 269';
				$sql .= ' AND `COL_TIME_ON` >= "1999-01-01 00:00:00"';

				// Exclude satellite contacts for Polska Award
				$sql .= ' AND (COL_PROP_MODE != "SAT" OR COL_PROP_MODE IS NULL)';

				// Only count allowed bands for Polska Award
				$bands = array('160m','80m','40m','30m','20m','17m','15m','12m','10m','6m','2m');
				$sql .= ' AND `COL_BAND` IN ('.implode(',', array_fill(0, count($bands), '?')).')';
				$binding = array_merge($binding, $bands);

				// Handle mode categories for Polska Award
				if (strtoupper($mode) == 'PHONE') {
					$modes = array('SSB','USB','LSB','AM','FM','SSTV');
					$sql .= ' AND (UPPER(`COL_MODE`) IN ('.implode(',', array_fill(0, count($modes), '?')).') OR UPPER(`COL_SUBMODE`) IN ('.implode(',', array_fill(0, count($modes), '?')).'))';
					$binding = array_merge($binding, $modes);
					$binding = array_merge($binding, $modes);
					$mode = ''; // Clear mode so it's not processed again later
				} elseif (strtoupper($mode) == 'DIGI') {
					$digimodes = array('RTTY','PSK','PSK31','PSK63','PSK125','PSKR','FSK','FSK441','FT4','FT8','JS8','JT4','JT6M','JT9','JT65','MFSK','OLIVIA','OPERA','PAX','PAX2','PKT','Q15','QRA64','ROS','T10','THOR','THRB','TOR','VARA','WSPR');
					$sql .= ' AND (UPPER(`COL_MODE`) IN ('.implode(',', array_fill(0, count($digimodes), '?')).') OR UPPER(`COL_SUBMODE`) IN ('.implode(',', array_fill(0, count($digimodes), '?')).'))';
					$binding = array_merge($binding, $digimodes);
					$binding = array_merge($binding, $digimodes);
					$mode = ''; // Clear mode so it's not processed again later
				} elseif (strtoupper($mode) == 'CW') {
					$sql .= ' AND UPPER(`COL_MODE`) = "CW"';
					$mode = ''; // Clear mode so it's not processed again later
				} elseif (strtoupper($mode) == 'MIXED') {
					$mode = 'All'; // MIXED means all modes
				}
				break;
			case 'JCC':
				// Designated cities have their wards listed in ku_list.json as
				// "city number + ward" (e.g. 131013 = ward of city 1310), so the
				// city numbers are the first four digits of the ward numbers.
				$ku_list = json_decode(file_get_contents(FCPATH . 'assets/json/japan_award/ku_list.json'), true) ?? [];
				$designated_cities = array_unique(array_map(function ($ward) {
					return substr((string) $ward, 0, 4);
				}, array_keys($ku_list)));
				if (in_array($searchphrase, $designated_cities, true)) {
					$sql .= ' WHERE (`COL_CNTY` = ? OR (`COL_CNTY` LIKE ? ESCAPE "!" AND CHAR_LENGTH(`COL_CNTY`) = 6))';
					$binding[] = $searchphrase;
					$binding[] = $searchphrase.'%';
				} else {
					$sql .= ' WHERE `COL_CNTY` = ?';
					$binding[] = $searchphrase;
				}
				$sql .= ' AND `COL_DXCC` = 339';
				break;
			case 'JCG':
				// Ogasawara-Shicho also includes DXCC 177/192 regardless of CNTY.
				if ($searchphrase == '10007') {
					$sql .= ' WHERE ((`COL_CNTY` = ? AND `COL_DXCC` = 339) OR `COL_DXCC` IN (177, 192))';
				} else {
					$sql .= ' WHERE `COL_CNTY` = ? AND `COL_DXCC` = 339';
				}
				$binding[] = $searchphrase;
				break;
			case 'SOTA':
				$sql .= ' WHERE `COL_SOTA_REF` = ?';
				$binding[] = $searchphrase;
				break;
			case 'WWFF':
				$sql .= ' WHERE `COL_WWFF_REF` = ?';
				$binding[] = $searchphrase;
				break;
			case 'POTA':
				// COL_POTA_REF can hold several comma-separated references
				// (e.g. "K-1234,K-5678"), so match with FIND_IN_SET. For
				// single-reference rows this behaves like an equality check.
				$sql .= ' WHERE FIND_IN_SET(?, `COL_POTA_REF`) > 0';
				$binding[] = $searchphrase;
				break;
			case 'DOK':
				$sql .= ' WHERE `COL_DARC_DOK` = ?';
				$binding[] = $searchphrase;
				break;
			case 'WAB':
				$sql .= ' WHERE `COL_SIG` = "WAB" AND `COL_SIG_INFO` = ?';
				$binding[] = $searchphrase;
				break;
			case 'WAC':
				$sql .= ' WHERE `COL_CONT` = ?';
				$binding[] = $searchphrase;
				break;
			case 'WAJA':
				$state = str_pad($searchphrase, 2, '0', STR_PAD_LEFT);
				$sql .= ' WHERE `COL_STATE` = ? AND `COL_DXCC` = 339';
				$binding[] = $state;
				break;
			case 'WAIP':
				$sql .= ' WHERE `COL_STATE` = ?';
				$binding[] = $searchphrase;
				$sql .= ' AND `COL_DXCC` IN (225, 248)';
				$sql .= ' AND `COL_TIME_ON` >= "1948-06-02 00:00:00"';

				// Exclude satellite contacts for Italian Award
				$sql .= ' AND (COL_PROP_MODE != "SAT" OR COL_PROP_MODE IS NULL)';

				// Only count allowed bands for Italian Award
				$bands = array('160m','80m','40m','30m','20m','17m','15m','12m','10m','6m','2m');
				$sql .= ' AND `COL_BAND` IN ('.implode(',', array_fill(0, count($bands), '?')).')';
				$binding = array_merge($binding, $bands);

				// Handle mode categories for Italian Award
				if (strtoupper($mode) == 'PHONE') {
					$modes = array('SSB','USB','LSB','AM','FM','SSTV');
					$sql .= ' AND (UPPER(`COL_MODE`) IN ('.implode(',', array_fill(0, count($modes), '?')).') OR UPPER(`COL_SUBMODE`) IN ('.implode(',', array_fill(0, count($modes), '?')).'))';
					$binding = array_merge($binding, $modes);
					$binding = array_merge($binding, $modes);
					$mode = ''; // Clear mode so it's not processed again later
				} elseif (strtoupper($mode) == 'DIGI') {
					$digimodes = array('RTTY','PSK','PSK31','PSK63','PSK125','PSKR','FSK','FSK441','FT4','FT8','JS8','JT4','JT6M','JT9','JT65','MFSK','OLIVIA','OPERA','PAX','PAX2','PKT','Q15','QRA64','ROS','T10','THOR','THRB','TOR','VARA','WSPR');
					$sql .= ' AND (UPPER(`COL_MODE`) IN ('.implode(',', array_fill(0, count($digimodes), '?')).') OR UPPER(`COL_SUBMODE`) IN ('.implode(',', array_fill(0, count($digimodes), '?')).'))';
					$binding = array_merge($binding, $digimodes);
					$binding = array_merge($binding, $digimodes);
					$mode = ''; // Clear mode so it's not processed again later
				} elseif (strtoupper($mode) == 'CW') {
					$sql .= ' AND UPPER(`COL_MODE`) = "CW"';
					$mode = ''; // Clear mode so it's not processed again later
				} elseif (strtoupper($mode) == 'MIXED') {
					$mode = 'All'; // MIXED means all modes
				}
				break;
			case 'WAPC':
				if($searchphrase == 'HK'){
					$sql .= ' WHERE `COL_DXCC` = 321';
				}
				else if($searchphrase == 'MO'){
					$sql .= ' WHERE `COL_DXCC` = 152';
				}
				else if($searchphrase == 'TW'){
					$sql .= ' WHERE `COL_DXCC` IN (386,505)';
				}
				else if($searchphrase == 'HI'){
					$sql .= ' WHERE ((`COL_DXCC` = 318 AND `COL_STATE` = "HI") OR `COL_DXCC` = 506)';
				}
				else{
					$sql .= ' WHERE `COL_STATE` = ? AND `COL_DXCC` = 318';
					$binding[] = $searchphrase;
				}
				break;
			case 'QSLRDATE':
				$sql .= ' WHERE date(`COL_QSLRDATE`)=date(SYSDATE())';
				break;
			case 'QSLSDATE':
				$sql .= ' WHERE date(`COL_QSLSDATE`)=date(SYSDATE())';
				break;
			case 'EQSLRDATE':
				$sql .= ' WHERE date(`COL_EQSL_QSLRDATE`)=date(SYSDATE())';
				break;
			case 'EQSLSDATE':
				$sql .= ' WHERE date(`COL_EQSL_QSLSDATE`)=date(SYSDATE())';
				break;
			case 'LOTWRDATE':
				$sql .= ' WHERE date(`COL_LOTW_QSLRDATE`)=date(SYSDATE())';
				break;
			case 'LOTWSDATE':
				$sql .= ' WHERE date(`COL_LOTW_QSLSDATE`)=date(SYSDATE())';
				break;
			case 'QRZRDATE':
				$sql .= ' WHERE date(`COL_QRZCOM_QSO_DOWNLOAD_DATE`)=date(SYSDATE())';
				break;
			case 'QRZSDATE':
				$sql .= ' WHERE date(`COL_QRZCOM_QSO_UPLOAD_DATE`)=date(SYSDATE())';
				break;
			case 'CLUBLOGRDATE':
				$sql .= ' WHERE date(`COL_CLUBLOG_QSO_DOWNLOAD_DATE`)=date(SYSDATE())';
				break;
			case 'CLUBLOGSDATE':
				$sql .= ' WHERE date(`COL_CLUBLOG_QSO_UPLOAD_DATE`)=date(SYSDATE())';
				break;
		}

		$sql .= ' AND `'.$this->config->item('table_name').'`.`station_id` IN (' .implode(',', array_fill(0, count($logbooks_locations_array), '?')). ')';
		$binding = array_merge($binding, array_map('intval', $logbooks_locations_array));

		if (strtolower($band) != 'all') {
			if ($band != "SAT") {
				$sql .= ' AND (`COL_PROP_MODE` != "SAT" OR `COL_PROP_MODE` IS NULL)';
				$sql .= ' AND `COL_BAND` = ?';
				$binding[] = $band;
			} else {
				$sql .= ' AND `COL_PROP_MODE` = "SAT"';
				if ($sat != 'All' && $sat != null) {
					$sql .= ' AND `COL_SAT_NAME` = ?';
					$binding[] = $sat;
				}
				if ($orbit != 'All' && $orbit != null) {
					$sql .= ' AND `satellite`.`orbit` = ?';
					$binding[] = $orbit;
				}
			}
		}

		if (!empty($qsl)) {
			$qslfilter = array();
			if (strpos($qsl, "Q") !== false) {
				$qslfilter[] = '`COL_QSL_RCVD` = "Y"';
			}
			if (strpos($qsl, "L") !== false) {
				$qslfilter[] = '`COL_LOTW_QSL_RCVD` = "Y"';
			}
			if (strpos($qsl, "E") !== false) {
				$qslfilter[] = '`COL_EQSL_QSL_RCVD` = "Y"';
			}
			if (strpos($qsl, "Z") !== false) {
				$qslfilter[] = '`COL_QRZCOM_QSO_DOWNLOAD_STATUS` = "Y"';
			}
			if (strpos($qsl, "C") !== false) {
				$qslfilter[] = '`COL_CLUBLOG_QSO_DOWNLOAD_STATUS` = "Y"';
			}
			$sql .= ' AND (' . implode(' OR ', $qslfilter) . ')';
		}

		if (strtolower($mode) != 'all' && $mode != '') {
			$sql .= ' AND ( `COL_MODE` = ? OR `COL_SUBMODE` = ? )';
			$binding[] = $mode;
			$binding[] = $mode;
		}

		if ($datefrom != null) {
			$sql .= ' AND `COL_TIME_ON` >= ?';
			$binding[] = $datefrom.' 00:00:00';
		}
		if ($dateto != null) {
			$sql .= ' AND `COL_TIME_ON` <= ?';
			$binding[] = $dateto.' 23:59:59';
		}
		$sql .= ' ORDER BY `COL_TIME_ON` DESC, `COL_PRIMARY_KEY` DESC';

		$sql .= ' LIMIT 500';

		return $this->db->query($sql, $binding);
	}


	public function vucc_qso_details($gridsquare, $band) {
		$this->load->model('logbooks_model');
		$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));

		$location_list = "'" . implode("','", $logbooks_locations_array) . "'";

		$binding = [];
		$sql = "select * from " . $this->config->item('table_name') .
			" where station_id in (" . $location_list . ")" .
			" and (col_gridsquare like concat(?,'%')
			or col_vucc_grids like concat('%',?,'%')";
		$binding[] = $gridsquare;
		$binding[] = $gridsquare;

		if ($band != 'All') {
			if ($band == 'SAT') {
				$sql .= " and col_prop_mode = ?";
				$binding[] = $band;
			} else {
				$sql .= " and col_prop_mode !='SAT'";
				$sql .= " and col_band = ?";
				$binding[] = $band;
			}
		}

		return $this->db->query($sql, $binding);
	}

	public function get_callsigns($callsign) {
		$this->load->model('logbooks_model');
		$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));
		$this->db->select('COL_CALL');
		$this->db->distinct();
		$this->db->like('COL_CALL', $callsign);
		$this->db->where_in('station_id', $logbooks_locations_array);

		return $this->db->get($this->config->item('table_name'));
	}

	public function call_darc_dok($callsign) {
		$this->load->model('logbooks_model');
		$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));
		$this->db->select('COL_DARC_DOK');
		$this->db->where('COL_CALL', $callsign);
		$this->db->where_in('station_id', $logbooks_locations_array);
		$this->db->order_by("COL_TIME_ON", "desc");
		$this->db->limit(1);

		$query = $this->db->get($this->config->item('table_name'));
		if ($query->num_rows() > 0) {
			$data = $query->row();
			return $data->COL_DARC_DOK;
		} else {
			return NULL;
		}
	}

	function add_qso($data, $skipexport = false, $batchmode = false) {

		if ($data['COL_DXCC'] == "Not Found") {
			$data['COL_DXCC'] = NULL;
		}

		if (!is_null($data['COL_RX_PWR'])) {
			$data['COL_RX_PWR'] = str_replace("W", "", $data['COL_RX_PWR']);
		}

		if ((!is_null($data['COL_RX_PWR'])) && (!((is_numeric($data['COL_RX_PWR']))))) {	// Filled but not numeric?
			$data['COL_RX_PWR']=NULL;
		}

		// Add QSO to database
		if ($batchmode) {
			return $this->sanitize_utf8($data);
		} else {
			$data = $this->sanitize_utf8($data);
			$this->db->insert($this->config->item('table_name'), $data);

			$last_id = $this->db->insert_id();

			if ($this->session->userdata('user_amsat_status_upload') && $data['COL_PROP_MODE'] == "SAT") {
				$this->upload_amsat_status($data);
			}

			// No point in fetching hrdlog code or qrz api key and qrzrealtime setting if we're skipping the export
			if (!$skipexport) {
				$export_errors = [];

				// Fetch all credentials in a single query (optimization: reduces 4 queries to 1)
				$creds = $this->get_all_export_credentials($data['station_id']);

				// Cache QSO data once if any real-time export is enabled (avoids 4 identical queries with 8 joins each)
				$qso = null;
				$needs_qso_lookup = (
					$creds && (
					(isset($creds->ucp) && isset($creds->ucn) && $creds->clublogignore != 1 && $creds->clublogrealtime == 1) ||
					(isset($creds->hrdlog_code) && isset($creds->hrdlog_username) && $creds->hrdlogrealtime == 1) ||
					(isset($creds->qrzapikey) && $creds->qrzrealtime == 1) ||
					(isset($creds->webadifapikey) && $creds->webadifrealtime == 1)
					)
				);

				if ($needs_qso_lookup) {
					$qso = $this->get_qso($last_id, true)->result();
				}

			// ClubLog export
			if ($creds && isset($creds->ucp) && isset($creds->ucn) && (($creds->ucp ?? '') != '') && (($creds->ucn ?? '') != '') && ($creds->clublogignore != 1) && ($creds->clublogrealtime == 1)) {
					if (!$this->load->is_loaded('AdifHelper')) {
						$this->load->library('AdifHelper');
					}

					if (!$this->load->is_loaded('clublog_model')) {
						$this->load->model('clublog_model');
					}

					$adif = $this->adifhelper->getAdifLine($qso[0]);
					$result = $this->clublog_model->push_qso_to_clublog($creds->ucn, $creds->ucp, $data['COL_STATION_CALLSIGN'], $adif, $data['station_id']);
					if ($result['status'] == 'OK') {
						$this->mark_clublog_qsos_sent($last_id);
					} else {
						$msg = $this->sanitize_export_error($result['status']);
						if (str_contains($msg, 'Login rejected')) {
							$msg .= ' — ' . __('Realtime upload disabled');
						}
						$export_errors[] = ['provider' => 'ClubLog', 'message' => $msg];
					}
				}

				// HRDLog export
				if ($creds && isset($creds->hrdlog_code) && isset($creds->hrdlog_username) && $creds->hrdlogrealtime == 1) {
					if (!$this->load->is_loaded('AdifHelper')) {
						$this->load->library('AdifHelper');
					}

					$adif = $this->adifhelper->getAdifLine($qso[0]);
					$result = $this->push_qso_to_hrdlog($creds->hrdlog_username, $creds->hrdlog_code, $adif);
					if (($result['status'] == 'OK') || (($result['status'] == 'error') || ($result['status'] == 'duplicate') || ($result['status'] == 'auth_error'))) {
						$this->mark_hrdlog_qsos_sent($last_id);
					}
					if (in_array(($result['status'] ?? ''), ['error', 'auth_error'], true)) {
						$export_errors[] = ['provider' => 'HRDLog.net', 'message' => $this->sanitize_export_error($result['message'] ?? $result['status'])];
					}
				}

				// QRZ export
				if ($creds && isset($creds->qrzapikey) && $creds->qrzrealtime == 1) {
					if (!$this->load->is_loaded('AdifHelper')) {
						$this->load->library('AdifHelper');
					}

					$adif = $this->adifhelper->getAdifLine($qso[0]);
					$result = $this->push_qso_to_qrz($creds->qrzapikey, $adif);
					if (($result['status'] == 'OK') || (($result['status'] == 'error') && ($result['message'] == 'STATUS=FAIL&REASON=Unable to add QSO to database: duplicate&EXTENDED='))) {
						$this->mark_qrz_qsos_sent($last_id);
					} else {
						$export_errors[] = ['provider' => 'QRZ.com', 'message' => $this->sanitize_export_error($result['message'] ?? $result['status'])];
					}
				}

			// WebADIF export
			if ($creds && isset($creds->webadifapikey) && $creds->webadifrealtime == 1
				&& ($data['COL_PROP_MODE'] ?? '') == 'SAT'
				&& ($data['COL_SAT_NAME'] ?? '') == 'QO-100') {
				if (!$this->load->is_loaded('AdifHelper')) {
					$this->load->library('AdifHelper');
				}

				$adif = $this->adifhelper->getAdifLine($qso[0]);
				$result = $this->push_qso_to_webadif(
					$creds->webadifapiurl,
					$creds->webadifapikey,
					$adif
				);

				if (($result['status'] ?? '') == 'OK') {
					$this->mark_webadif_qsos_sent([$last_id]);
				} else {
					if (($result['status'] ?? '') == 'error') {
						$this->mark_webadif_qsos_failed([$last_id], $result['message'] ?? 'unknown error');
					}
					$export_errors[] = ['provider' => 'QO-100 Dx Club', 'message' => $this->sanitize_export_error($result['message'] ?? $result['status'])];
				}
			}

				$this->last_export_errors = $export_errors;
			}

			// Invalidate DXCluster cache for this callsign
			$this->dxclustercache->invalidate_for_callsign($data['COL_CALL']);

			// Return QSO ID for ADIF generation
			return $last_id;
		}
	}

	private function sanitize_export_error($msg) {
		$msg = preg_replace('/\s+/', ' ', strip_tags((string)$msg));
		return mb_substr(htmlspecialchars($msg), 0, 120) . (mb_strlen($msg) > 120 ? '…' : '');
	}

	/*
	 * Function checks if a HRDLog Code and Username exists in the table with the given station id
	 */
	function exists_hrdlog_credentials($station_id) {

		//checks only disabled state
		$sql = 'select hrdlog_username, hrdlog_code, hrdlogrealtime from station_profile
		  where station_id = ? and hrdlogrealtime >= 0;';

		$query = $this->db->query($sql, $station_id);

		$result = $query->row();

		if ($result) {
			return $result;
		} else {
			return false;
		}
	}

	/*
   * Function checks if a QRZ API Key exists in the table with the given station id
  */
	function exists_qrz_api_key($station_id) {
		$sql = 'select qrzapikey, qrzrealtime from station_profile
            where station_id = ?';

		$query = $this->db->query($sql, $station_id);

		$result = $query->row();

		if ($result) {
			return $result;
		} else {
			return false;
		}
	}

	/*
	 * Function checks if a WebADIF API Key exists in the table with the given station id
	*/
	function exists_webadif_api_key($station_id) {
		$sql = 'select webadifapikey, webadifapiurl, webadifrealtime from station_profile
		  where station_id = ?';

		$query = $this->db->query($sql, $station_id);

		$result = $query->row();

		if ($result) {
			return $result;
		} else {
			return false;
		}
	}

	/*
	 * Optimized function to fetch all export credentials in a single query
	 * Returns object with all credential properties for all services
	 */
	function get_all_export_credentials($station_id) {
		$sql = 'SELECT
					prof.hrdlog_username, prof.hrdlog_code, prof.hrdlogrealtime,
					prof.qrzapikey, prof.qrzrealtime,
					prof.webadifapikey, prof.webadifapiurl, prof.webadifrealtime,
					prof.clublogrealtime, prof.clublogignore,
					auth.user_clublog_name as ucn, auth.user_clublog_password as ucp
				FROM station_profile prof
				INNER JOIN ' . $this->config->item('auth_table') . ' auth ON (auth.user_id = prof.user_id)
				WHERE prof.station_id = ?';

		$query = $this->db->query($sql, $station_id);
		$result = $query->row();

		if ($result) {
			return $result;
		} else {
			return false;
		}
	}

	/*
   * Function uploads a QSO to HRDLog with the API given.
   * $adif contains a line with the QSO in the ADIF format. QSO ends with an <EOR>
   */
	function push_qso_to_hrdlog($hrdlog_username, $apikey, $adif, $replaceoption = false) {
		$url = 'https://robot.hrdlog.net/newentry.aspx';

		$post_data['Code'] = $apikey;
		if ($replaceoption) {
			$post_data['Cmd'] = 'UPDATE';
			$post_data['ADIFKey'] = $adif;
		}
		$post_data['ADIFData'] = $adif;

		$post_data['Callsign'] = $hrdlog_username;


		$post_encoded = http_build_query($post_data);

		$ch = curl_init($url);
		curl_setopt($ch, CURLOPT_POST, true);
		curl_setopt($ch, CURLOPT_POSTFIELDS, $post_encoded);
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, 1);
		curl_setopt($ch, CURLOPT_HEADER, 0);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
		curl_setopt($ch, CURLOPT_TIMEOUT, 5);
		curl_setopt($ch, CURLOPT_HTTPHEADER, array('Content-Type: application/x-www-form-urlencoded'));
		$content = curl_exec($ch);
		if ($content) {
			if (stristr($content, '<insert>1')) {
				$result['status'] = 'OK';
				return $result;
			} elseif (stristr($content, '<insert>0')) {
				$result['status'] = 'duplicate';
				$result['message'] = $content;
				return $result;
			} elseif (stristr($content, 'Unknown user</error>')) {
				$result['status'] = 'auth_error';
				$result['message'] = $content;
				return $result;
			} elseif (stristr($content, 'Invalid token</error>')) {
				$result['status'] = 'auth_error';
				$result['message'] = $content;
				return $result;
			} else {
				$result['status'] = 'error';
				$result['message'] = $content;
				return $result;
			}
		}
		if (curl_errno($ch)) {
			$result['status'] = 'error';
			$result['message'] = 'Curl error: ' . curl_errno($ch);
			return $result;
		}
	}

	/*
   * Function uploads a QSO to QRZ with the API given.
   * $adif contains a line with the QSO in the ADIF format. QSO ends with an <EOR>
   */
	function push_qso_to_qrz($apikey, $adif, $replaceoption = false) {
		$url = 'https://logbook.qrz.com/api'; // TODO: Move this to database

		$post_data['KEY'] = $apikey;
		$post_data['ACTION'] = 'INSERT';
		$post_data['ADIF'] = $adif;

		if ($replaceoption) {
			$post_data['OPTION'] = 'REPLACE';
		}

		$ch = curl_init($url);
		curl_setopt($ch, CURLOPT_POST, true);
		curl_setopt($ch, CURLOPT_POSTFIELDS, $post_data);
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, 1);
		curl_setopt($ch, CURLOPT_HEADER, 0);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
		curl_setopt($ch, CURLOPT_TIMEOUT, 5);
		curl_setopt($ch, CURLOPT_USERAGENT, 'Wavelog/'.$this->optionslib->get_option('version'));
		$content = curl_exec($ch);
		if ($content) {
			if (stristr($content, 'RESULT=OK') || stristr($content, 'RESULT=REPLACE')) {
				$result['status'] = 'OK';
				return $result;
			} else {
				$result['status'] = 'error';
				$result['message'] = $content;
				return $result;
			}
		}
		if (curl_errno($ch)) {
			$result['status'] = 'error';
			$result['message'] = 'Curl error: ' . curl_errno($ch);
			return $result;
		}
	}

	/*
	 * Function uploads a QSO to WebADIF consumer with the API given.
	 *
	 * @param string $url    URL of the webADIF API endpoint.
	 * @param string $apikey API key for the webADIF consumer.
	 * @param string $adif   Line with the QSO in the ADIF format, ending with <EOR>.
	 *
	 * @return array ['status' => 'OK'] on success (HTTP 200),
	 *               ['status' => 'temp_error', 'message' => sanitized reason] for temporary
	 *               failures (connection error, timeout, HTTP 408, 429 or 5xx) — the QSO is
	 *               not marked and will be retried on the next upload,
	 *               ['status' => 'error', 'message' => sanitized reason] for real rejections
	 *               (any other non-200 response) — the QSO is marked as rejected.
	 */
	function push_qso_to_webadif($url, $apikey, $adif): array {

		$headers = array(
			'Content-Type: text/plain',
			'X-API-Key: ' . $apikey
		);

		if (substr($url, -1) !== "/") {
			$url .= "/";
		}

		$ch = curl_init($url . "qso");
		curl_setopt($ch, CURLOPT_POST, true);
		curl_setopt($ch, CURLOPT_POSTFIELDS, (string)$adif);
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, 1);
		curl_setopt($ch, CURLOPT_HEADER, 0);
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
		curl_setopt($ch, CURLOPT_TIMEOUT, 5);

		$content = curl_exec($ch);
		$errors = curl_error($ch);
		$response = curl_getinfo($ch, CURLINFO_HTTP_CODE);

		if ($response === 200) {
			return ['status' => 'OK'];
		}

		$message = 'HTTP ' . $response . ': ' . trim(strip_tags((string)$content));
		if ($errors !== '') {
			$message .= ' (' . $errors . ')';
		}
		$temp = ($response === 0 || $response === 408 || $response === 429 || $response >= 500);
		return ['status' => $temp ? 'temp_error' : 'error', 'message' => mb_substr($message, 0, 255)];
	}

	/*
   * Function marks QSOs as uploaded to Clublog
   * $primarykey is the unique id for that QSO in the logbook
   */
	function mark_clublog_qsos_sent($primarykey) {
		$data = array(
			'COL_CLUBLOG_QSO_UPLOAD_DATE' => date("Y-m-d H:i:s", strtotime("now")),
			'COL_CLUBLOG_QSO_UPLOAD_STATUS' => 'Y',
		);

		$this->db->where('COL_PRIMARY_KEY', $primarykey);

		$this->db->update($this->config->item('table_name'), $data);

		return true;
	}


	/*
   * Function marks QSOs as uploaded to HRDLog.
   * $primarykey is the unique id for that QSO in the logbook
   */
	function mark_hrdlog_qsos_sent($primarykey) {
		$data = array(
			'COL_HRDLOG_QSO_UPLOAD_DATE' => date("Y-m-d H:i:s", strtotime("now")),
			'COL_HRDLOG_QSO_UPLOAD_STATUS' => 'Y',
		);

		$this->db->where('COL_PRIMARY_KEY', $primarykey);

		$this->db->update($this->config->item('table_name'), $data);

		return true;
	}

	/*
   * Function marks QSOs as uploaded to QRZ.
   * $primarykey is the unique id for that QSO in the logbook
   */
	function mark_qrz_qsos_sent($primarykey, $state = 'Y') {
		$data = array(
			'COL_QRZCOM_QSO_UPLOAD_DATE' => date("Y-m-d H:i:s", strtotime("now")),
			'COL_QRZCOM_QSO_UPLOAD_STATUS' => $state,
		);

		$this->db->where('COL_PRIMARY_KEY', $primarykey);

		$this->db->update($this->config->item('table_name'), $data);

		return true;
	}

	/*
	* Function marks QSOs as uploaded to WebADIF.
	* $qsoIDs is an arroy of unique id for the QSOs in the logbook
	*/
	function mark_webadif_qsos_sent(array $qsoIDs) {
		$data = [];
		$now = date("Y-m-d H:i:s", strtotime("now"));
		foreach ($qsoIDs as $qsoID) {
			$data[] = [
				'upload_date' => $now,
				'status' => 'Y',
				'qso_id' => $qsoID,
			];
		}
		$this->db->insert_batch('webadif', $data);
		return true;
	}

	/*
	 * Function marks QSOs as rejected by the WebADIF consumer.
	 * The rejection reason is stored for later display. Rejected QSOs carry an
	 * upload_date, so get_webadif_qsos() does not pick them up again.
	 *
	 * @param array  $qsoIDs  Array of unique ids (COL_PRIMARY_KEY) of the QSOs in the logbook.
	 * @param string $message Sanitized rejection reason from the WebADIF consumer.
	 *
	 * @return bool true on success.
	 */
	function mark_webadif_qsos_failed(array $qsoIDs, string $message = '') {
		$data = [];
		$now = date("Y-m-d H:i:s", strtotime("now"));
		foreach ($qsoIDs as $qsoID) {
			$data[] = [
				'upload_date' => $now,
				'status' => 'I',
				'message' => $message,
				'qso_id' => $qsoID,
			];
		}
		$this->db->insert_batch('webadif', $data);
		return true;
	}

	/*
	 * Function returns the QSOs of a station that were rejected by the WebADIF consumer.
	 *
	 * @param int $station_id Station id the QSOs belong to.
	 *
	 * @return array List of rejected QSOs with call, datetime and rejection reason.
	 */
	function get_webadif_rejected_qsos($station_id) {
		$sql = 'SELECT qsos.COL_CALL, qsos.COL_TIME_ON, webadif.message
			FROM ' . $this->config->item('table_name') . ' qsos
			INNER JOIN webadif ON qsos.COL_PRIMARY_KEY = webadif.qso_id
			WHERE qsos.station_id = ?
			AND webadif.status = \'I\'
			ORDER BY qsos.COL_TIME_ON';
		$query = $this->db->query($sql, [$station_id]);
		return $query->result();
	}

	/*
	 * Function deletes the rejection markers of a station, so its QSOs are picked
	 * up again by the next WebADIF upload.
	 *
	 * @param int $station_id Station id the rejected QSOs belong to.
	 *
	 * @return bool true on success.
	 */
	function reset_webadif_rejected_qsos($station_id) {
		$sql = 'DELETE webadif FROM webadif
			INNER JOIN ' . $this->config->item('table_name') . ' qsos ON qsos.COL_PRIMARY_KEY = webadif.qso_id
			WHERE qsos.station_id = ?
			AND webadif.status = \'I\'';
		$this->db->query($sql, [$station_id]);
		return true;
	}

	function upload_amsat_status($data) {
		$this->load->is_loaded('cache') ?: $this->load->driver('cache', [
			'adapter' => $this->config->item('cache_adapter') ?? 'file',
			'backup' => $this->config->item('cache_backup') ?? 'file',
			'key_prefix' => $this->config->item('cache_key_prefix') ?? ''
		]);
		$sat_name = '';
		switch ($data['COL_SAT_NAME']) {
			case 'AO-7':
				if ($data['COL_BAND'] == '2m' && $data['COL_BAND_RX'] == '10m') {
					$sat_name = 'AO-7_[V/a]';
				}
				if ($data['COL_BAND'] == '70cm' && $data['COL_BAND_RX'] == '2m') {
					$sat_name = 'AO-7_[U/v]';
				}
				break;
			case 'QO-100':
				$sat_name = 'QO-100_[NB]';
				break;
			case 'PO-101':
				if ($data['COL_MODE'] == 'FM') {
					$sat_name = 'PO-101_[FM]';
				} else if ($data['COL_MODE'] == 'PKT') {
					$sat_name = 'PO-101_[APRS]';
				}
				break;
			case 'ARISS':
			case 'ISS':
				if ($data['COL_MODE'] == 'FM') {
					$sat_name = 'ISS_[FM]';
				} else if ($data['COL_MODE'] == 'PKT') {
					$sat_name = 'ISS_[APRS]';
				}
				break;
			case 'CAS-3H':
				$sat_name = 'CAS-3H_[FM]';
				break;
			case 'AO-73':
				$sat_name = 'AO-73_[U/v]';
				break;
			case 'AO-91':
				$sat_name = 'AO-91_[FM]';
				break;
			case 'AO-123':
				$sat_name = 'AO-123_[FM]';
				break;
			case 'FO-29':
				$sat_name = 'FO-29_[V/u]';
				break;
			case 'IO-86':
				$sat_name = 'IO-86_[FM]';
				break;
			case 'JO-97':
				$sat_name = 'JO-97_[U/v]';
				break;
			case 'NO-44':
				$sat_name = 'NO-44_[APRS]';
				break;
			case 'RS-44':
				$sat_name = 'RS-44_[V/u]';
				break;
			case 'SO-125':
				$sat_name = 'SO-125_[FM]';
				break;
			case 'SO-50':
				$sat_name = 'SO-50_[FM]';
				break;
			case 'SONATE2':
				if ($data['COL_MODE'] == 'PKT') {
					$sat_name = 'SONATE-2_[APRS]';
				} else {
					$sat_name = 'SONATE-2_[SSTV]';
				}
				break;
			case (substr($data['COL_SAT_NAME'], 0, 5) == 'TEV2-'):
				$sat_name = 'TEVEL2-'.substr($data['COL_SAT_NAME'], 5, 1).'_[FM]';
				break;
			case 'SO-131':
			case 'UNNE-1B':
				$sat_name = 'SO-131_[V/u_FM]';
				break;
			default:
				return;
		}
		$amsat_source_grid = '';
		if (array_key_exists('COL_MY_GRIDSQUARE', $data)) {
			$amsat_source_grid = $data['COL_MY_GRIDSQUARE'];
		} else if (array_key_exists('COL_MY_VUCC_GRIDS', $data)) {
			$amsat_source_grid = strtok($data['COL_MY_VUCC_GRIDS'], ',');
		}
		if ($amsat_source_grid != '') {
			// Cache time to prevent uploading spots as corrections within configured time interval
			$amsat_status_cache_time = 15;
			$observed_at = (string)($data['COL_TIME_ON'] ?? '');
			if ($observed_at === '') {
				return;
			}
			if (abs(strtotime($observed_at) - strtotime((string)$this->cache->get('amsat_status_'.$data['COL_STATION_CALLSIGN'].'_'.$amsat_source_grid.'_'.$sat_name))) < (60 * $amsat_status_cache_time)) {
				log_message('debug', 'AMSAT status upload skipped because last spot was within '.$amsat_status_cache_time.' min of the last reported one');
				return;
			}
			try {
				$observed_dt = new DateTime($observed_at, new DateTimeZone('UTC'));
				$reported_at = $observed_dt->format('Y-m-d\\TH:i:s\\Z');
			} catch (Exception $e) {
				log_message('debug', 'AMSAT status upload skipped: invalid time for ' . $sat_name . ' - ' . $e->getMessage());
				return;
			}
			$url = 'https://status.amsat.org/api/v1/reports.php';
			$payload = array(
				'name' => $sat_name,
				'report' => 'Heard',
				'callsign' => $data['COL_STATION_CALLSIGN'],
				'reported_at' => $reported_at,
				'grid_square' => substr($amsat_source_grid,0,6)
			);
			$body = json_encode($payload);
			$ch = curl_init();
			curl_setopt($ch, CURLOPT_URL, $url);
			curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
			curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
			curl_setopt($ch, CURLOPT_TIMEOUT, 5);
			curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
			curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
			curl_setopt($ch, CURLOPT_USERAGENT, 'Wavelog/'.$this->optionslib->get_option('version'));
			curl_setopt($ch, CURLOPT_HTTPHEADER, array(
				'Accept: application/json',
				'Content-Type: application/json',
			));
			curl_exec($ch);
			$this->cache->save('amsat_status_'.$data['COL_STATION_CALLSIGN'].'_'.$amsat_source_grid.'_'.$sat_name, $observed_at, 60*60*24*7);
		}
	}

	/**
	 * Edit a QSO from the posted edit form
	 *
	 * Reads all fields from POST (id = COL_PRIMARY_KEY). Notifies the user's
	 * QSO topic and, if the QSO is in a contest session, the contest logger.
	 *
	 * @return array ['success' => bool, 'detail' => string|Exception on failure]
	 */
	function edit() {
		$retvals=[];
		$retvals['success']=false;
		$qso = $this->get_qso($this->input->post('id'))->row();

		$entity = $this->get_entity($this->input->post('dxcc_id'));
		$stationId = $this->input->post('station_profile');
		$country = ucwords(strtolower($entity['name'] ?? ''), "- (/");	// Prevent Errors, if JS-Fence doesn't help

		// be sure that station belongs to user
		$this->load->model('stations');
		if (!$this->stations->check_station_is_accessible($stationId)) {
			$retvals['detail']=__('Station ID not allowed');
			return $retvals;
		}

		if (trim($this->input->post('callsign')) == '') {
			$retvals['detail']=__('No Call given');
			return $retvals;
		}

		if (!$this->is_valid_callsign($this->input->post('callsign'))) {
			$retvals['detail']=__('Invalid callsign');
			return $retvals;
		}

		$station_profile = $this->stations->profile_clean($stationId);
		$stationCallsign = trim($station_profile->station_callsign);
		$iotaRef = $station_profile->station_iota ?? '';
		$sotaRef = $station_profile->station_sota ?? '';
		$wwffRef = $station_profile->station_wwff ?? '';
		$potaRef = $station_profile->station_pota ?? '';
		$sig     = $station_profile->station_sig ?? '';
		$sigInfo = $station_profile->station_sig_info ?? '';

		$mode = $this->get_main_mode_if_submode($this->input->post('mode'));
		if ($mode == null) {
			$mode = $this->input->post('mode');
			$submode = null;
		} else {
			$submode = $this->input->post('mode');
		}

		if ($this->input->post('transmit_power') !== null && $this->input->post('transmit_power') !== '') {
			$txpower = filter_var($this->input->post('transmit_power'), FILTER_VALIDATE_FLOAT);
			$txpower = ($txpower === false) ? null : round($txpower, 3);
		} else {
			$txpower = null;
		}

		if ($this->input->post('email')) {
			$email = $this->input->post('email',TRUE);
		} else {
			$email = null;
		}

		if ($this->input->post('region')) {
			$region = $this->input->post('region',TRUE);
		} else {
			$region = null;
		}

		if ($this->input->post('stx')) {
			$stx_string = $this->input->post('stx');
		} else {
			$stx_string = null;
		}

		if ($this->input->post('srx')) {
			$srx_string = $this->input->post('srx');
		} else {
			$srx_string = null;
		}

		$dxcc = $this->normalize_dxcc($this->input->post('dxcc_id'));
		if ($dxcc !== NULL) {
			if (stristr($this->input->post('usa_county') ?? '', ',')) {	// Already comma-seperated County?
				$uscounty = $this->input->post('usa_county');
			} elseif ($this->input->post('usa_county') && $this->input->post('input_state_edit')) {	// Both filled (and no comma - because that fits one above)
				switch ($dxcc) {
					case 6:
					case 110:
					case 291:
						$uscounty = trim($this->input->post('input_state_edit') . "," . $this->input->post('usa_county'));
						break;
					default:
						$uscounty = $this->input->post('usa_county');
				}
			} else {	// nothing from above?
				$uscounty = null;
			}

		} else {
			$retvals['detail']=__("DXCC has to be Numeric");
			return $retvals;
		}

		if ($this->input->post('qsl_sent')) {
			$qsl_sent = $this->input->post('qsl_sent',true);
		} else {
			$qsl_sent = 'N';
		}

		if ($this->input->post('qsl_rcvd')) {
			// 'V' is a deprecated import-only QSL Rcvd value (ADIF 3.1.6) — never store it
			$qsl_rcvd = strtoupper($p = $this->input->post('qsl_rcvd', true)) === 'V' ? 'Y' : $p;
		} else {
			$qsl_rcvd = 'N';
		}

		if ($this->input->post('eqsl_sent')) {
			$eqsl_sent = $this->input->post('eqsl_sent',true);
		} else {
			$eqsl_sent = 'N';
		}

		if ($this->input->post('eqsl_rcvd')) {
			$eqsl_rcvd = strtoupper($p = $this->input->post('eqsl_rcvd', true)) === 'V' ? 'Y' : $p;
		} else {
			$eqsl_rcvd = 'N';
		}

		if ($this->input->post('qrz_sent')) {
			$qrz_sent = $this->input->post('qrz_sent',true);
		} else {
			$qrz_sent = 'N';
		}

		if ($this->input->post('qrz_rcvd')) {
			$qrz_rcvd = $this->input->post('qrz_rcvd',true);
		} else {
			$qrz_rcvd = 'N';
		}

		if ($this->input->post('clublog_sent')) {
			$clublog_sent = $this->input->post('clublog_sent',true);
		} else {
			$clublog_sent = 'N';
		}

		if ($this->input->post('clublog_rcvd')) {
			$clublog_rcvd = $this->input->post('clublog_rcvd',true);
		} else {
			$clublog_rcvd = 'N';
		}

		if ($this->input->post('dcl_sent')) {
			$dcl_sent = $this->input->post('dcl_sent',true);
		} else {
			$dcl_sent = 'N';
		}

		if ($this->input->post('dcl_rcvd')) {
			$dcl_rcvd = strtoupper($p = $this->input->post('dcl_rcvd', true)) === 'V' ? 'Y' : $p;
		} else {
			$dcl_rcvd = 'N';
		}

		if (in_array($this->input->post('prop_mode'), $this->config->item('lotw_unsupported_prop_modes'))) {
			$lotw_sent = 'I';
		} elseif ($this->input->post('lotw_sent')) {
			$lotw_sent = $this->input->post('lotw_sent');
		} else {
			$lotw_sent = 'N';
		}

		if (in_array($this->input->post('prop_mode'), $this->config->item('lotw_unsupported_prop_modes'))) {
			$lotw_rcvd = 'I';
		} elseif ($this->input->post('lotw_rcvd')) {
			$lotw_rcvd = strtoupper($p = $this->input->post('lotw_rcvd', true)) === 'V' ? 'Y' : $p;
		} else {
			$lotw_rcvd = 'N';
		}

		if ($qsl_sent == 'N') {
			$qslsdate = null;
		} elseif (!$qso->COL_QSLSDATE || $qso->COL_QSL_SENT != $qsl_sent) {
			$qslsdate = date('Y-m-d H:i:s');
		} else {
			$qslsdate = $qso->COL_QSLSDATE;
		}

		if ($qsl_rcvd == 'N') {
			$qslrdate = null;
		} elseif (!$qso->COL_QSLRDATE || $qso->COL_QSL_RCVD != $qsl_rcvd) {
			$qslrdate = date('Y-m-d H:i:s');
		} else {
			$qslrdate = $qso->COL_QSLRDATE;
		}

		if ($eqsl_sent == 'N') {
			$eqslsdate = null;
		} elseif (!$qso->COL_EQSL_QSLSDATE || $qso->COL_EQSL_QSL_SENT != $eqsl_sent) {
			$eqslsdate = date('Y-m-d H:i:s');
		} else {
			$eqslsdate = $qso->COL_EQSL_QSLSDATE;
		}

		if ($eqsl_rcvd == 'N') {
			$eqslrdate = null;
		} elseif (!$qso->COL_EQSL_QSLRDATE || $qso->COL_EQSL_QSL_RCVD != $eqsl_rcvd) {
			$eqslrdate = date('Y-m-d H:i:s');
		} else {
			$eqslrdate = $qso->COL_EQSL_QSLRDATE;
		}

		if ($lotw_sent == 'N') {
			$lotwsdate = null;
		} elseif (!$qso->COL_LOTW_QSLSDATE || $qso->COL_LOTW_QSL_SENT != $lotw_sent) {
			$lotwsdate = date('Y-m-d H:i:s');
		} else {
			$lotwsdate = $qso->COL_LOTW_QSLSDATE;
		}

		if ($lotw_rcvd == 'N') {
			$lotwrdate = null;
		} elseif (!$qso->COL_LOTW_QSLRDATE || $qso->COL_LOTW_QSL_RCVD != $lotw_rcvd) {
			$lotwrdate = date('Y-m-d H:i:s');
		} else {
			$lotwrdate = $qso->COL_LOTW_QSLRDATE;
		}

		if ($qrz_sent == 'N' && $qso->COL_QRZCOM_QSO_UPLOAD_STATUS != $qrz_sent) {
			$qrzsdate = null;
		} elseif (!$qso->COL_QRZCOM_QSO_UPLOAD_DATE || $qso->COL_QRZCOM_QSO_UPLOAD_STATUS != $qrz_sent) {
			$qrzsdate = date('Y-m-d H:i:s');
		} else {
			$qrzsdate = $qso->COL_QRZCOM_QSO_UPLOAD_DATE;
		}

		if ($qrz_rcvd == 'N' && $qso->COL_QRZCOM_QSO_DOWNLOAD_STATUS != $qrz_rcvd) {
			$qrzrdate = null;
		} elseif (!$qso->COL_QRZCOM_QSO_DOWNLOAD_DATE || $qso->COL_QRZCOM_QSO_DOWNLOAD_STATUS != $qrz_rcvd) {
			$qrzrdate = date('Y-m-d H:i:s');
		} else {
			$qrzrdate = $qso->COL_QRZCOM_QSO_DOWNLOAD_DATE;
		}

		if ($clublog_sent == 'N' && $qso->COL_CLUBLOG_QSO_UPLOAD_STATUS != $clublog_sent) {
			$clublogsdate = null;
		} elseif (!$qso->COL_CLUBLOG_QSO_UPLOAD_DATE || $qso->COL_CLUBLOG_QSO_UPLOAD_STATUS != $clublog_sent) {
			$clublogsdate = date('Y-m-d H:i:s');
		} else {
			$clublogsdate = $qso->COL_CLUBLOG_QSO_UPLOAD_DATE;
		}

		if ($clublog_rcvd == 'N' && $qso->COL_CLUBLOG_QSO_DOWNLOAD_STATUS != $clublog_rcvd) {
			$clublogrdate = null;
		} elseif (!$qso->COL_CLUBLOG_QSO_DOWNLOAD_DATE || $qso->COL_CLUBLOG_QSO_DOWNLOAD_STATUS != $clublog_rcvd) {
			$clublogrdate = date('Y-m-d H:i:s');
		} else {
			$clublogrdate = $qso->COL_CLUBLOG_QSO_DOWNLOAD_DATE;
		}

		if ($dcl_sent == 'N' && $qso->COL_DCL_QSL_SENT != $dcl_sent) {
			$dclsdate = null;
		} elseif (!$qso->COL_DCL_QSLSDATE || $qso->COL_DCL_QSL_SENT != $dcl_sent) {
			$dclsdate = date('Y-m-d H:i:s');
		} else {
			$dclsdate = $qso->COL_DCL_QSLSDATE;
		}

		if ($dcl_rcvd == 'N' && $qso->COL_DCL_QSL_RCVD != $dcl_rcvd) {
			$dclrdate = null;
		} elseif (!$qso->COL_DCL_QSLRDATE || $qso->COL_DCL_QSL_RCVD != $dcl_rcvd) {
			$dclrdate = date('Y-m-d H:i:s');
		} else {
			$dclrdate = $qso->COL_DCL_QSLRDATE;
		}

		if (is_numeric($this->input->post('distance')) && $this->input->post('distance') == 0) {
			$distance = 0;
		} elseif (($this->input->post('distance')) && (is_numeric($this->input->post('distance')))) {
			$distance = $this->input->post('distance');
		} else {
			$distance = null;
		}

		// Check if time_off is before time_on. If: set time_off to time_on
		$time_on = date("Y-m-d H:i:s", strtotime($this->input->post('time_on')));
		if (($this->input->post('time_off') ?? '') != '') {
			$time_off = date("Y-m-d H:i:s", strtotime($this->input->post('time_off')));
			$_tmp_datetime_off = strtotime($time_off);
			if ($_tmp_datetime_off < strtotime($this->input->post('time_on'))) {
				$time_off = $time_on;
			}
		} else {
			$time_off = $time_on;
		}

		$dxcc = $this->normalize_dxcc($this->input->post('dxcc_id'));
		if ($dxcc === NULL) {
			$retvals['detail']=__("DXCC has to be Numeric");
			return $retvals;
		}

		$data = array(
			'COL_TIME_ON' => $time_on,
			'COL_TIME_OFF' => $time_off,
			'COL_CALL' => strtoupper(trim($this->input->post('callsign'))),
			'COL_BAND' => $this->input->post('band'),
			'COL_BAND_RX' => $this->input->post('band_rx'),
			'COL_FREQ' => $this->parse_frequency($this->input->post('freq')),
			'COL_MODE' => $mode,
			'COL_SUBMODE' => $submode,
			'COL_RST_RCVD' => $this->input->post('rst_rcvd'),
			'COL_RST_SENT' => $this->input->post('rst_sent'),
			'COL_GRIDSQUARE' => strtoupper(trim($this->input->post('locator'))),
			'COL_VUCC_GRIDS' => strtoupper(preg_replace('/\s+/', '', $this->input->post('vucc_grids'))),
			'COL_DISTANCE' => $distance,
			'COL_COMMENT' => $this->input->post('comment'),
			'COL_NAME' => $this->input->post('name'),
			'COL_COUNTRY' => $country,
			'COL_CONT' => $this->input->post('continent'),
			'COL_DXCC' => $dxcc,
			'COL_CQZ' => $this->input->post('cqz') != '' ? $this->input->post('cqz') : null,
			'COL_ITUZ' => $this->input->post('ituz') != '' ? $this->input->post('ituz') : null,
			'COL_SAT_NAME' => $this->input->post('sat_name'),
			'COL_SAT_MODE' => $this->input->post('sat_mode'),
			'COL_NOTES' => $this->input->post('notes'),
			'COL_QSLSDATE' => $qslsdate,
			'COL_QSLRDATE' => $qslrdate,
			'COL_QSL_SENT' => $qsl_sent,
			'COL_QSL_RCVD' => $qsl_rcvd,
			'COL_QSL_SENT_VIA' => $this->input->post('qsl_sent_method'),
			'COL_QSL_RCVD_VIA' => $this->input->post('qsl_rcvd_method'),
			'COL_EQSL_QSLSDATE' => $eqslsdate,
			'COL_EQSL_QSLRDATE' => $eqslrdate,
			'COL_EQSL_QSL_SENT' => $this->input->post('eqsl_sent'),
			'COL_EQSL_QSL_RCVD' => $eqsl_rcvd,
			'COL_QSLMSG' => $this->input->post('qslmsg'),
			'COL_QRZCOM_QSO_UPLOAD_DATE' => $qrzsdate,
			'COL_QRZCOM_QSO_DOWNLOAD_DATE' => $qrzrdate,
			'COL_QRZCOM_QSO_UPLOAD_STATUS' => $qrz_sent,
			'COL_QRZCOM_QSO_DOWNLOAD_STATUS' => $qrz_rcvd,
			'COL_LOTW_QSLSDATE' => $lotwsdate,
			'COL_LOTW_QSLRDATE' => $lotwrdate,
			'COL_LOTW_QSL_SENT' => $lotw_sent,
			'COL_LOTW_QSL_RCVD' => $lotw_rcvd,
			'COL_CLUBLOG_QSO_UPLOAD_DATE' => $clublogsdate,
			'COL_CLUBLOG_QSO_DOWNLOAD_DATE' => $clublogrdate,
			'COL_CLUBLOG_QSO_DOWNLOAD_STATUS' => $clublog_rcvd,
			'COL_CLUBLOG_QSO_UPLOAD_STATUS' => $clublog_sent,
			'COL_DCL_QSLSDATE' => $dclsdate,
			'COL_DCL_QSLRDATE' => $dclrdate,
			'COL_DCL_QSL_RCVD' => $dcl_rcvd,
			'COL_DCL_QSL_SENT' => $dcl_sent,
			'COL_IOTA' => $this->input->post('iota_ref'),
			'COL_SOTA_REF' => strtoupper(trim($this->input->post('sota_ref'))),
			'COL_WWFF_REF' => strtoupper(trim($this->input->post('wwff_ref'))),
			'COL_POTA_REF' => strtoupper(trim($this->input->post('pota_ref'))),
			'COL_TX_PWR' => $txpower,
			'COL_SIG' => strtoupper(trim($this->input->post('sig'))),
			'COL_SIG_INFO' => strtoupper(trim($this->input->post('sig_info'))),
			'COL_DARC_DOK' => strtoupper(trim($this->input->post('darc_dok'))),
			'COL_QTH' => $this->input->post('qth'),
			'COL_PROP_MODE' => $this->input->post('prop_mode'),
			'COL_ANT_PATH' => $this->input->post('ant_path'),
			'COL_FREQ_RX' => $this->parse_frequency($this->input->post('freq_display_rx')),
			'COL_STX_STRING' => strtoupper(trim($this->input->post('stx_string'))),
			'COL_SRX_STRING' => strtoupper(trim($this->input->post('srx_string'))),
			'COL_STX' => $stx_string,
			'COL_SRX' => $srx_string,
			'COL_CONTEST_ID' => $this->input->post('contest_name'),
			'COL_QSL_VIA' => $this->input->post('qsl_via_callsign'),
			'COL_ANT_AZ' => $this->input->post('ant_az') != '' ? $this->input->post('ant_az') : null,
			'COL_ANT_EL' => $this->input->post('ant_el') != '' ? $this->input->post('ant_el') : null,
			'station_id' => $stationId,
			'COL_STATION_CALLSIGN' => $stationCallsign,
			'COL_OPERATOR' => strtoupper(trim($this->input->post('operator_callsign') ?? $qso->COL_OPERATOR)),
			'COL_STATE' => $this->input->post('input_state_edit'),
			'COL_CNTY' => $uscounty,
			'COL_MY_IOTA' => $iotaRef,
			'COL_MY_SOTA_REF' => $sotaRef,
			'COL_MY_WWFF_REF' => $wwffRef,
			'COL_MY_POTA_REF' => $potaRef,
			'COL_MY_SIG' => $sig,
			'COL_MY_SIG_INFO' => $sigInfo,
			'COL_EMAIL' => $email ?? '',
			'COL_REGION' => $region ?? '',
		);

		// Moved to another station location: take its details, as an import onto it would.
		if ((string) $stationId !== (string) $qso->station_id) {
			$their = $data['COL_GRIDSQUARE'] !== '' ? $data['COL_GRIDSQUARE'] : $data['COL_VUCC_GRIDS'];
			$data = array_merge($data, $this->station_move_fields($this->station_row($stationId), $their, $data['COL_ANT_PATH']));
		}

		if ($this->exists_hrdlog_credentials($data['station_id'])) {
			$data['COL_HRDLOG_QSO_UPLOAD_STATUS'] = 'M';
		}

		$clublog_relevant_update = $this->has_non_routing_changes($qso, $data);

		$this->db->where('COL_PRIMARY_KEY', $this->input->post('id'));
		$data = $this->sanitize_utf8($data);
		try {
			$this->db->update($this->config->item('table_name'), $data);
			$this->set_qrzcom_modified($this->input->post('id'));
			if ($clublog_relevant_update) {
				$this->set_clublog_modified($this->input->post('id'));
			}
			$retvals['success']=true;
			$this->notify_qso_change($station_profile->user_id);
			$this->notify_contest_change($this->contest_session_for_notify($this->input->post('id', true)));

			// Invalidate DXCluster cache for this callsign
			$this->dxclustercache->invalidate_for_callsign($data['COL_CALL']);
			$this->load->is_loaded('Mh') ?: $this->load->library('Mh');
			$this->mh->qso_event('edited', [(int) $this->input->post('id')]);
		} catch (Exception $e) {
			$retvals['success']=false;
			$retvals['detail']=$e;
		}

		return($retvals);
	}

	/*
	 * Update a QSO with a prebuilt COL_* data array (REST API edit path).
	 *
	 * Unlike edit() above this reads nothing from POST or the session, so it
	 * works for sessionless contexts. Ownership must be verified by the caller
	 * via check_qso_is_accessible() beforehand.
	 *
	 * @param int      $id      QSO primary key (COL_PRIMARY_KEY)
	 * @param array    $data    COL_* column => value pairs to update
	 * @param int|null $user_id Station owner, scopes the MQTT edit event; null = session user
	 * @return bool True
	 */
	function update_qso_columns($id, $data, $user_id = null) {
		$data = $this->sanitize_utf8($data);

		// Flag the QSO as modified for HRDLog re-upload, same as edit() does.
		// Fall back to the QSO's current station when the update doesn't move it.
		if (!isset($data['station_id'])) {
			$this->db->select('station_id');
			$this->db->where('COL_PRIMARY_KEY', $id);
			$row = $this->db->get($this->config->item('table_name'))->row();
			$station_id = $row->station_id ?? null;
		} else {
			$station_id = $data['station_id'];
		}
		if ($station_id !== null && $this->exists_hrdlog_credentials($station_id)) {
			$data['COL_HRDLOG_QSO_UPLOAD_STATUS'] = 'M';
		}

		$this->db->where('COL_PRIMARY_KEY', $id);
		$current_row = $this->db->get($this->config->item('table_name'))->row();
		$old_clublog = $current_row->COL_CLUBLOG_QSO_UPLOAD_STATUS ?? '';
		$clublog_relevant_update = $this->has_non_routing_changes($current_row, $data);

		$this->db->where('COL_PRIMARY_KEY', $id);
		$this->db->update($this->config->item('table_name'), $data);

		if (($old_clublog == 'I' || $old_clublog == 'Y') && $clublog_relevant_update) {
			$this->set_clublog_modified($id);
		}

		// Invalidate DXCluster cache for this callsign
		if (isset($data['COL_CALL'])) {
			$this->dxclustercache->invalidate_for_callsign($data['COL_CALL']);
		}
		$this->load->is_loaded('Mh') ?: $this->load->library('Mh');
		$this->mh->qso_event('edited', [$id], $user_id);

		return true;
	}

	/*
	 * Whether $call is a syntactically valid amateur radio callsign.
	 * This is rather a soft check to catch malicious input, not a full validation of the callsign.
	 * (e.g. dashes are allowed, even though they are not valid, but they are used by the people and
	 * we simply don't want too many support tickets).
	 *
	 * Make sure matches assets/js/sections/callsign_validation.js
	 */
	function is_valid_callsign($call) {
		return (bool) preg_match('/^[A-Z0-9\/\-]{1,30}$/', strtoupper(trim((string) $call)));
	}

	/* Show custom number of qsos */
	function last_custom($num) {
		$this->load->model('logbooks_model');
		$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));

		if (!empty($logbooks_locations_array)) {
			$this->db->select('COL_CALL, COL_BAND, COL_FREQ, COL_TIME_ON, COL_RST_RCVD, COL_RST_SENT, COL_MODE, COL_SUBMODE, COL_NAME, COL_COUNTRY, COL_DXCC, COL_PRIMARY_KEY, COL_SAT_NAME, COL_SRX, COL_SRX_STRING, COL_STX, COL_STX_STRING, COL_VUCC_GRIDS, COL_GRIDSQUARE, COL_MY_GRIDSQUARE, COL_OPERATOR, COL_IOTA, COL_WWFF_REF, COL_POTA_REF, COL_STATE, COL_CNTY, COL_DISTANCE, COL_SOTA_REF, COL_CONTEST_ID, COL_DARC_DOK, dxcc_entities.end AS end');
			$this->db->join('dxcc_entities', $this->config->item('table_name') . '.col_dxcc = dxcc_entities.adif', 'left outer');
			$this->db->where_in('station_id', $logbooks_locations_array);
			$this->db->order_by("COL_TIME_ON", "desc");
			$this->db->order_by("COL_PRIMARY_KEY", "desc");
			$this->db->limit($num);

			return $this->db->get($this->config->item('table_name'));
		} else {
			return false;
		}
	}

	/*
  *
  * Function: call_lookup_result
  *
  * Usage: Callsign lookup data for API/callsign_lookup
  *
  */
	// $operator: optional COL_OPERATOR restriction. Used by the REST API v2 so a
	// clubstation member below officer level cannot read back data from a QSO
	// another operator made. Defaults to '' = no restriction (v1 behaviour).
	function call_lookup_result($callsign, $station_ids, $user_default_confirmation, $band, $mode, $operator = '') {
		$qsl_where = $this->qsl_default_where($user_default_confirmation);
		$band_addon='COL_BAND=?';
		if ($band == 'SAT') {
			$band_addon="COL_PROP_MODE=?";
		}

		$flags = "CASE WHEN ( (".$qsl_where.") ) THEN 1  ELSE 0 END AS CNF,
			CASE WHEN ( (".$qsl_where.") AND ".$band_addon.") THEN 1  ELSE 0 END AS CNF_BAND,
			CASE WHEN ( (".$qsl_where.") AND ".$band_addon." AND COL_MODE=?) THEN 1  ELSE 0 END AS CNF_BAND_MODE,
			CASE WHEN ( ".$band_addon.") THEN 1  ELSE 0 END AS WORKED_BAND,
			CASE WHEN ( ".$band_addon." AND COL_MODE=?) THEN 1  ELSE 0 END AS WORKED_BAND_MODE";
		$where = " FROM ".$this->config->item('table_name')." WHERE station_id IN (".$station_ids.") AND COL_CALL = ?";
		$where_binding = [$band, $band, $mode, $band, $band, $mode, $callsign];
		if ($operator !== null && $operator !== '') {
			$where.=" AND upper(COL_OPERATOR) = ?";
			$where_binding[]=strtoupper($operator);
		}

		// The detail row is picked by its per-QSO flags, the returned CALL_* flags
		// are aggregated over all QSOs of the call. Otherwise e.g. a confirmed QSO
		// on another band would hide the worked state on the requested band.
		$sql="SELECT detail.COL_CALL, detail.COL_NAME, detail.COL_QSL_VIA, detail.COL_GRIDSQUARE, detail.COL_QTH, detail.COL_IOTA, detail.COL_TIME_ON, detail.COL_STATE, detail.COL_CNTY, detail.COL_DXCC, detail.COL_CONT,
			agg.CALL_CNF, agg.CALL_CNF_BAND, agg.CALL_CNF_BAND_MODE, agg.CALL_WORKED_BAND, agg.CALL_WORKED_BAND_MODE
		FROM (SELECT COL_CALL, COL_NAME, COL_QSL_VIA, COL_GRIDSQUARE, COL_QTH, COL_IOTA, COL_TIME_ON, COL_STATE, COL_CNTY, COL_DXCC, COL_CONT, ".$flags.$where."
			ORDER BY CNF desc, WORKED_BAND desc, CNF_BAND desc, WORKED_BAND_MODE desc, CNF_BAND_MODE desc, COL_TIME_ON desc limit 1) AS detail
		CROSS JOIN (SELECT MAX(CNF) AS CALL_CNF, MAX(CNF_BAND) AS CALL_CNF_BAND, MAX(CNF_BAND_MODE) AS CALL_CNF_BAND_MODE,
			MAX(WORKED_BAND) AS CALL_WORKED_BAND, MAX(WORKED_BAND_MODE) AS CALL_WORKED_BAND_MODE
			FROM (SELECT ".$flags.$where.") AS flags) AS agg";
		$binding = array_merge($where_binding, $where_binding);

		$query = $this->db->query($sql, $binding);
		$data = [];
		if ($query->num_rows() > 0) {
			$data = $query->row();
		}
		return $data;
	}


	function times_worked($callsign) {
		$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));
		$this->db->select('count(1) as TWKED');
		$this->db->join('station_profile', 'station_profile.station_id = ' . $this->config->item('table_name') . '.station_id');
		$this->db->group_start();
		$this->db->where($this->config->item('table_name') . '.COL_CALL', $callsign);
		$this->db->or_like($this->config->item('table_name') . '.COL_CALL', '/' . $callsign, 'before');
		$this->db->or_like($this->config->item('table_name') . '.COL_CALL', $callsign . '/', 'after');
		$this->db->or_like($this->config->item('table_name') . '.COL_CALL', '/' . $callsign . '/');

		$this->db->group_end();
		$this->db->where('station_profile.user_id', $this->session->userdata('user_id'));
		$this->db->where_in('station_profile.station_id', $logbooks_locations_array);
		$this->db->limit(1);
		$query = $this->db->get($this->config->item('table_name'));
		$name = "";
		if ($query->num_rows() > 0) {
			$data = $query->row();
			$times_worked = $data->TWKED;
		}

		return $times_worked ?? 0;
	}


	/**
	 * Collect callbook-like fields (name, QTH, grid, ...) from previous QSOs with this call.
	 * Scans the newest N QSOs across all station profiles of the logged-in user; N is the
	 * user setting qso/prefill_lookback (0-10, default 10). 0 skips the logbook scan
	 * entirely, so only the callbook is used for prefill.
	 *
	 * @param string $callsign Callsign to look up (exact match on COL_CALL)
	 * @return array Keys name, qra, qth, iota, email, qslvia, state, us_county, ituz, cqz; '' when unknown
	 */
	public function get_callsign_all_info($callsign) {
		$table_name = $this->config->item('table_name');
		$user_id = $this->session->userdata('user_id');

		$result = array(
			'name' => '',
			'qra' => '',
			'qth' => '',
			'iota' => '',
			'email' => '',
			'qslvia' => '',
			'state' => '',
			'us_county' => '',
			'ituz' => '',
			'cqz' => ''
		);

		$this->load->model('user_options_model');
		$lookback = (int) ($this->user_options_model->get_options('qso', array('option_name' => 'prefill_lookback', 'option_key' => 'count'))->row()->option_value ?? 10);
		$lookback = max(0, min(10, $lookback));
		if ($lookback === 0) {
			return $result;
		}

		$sql = "
			SELECT
				COL_NAME,
				COL_GRIDSQUARE,
				COL_QTH,
				COL_IOTA,
				COL_EMAIL,
				COL_QSL_VIA,
				COL_STATE,
				COL_CNTY,
				COL_ITUZ,
				COL_CQZ
			FROM {$table_name}
			INNER JOIN station_profile ON station_profile.station_id = {$table_name}.station_id
			WHERE COL_CALL = ?
			AND station_profile.user_id = ?
			ORDER BY COL_TIME_ON DESC
			LIMIT ?
		";

		$query = $this->db->query($sql, array($callsign, $user_id, $lookback));

		if ($query->num_rows() > 0) {
			// Iterate through results to find first non-empty value for each field
			foreach ($query->result() as $data) {
				if (empty($result['name']) && !empty($data->COL_NAME)) {
					$result['name'] = $data->COL_NAME;
				}
				if (empty($result['qra']) && !empty($data->COL_GRIDSQUARE)) {
					$result['qra'] = strtoupper($data->COL_GRIDSQUARE);
				}
				if (empty($result['qth']) && !empty($data->COL_QTH)) {
					$result['qth'] = $data->COL_QTH;
				}
				if (empty($result['iota']) && !empty($data->COL_IOTA)) {
					$result['iota'] = $data->COL_IOTA;
				}
				if (empty($result['email']) && !empty($data->COL_EMAIL)) {
					$result['email'] = $data->COL_EMAIL;
				}
				if (empty($result['qslvia']) && !empty($data->COL_QSL_VIA)) {
					$result['qslvia'] = $data->COL_QSL_VIA;
				}
				if (empty($result['state']) && !empty($data->COL_STATE)) {
					$result['state'] = $data->COL_STATE;
				}
				if (empty($result['us_county']) && !empty($data->COL_CNTY)) {
					// Special case: extract county after comma
					$cnty = $data->COL_CNTY;
					if (strpos($cnty, ',') !== false) {
						$result['us_county'] = substr($cnty, (strpos($cnty, ',') + 1));
					} else {
						$result['us_county'] = $cnty;
					}
				}
				if (empty($result['ituz']) && !empty($data->COL_ITUZ)) {
					$result['ituz'] = $data->COL_ITUZ;
				}
				if (empty($result['cqz']) && !empty($data->COL_CQZ)) {
					$result['cqz'] = $data->COL_CQZ;
				}

				// Early exit if all fields are populated
				if (!empty($result['name']) && !empty($result['qra']) && !empty($result['qth']) &&
					!empty($result['iota']) && !empty($result['email']) && !empty($result['qslvia']) &&
					!empty($result['state']) && !empty($result['us_county']) &&
					!empty($result['ituz']) && !empty($result['cqz'])) {
					break;
				}
			}
		}

		return $result;
	}

	/* Return QSO Info */
	function qso_info($id) {
		if ($this->check_qso_is_accessible($id)) {
			$this->db->where('COL_PRIMARY_KEY', $id);
			$this->db->join('station_profile', 'station_profile.station_id = ' . $this->config->item('table_name') . '.station_id');
			$this->db->join('dxcc_entities', $this->config->item('table_name') . '.col_dxcc = dxcc_entities.adif', 'left');
			$this->db->join('lotw_users', 'lotw_users.callsign = ' . $this->config->item('table_name') . '.col_call', 'left outer');

			return $this->db->get($this->config->item('table_name'));
		} else {
			return;
		}
	}


	// Set Paper to received
	function paperqsl_update($qso_id, $method) {
		if ($this->check_qso_is_accessible($qso_id)) {

			$data = array(
				'COL_QSLRDATE' => date('Y-m-d H:i:s'),
				'COL_QSL_RCVD' => 'Y',
				'COL_QSL_RCVD_VIA' => $method
			);

			$this->db->where('COL_PRIMARY_KEY', $qso_id);
			$this->db->where('COL_QSL_RCVD !=', 'Y');

			$this->db->update($this->config->item('table_name'), $data);
			if ($this->db->affected_rows()>0) {	// Only set to modified if REALLY modified
				$this->set_qrzcom_modified($qso_id);
				$this->set_clublog_modified($qso_id);
			}

		} else {
			return;
		}
	}


	// Set Paper to sent
	function paperqsl_update_sent($qso_id, $method) {
		if ($this->check_qso_is_accessible($qso_id)) {
			if ($method != '') {
				$data = array(
					'COL_QSLSDATE' => date('Y-m-d H:i:s'),
					'COL_QSL_SENT' => 'Y',
					'COL_QSL_SENT_VIA' => $method
				);
			} else {
				$data = array(
					'COL_QSLSDATE' => date('Y-m-d H:i:s'),
					'COL_QSL_SENT' => 'Y'
				);
			}

			$this->db->where('COL_PRIMARY_KEY', $qso_id);
			$this->db->where('COL_QSL_SENT !=', 'Y');

			$this->db->update($this->config->item('table_name'), $data);

			if ($this->db->affected_rows()>0) {	// Only set to modified if REALLY modified
				$this->set_qrzcom_modified($qso_id);
				$this->set_clublog_modified($qso_id);
			}
		} else {
			return;
		}
	}


	// Set Paper to requested
	function paperqsl_requested($qso_id, $method) {
		if ($this->check_qso_is_accessible($qso_id)) {

			$data = array(
				'COL_QSLSDATE' => date('Y-m-d H:i:s'),
				'COL_QSL_SENT' => 'R',
				'COL_QSL_SENT_VIA' => $method
			);

			$this->db->where('COL_PRIMARY_KEY', $qso_id);
			$this->db->group_start();
			$this->db->where('COL_QSL_SENT !=','R');
			$this->db->or_where('COL_QSL_SENT_VIA !=', $method);
			$this->db->group_end();

			$this->db->update($this->config->item('table_name'), $data);

			if ($this->db->affected_rows()>0) {	// Only set to modified if REALLY modified
				$this->set_qrzcom_modified($qso_id);
				$this->set_clublog_modified($qso_id);
			}
		} else {
			return;
		}
	}


	function paperqsl_ignore($qso_id, $method) {
		if ($this->check_qso_is_accessible($qso_id)) {

			$data = array(
				'COL_QSLSDATE' => date('Y-m-d H:i:s'),
				'COL_QSL_SENT' => 'I'
			);

			$this->db->where('COL_PRIMARY_KEY', $qso_id);
			$this->db->where('COL_QSL_SENT !=', 'I');

			$this->db->update($this->config->item('table_name'), $data);

			if ($this->db->affected_rows()>0) {	// Only set to modified if REALLY modified
				$this->set_qrzcom_modified($qso_id);
				$this->set_clublog_modified($qso_id);
			}
		} else {
			return;
		}
	}

	function get_qsos_for_printing($station_id2 = null) {
		$binding = [];
		$this->load->model('stations');
		$station_id = $this->stations->find_active();

		$sql = 'SELECT
		  STATION_CALLSIGN,
		  COL_PRIMARY_KEY,
		  COL_CALL,
		  COL_QSL_VIA,
		  COL_TIME_ON,
		  COL_MODE,
		  COL_SUBMODE,
		  COL_FREQ,
		  UPPER(COL_BAND) as COL_BAND,
		  COL_RST_SENT,
		  COL_SAT_NAME,
		  COL_SAT_MODE,
		  COL_PROP_MODE,
		  COL_QSL_RCVD,
		  COL_GRIDSQUARE,
		  COL_MY_GRIDSQUARE,
		  COL_COMMENT,
		  (select adif from dxcc_prefixes where  (CASE WHEN COL_QSL_VIA != \'\' THEN COL_QSL_VIA ELSE COL_CALL END) like concat(dxcc_prefixes.`call`,\'%\') order by end limit 1) as ADIF,
		  (select entity from dxcc_prefixes where  (CASE WHEN COL_QSL_VIA != \'\' THEN COL_QSL_VIA ELSE COL_CALL END) like concat(dxcc_prefixes.`call`,\'%\') order by end limit 1) as ENTITY,
		  (CASE WHEN COL_QSL_VIA != \'\' THEN COL_QSL_VIA ELSE COL_CALL END) AS COL_ROUTING
		  FROM ' . $this->config->item('table_name') . ' thcv
		  join station_profile on thcv.station_id = station_profile.station_id
		  WHERE
		  COL_QSL_SENT in (\'R\', \'Q\')';

		if ($station_id2 == NULL) {
			$sql .= ' and thcv.station_id = ?';
			$binding[] = $station_id;
		} else if ($station_id2 != 'All') {
			$sql .= ' and thcv.station_id = ?';
			$binding[] = $station_id2;
		}

		// always filter user. this ensures that even if the station_id is from another user no inaccesible QSOs will be returned
		$sql .= ' and station_profile.user_id = ?';
		$binding[] = $this->session->userdata('user_id');

		$sql .= ' ORDER BY ADIF, COL_ROUTING';

		$query = $this->db->query($sql, $binding);
		return $query;
	}

	function get_qsos($num, $offset, $StationLocationsArray = null, $band = '', $map = false) {
		if ($StationLocationsArray == null) {
			$this->load->model('logbooks_model');
			$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));
		} else {
			$logbooks_locations_array = $StationLocationsArray;
		}

		if (empty($logbooks_locations_array)) {
			return array();
		}

		if (empty($logbooks_locations_array)) {
			return array();
		}

		// Load all satellites once for PHP-side join (much faster than SQL COALESCE)
		$satellites = [];
		$sat_query = $this->db->select('name, displayname')->get('satellite');
		foreach ($sat_query->result() as $sat) {
			$satellites[$sat->name] = $sat->displayname;
		}

		$binding = array();
		$sql = "SELECT qsos.*, station_profile.*, dxcc_entities.*, lotw_users.callsign, lotw_users.lastupload
			FROM ".$this->config->item('table_name')." qsos
			JOIN `station_profile` ON `station_profile`.`station_id` = qsos.`station_id`
			LEFT JOIN `dxcc_entities` ON qsos.`col_dxcc` = `dxcc_entities`.`adif`
			LEFT OUTER JOIN `lotw_users` ON `lotw_users`.`callsign` = qsos.`col_call`
			WHERE 1=1";
		if ($band != '') {
			if ($band == 'SAT') {
				$sql .= " AND qsos.`col_prop_mode` = 'SAT'";
			} else {
				$sql .= " AND qsos.`col_prop_mode` != 'SAT' AND qsos.`col_band` = ?";
				$binding[] = $band;
			}
		}
		$sql .= " AND qsos.`station_id` IN ?
			ORDER BY qsos.`COL_TIME_ON` DESC, qsos.`COL_PRIMARY_KEY` DESC";
		$binding[] = $logbooks_locations_array;
		if ($num) {
			$sql .= " LIMIT ?";
			$binding[] = (int) $num;
		}
		if ($offset) {
			$sql .= " OFFSET ?";
			$binding[] = (int) $offset;
		}
		$sql .= ";";
		$query = $this->db->query($sql, $binding);

		// Add satellite data via PHP-side join (much faster than SQL COALESCE join)
		$results = $query->result();
		foreach ($results as &$row) {
			$row->sat_name = $row->COL_SAT_NAME ?? null;
			$row->sat_displayname = null;
			if (!empty($row->COL_SAT_NAME) && isset($satellites[$row->COL_SAT_NAME])) {
				$row->sat_displayname = $satellites[$row->COL_SAT_NAME];
			}
		}
		unset($row);

		// Apply map filter in PHP to ensure pagination works correctly
		// When $map is true, filter out QSOs without gridsquare data AFTER applying LIMIT/OFFSET
		if ($map == true) {
			$results = array_filter($results, function($row) {
				return !empty($row->COL_GRIDSQUARE) || !empty($row->COL_VUCC_GRIDS);
			});
			// Reverse array so that most recent QSOs get plotted on top of the map
			$results = array_reverse($results);
			// Re-index array after filtering
			$results = array_values($results);
		}

		// Return a query-like object with result() method for compatibility
		return new class($results) {
			private $data;

			public function __construct($data) {
				$this->data = $data;
			}

			public function result() {
				return $this->data;
			}

			public function num_rows() {
				return count($this->data);
			}

			public function num_fields() {
				return empty($this->data) ? 0 : count(get_object_vars($this->data[0]));
			}
		};
	}

	// Shared WHERE builder for the REST API v2 QSO endpoint. Produces one filter
	// clause used by BOTH get_qsos_filtered() (the paginated fetch) and
	// count_qsos_filtered() (the total), so the list and its `total` can never
	// diverge. Every column is referenced through the `qsos` alias. Bindings are
	// appended in placeholder order.
	//
	// $filters keys, all optional but for station_ids; an absent or empty value
	// means "do not filter on this":
	//   station_ids  int[]   station-location ids (already ownership-checked)
	//   callsign     string  exact match on COL_CALL
	//   dxcc_id      string  exact match on COL_DXCC
	//   band         string  'SAT' or a COL_BAND value
	//   mode         string  a COL_MODE or COL_SUBMODE value
	//   qsl_filter   array   any of lotw|qsl|eqsl|clublog (OR-combined)
	//   since_id     int     COL_PRIMARY_KEY > since_id
	//   qso_since    string  'Y-m-d' floor on COL_TIME_ON
	//   qso_until    string  'Y-m-d' ceiling on COL_TIME_ON
	//   operator     string  restrict to that COL_OPERATOR
	//
	// Unknown keys are ignored, so a caller can hand in its whole filter set even
	// when part of it is consumed elsewhere (see count_confirmations_filtered()).
	private function _qso_v2_filter_where($filters, &$bindings) {
		$where = " WHERE qsos.`station_id` IN ?";
		$bindings[] = $filters['station_ids'];

		// Clubstation members below officer level only ever see their own QSOs.
		// Compared uppercased, the same way the ADIF export filters it.
		if (($filters['operator'] ?? '') !== '') {
			$where .= " AND upper(qsos.`COL_OPERATOR`) = ?";
			$bindings[] = strtoupper($filters['operator']);
		}

		if (($filters['callsign'] ?? '') !== '') {
			$where .= " AND qsos.`COL_CALL` = ?";
			$bindings[] = strtoupper($filters['callsign']);
		}

		if (($filters['dxcc_id'] ?? null) !== null) {
			$where .= " AND qsos.`COL_DXCC` = ?";
			$bindings[] = $filters['dxcc_id'];
		}

		if ((int) ($filters['since_id'] ?? 0) > 0) {
			$where .= " AND qsos.`COL_PRIMARY_KEY` > ?";
			$bindings[] = (int) $filters['since_id'];
		}

		// Date-only floor on the QSO time, inclusive of the whole given day.
		if (($filters['qso_since'] ?? '') !== '') {
			$where .= " AND qsos.`COL_TIME_ON` >= ?";
			$bindings[] = $filters['qso_since'] . ' 00:00:00';
		}

		// Same for the upper bound: the given day still counts in full.
		if (($filters['qso_until'] ?? '') !== '') {
			$where .= " AND qsos.`COL_TIME_ON` <= ?";
			$bindings[] = $filters['qso_until'] . ' 23:59:59';
		}

		if (($filters['band'] ?? '') !== '') {
			if ($filters['band'] === 'SAT') {
				$where .= " AND qsos.`col_prop_mode` = 'SAT'";
			} else {
				$where .= " AND qsos.`col_prop_mode` != 'SAT' AND qsos.`col_band` = ?";
				$bindings[] = $filters['band'];
			}
		}

		// Match either the main mode or the submode, so e.g. mode=FT8 finds both
		// QSOs stored as COL_MODE=FT8 and as COL_MODE=MFSK/COL_SUBMODE=FT8.
		if (($filters['mode'] ?? '') !== '') {
			$where .= " AND (qsos.`col_mode` = ? OR qsos.`col_submode` = ?)";
			$bindings[] = $filters['mode'];
			$bindings[] = $filters['mode'];
		}

		if (!empty($filters['qsl_filter'])) {
			$clauses = [];
			foreach ($filters['qsl_filter'] as $method) {
				if (isset(self::CONFIRMATION_COLUMNS[$method])) {
					$clauses[] = "qsos.`" . self::CONFIRMATION_COLUMNS[$method]['rcvd'] . "` = 'Y'";
				}
			}
			if (!empty($clauses)) {
				$where .= " AND (" . implode(" OR ", $clauses) . ")";
			}
		}

		return $where;
	}

	// Fetch a page of QSOs for the REST API v2 QSO endpoint. Returns rows with
	// the full COL_* plus station_profile columns, so the same result set can be
	// rendered as JSON or as ADIF (via AdifHelper). $order is 'id_asc' (ascending
	// primary key, for incremental ADIF sync) or 'time_desc' (newest first, for
	// browsing). $filters is the set documented at _qso_v2_filter_where() and is
	// shared verbatim with count_qsos_filtered().
	function get_qsos_filtered($filters, $order = 'time_desc', $limit = 50, $offset = 0) {
		if (empty($filters['station_ids'])) {
			return $this->db->query("SELECT * FROM " . $this->config->item('table_name') . " WHERE 1=0");
		}

		$tbl = $this->config->item('table_name');
		$bindings = [];
		$where = $this->_qso_v2_filter_where($filters, $bindings);

		$sql = "SELECT qsos.*, station_profile.*, dxcc_entities.name AS station_country
			FROM {$tbl} qsos
			JOIN station_profile ON station_profile.station_id = qsos.station_id
			LEFT OUTER JOIN dxcc_entities ON station_profile.station_dxcc = dxcc_entities.adif"
			. $where;

		$sql .= ($order === 'id_asc')
			? " ORDER BY qsos.`COL_PRIMARY_KEY` ASC"
			: " ORDER BY qsos.`COL_TIME_ON` DESC, qsos.`COL_PRIMARY_KEY` DESC";

		$sql .= " LIMIT ? OFFSET ?";
		$bindings[] = (int) $limit;
		$bindings[] = (int) $offset;

		return $this->db->query($sql, $bindings);
	}

	// Count QSOs for the REST API v2 QSO endpoint, using the exact same filter as
	// get_qsos_filtered() so `total` matches the paginated result set.
	function count_qsos_filtered($filters) {
		if (empty($filters['station_ids'])) {
			return 0;
		}

		$bindings = [];
		$where = $this->_qso_v2_filter_where($filters, $bindings);
		$sql = "SELECT COUNT(*) AS cnt FROM " . $this->config->item('table_name') . " qsos" . $where;

		return (int) $this->db->query($sql, $bindings)->row()->cnt;
	}

	// Build the conditional-count SELECT list for the confirmation statistics,
	// one column per requested type plus a combined "total". Same idiom as
	// Stats::modeBandQsl(), but with an optional received-date floor.
	//
	// $since belongs inside the CASE, not in the WHERE: a WHERE clause on one
	// type's date column would also suppress the rows counted for every other
	// type, which is not what "confirmations received since X" means.
	private function _confirmation_count_columns($types, $since, &$bindings) {
		// Base the counters on the number of QSOs they were drawn from, otherwise
		// a bare "36 LoTW" says nothing about how much is still unconfirmed.
		$columns = ["count(*) as `qsos`"];
		$any = [];

		foreach ($types as $type) {
			$cols = self::CONFIRMATION_COLUMNS[$type] ?? null;
			if ($cols === null) {
				continue;
			}

			$clause = "qsos.`{$cols['rcvd']}` = 'Y'";
			if ($since !== '') {
				$clause .= " AND qsos.`{$cols['date']}` >= ?";
			}

			$columns[] = "count(case when {$clause} then 1 end) as `{$type}`";
			if ($since !== '') {
				$bindings[] = $since;
			}
			$any[] = $clause;
		}

		// QSOs confirmed by at least one requested type. Deliberately not the sum
		// of the per-type counts: a QSO confirmed via both LoTW and eQSL is one
		// confirmed QSO, not two.
		if (!empty($any)) {
			$columns[] = "count(case when (" . implode(" OR ", $any) . ") then 1 end) as `confirmed`";
			if ($since !== '') {
				foreach ($any as $unused) {
					$bindings[] = $since;
				}
			}
		}

		return $columns;
	}

	// Confirmation counts per QSL type for the REST API v2 statistic endpoint.
	// Reuses the QSO v2 filter (station scope, band incl. the SAT special case,
	// mode incl. submode, qso_since/qso_until) and adds per-type received-date
	// filtering.
	//
	// $filters carries the QSO filters from _qso_v2_filter_where() plus two keys
	// only this counter knows:
	//   types  string[]  subset of the CONFIRMATION_COLUMNS keys
	//   since  string    'Y-m-d', matched against each type's own date column
	//
	// $group_by is '' for grand totals, else 'band' or 'mode'.
	//
	// Returns an assoc array of counts when ungrouped, else a list of rows each
	// carrying the group key plus the same counts.
	function count_confirmations_filtered($filters, $group_by = '') {
		$types = array_values(array_intersect($filters['types'] ?? [], array_keys(self::CONFIRMATION_COLUMNS)));

		if (empty($filters['station_ids']) || empty($types)) {
			if ($group_by !== '') {
				return [];
			}
			return array_fill_keys(array_merge(['qsos'], $types, ['confirmed']), 0);
		}

		// Select bindings are consumed before the WHERE bindings, so the count
		// columns must be built first.
		$bindings = [];
		$columns = $this->_confirmation_count_columns($types, $filters['since'] ?? '', $bindings);

		// Whitelisted grouping expressions — never interpolate caller input here.
		// The mode key prefers the submode so e.g. FT8 does not vanish into MFSK,
		// mirroring the double match in _qso_v2_filter_where().
		$group_exprs = [
			'band' => "lower(qsos.`col_band`)",
			'mode' => "coalesce(nullif(qsos.`col_submode`, ''), qsos.`col_mode`)",
		];
		$group_expr = $group_exprs[$group_by] ?? null;
		if ($group_expr !== null) {
			array_unshift($columns, "{$group_expr} as `{$group_by}`");
		}

		$where = $this->_qso_v2_filter_where($filters, $bindings);

		$sql = "SELECT " . implode(", ", $columns)
			. " FROM " . $this->config->item('table_name') . " qsos"
			. $where;

		if ($group_expr !== null) {
			// No HAVING: a group with QSOs but no confirmations is exactly the gap
			// worth seeing, and dropping it would break the invariant that the
			// breakdown columns sum back to the grand totals.
			$sql .= " GROUP BY {$group_expr} ORDER BY `confirmed` DESC, `qsos` DESC";
		}

		$query = $this->db->query($sql, $bindings);

		if ($group_expr !== null) {
			return $query->result_array();
		}

		return $query->row_array() ?: array_fill_keys(array_merge(['qsos'], $types, ['confirmed']), 0);
	}

	// Per-(QSO, confirmation-type) row list for the REST API v2 confirmation
	// endpoint. The API counterpart to the web UI's Confirmations page
	// (Qsl_model::getConfirmations): a UNION ALL across the requested types, so
	// a QSO confirmed via both LoTW and eQSL appears as two rows. Each part
	// reuses the shared QSO v2 filter (_qso_v2_filter_where: station scope,
	// band incl. SAT, mode/submode, callsign, qso dates, operator) and adds
	// the type's own rcvd='Y' flag plus an optional received-date floor.
	//
	// Unlike count_confirmations_filtered(), which counts QSOs, this counts
	// pairs: a multi-confirmed QSO contributes one row per type, not one.
	//
	// $filters is the set documented at _qso_v2_filter_where() plus:
	//   types  string[]  subset of CONFIRMATION_COLUMNS keys
	//   since  string    'Y-m-d', matched against each type's own date column
	function get_confirmations_list($filters, $limit, $offset) {
		$types = array_values(array_intersect($filters['types'] ?? [], array_keys(self::CONFIRMATION_COLUMNS)));
		if (empty($filters['station_ids']) || empty($types)) {
			return $this->db->query("SELECT * FROM " . $this->config->item('table_name') . " WHERE 1=0");
		}

		$tbl   = $this->config->item('table_name');
		$since = $filters['since'] ?? '';
		$parts   = [];
		$bindings = [];

		foreach ($types as $type) {
			$cols  = self::CONFIRMATION_COLUMNS[$type];
			$label = self::CONFIRMATION_TYPE_LABELS[$type];

			// Each UNION arm needs its own bindings (incl. the IN ? array), so
			// _qso_v2_filter_where writes into a per-arm buffer we then append
			// in order to the query-wide bindings - placeholder order must
			// follow SQL order, and the arms are concatenated in $types order.
			$part_bindings = [];
			$where = $this->_qso_v2_filter_where($filters, $part_bindings);
			$where .= " AND qsos.`" . $cols['rcvd'] . "` = 'Y'";
			if ($since !== '') {
				$where .= " AND qsos.`" . $cols['date'] . "` >= ?";
				$part_bindings[] = $since;
			}

			$parts[] = "SELECT qsos.`COL_PRIMARY_KEY` AS qso_id, qsos.`COL_CALL` AS callsign,"
				. " qsos.`COL_TIME_ON` AS qso_date, qsos.`COL_MODE` AS mode,"
				. " qsos.`COL_SUBMODE` AS submode, qsos.`COL_BAND` AS band,"
				. " qsos.`COL_GRIDSQUARE` AS gridsquare, qsos.`COL_VUCC_GRIDS` AS vucc_grids,"
				. " qsos.`COL_SAT_NAME` AS sat_name, qsos.`COL_SAT_MODE` AS sat_mode,"
				. " qsos.`" . $cols['date'] . "` AS confirmation_date,"
				. " '" . $label . "' AS type"
				. " FROM " . $tbl . " qsos"
				. $where;

			foreach ($part_bindings as $b) {
				$bindings[] = $b;
			}
		}

		$sql = "SELECT * FROM (" . implode(" UNION ALL ", $parts) . ") AS unioned_results"
			. " ORDER BY confirmation_date DESC, qso_id DESC"
			. " LIMIT ? OFFSET ?";
		$bindings[] = (int) $limit;
		$bindings[] = (int) $offset;

		return $this->db->query($sql, $bindings);
	}

	// Count of (QSO, confirmation-type) pairs across all pages for the same
	// filter used by get_confirmations_list(), so the pagination `total`
	// matches the listed rows. Same UNION ALL shape, reduced to a count.
	function count_confirmations_list($filters) {
		$types = array_values(array_intersect($filters['types'] ?? [], array_keys(self::CONFIRMATION_COLUMNS)));
		if (empty($filters['station_ids']) || empty($types)) {
			return 0;
		}

		$tbl   = $this->config->item('table_name');
		$since = $filters['since'] ?? '';
		$parts   = [];
		$bindings = [];

		foreach ($types as $type) {
			$cols = self::CONFIRMATION_COLUMNS[$type];

			$part_bindings = [];
			$where = $this->_qso_v2_filter_where($filters, $part_bindings);
			$where .= " AND qsos.`" . $cols['rcvd'] . "` = 'Y'";
			if ($since !== '') {
				$where .= " AND qsos.`" . $cols['date'] . "` >= ?";
				$part_bindings[] = $since;
			}

			$parts[] = "SELECT 1 FROM " . $tbl . " qsos" . $where;

			foreach ($part_bindings as $b) {
				$bindings[] = $b;
			}
		}

		$sql = "SELECT COUNT(*) AS cnt FROM (" . implode(" UNION ALL ", $parts) . ") AS unioned_results";
		return (int) $this->db->query($sql, $bindings)->row()->cnt;
	}

	function get_qso($id, $trusted = false) {
		if ($trusted || ($this->check_qso_is_accessible($id))) {
			$this->db->select($this->config->item('table_name') . '.*, station_profile.*, dxcc_entities.*, coalesce(dxcc_entities_2.name, "- NONE -") as station_country, dxcc_entities_2.end as station_end, eQSL_images.image_file as eqsl_image_file, lotw_users.callsign as lotwuser, lotw_users.lastupload, primary_subdivisions.subdivision, satellite.displayname AS sat_displayname, coalesce(contest.name, COL_CONTEST_ID) AS contestname');
			$this->db->from($this->config->item('table_name'));
			$this->db->join('dxcc_entities', $this->config->item('table_name') . '.col_dxcc = dxcc_entities.adif', 'left');
			$this->db->join('station_profile', 'station_profile.station_id = ' . $this->config->item('table_name') . '.station_id', 'left');
			$this->db->join('dxcc_entities as dxcc_entities_2', 'station_profile.station_dxcc = dxcc_entities_2.adif', 'left outer');
			$this->db->join('eQSL_images', $this->config->item('table_name') . '.COL_PRIMARY_KEY = eQSL_images.qso_id', 'left outer');
			$this->db->join('lotw_users', $this->config->item('table_name') . '.COL_CALL = lotw_users.callsign', 'left outer');
			$this->db->join('primary_subdivisions', $this->config->item('table_name') . '.COL_DXCC = primary_subdivisions.adif AND ' . $this->config->item('table_name') . '.COL_STATE = primary_subdivisions.state', 'left outer');
			$this->db->join('satellite', $this->config->item('table_name') . '.COL_SAT_NAME = satellite.name', 'left outer');
			$this->db->join('contest', $this->config->item('table_name') . '.COL_CONTEST_ID = contest.adifname', 'left outer');
			$this->db->where('COL_PRIMARY_KEY', $id);
			$this->db->limit(1);

			return $this->db->get();
		} else {
			return;
		}
	}

	/*
     * Function returns the QSOs from the logbook, which have not been either marked as uploaded to hrdlog, or has been modified with an edit
     */
	function get_hrdlog_qsos($station_id) {
		$binding = [];
		$sql = 'select *, dxcc_entities.name as station_country from ' . $this->config->item('table_name') . ' thcv ' .
			' left join station_profile on thcv.station_id = station_profile.station_id' .
			' left outer join dxcc_entities on thcv.col_my_dxcc = dxcc_entities.adif' .
			' where thcv.station_id = ?' .
			' and station_profile.hrdlogrealtime>=0
			  and (COL_HRDLOG_QSO_UPLOAD_STATUS is NULL
		  or COL_HRDLOG_QSO_UPLOAD_STATUS = ""
		  or COL_HRDLOG_QSO_UPLOAD_STATUS = "M"
		  or COL_HRDLOG_QSO_UPLOAD_STATUS = "N")';
		$binding[] = $station_id;

		$query = $this->db->query($sql, $binding);
		return $query;
	}

	/*
     * Function returns the QSOs from the logbook, which have not been either marked as uploaded to qrz, or has been modified with an edit
     */
	function get_qrz_qsos($station_id, $trusted = false) {
		$binding = [];
		$this->load->model('stations');
		if ((!$trusted) && (!$this->stations->check_station_is_accessible($station_id))) {
			return;
		}
		$sql = 'select *, dxcc_entities.name as station_country from ' . $this->config->item('table_name') . ' thcv ' .
			' left join station_profile on thcv.station_id = station_profile.station_id' .
			' left outer join dxcc_entities on thcv.col_my_dxcc = dxcc_entities.adif' .
			' where thcv.station_id = ?' .
			' and (COL_QRZCOM_QSO_UPLOAD_STATUS is NULL
		  or COL_QRZCOM_QSO_UPLOAD_STATUS = ""
		  or COL_QRZCOM_QSO_UPLOAD_STATUS = "M"
		  or COL_QRZCOM_QSO_UPLOAD_STATUS = "N")';
		$binding[] = $station_id;

		$query = $this->db->query($sql, $binding);
		return $query;
	}

	/**
	 * Generic function to set the QRZ.com Upload status to 'modified'
	 *
	 * @param int $qso_id  the QSO primary key (COL_PRIMARY_KEY)
	 */

	function set_qrzcom_modified($qso_id) {
		$this->set_modified_status($qso_id, 'COL_QRZCOM_QSO_UPLOAD_STATUS');
	}

	/**
	 * A station location with its DXCC entity name as station_country, cached
	 * per request (the ADIF import asks for the same station once per QSO).
	 *
	 * @param int $station_id station_profile id
	 * @return array|null The station_profile row, or null if there is none.
	 */
	public function station_row($station_id) {
		if (!(array_key_exists($station_id, $this->station_result))) {
			$this->db->select('station_profile.*, dxcc_entities.name as station_country');
			$this->db->where('station_id', $station_id);
			$this->db->join('dxcc_entities', 'station_profile.station_dxcc = dxcc_entities.adif', 'left outer');
			$this->station_result[$station_id] = $this->db->get('station_profile');
		}
		if ($this->station_result[$station_id]->num_rows() == 0) {
			return null;
		}
		return $this->station_result[$station_id]->row_array();
	}

	/**
	 * The QSO columns a station location sets (my grid or VUCC grids, city,
	 * references, DXCC, country, county, zones, station callsign), the same for
	 * an imported QSO and one moved to the station.
	 *
	 * @param array $row A station_row() result.
	 * @return array COL_* => value
	 */
	public function station_qso_fields($row) {
		$data = [];
		if (strpos(trim($row['station_gridsquare']), ',') !== false) {
			$data['COL_MY_VUCC_GRIDS'] = strtoupper(trim($row['station_gridsquare']));
		} else {
			$data['COL_MY_GRIDSQUARE'] = strtoupper(trim($row['station_gridsquare']));
		}

		$data['COL_MY_CITY'] = trim($row['station_city']);
		$data['COL_MY_IOTA'] = strtoupper(trim($row['station_iota'] ?? ''));
		$data['COL_MY_SOTA_REF'] = strtoupper(trim($row['station_sota'] ?? ''));
		$data['COL_MY_WWFF_REF'] = strtoupper(trim($row['station_wwff'] ?? ''));
		$data['COL_MY_POTA_REF'] = strtoupper(trim($row['station_pota'] ?? ''));
		$data['COL_MY_SIG'] = strtoupper(trim($row['station_sig'] ?? ''));
		$data['COL_MY_SIG_INFO'] = strtoupper(trim($row['station_sig_info'] ?? ''));

		$data['COL_STATION_CALLSIGN'] = strtoupper(trim($row['station_callsign'] ?? ''));
		$data['COL_MY_DXCC'] = strtoupper(trim($row['station_dxcc'] ?? ''));
		$data['COL_MY_COUNTRY'] = strtoupper(trim($row['station_country'] ?? ''));
		$data['COL_MY_CNTY'] = strtoupper(trim($row['station_cnty'] ?? ''));
		$data['COL_MY_CQ_ZONE'] = strtoupper(trim($row['station_cq'] ?? ''));
		$data['COL_MY_ITU_ZONE'] = strtoupper(trim($row['station_itu'] ?? ''));
		return $data;
	}

	/**
	 * The columns a QSO moved to another station location gets: the location's
	 * station_qso_fields(), the other of my grid / my VUCC grids cleared, and the
	 * distance measured from the new grid when the other station's grid is known.
	 *
	 * @param array       $station  station_row() of the new location.
	 * @param string|null $their    The other station's gridsquare or VUCC grids.
	 * @param string|null $ant_path ADIF ANT_PATH of the QSO.
	 * @return array COL_* => value
	 */
	public function station_move_fields($station, $their, $ant_path = null) {
		$fields = $this->station_qso_fields($station);
		if (array_key_exists('COL_MY_VUCC_GRIDS', $fields)) {
			$fields['COL_MY_GRIDSQUARE'] = '';
		} else {
			$fields['COL_MY_VUCC_GRIDS'] = '';
		}
		if (trim((string) $their) !== '') {
			$this->load->is_loaded('Qra') ?: $this->load->library('Qra');
			$fields['COL_DISTANCE'] = $this->qra->distance(strtoupper(trim($station['station_gridsquare'])), $their, 'K', $ant_path);
		}
		return $fields;
	}

	/**
	 * Set Club Log upload status to 'modified'.
	 *
	 * Club Log reacts to the exported confirmation fields and dates, not to
	 * paper routing metadata like QSL_*_VIA.
	 *
	 * @param int $qso_id  the QSO primary key (COL_PRIMARY_KEY)
	 */
	function set_clublog_modified($qso_id) {
		$this->set_modified_status($qso_id, 'COL_CLUBLOG_QSO_UPLOAD_STATUS');
	}

	/**
	 * Set a confirmation upload status to 'modified'.
	 *
	 * Only mark rows that were already uploaded before or were invalid.
	 *
	 * @param int $qso_id  the QSO primary key (COL_PRIMARY_KEY)
	 * @param string $column The status column to update.
	 */
	private function set_modified_status($qso_id, $column) {
		$data = array(
			$column => 'M'
		);

		$this->db->where('COL_PRIMARY_KEY', $qso_id);
		$this->db->group_start();
		$this->db->where($column, 'Y');
		$this->db->or_where($column, 'I');
		$this->db->group_end();
		$this->db->update($this->config->item('table_name'), $data);
	}

	/**
	 * Detect whether an update changes anything relevant for Club Log beyond
	 * routing metadata.
	 *
	 * Routing fields like QSL_*_VIA do not count here, because Club Log does
	 * not use them for its confirmation state.
	 *
	 * @param object|null $current_row The current QSO row loaded from the DB.
	 * @param array $data The pending update payload.
	 * @return bool True when at least one non-routing field changed.
	 */
	private function has_non_routing_changes($current_row, $data) {
		if ($current_row === null) {
			return false;
		}

		$routing_columns = array(
			'COL_QSL_VIA',
			'COL_QSL_SENT_VIA',
			'COL_QSL_RCVD_VIA',
		);

		foreach ($data as $column => $value) {
			if (in_array($column, $routing_columns, true)) {
				continue;
			}

			$current_value = $current_row->$column ?? null;
			if ($current_value != $value) {
				return true;
			}
		}

		return false;
	}

	/*
     * Function returns the QSOs from the logbook, which have not been either marked as uploaded to webADIF
     */
	function get_webadif_qsos($station_id, $from = null, $to = null, $trusted = false) {
		$binding = [];
		$this->load->model('stations');
		if ((!$trusted) && (!$this->stations->check_station_is_accessible($station_id))) {
			return;
		}
		$sql = "
			SELECT qsos.*, station_profile.*, dxcc_entities.name as station_country
			FROM " . $this->config->item('table_name') . " qsos
			INNER JOIN station_profile ON qsos.station_id = station_profile.station_id
			LEFT JOIN dxcc_entities on qsos.col_my_dxcc = dxcc_entities.adif
			LEFT OUTER JOIN webadif ON qsos.COL_PRIMARY_KEY = webadif.qso_id
			WHERE qsos.station_id = ?
			AND qsos.COL_SAT_NAME = 'QO-100'
			AND webadif.upload_date IS NULL
		";
		$binding[] = $station_id;

		if ($from) {
			$from = DateTime::createFromFormat('Y-m-d', $from);
			if ($from === false) {
				return null;
			}
			$from = $from->format('Y-m-d');

			$sql .= "  AND qsos.COL_TIME_ON >= ?";
			$binding[] = $from;
		}
		if ($to) {
			$to = DateTime::createFromFormat('Y-m-d', $to);
			if ($to === false) {
				return null;
			}
			$to = $to->format('Y-m-d');

			$sql .= "  AND qsos.COL_TIME_ON <= ?";
			$binding[] = $to;
		}

		return $this->db->query($sql, $binding);
	}

	/*
     * Function returns all the station_id's with QRZ API Key's
     */
	function get_station_id_with_qrz_api() {
		$sql = 'select station_id, qrzapikey, qrzrealtime from station_profile
		  where coalesce(qrzapikey, "") <> ""';

		$query = $this->db->query($sql);

		$result = $query->result();

		if ($result) {
			return $result;
		} else {
			return null;
		}
	}

	/*
     * Function returns all the station_id's with HRDLOG Code
     */
	function get_station_id_with_hrdlog_code() {
		$sql = 'SELECT station_id, hrdlog_username, hrdlog_code, station_callsign
                FROM station_profile
                WHERE coalesce(hrdlog_username, "") <> ""
		AND hrdlogrealtime>=0
                AND coalesce(hrdlog_code, "") <> ""';

		$query = $this->db->query($sql);

		$result = $query->result();

		if ($result) {
			return $result;
		} else {
			return null;
		}
	}

	/*
     * Function returns all the station_id's with QRZ API Key's
     */
	function get_qrz_apikeys() {
		$sql = 'select GROUP_CONCAT(station_id) as station_ids, qrzapikey, user_id from station_profile
			where coalesce(qrzapikey, "") <> "" group by qrzapikey, user_id order by qrzapikey';

		$query = $this->db->query($sql);

		$result = $query->result();

		if ($result) {
			return $result;
		} else {
			return null;
		}
	}

	/*
     * Function returns all the station_id's with QRZ API Key's
     */
	function get_station_id_with_webadif_api() {
		$sql = "
			SELECT station_id, webadifapikey, webadifapiurl
			FROM station_profile
            WHERE COALESCE(webadifapikey, '') <> ''
              AND COALESCE(webadifapiurl, '') <> ''
		";

		$query = $this->db->query($sql);
		$result = $query->result();
		if ($result) {
			return $result;
		} else {
			return null;
		}
	}

	function get_last_qsos($num, $StationLocationsArray = null) {
		$binding = [];
		if ($StationLocationsArray == null) {
			$this->load->model('logbooks_model');
			$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));
		} else {
			$logbooks_locations_array = $StationLocationsArray;
		}

		if ($logbooks_locations_array) {
			$location_list = "'" . implode("','", $logbooks_locations_array) . "'";

			$sql = "SELECT * FROM ( SELECT * FROM " . $this->config->item('table_name') . "
			    WHERE station_id IN(" . $location_list . ")
			    ORDER BY col_time_on DESC, col_primary_key DESC
			    LIMIT ?) hrd
			    JOIN station_profile ON station_profile.station_id = hrd.station_id
			    LEFT JOIN dxcc_entities ON hrd.col_dxcc = dxcc_entities.adif
			    ORDER BY col_time_on DESC, col_primary_key DESC";
			$binding[] = $num * 1;
			$query = $this->db->query($sql, $binding);

			return $query;
		} else {
			return null;
		}
	}

	function check_if_callsign_cnfmd_in_logbook($callsign, $StationLocationsArray = null, $band = null, $mode = null) {

		if ($StationLocationsArray == null) {
			$this->load->model('logbooks_model');
			$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));
		} else {
			$logbooks_locations_array = $StationLocationsArray;
		}

		$user_default_confirmation = $this->session->userdata('user_default_confirmation');
		$extrawhere = '';
		if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'Q') !== false) {
			$extrawhere = "COL_QSL_RCVD='Y'";
		}
		if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'L') !== false) {
			if ($extrawhere != '') {
				$extrawhere .= " OR";
			}
			$extrawhere .= " COL_LOTW_QSL_RCVD='Y'";
		}
		if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'E') !== false) {
			if ($extrawhere != '') {
				$extrawhere .= " OR";
			}
			$extrawhere .= " COL_EQSL_QSL_RCVD='Y'";
		}

		if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'Z') !== false) {
			if ($extrawhere != '') {
				$extrawhere .= " OR";
			}
			$extrawhere .= " COL_QRZCOM_QSO_DOWNLOAD_STATUS='Y'";
		}
		if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'C') !== false) {
			if ($extrawhere != '') {
				$extrawhere .= " OR";
			}
			$extrawhere .= " COL_CLUBLOG_QSO_DOWNLOAD_STATUS='Y'";
		}


		$this->db->select('COL_CALL');
		$this->db->where_in('station_id', $logbooks_locations_array);
		$this->db->where('COL_CALL', $callsign);

		if (isset($mode)) {
			$this->db->where(" COL_MODE in ".$this->Modes->get_modes_from_qrgmode($mode,true));
		}

		$band = ($band == 'All') ? null : $band;
		if ($band != null && $band != 'SAT') {
			$this->db->where('COL_BAND', $band);
		} else if ($band == 'SAT') {
			// Where col_sat_name is not empty
			$this->db->where('COL_SAT_NAME !=', '');
		}
		if ($extrawhere != '') {
			$this->db->where('(' . $extrawhere . ')');
		} else {
			$this->db->where("1=0");
		}
		$this->db->limit('2');
		$query = $this->db->get($this->config->item('table_name'));

		return $query->num_rows();
	}

	function check_if_callsign_worked_in_logbook($callsign, $StationLocationsArray = null, $band = null, $mode = null) {

		if ($StationLocationsArray == null) {
			$this->load->model('logbooks_model');
			$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));
		} else {
			$logbooks_locations_array = $StationLocationsArray;
		}

		$this->db->select('COL_CALL');
		$this->db->where_in('station_id', $logbooks_locations_array);
		$this->db->where('COL_CALL', $callsign);

		if (isset($mode)) {
			$this->db->where(" COL_MODE in ".$this->Modes->get_modes_from_qrgmode($mode,true));
		}

		$band = ($band == 'All') ? null : $band;
		if ($band != null && $band != 'SAT') {
			$this->db->where('COL_BAND', $band);
		} else if ($band == 'SAT') {
			// Where col_sat_name is not empty
			$this->db->where('COL_SAT_NAME !=', '');
		}
		$this->db->limit('2');
		$query = $this->db->get($this->config->item('table_name'));

		return $query->num_rows();
	}

	function check_if_dxcc_worked_in_logbook($dxcc, $StationLocationsArray = null, $band = null, $mode = null) {

		if ($StationLocationsArray == null) {
			$this->load->model('logbooks_model');
			$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));
		} else {
			$logbooks_locations_array = $StationLocationsArray;
		}

		$this->db->select('COL_DXCC');
		$this->db->where_in('station_id', $logbooks_locations_array);
		$this->db->where('COL_DXCC', $dxcc);

		if (isset($mode)) {
			$this->db->where(" COL_MODE in ".$this->Modes->get_modes_from_qrgmode($mode,true));
		}

		$band = ($band == 'All') ? null : $band;
		if ($band != null && $band != 'SAT') {
			$this->db->where('COL_BAND', $band);
		} else if ($band == 'SAT') {
			// Where col_sat_name is not empty
			$this->db->where('COL_SAT_NAME !=', '');
		}
		$this->db->limit('2');

		$query = $this->db->get($this->config->item('table_name'));
		return $query->num_rows();
	}

	private function qsl_default_where($user_default_confirmation) {
		$extrawhere='';
		if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'Q') !== false) {
			$extrawhere = "COL_QSL_RCVD='Y'";
		}
		if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'L') !== false) {
			if ($extrawhere != '') {
				$extrawhere .= " OR";
			}
			$extrawhere .= " COL_LOTW_QSL_RCVD='Y'";
		}
		if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'E') !== false) {
			if ($extrawhere != '') {
				$extrawhere .= " OR";
			}
			$extrawhere .= " COL_EQSL_QSL_RCVD='Y'";
		}

		if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'Z') !== false) {
			if ($extrawhere != '') {
				$extrawhere .= " OR";
			}
			$extrawhere .= " COL_QRZCOM_QSO_DOWNLOAD_STATUS='Y'";
		}
		if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'C') !== false) {
			if ($extrawhere != '') {
				$extrawhere .= " OR";
			}
			$extrawhere .= " COL_CLUBLOG_QSO_DOWNLOAD_STATUS='Y'";
		}
		if ($extrawhere == '') {
			$extrawhere='1=0';	// No default_confirmations set? in that case everything is false
		}
		return $extrawhere;
	}

	// $operator: see call_lookup_result() - optional COL_OPERATOR restriction for
	// the REST API v2, no restriction by default.
	function check_if_dxcc_cnfmd_in_logbook_api($user_default_confirmation,$dxcc, $station_ids = null, $band = null, $mode = null, $operator = '') {
		$binding=[];
		if ($station_ids == null) {
			return [];
		}

		$extrawhere = $this->qsl_default_where($user_default_confirmation);

		$sql="SELECT count(1) as CNT from ".$this->config->item('table_name')." where station_id in (".$station_ids.") and (".$extrawhere.") and COL_DXCC=?";
		$binding[]=$dxcc;

		$band = ($band == 'All') ? null : $band;
		if ($band != null && $band != 'SAT') {
			$sql.=" AND COL_BAND = ?";
			$binding[]=$band;
		} else if ($band == 'SAT') {
			$sql.=" AND COL_PROP_MODE = ?";
			$binding[]=$band;
		}

		if ($mode != null) {
			$sql.=" AND COL_MODE = ?";
			$binding[]=$mode;
		}

		if ($operator !== null && $operator !== '') {
			$sql.=" AND upper(COL_OPERATOR) = ?";
			$binding[]=strtoupper($operator);
		}

		$query = $this->db->query($sql, $binding);
		$row = $query->row();
		if (isset($row)) {
			return ($row->CNT);
		} else {
			return 0;
		}
	}


	function check_if_dxcc_cnfmd_in_logbook($dxcc, $StationLocationsArray = null, $band = null, $mode = null) {

		if ($StationLocationsArray == null) {
			$this->load->model('logbooks_model');
			$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));
		} else {
			$logbooks_locations_array = $StationLocationsArray;
		}

		$user_default_confirmation = $this->session->userdata('user_default_confirmation');
		$extrawhere = '';
		if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'Q') !== false) {
			$extrawhere = "COL_QSL_RCVD='Y'";
		}
		if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'L') !== false) {
			if ($extrawhere != '') {
				$extrawhere .= " OR";
			}
			$extrawhere .= " COL_LOTW_QSL_RCVD='Y'";
		}
		if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'E') !== false) {
			if ($extrawhere != '') {
				$extrawhere .= " OR";
			}
			$extrawhere .= " COL_EQSL_QSL_RCVD='Y'";
		}

		if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'Z') !== false) {
			if ($extrawhere != '') {
				$extrawhere .= " OR";
			}
			$extrawhere .= " COL_QRZCOM_QSO_DOWNLOAD_STATUS='Y'";
		}
		if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'C') !== false) {
			if ($extrawhere != '') {
				$extrawhere .= " OR";
			}
			$extrawhere .= " COL_CLUBLOG_QSO_DOWNLOAD_STATUS='Y'";
		}


		$this->db->select('COL_DXCC');
		$this->db->where_in('station_id', $logbooks_locations_array);
		$this->db->where('COL_DXCC', $dxcc);

		if (isset($mode)) {
			$this->db->where(" COL_MODE in ".$this->Modes->get_modes_from_qrgmode($mode,true));
		}

		$band = ($band == 'All') ? null : $band;
		if ($band != null && $band != 'SAT') {
			$this->db->where('COL_BAND', $band);
		} else if ($band == 'SAT') {
			// Where col_sat_name is not empty
			$this->db->where('COL_SAT_NAME !=', '');
		}
		if ($extrawhere != '') {
			$this->db->where('(' . $extrawhere . ')');
		} else {
			$this->db->where("1=0");
		}
		$this->db->limit('2');

		$query = $this->db->get($this->config->item('table_name'));

		return $query->num_rows();
	}

	/**
	 * Get worked/confirmed status for multiple callsigns and DXCC entities
	 * using two batched, prepared queries instead of one query per value.
	 *
	 * Confirmation semantics match check_if_callsign_cnfmd_in_logbook() /
	 * check_if_dxcc_cnfmd_in_logbook() (qsl_default_where(), incl. the 1=0
	 * fallback when no default confirmations are set).
	 *
	 * @param array $callsigns List of callsigns to check against the log
	 * @param array $dxccs List of DXCC ADIF ids to check against the log
	 * @return array ['call' => [callsign => ['wked' => bool, 'cnfmd' => bool]],
	 *               'dxcc' => [adif => ['wked' => bool, 'cnfmd' => bool]]]
	 *               Absent key means not worked (wked/cnfmd both false).
	 */
	function get_status_batch($callsigns, $dxccs, $iotas = array()) {
		$result = ['call' => [], 'dxcc' => [], 'iota' => []];

		$this->load->model('logbooks_model');
		$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));

		if ($logbooks_locations_array[0] === -1) {
			return $result;
		}

		$extrawhere = $this->qsl_default_where($this->session->userdata('user_default_confirmation'));

		$table = $this->config->item('table_name');
		$loc_marks = implode(',', array_fill(0, count($logbooks_locations_array), '?'));

		if (!empty($callsigns)) {
			$call_marks = implode(',', array_fill(0, count($callsigns), '?'));
			$sql = "SELECT COL_CALL AS k, MAX(CASE WHEN (" . $extrawhere . ") THEN 1 ELSE 0 END) AS cnf"
				. " FROM " . $table
				. " WHERE station_id IN (" . $loc_marks . ") AND COL_CALL IN (" . $call_marks . ")"
				. " GROUP BY COL_CALL";
			foreach ($this->db->query($sql, array_merge($logbooks_locations_array, $callsigns))->result() as $row) {
				$result['call'][$row->k] = ['wked' => true, 'cnfmd' => $row->cnf == 1];
			}
		}

		if (!empty($dxccs)) {
			$dxcc_marks = implode(',', array_fill(0, count($dxccs), '?'));
			$sql = "SELECT COL_DXCC AS k, MAX(CASE WHEN (" . $extrawhere . ") THEN 1 ELSE 0 END) AS cnf"
				. " FROM " . $table
				. " WHERE station_id IN (" . $loc_marks . ") AND COL_DXCC IN (" . $dxcc_marks . ")"
				. " GROUP BY COL_DXCC";
			foreach ($this->db->query($sql, array_merge($logbooks_locations_array, $dxccs))->result() as $row) {
				$result['dxcc'][$row->k] = ['wked' => true, 'cnfmd' => $row->cnf == 1];
			}
		}

		if (!empty($iotas)) {
			$iotas = array_map('strtoupper', $iotas);
			$iota_marks = implode(',', array_fill(0, count($iotas), '?'));
			$sql = "SELECT UPPER(COL_IOTA) AS k, MAX(CASE WHEN (" . $extrawhere . ") THEN 1 ELSE 0 END) AS cnf"
				. " FROM " . $table
				. " WHERE station_id IN (" . $loc_marks . ") AND UPPER(COL_IOTA) IN (" . $iota_marks . ")"
				. " GROUP BY UPPER(COL_IOTA)";
			foreach ($this->db->query($sql, array_merge($logbooks_locations_array, $iotas))->result() as $row) {
				$result['iota'][$row->k] = ['wked' => true, 'cnfmd' => $row->cnf == 1];
			}
		}

		return $result;
	}

	/**
	 * Batch version - Get statuses for multiple spots in a single query
	 *
	 * @param array $spots Array of spots with callsign, dxcc_id, continent
	 * @param array $logbooks_locations_array Station IDs
	 * @param string $band Band filter
	 * @param string $mode Mode filter
	 * @return array Keyed by callsign with status arrays
	 */
	function get_batch_spot_statuses($spots, $logbooks_locations_array, $band = null, $mode = null) {
		if (empty($spots) || empty($logbooks_locations_array)) {
			return [];
		}

		// Load cache driver for file caching
		$cache_enabled = $this->config->item('enable_dxcluster_file_cache_worked') === true;

		// Cache TTL in seconds (15 minutes = 900 seconds)
		$cache_ttl = 900;

		// Initialize in-memory cache if not already done
		if (!isset($this->spot_status_cache)) {
			$this->spot_status_cache = [];
		}

		$user_default_confirmation = $this->session->userdata('user_default_confirmation');
		$qsl_where = $this->qsl_default_where($user_default_confirmation);

		// Collect unique callsigns, dxccs, continents (no need for band/mode maps)
		// Check cache for entire callsign (not per band/mode) for maximum reuse
		$callsigns = [];
		$dxccs = [];
		$continents = [];
		$statuses = [];

		// Build cache key with user_id, logbook_ids, and confirmation preference
		$user_id = $this->session->userdata('user_id');
		$logbook_ids_key = $this->dxclustercache->get_logbook_key($user_id, $logbooks_locations_array, $user_default_confirmation);
		$spots_by_callsign = []; // Group spots by callsign for processing

		foreach ($spots as $spot) {
			// Validate spot has required properties (must be non-empty)
			if (empty($spot->spotted) || empty($spot->dxcc_spotted->dxcc_id) || empty($spot->band) || empty($spot->mode)) {
				continue;
			}

			$callsign = $spot->spotted;
			$dxcc = $spot->dxcc_spotted->dxcc_id;
			$cont = $spot->dxcc_spotted->cont ?? '';

			// Collect unique callsigns/dxccs/continents - query once per unique value
			$callsigns[$callsign] = true;
			$dxccs[$dxcc] = true;
			$continents[$cont] = true;

			// Group spots by callsign for later processing
			if (!isset($spots_by_callsign[$callsign])) {
				$spots_by_callsign[$callsign] = [];
			}
			$spots_by_callsign[$callsign][] = $spot;
		}

		// Check cache for callsigns we've already queried (get ALL band/mode data once per callsign)
		// Priority: 1) In-memory cache, 2) File cache, 3) Database query
		$callsigns_to_query = [];
		$dxccs_to_query = [];
		$continents_to_query = [];

		foreach (array_keys($callsigns) as $callsign) {
			$cache_key = "{$logbook_ids_key}|call|{$callsign}";

			// Check in-memory cache first
			if (!array_key_exists($cache_key, $this->spot_status_cache)) {
				// Check file cache
				if ($cache_enabled) {
					$file_cache_key = $this->dxclustercache->get_worked_call_key($logbook_ids_key, $callsign);
					$cached_data = $this->cache->get($file_cache_key);
					if ($cached_data !== false) {
						// Load from file cache into in-memory cache
						$this->spot_status_cache[$cache_key] = $cached_data;
						continue;
					}
				}
				// Not in either cache, need to query
				$callsigns_to_query[$callsign] = true;
			}
		}

		foreach (array_keys($dxccs) as $dxcc) {
			$cache_key = "{$logbook_ids_key}|dxcc|{$dxcc}";

			if (!array_key_exists($cache_key, $this->spot_status_cache)) {
				if ($cache_enabled) {
					$file_cache_key = $this->dxclustercache->get_worked_dxcc_key($logbook_ids_key, $dxcc);
					$cached_data = $this->cache->get($file_cache_key);
					if ($cached_data !== false) {
						$this->spot_status_cache[$cache_key] = $cached_data;
						continue;
					}
				}
				$dxccs_to_query[$dxcc] = true;
			}
		}

		foreach (array_keys($continents) as $cont) {
			$cache_key = "{$logbook_ids_key}|cont|{$cont}";

			if (!array_key_exists($cache_key, $this->spot_status_cache)) {
				if ($cache_enabled) {
					$file_cache_key = $this->dxclustercache->get_worked_cont_key($logbook_ids_key, $cont);
					$cached_data = $this->cache->get($file_cache_key);
					if ($cached_data !== false) {
						$this->spot_status_cache[$cache_key] = $cached_data;
						continue;
					}
				}
				$continents_to_query[$cont] = true;
			}
		}

		// If everything is cached, skip queries and just map results
		if (empty($callsigns_to_query) && empty($dxccs_to_query) && empty($continents_to_query)) {
			// All data cached, map to spots
			foreach ($spots_by_callsign as $callsign => $callsign_spots) {
				foreach ($callsign_spots as $spot) {
					$statuses[$callsign] = $this->map_spot_status_from_cache($spot, $logbook_ids_key);
				}
			}
			return $statuses;
		}

		// Build placeholders for station IDs
		$station_ids_placeholders = implode(',', array_fill(0, count($logbooks_locations_array), '?'));

		// Query only uncached items - get ALL band/mode combinations
		$callsigns_array = array_keys($callsigns_to_query);
		$dxccs_array = array_keys($dxccs_to_query);
		$continents_array = array_keys($continents_to_query);

		// OPTIMIZATION: Use ONE query instead of two (worked + confirmed)
		$combined_queries = [];
		$bind_params = [];

		if (!empty($callsigns_array)) {
			$callsigns_placeholders = implode(',', array_fill(0, count($callsigns_array), '?'));
			// Single query with conditional aggregation for worked AND confirmed
			$combined_queries[] = "
				SELECT 'call' as type, COL_CALL as identifier, COL_BAND as band, COL_MODE as mode, 1 as worked, MAX(CASE WHEN ({$qsl_where}) THEN 1 ELSE 0 END) as confirmed
				FROM {$this->config->item('table_name')} FORCE INDEX (idx_HRD_COL_CALL_station_id)
				WHERE station_id IN ({$station_ids_placeholders})
				AND COL_CALL IN ({$callsigns_placeholders})
				GROUP BY COL_CALL, COL_BAND, COL_MODE
			";
			$bind_params = array_merge($bind_params, $logbooks_locations_array, $callsigns_array);
		}

		if (!empty($dxccs_array)) {
			$dxccs_placeholders = implode(',', array_fill(0, count($dxccs_array), '?'));
			$combined_queries[] = "
				SELECT 'dxcc' as type, COL_DXCC as identifier, COL_BAND as band, COL_MODE as mode, 1 as worked, MAX(CASE WHEN ({$qsl_where}) THEN 1 ELSE 0 END) as confirmed
				FROM {$this->config->item('table_name')} FORCE INDEX (idx_HRD_COL_DXCC_station_id)
				WHERE station_id IN ({$station_ids_placeholders})
				AND COL_DXCC IN ({$dxccs_placeholders})
				GROUP BY COL_DXCC, COL_BAND, COL_MODE
			";
			$bind_params = array_merge($bind_params, $logbooks_locations_array, $dxccs_array);
		}

		if (!empty($continents_array)) {
			$continents_placeholders = implode(',', array_fill(0, count($continents_array), '?'));
			$combined_queries[] = "
				SELECT 'cont' as type, COL_CONT as identifier, COL_BAND as band, COL_MODE as mode, 1 as worked, MAX(CASE WHEN ({$qsl_where}) THEN 1 ELSE 0 END) as confirmed
				FROM {$this->config->item('table_name')} FORCE INDEX (idx_HRD_station_id)
				WHERE station_id IN ({$station_ids_placeholders})
				AND COL_CONT IN ({$continents_placeholders})
				GROUP BY COL_CONT, COL_BAND, COL_MODE
			";
			$bind_params = array_merge($bind_params, $logbooks_locations_array, $continents_array);
		}

		if (empty($combined_queries)) {
			// Nothing to query, use cached data
			foreach ($spots_by_callsign as $callsign => $callsign_spots) {
				foreach ($callsign_spots as $spot) {
					$statuses[$callsign] = $this->map_spot_status_from_cache($spot, $logbook_ids_key);
				}
			}
			return $statuses;
		}

		$combined_sql = implode(' UNION ALL ', $combined_queries);
		$query = $this->db->query($combined_sql, $bind_params);
		$results = $query->result_array();

		// Build comprehensive cache structure: identifier => [band|mode => status]
		// Pre-allocate arrays to avoid repeated checks
		$call_data = [];
		$dxcc_data = [];
		$cont_data = [];

		// Pre-build mode mapping lookup table to avoid repeated function calls
		$mode_cache = [];

		// Process ALL results in one pass (worked AND confirmed combined)
		foreach ($results as $row) {
			$identifier = $row['identifier'];
			$band = $row['band'];
			$logbook_mode = $row['mode'];
			$worked = (bool)$row['worked'];
			$confirmed = (bool)$row['confirmed'];

			// Check mode cache first to avoid redundant conversions
			if (!isset($mode_cache[$logbook_mode])) {
				// Convert logbook mode to spot mode category (phone/cw/digi)
				$qrgmode = @$this->Modes->get_qrgmode_from_mode($logbook_mode);
				$qrgmode_lower = strtolower($qrgmode ?? '');

				// Check if qrgmode is valid (phone/cw/data/digi), otherwise use fallback
				if (!empty($qrgmode) && in_array($qrgmode_lower, ['phone', 'cw', 'data', 'digi'])) {
					$mode_cache[$logbook_mode] = ($qrgmode_lower === 'data') ? 'digi' : $qrgmode_lower;
				} else {
					// Fallback to hardcoded mapping
					$logbook_mode_upper = strtoupper($logbook_mode);
					if (in_array($logbook_mode_upper, ['SSB', 'FM', 'AM', 'PHONE'])) {
						$mode_cache[$logbook_mode] = 'phone';
					} elseif ($logbook_mode_upper === 'CW') {
						$mode_cache[$logbook_mode] = 'cw';
					} else {
						$mode_cache[$logbook_mode] = 'digi';
					}
				}
			}

			$mode_category = $mode_cache[$logbook_mode];
			$band_mode_key = $band . '|' . $mode_category;

			// Store in appropriate data structure
			if ($row['type'] === 'call') {
				if (!isset($call_data[$identifier])) {
					$call_data[$identifier] = [];
				}
				$call_data[$identifier][$band_mode_key] = [
					'worked' => $worked,
					'confirmed' => $confirmed
				];
			} elseif ($row['type'] === 'dxcc') {
				if (!isset($dxcc_data[$identifier])) {
					$dxcc_data[$identifier] = [];
				}
				$dxcc_data[$identifier][$band_mode_key] = [
					'worked' => $worked,
					'confirmed' => $confirmed
				];
			} elseif ($row['type'] === 'cont') {
				if (!isset($cont_data[$identifier])) {
					$cont_data[$identifier] = [];
				}
				$cont_data[$identifier][$band_mode_key] = [
					'worked' => $worked,
					'confirmed' => $confirmed
				];
			}
		}

		// Cache the complete data for each callsign/dxcc/continent (both in-memory and file)
		// OPTIMIZATION: Batch file cache writes if enabled to reduce I/O operations
		$file_cache_batch = [];

		// Store worked items with their band/mode data
		foreach ($call_data as $callsign => $data) {
			$cache_key = "{$logbook_ids_key}|call|{$callsign}";
			$this->spot_status_cache[$cache_key] = $data;

			if ($cache_enabled) {
				$file_cache_key = $this->dxclustercache->get_worked_call_key($logbook_ids_key, $callsign);
				$file_cache_batch[$file_cache_key] = $data;
			}
		}
		foreach ($dxcc_data as $dxcc => $data) {
			$cache_key = "{$logbook_ids_key}|dxcc|{$dxcc}";
			$this->spot_status_cache[$cache_key] = $data;

			if ($cache_enabled) {
				$file_cache_key = $this->dxclustercache->get_worked_dxcc_key($logbook_ids_key, $dxcc);
				$file_cache_batch[$file_cache_key] = $data;
			}
		}
		foreach ($cont_data as $cont => $data) {
			$cache_key = "{$logbook_ids_key}|cont|{$cont}";
			$this->spot_status_cache[$cache_key] = $data;

			if ($cache_enabled) {
				$file_cache_key = $this->dxclustercache->get_worked_cont_key($logbook_ids_key, $cont);
				$file_cache_batch[$file_cache_key] = $data;
			}
		}

		// Cache NOT WORKED items (negative results) - store empty arrays
		// This prevents redundant database queries for callsigns/dxccs/continents not in logbook
		foreach ($callsigns_array as $callsign) {
			if (!isset($call_data[$callsign])) {
				$cache_key = "{$logbook_ids_key}|call|{$callsign}";
				$this->spot_status_cache[$cache_key] = []; // Empty = not worked

				if ($cache_enabled) {
					$file_cache_key = $this->dxclustercache->get_worked_call_key($logbook_ids_key, $callsign);
					$file_cache_batch[$file_cache_key] = [];
				}
			}
		}
		foreach ($dxccs_array as $dxcc) {
			if (!isset($dxcc_data[$dxcc])) {
				$cache_key = "{$logbook_ids_key}|dxcc|{$dxcc}";
				$this->spot_status_cache[$cache_key] = [];

				if ($cache_enabled) {
					$file_cache_key = $this->dxclustercache->get_worked_dxcc_key($logbook_ids_key, $dxcc);
					$file_cache_batch[$file_cache_key] = [];
				}
			}
		}
		foreach ($continents_array as $cont) {
			if (!isset($cont_data[$cont])) {
				$cache_key = "{$logbook_ids_key}|cont|{$cont}";
				$this->spot_status_cache[$cache_key] = [];

				if ($cache_enabled) {
					$file_cache_key = $this->dxclustercache->get_worked_cont_key($logbook_ids_key, $cont);
					$file_cache_batch[$file_cache_key] = [];
				}
			}
		}

		if ($cache_enabled && !empty($file_cache_batch)) {
			foreach ($file_cache_batch as $key => $data) {
				$this->cache->save($key, $data, $cache_ttl);
			}
		}		// Now map all spots to their status using cached data (query results + previously cached)
		foreach ($spots_by_callsign as $callsign => $callsign_spots) {
			foreach ($callsign_spots as $spot) {
				$statuses[$callsign] = $this->map_spot_status_from_cache($spot, $logbook_ids_key);
			}
		}

		return $statuses;
	}

	/**
	 * Helper function to map spot status from cached data
	 */
	private function map_spot_status_from_cache($spot, $logbook_ids_key) {
		$callsign = $spot->spotted;
		$dxcc = $spot->dxcc_spotted->dxcc_id;
		$cont = $spot->dxcc_spotted->cont;
		$spot_band = ($spot->band == 'SAT') ? 'SAT' : $spot->band;
		$spot_mode = $spot->mode;

		$band_mode_key = $spot_band . '|' . $spot_mode;

		// Get cached data for this callsign/dxcc/continent
		$call_cache_key = "{$logbook_ids_key}|call|{$callsign}";
		$dxcc_cache_key = "{$logbook_ids_key}|dxcc|{$dxcc}";
		$cont_cache_key = "{$logbook_ids_key}|cont|{$cont}";

		$call_data = $this->spot_status_cache[$call_cache_key] ?? [];
		$dxcc_data = $this->spot_status_cache[$dxcc_cache_key] ?? [];
		$cont_data = $this->spot_status_cache[$cont_cache_key] ?? [];

		// Check if worked/confirmed on this specific band+mode
		$worked_call = isset($call_data[$band_mode_key]) && $call_data[$band_mode_key]['worked'];
		$cnfmd_call = isset($call_data[$band_mode_key]) && $call_data[$band_mode_key]['confirmed'];
		$worked_dxcc = isset($dxcc_data[$band_mode_key]) && $dxcc_data[$band_mode_key]['worked'];
		$cnfmd_dxcc = isset($dxcc_data[$band_mode_key]) && $dxcc_data[$band_mode_key]['confirmed'];
		$worked_cont = isset($cont_data[$band_mode_key]) && $cont_data[$band_mode_key]['worked'];
		$cnfmd_cont = isset($cont_data[$band_mode_key]) && $cont_data[$band_mode_key]['confirmed'];

		return [
			'worked_call' => $worked_call,
			'worked_dxcc' => $worked_dxcc,
			'worked_continent' => $worked_cont,
			'cnfmd_call' => $cnfmd_call,
			'cnfmd_dxcc' => $cnfmd_dxcc,
			'cnfmd_continent' => $cnfmd_cont
		];
	}

	/**
	 * Batch version - Get last worked info for multiple callsigns with their specific bands and modes
	 *
	 * @param array $spots Array of spot objects (must have 'spotted', 'band', and 'mode' properties)
	 * @param array $logbooks_locations_array Station IDs
	 * @return array Keyed by callsign with last worked info
	 */
	function get_batch_last_worked($spots, $logbooks_locations_array) {
		if (empty($spots) || empty($logbooks_locations_array)) {
			return [];
		}

		// Build placeholders for station IDs
		$station_ids_placeholders = implode(',', array_fill(0, count($logbooks_locations_array), '?'));

		// Collect unique callsigns and build callsign->band->mode mapping
		$callsigns = [];
		$callsign_band_mode_map = []; // callsign => [band|mode => true]

		foreach ($spots as $spot) {
			if (!isset($spot->spotted) || !isset($spot->band) || !isset($spot->mode)) {
				continue;
			}

			$callsign = $spot->spotted;
			$spot_band = ($spot->band == 'SAT') ? 'SAT' : $spot->band;
			$spot_mode = $spot->mode;

			$callsigns[$callsign] = true;
			if (!isset($callsign_band_mode_map[$callsign])) {
				$callsign_band_mode_map[$callsign] = [];
			}
			$band_mode_key = $spot_band . '|' . $spot_mode;
			$callsign_band_mode_map[$callsign][$band_mode_key] = true;
		}

		if (empty($callsigns)) {
			return [];
		}

		// Build IN clause for callsigns
		$callsigns_array = array_keys($callsigns);
		$callsigns_placeholders = implode(',', array_fill(0, count($callsigns_array), '?'));

		// Optimized query using window function (MySQL 8.0+)
		// Get the most recent QSO for each callsign/band/mode combination
		// Will use idx_station_call_time index if available, otherwise falls back to existing indexes
		$sql = "
			SELECT COL_CALL, COL_TIME_ON as LAST_QSO, COL_MODE as LAST_MODE, COL_BAND
			FROM (
				SELECT COL_CALL, COL_TIME_ON, COL_MODE, COL_BAND,
					ROW_NUMBER() OVER (PARTITION BY COL_CALL, COL_BAND, COL_MODE ORDER BY COL_TIME_ON DESC) as rn
				FROM {$this->config->item('table_name')}
				WHERE station_id IN ({$station_ids_placeholders})
				AND COL_CALL IN ({$callsigns_placeholders})
			) t
			WHERE rn = 1
		";

		$bind_params = array_merge($logbooks_locations_array, $callsigns_array);

		$query = $this->db->query($sql, $bind_params);
		$results = $query->result();

		// Build lookup map keyed by callsign
		// Only include results where the band+mode matches what we're looking for
		$last_worked = [];
		foreach ($results as $row) {
			$callsign = $row->COL_CALL;
			$band = $row->COL_BAND;
			$logbook_mode = $row->LAST_MODE;

			// Convert logbook mode to spot mode category
			$qrgmode = @$this->Modes->get_qrgmode_from_mode($logbook_mode);
			$qrgmode_lower = strtolower($qrgmode ?? '');

			// Check if qrgmode is valid (phone/cw/data/digi), otherwise use fallback
			if (!empty($qrgmode) && in_array($qrgmode_lower, ['phone', 'cw', 'data', 'digi'])) {
				$mode_category = $qrgmode_lower;
				if ($mode_category === 'data') {
					$mode_category = 'digi';
				}
			} else {
				// Fallback to hardcoded mapping
				$logbook_mode_upper = strtoupper($logbook_mode ?? '');
				if (in_array($logbook_mode_upper, ['SSB', 'FM', 'AM', 'PHONE'])) {
					$mode_category = 'phone';
				} elseif (in_array($logbook_mode_upper, ['CW'])) {
					$mode_category = 'cw';
				} else {
					$mode_category = 'digi';
				}
			}
			$band_mode_key = $band . '|' . $mode_category;

			// Check if we have a spot for this callsign on this band+mode
			if (isset($callsign_band_mode_map[$callsign]) && isset($callsign_band_mode_map[$callsign][$band_mode_key])) {
				// Only store the first (most recent) match for each callsign
				if (!isset($last_worked[$callsign])) {
					$last_worked[$callsign] = $row;
				}
			}
		}

		return $last_worked;
	}

	function check_sat_grid($grid) {
		$this->load->model('logbooks_model');
		$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));
		$sql = "SELECT COALESCE(NULLIF(COL_LOTW_QSL_RCVD, ''), 'N') AS lotw,
			COALESCE(NULLIF(COL_QSL_RCVD, ''), 'N') as qsl, COUNT(COL_PRIMARY_KEY) AS count
			FROM ".$this->config->item('table_name')."
			WHERE COL_PROP_MODE = 'SAT'
			AND ( SUBSTRING(COL_GRIDSQUARE, 1, 4) = ? OR COL_VUCC_GRIDS LIKE ? )
			AND station_id in ('".implode("','", $logbooks_locations_array)."')
			GROUP BY COL_LOTW_QSL_RCVD, COL_QSL_RCVD;";
		$query = $this->db->query($sql, array($grid, "%".$grid."%"));
		if ($query->num_rows() > 0) {
			foreach ($query->result() as $row) {
				if ($row->count > 0 && ($row->lotw == 'Y' || $row->qsl == 'Y')) {
					return 2;
				}
			}
			return 1;
		} else {
			return 0;
		}
	}

	// $operator: see call_lookup_result() - optional COL_OPERATOR restriction for
	// the REST API v2, no restriction by default.
	function check_if_grid_worked_in_logbook($grid, $StationLocationsArray = null, $band = null, $cnfm = null, $operator = '') {

		if ($StationLocationsArray == null) {
			$this->load->model('logbooks_model');
			$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));
		} else {
			$logbooks_locations_array = $StationLocationsArray;
		}

		switch ($cnfm) {
			case 'qsl':
				$this->db->select('COL_QSL_RCVD as gridorcnfm');
				$this->db->group_by('COL_QSL_RCVD');
				break;
			case 'lotw':
				$this->db->select('COL_LOTW_QSL_RCVD as gridorcnfm');
				$this->db->group_by('COL_LOTW_QSL_RCVD');
				break;
			case 'eqsl':
				$this->db->select('COL_EQSL_QSL_RCVD as gridorcnfm');
				$this->db->group_by('COL_EQSL_QSL_RCVD');
				break;
			default:
				$this->db->select('SUBSTR(COL_GRIDSQUARE,1 ,4) as gridorcnfm');
				$this->db->group_by('gridorcnfm');
				break;
		}
		$this->db->order_by('gridorcnfm');
		$this->db->where_in('station_id', $logbooks_locations_array);
		$this->db->group_start();
		$this->db->like('COL_GRIDSQUARE', $grid);
		$this->db->or_like('COL_VUCC_GRIDS', $grid);
		$this->db->group_end();

		$band = ($band == 'All') ? null : $band;
		if ($band != null && $band != 'SAT') {
			$this->db->where('COL_BAND', $band);
		} else if ($band == 'SAT') {
			// Where col_sat_name is not empty
			$this->db->where('COL_SAT_NAME !=', '');
		}

		if ($operator !== null && $operator !== '') {
			$this->db->where('upper(COL_OPERATOR)', strtoupper($operator));
		}

		$query = $this->db->get($this->config->item('table_name'));

		return $query;
	}

	/* Get all QSOs with a valid grid for use in the KML export */
	function kml_get_all_qsos($band, $mode, $dxcc, $cqz, $propagation, $fromdate, $todate) {
		$this->load->model('logbooks_model');
		$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));

		$table = $this->config->item('table_name');
		$in_placeholders = implode(',', array_fill(0, count($logbooks_locations_array), '?'));

		$sql = "SELECT COL_CALL, COL_BAND, COL_TIME_ON, COL_RST_RCVD, COL_RST_SENT, COL_MODE, COL_SUBMODE, COL_NAME, COL_COUNTRY, COL_PRIMARY_KEY, COL_SAT_NAME, COL_GRIDSQUARE
			FROM " . $table . "
			WHERE station_id IN (" . $in_placeholders . ")
			AND coalesce(COL_GRIDSQUARE, '') <> ''";

		$params = $logbooks_locations_array;

		if ($band != 'All') {
			if ($band == 'SAT') {
				$sql .= " AND COL_PROP_MODE = ?";
				$params[] = $band;
			} else {
				$sql .= " AND (COL_PROP_MODE != 'SAT' OR COL_PROP_MODE IS NULL) AND COL_BAND = ?";
				$params[] = $band;
			}
		}

		if ($mode != 'All') {
			$sql .= " AND COL_MODE = ?";
			$params[] = $mode;
		}

		if ($dxcc != 'All') {
			$sql .= " AND COL_DXCC = ?";
			$params[] = $dxcc;
		}

		if ($cqz != 'All') {
			$sql .= " AND COL_CQZ = ?";
			$params[] = $cqz;
		}

		if ($propagation != 'All') {
			$sql .= " AND COL_PROP_MODE = ?";
			$params[] = $propagation;
		}

		// If date is set, we add it to the where-statement
		if ($fromdate != "") {
			$sql .= " AND " . $table . ".COL_TIME_ON >= ?";
			$params[] = $fromdate . ' 00:00:00';
		}
		if ($todate != "") {
			$sql .= " AND " . $table . ".COL_TIME_ON <= ?";
			$params[] = $todate . ' 23:59:59';
		}

		$query = $this->db->query($sql, $params);
		return $query;
	}

	function totals_year() {

		$this->load->model('logbooks_model');
		$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));

		if ($logbooks_locations_array[0] === -1) {
			return null;
		}

		$this->db->select('DATE_FORMAT(COL_TIME_ON, \'%Y\') as \'year\',COUNT(COL_PRIMARY_KEY) as \'total\'', FALSE);
		$this->db->where_in('station_id', $logbooks_locations_array);
		$this->db->group_by('DATE_FORMAT(COL_TIME_ON, \'%Y\')');
		$this->db->order_by('year', 'DESC');

		$query = $this->db->get($this->config->item('table_name'));

		return $query;
	}

	function totals_year_month($dateFrom = null, $dateTo = null) {

		$this->load->model('logbooks_model');
		$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));

		if ($logbooks_locations_array[0] === -1) {
			return null;
		}

		$location_list = implode(',', array_fill(0, count($logbooks_locations_array), '?'));
		$params = $logbooks_locations_array;

		if (empty($dateFrom) && empty($dateTo)) {
			// Aggregate across all dates
			$sql = "SELECT DATE_FORMAT(COL_TIME_ON, '%m') AS month, COUNT(COL_PRIMARY_KEY) AS total
					FROM " . $this->config->item('table_name') . "
					WHERE station_id IN ($location_list)
					GROUP BY DATE_FORMAT(COL_TIME_ON, '%m')
					ORDER BY month ASC";
		} else {
			// Filter by date range
			$sql = "SELECT DATE_FORMAT(COL_TIME_ON, '%m') AS month, COUNT(COL_PRIMARY_KEY) AS total
					FROM " . $this->config->item('table_name') . "
					WHERE station_id IN ($location_list)";
			if (!empty($dateFrom)) {
				$sql .= " AND COL_TIME_ON >= ?";
				$params[] = $dateFrom . ' 00:00:00';
			}
			if (!empty($dateTo)) {
				$sql .= " AND COL_TIME_ON <= ?";
				$params[] = $dateTo . ' 23:59:59';
			}
			$sql .= " GROUP BY DATE_FORMAT(COL_TIME_ON, '%m')
					ORDER BY month ASC";
		}

		$query = $this->db->query($sql, $params);

		return $query;
	}

	/* Return total number of qsos */
	function total_qsos($StationLocationsArray = null, $api_key = null) {
		if ($StationLocationsArray == null) {
			$this->load->model('logbooks_model');
			if ($api_key != null) {
				$this->load->model('api_model');
				if (strpos($this->api_model->access($api_key), 'r') !== false) {
					$this->api_model->update_last_used($api_key);
					$user_id = $this->api_model->key_userid($api_key);
					$active_station_logbook = $this->logbooks_model->find_active_station_logbook_from_userid($user_id);
					$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($active_station_logbook);
				} else {
					$logbooks_locations_array = [];
				}
			} else {
				$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));
			}
		} else {
			$logbooks_locations_array = $StationLocationsArray;
		}

		if ($logbooks_locations_array) {
			$this->db->select('COUNT( * ) as count', FALSE);
			$this->db->where_in('station_id', $logbooks_locations_array);
			$query = $this->db->get($this->config->item('table_name'));

			if ($query->num_rows() > 0) {
				foreach ($query->result() as $row) {
					return $row->count;
				}
			}
		} else {
			return null;
		}
	}

	/*
	 * Combined function to get all QSO counts (today, month, year, total) in a single query
	 * This reduces 4 separate queries to 1, improving performance
	 */
	function get_qso_counts($StationLocationsArray = null, $api_key = null) {
		if ($StationLocationsArray == null) {
			$this->load->model('logbooks_model');
			if ($api_key != null) {
				$this->load->model('api_model');
				if (strpos($this->api_model->access($api_key), 'r') !== false) {
					$this->api_model->update_last_used($api_key);
					$user_id = $this->api_model->key_userid($api_key);
					$active_station_logbook = $this->logbooks_model->find_active_station_logbook_from_userid($user_id);
					$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($active_station_logbook);
				} else {
					$logbooks_locations_array = [];
				}
			} else {
				$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));
			}
		} else {
			$logbooks_locations_array = $StationLocationsArray;
		}

		if ($logbooks_locations_array[0] === -1) {
			return [
				'total' => 0,
				'today' => 0,
				'month' => 0,
				'year' => 0
			];
		}

		// Calculate date boundaries once
		$todayStart = date('Y-m-d 00:00:00');
		$todayEnd = date('Y-m-d 23:59:59');
		$monthStart = date('Y-m-01 00:00:00');

		$date = new DateTime('now');
		$date->modify('last day of this month');
		$monthEnd = $date->format('Y-m-d') . ' 23:59:59';

		$yearStart = date('Y-01-01 00:00:00');
		$yearEnd = date('Y-12-31 23:59:59');

		// Single query with conditional aggregation
		$sql = "SELECT
			COUNT(*) as total,
			SUM(CASE WHEN COL_TIME_ON >= ? AND COL_TIME_ON <= ? THEN 1 ELSE 0 END) as today,
			SUM(CASE WHEN COL_TIME_ON >= ? AND COL_TIME_ON <= ? THEN 1 ELSE 0 END) as month,
			SUM(CASE WHEN COL_TIME_ON >= ? AND COL_TIME_ON <= ? THEN 1 ELSE 0 END) as year
			FROM " . $this->config->item('table_name') . "
			WHERE station_id IN ('" . implode("','", $logbooks_locations_array) . "')";

		$query = $this->db->query($sql, [$todayStart, $todayEnd, $monthStart, $monthEnd, $yearStart, $yearEnd]);

		if ($query->num_rows() > 0) {
			$row = $query->row();
			return [
				'total' => (int)$row->total,
				'today' => (int)$row->today,
				'month' => (int)$row->month,
				'year' => (int)$row->year
			];
		}

		return [
			'total' => 0,
			'today' => 0,
			'month' => 0,
			'year' => 0
		];
	}

	/**
	 * Number of currently active DXCC entities (not deleted, excluding the
	 * "None" placeholder). Matches the dashboard's Needed denominator
	 * (Dxcc::list_current()) and feeds the statistics API's "available"
	 * DXCC count.
	 *
	 * @return int
	 */
	function count_dxcc_entities() {
		return (int) $this->db->query('SELECT COUNT(*) AS count FROM dxcc_entities WHERE end IS NULL AND adif != 0')->row()->count;
	}

	private function where_date_range($dateFrom, $dateTo) {
		if (!empty($dateFrom)) {
			$this->db->where('COL_TIME_ON >=', $dateFrom . ' 00:00:00');
		}
		if (!empty($dateTo)) {
			$this->db->where('COL_TIME_ON <=', $dateTo . ' 23:59:59');
		}
	}

	/* Return total amount of SSB QSOs logged */
	function total_ssb($dateFrom = null, $dateTo = null) {

		$this->load->model('logbooks_model');
		$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));

		if ($logbooks_locations_array[0] === -1) {
			return null;
		}
		$mode[] = 'SSB';
		$mode[] = 'LSB';
		$mode[] = 'USB';

		$this->db->select('COUNT( * ) as count', FALSE);
		$this->db->where_in('station_id', $logbooks_locations_array);
		$this->db->where_in('COL_MODE', $mode);
		$this->where_date_range($dateFrom, $dateTo);
		$query = $this->db->get($this->config->item('table_name'));

		if ($query->num_rows() > 0) {
			foreach ($query->result() as $row) {
				return $row->count;
			}
		}
	}

	/* Return total number of satellite QSOs */
	function total_sat($dateFrom = null, $dateTo = null) {

		$this->load->model('logbooks_model');
		$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));

		if ($logbooks_locations_array[0] === -1) {
			return null;
		}

		$this->db->select('COL_SAT_NAME, COUNT( * ) as count', FALSE);
		$this->db->where_in('station_id', $logbooks_locations_array);
		$this->db->where('COL_SAT_NAME is not null');
		$this->db->where('COL_SAT_NAME !=', '');
		$this->db->where('COL_PROP_MODE', 'SAT');
		$this->where_date_range($dateFrom, $dateTo);
		$this->db->order_by('count DESC');
		$this->db->group_by('COL_SAT_NAME');
		$query = $this->db->get($this->config->item('table_name'));

		return $query;
	}

	/* Return total number of QSOs per continent */
	function total_continents($searchCriteria) {

		$this->load->model('logbooks_model');
		$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));

		if ($logbooks_locations_array[0] === -1) {
			return null;
		}

		$this->db->select('COL_CONT, COUNT( * ) as count', FALSE);
		$this->db->where_in('station_id', $logbooks_locations_array);
		$this->db->where('COL_CONT is not null');
		$this->db->where('COL_CONT !=', '');
		$this->db->where_in('COL_CONT', ['AF', 'EU', 'AS', 'SA', 'NA', 'OC', 'AN']);

		if ($searchCriteria['mode'] !== '') {
			$this->db->group_start();
			$this->db->where('COL_MODE', $searchCriteria['mode']);
			$this->db->or_where('COL_SUBMODE', $searchCriteria['mode']);
			$this->db->group_end();
		}

		if ($searchCriteria['band'] !== '') {
			if ($searchCriteria['band'] != "SAT") {
				$this->db->where('COL_BAND', $searchCriteria['band']);
				$this->db->where("(COL_PROP_MODE != 'SAT' OR COL_PROP_MODE IS NULL)");
			} else {
				$this->db->where('COL_PROP_MODE', 'SAT');
			}
		}

		$this->db->order_by('count DESC');
		$this->db->group_by('COL_CONT');
		$query = $this->db->get($this->config->item('table_name'));

		return $query;
	}

	/* Return total number of CW QSOs */
	function total_cw($dateFrom = null, $dateTo = null) {

		$this->load->model('logbooks_model');
		$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));

		if ($logbooks_locations_array[0] === -1) {
			return null;
		}

		$this->db->select('COUNT( * ) as count', FALSE);
		$this->db->where_in('station_id', $logbooks_locations_array);
		$this->db->where('COL_MODE', 'CW');
		$this->where_date_range($dateFrom, $dateTo);
		$query = $this->db->get($this->config->item('table_name'));

		if ($query->num_rows() > 0) {
			foreach ($query->result() as $row) {
				return $row->count;
			}
		}
	}

	/* Return total number of FM QSOs */
	function total_am($dateFrom = null, $dateTo = null) {

		$this->load->model('logbooks_model');
		$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));

		if ($logbooks_locations_array[0] === -1) {
			return null;
		}

		$this->db->select('COUNT( * ) as count', FALSE);
		$this->db->where_in('station_id', $logbooks_locations_array);
		$this->db->where('COL_MODE', 'AM');
		$this->where_date_range($dateFrom, $dateTo);
		$query = $this->db->get($this->config->item('table_name'));

		if ($query->num_rows() > 0) {
			foreach ($query->result() as $row) {
				return $row->count;
			}
		}
	}

	function total_fm($dateFrom = null, $dateTo = null) {

		$this->load->model('logbooks_model');
		$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));

		if ($logbooks_locations_array[0] === -1) {
			return null;
		}

		$this->db->select('COUNT( * ) as count', FALSE);
		$this->db->where_in('station_id', $logbooks_locations_array);
		$this->db->where('COL_MODE', 'FM');
		$this->where_date_range($dateFrom, $dateTo);
		$query = $this->db->get($this->config->item('table_name'));

		if ($query->num_rows() > 0) {
			foreach ($query->result() as $row) {
				return $row->count;
			}
		}
	}

	/* Return total number of Digital QSOs */
	function total_digi($dateFrom = null, $dateTo = null) {

		$this->load->model('logbooks_model');
		$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));

		if ($logbooks_locations_array[0] === -1) {
			return null;
		}

		$this->db->select('COUNT( * ) as count', FALSE);
		$this->db->where_in('station_id', $logbooks_locations_array);
		$this->db->where('COL_MODE !=', 'SSB');
		$this->db->where('COL_MODE !=', 'LSB');
		$this->db->where('COL_MODE !=', 'USB');
		$this->db->where('COL_MODE !=', 'CW');
		$this->db->where('COL_MODE !=', 'FM');
		$this->db->where('COL_MODE !=', 'AM');
		$this->where_date_range($dateFrom, $dateTo);
		$query = $this->db->get($this->config->item('table_name'));

		if ($query->num_rows() > 0) {
			foreach ($query->result() as $row) {
				return $row->count;
			}
		}
	}

	/* Return total number of QSOs per band.
	 * $StationLocationsArray/$limit default to null so existing callers are
	 * unaffected; they let the session-less REST API scope + cap the result.
	 */
	function total_bands($dateFrom = null, $dateTo = null, $StationLocationsArray = null, $limit = null) {
		if ($StationLocationsArray === null) {
			$this->load->model('logbooks_model');
			$StationLocationsArray = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));
		}
		$logbooks_locations_array = $StationLocationsArray;

		if ($logbooks_locations_array[0] === -1) {
			return null;
		}

		$this->db->select('COL_BAND AS band, count( * ) AS count', FALSE);
		$this->db->where_in('station_id', $logbooks_locations_array);
		$this->where_date_range($dateFrom, $dateTo);
		$this->db->group_by('band');
		$this->db->order_by('count', 'DESC');
		if ($limit !== null) {
			$this->db->limit((int) $limit);
		}

		$query = $this->db->get($this->config->item('table_name'));

		return $query;
	}

	/* Return total number of QSOs per mode (mirror of total_bands()). */
	function total_modes($dateFrom = null, $dateTo = null, $StationLocationsArray = null, $limit = null) {
		if ($StationLocationsArray === null) {
			$this->load->model('logbooks_model');
			$StationLocationsArray = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));
		}
		$logbooks_locations_array = $StationLocationsArray;

		if ($logbooks_locations_array[0] === -1) {
			return null;
		}

		$this->db->select('COL_MODE AS mode, count( * ) AS count', FALSE);
		$this->db->where_in('station_id', $logbooks_locations_array);
		$this->where_date_range($dateFrom, $dateTo);
		$this->db->group_by('mode');
		$this->db->order_by('count', 'DESC');
		if ($limit !== null) {
			$this->db->limit((int) $limit);
		}

		$query = $this->db->get($this->config->item('table_name'));

		return $query;
	}

	/* Return total number of QSOs per operator */
	function total_operators($dateFrom = null, $dateTo = null) {

		//Load logbook model and get station locations
		$this->load->model('logbooks_model');
		$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));

		if ($logbooks_locations_array[0] === -1) {
			return null;
		}

		//get statistics from database
		$this->db->select('IFNULL(IF(COL_OPERATOR = "", COL_STATION_CALLSIGN, COL_OPERATOR), COL_STATION_CALLSIGN) AS operator, count( * ) AS count', FALSE);
		$this->db->where_in('station_id', $logbooks_locations_array);
		$this->where_date_range($dateFrom, $dateTo);
		$this->db->group_by('operator');
		$this->db->order_by('count', 'DESC');

		$query = $this->db->get($this->config->item('table_name'));

		//return result
		return $query;
	}

	/* Return combined countries breakdown + QSL stats in one query
	 *
	 * $dxcc_bands: band names that count toward the HF DXCC group (the user's
	 * bandxuser bands checked for the DXCC award). When null (Visitor, API)
	 * the band-based DXCC grouping is skipped entirely.
	 */
	function dashboard_stats_batch($StationLocationsArray = null, $dxcc_bands = null) {
		if ($StationLocationsArray == null) {
			$this->load->model('logbooks_model');
			$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));
		} else {
			$logbooks_locations_array = $StationLocationsArray;
		}

		if (!empty($logbooks_locations_array)) {
			$todayStart = date('Y-m-d 00:00:00');
			$tomorrowStart = date('Y-m-d 00:00:00', strtotime('+1 day'));
			$todayStartSql = $this->db->escape($todayStart);
			$tomorrowStartSql = $this->db->escape($tomorrowStart);

			$location_list = "'" . implode("','", $logbooks_locations_array) . "'";

			$sql = "SELECT
				-- Country stats (COUNT DISTINCT - filtered to valid DXCC only)
				-- Callsign stats
				COUNT(DISTINCT t.COL_CALL) as Unique_Callsigns,
				COUNT(DISTINCT CASE WHEN t.COL_COUNTRY != 'Invalid' AND d.end IS NULL AND t.COL_DXCC > 0 THEN t.COL_DXCC END) as Countries_Worked,
				COUNT(DISTINCT CASE WHEN t.COL_COUNTRY != 'Invalid' AND d.end IS NOT NULL AND t.COL_DXCC > 0 THEN t.COL_DXCC END) as Countries_Deleted_Worked,
				COUNT(DISTINCT CASE WHEN t.COL_QSL_RCVD = 'Y' AND t.COL_COUNTRY != 'Invalid' AND d.end IS NULL AND t.COL_DXCC > 0 THEN t.COL_DXCC END) as Countries_Worked_QSL,
				COUNT(DISTINCT CASE WHEN t.COL_QSL_RCVD = 'Y' AND t.COL_COUNTRY != 'Invalid' AND d.end IS NOT NULL AND t.COL_DXCC > 0 THEN t.COL_DXCC END) as Countries_Deleted_Worked_QSL,
				COUNT(DISTINCT CASE WHEN t.COL_LOTW_QSL_RCVD = 'Y' AND t.COL_COUNTRY != 'Invalid' AND d.end IS NULL AND t.COL_DXCC > 0 THEN t.COL_DXCC END) as Countries_Worked_LOTW,
				COUNT(DISTINCT CASE WHEN t.COL_LOTW_QSL_RCVD = 'Y' AND t.COL_COUNTRY != 'Invalid' AND d.end IS NOT NULL AND t.COL_DXCC > 0 THEN t.COL_DXCC END) as Countries_Deleted_Worked_LOTW,
				-- DXCC confirmed totals intentionally count only paper QSL + LoTW.
				-- eQSL is not longer part of DXCC (never should be)
				COUNT(DISTINCT CASE WHEN (t.COL_QSL_RCVD = 'Y' OR t.COL_LOTW_QSL_RCVD = 'Y') AND t.COL_COUNTRY != 'Invalid' AND d.end IS NULL AND t.COL_DXCC > 0 THEN t.COL_DXCC END) as Countries_Worked_Confirmed,
				COUNT(DISTINCT CASE WHEN (t.COL_QSL_RCVD = 'Y' OR t.COL_LOTW_QSL_RCVD = 'Y') AND t.COL_COUNTRY != 'Invalid' AND d.end IS NOT NULL AND t.COL_DXCC > 0 THEN t.COL_DXCC END) as Countries_Deleted_Confirmed,
				COUNT(DISTINCT CASE WHEN d.end IS NULL AND d.adif != 0 AND t.COL_COUNTRY != 'Invalid' AND t.COL_DXCC > 0 THEN t.COL_DXCC END) as Countries_Current,
				-- QSL stats (SUM - no filtering, all QSOs)
				SUM(CASE WHEN t.COL_QSL_SENT = 'Y' THEN 1 ELSE 0 END) as QSL_Sent,
				SUM(CASE WHEN t.COL_QSL_RCVD = 'Y' THEN 1 ELSE 0 END) as QSL_Received,
				SUM(CASE WHEN t.COL_QSL_SENT IN ('Q', 'R') THEN 1 ELSE 0 END) as QSL_Requested,
				SUM(CASE WHEN t.COL_EQSL_QSL_SENT = 'Y' THEN 1 ELSE 0 END) as eQSL_Sent,
				SUM(CASE WHEN t.COL_EQSL_QSL_RCVD = 'Y' THEN 1 ELSE 0 END) as eQSL_Received,
				SUM(CASE WHEN t.COL_LOTW_QSL_SENT = 'Y' THEN 1 ELSE 0 END) as LoTW_Sent,
				SUM(CASE WHEN t.COL_LOTW_QSL_RCVD = 'Y' THEN 1 ELSE 0 END) as LoTW_Received,
				SUM(CASE WHEN t.COL_QRZCOM_QSO_UPLOAD_STATUS = 'Y' THEN 1 ELSE 0 END) as QRZ_Sent,
				SUM(CASE WHEN t.COL_QRZCOM_QSO_DOWNLOAD_STATUS = 'Y' THEN 1 ELSE 0 END) as QRZ_Received,
				SUM(CASE WHEN t.COL_CLUBLOG_QSO_UPLOAD_STATUS = 'Y' THEN 1 ELSE 0 END) as ClubLog_Sent,
				SUM(CASE WHEN t.COL_CLUBLOG_QSO_DOWNLOAD_STATUS = 'Y' THEN 1 ELSE 0 END) as ClubLog_Received,
				-- Today's stats (SUM - no filtering, all QSOs)
				SUM(CASE WHEN t.COL_QSL_SENT = 'Y' AND t.COL_QSLSDATE >= " . $todayStartSql . " AND t.COL_QSLSDATE < " . $tomorrowStartSql . " THEN 1 ELSE 0 END) as QSL_Sent_today,
				SUM(CASE WHEN t.COL_QSL_RCVD = 'Y' AND t.COL_QSLRDATE >= " . $todayStartSql . " AND t.COL_QSLRDATE < " . $tomorrowStartSql . " THEN 1 ELSE 0 END) as QSL_Received_today,
				SUM(CASE WHEN t.COL_QSL_SENT IN ('Q', 'R') AND t.COL_QSLSDATE >= " . $todayStartSql . " AND t.COL_QSLSDATE < " . $tomorrowStartSql . " THEN 1 ELSE 0 END) as QSL_Requested_today,
				SUM(CASE WHEN t.COL_EQSL_QSL_SENT = 'Y' AND t.COL_EQSL_QSLSDATE >= " . $todayStartSql . " AND t.COL_EQSL_QSLSDATE < " . $tomorrowStartSql . " THEN 1 ELSE 0 END) as eQSL_Sent_today,
				SUM(CASE WHEN t.COL_EQSL_QSL_RCVD = 'Y' AND t.COL_EQSL_QSLRDATE >= " . $todayStartSql . " AND t.COL_EQSL_QSLRDATE < " . $tomorrowStartSql . " THEN 1 ELSE 0 END) as eQSL_Received_today,
				SUM(CASE WHEN t.COL_LOTW_QSL_SENT = 'Y' AND t.COL_LOTW_QSLSDATE >= " . $todayStartSql . " AND t.COL_LOTW_QSLSDATE < " . $tomorrowStartSql . " THEN 1 ELSE 0 END) as LoTW_Sent_today,
				SUM(CASE WHEN t.COL_LOTW_QSL_RCVD = 'Y' AND t.COL_LOTW_QSLRDATE >= " . $todayStartSql . " AND t.COL_LOTW_QSLRDATE < " . $tomorrowStartSql . " THEN 1 ELSE 0 END) as LoTW_Received_today,
				SUM(CASE WHEN t.COL_QRZCOM_QSO_UPLOAD_STATUS = 'Y' AND t.COL_QRZCOM_QSO_UPLOAD_DATE >= " . $todayStartSql . " AND t.COL_QRZCOM_QSO_UPLOAD_DATE < " . $tomorrowStartSql . " THEN 1 ELSE 0 END) as QRZ_Sent_today,
				SUM(CASE WHEN t.COL_QRZCOM_QSO_DOWNLOAD_STATUS = 'Y' AND t.COL_QRZCOM_QSO_DOWNLOAD_DATE >= " . $todayStartSql . " AND t.COL_QRZCOM_QSO_DOWNLOAD_DATE < " . $tomorrowStartSql . " THEN 1 ELSE 0 END) as QRZ_Received_today,
				SUM(CASE WHEN t.COL_CLUBLOG_QSO_UPLOAD_STATUS = 'Y' AND t.COL_CLUBLOG_QSO_UPLOAD_DATE >= " . $todayStartSql . " AND t.COL_CLUBLOG_QSO_UPLOAD_DATE < " . $tomorrowStartSql . " THEN 1 ELSE 0 END) as ClubLog_Sent_today,
				SUM(CASE WHEN t.COL_CLUBLOG_QSO_DOWNLOAD_STATUS = 'Y' AND t.COL_CLUBLOG_QSO_DOWNLOAD_DATE >= " . $todayStartSql . " AND t.COL_CLUBLOG_QSO_DOWNLOAD_DATE < " . $tomorrowStartSql . " THEN 1 ELSE 0 END) as ClubLog_Received_today
				FROM " . $this->config->item('table_name') . " t
				LEFT JOIN dxcc_entities d ON d.adif = t.col_dxcc
				WHERE t.station_id IN (" . $location_list . ")";

			$query = $this->db->query($sql);

			// Band-based DXCC split: SAT by propagation mode, VHF+ by the
			// band's group, HF by the user's DXCC award bands. QSOs on other
			// bands (unchecked, unknown or empty COL_BAND) belong to no group.
			$dxcc_groups = [];
			if (is_array($dxcc_bands)) {
				$bindings = [];
				$sql_groups = "SELECT
					CASE WHEN t.COL_PROP_MODE = 'SAT' THEN 'sat'
						WHEN b.bandgroup IN ('vhf','uhf','shf') THEN 'vhf'
						" . (empty($dxcc_bands) ? '' : "WHEN UPPER(t.COL_BAND) IN (" . implode(',', array_fill(0, count($dxcc_bands), '?')) . ") THEN 'hf'") . "
						ELSE NULL END as grp,
					COUNT(*) as qsos,
					COUNT(DISTINCT CASE WHEN t.COL_COUNTRY != 'Invalid' AND d.end IS NULL AND t.COL_DXCC > 0 THEN t.COL_DXCC END) as worked,
					COUNT(DISTINCT CASE WHEN t.COL_COUNTRY != 'Invalid' AND d.end IS NOT NULL AND t.COL_DXCC > 0 THEN t.COL_DXCC END) as deleted,
					COUNT(DISTINCT CASE WHEN t.COL_QSL_RCVD = 'Y' AND t.COL_COUNTRY != 'Invalid' AND d.end IS NULL AND t.COL_DXCC > 0 THEN t.COL_DXCC END) as qsl,
					COUNT(DISTINCT CASE WHEN t.COL_QSL_RCVD = 'Y' AND t.COL_COUNTRY != 'Invalid' AND d.end IS NOT NULL AND t.COL_DXCC > 0 THEN t.COL_DXCC END) as deleted_qsl,
					COUNT(DISTINCT CASE WHEN t.COL_LOTW_QSL_RCVD = 'Y' AND t.COL_COUNTRY != 'Invalid' AND d.end IS NULL AND t.COL_DXCC > 0 THEN t.COL_DXCC END) as lotw,
					COUNT(DISTINCT CASE WHEN t.COL_LOTW_QSL_RCVD = 'Y' AND t.COL_COUNTRY != 'Invalid' AND d.end IS NOT NULL AND t.COL_DXCC > 0 THEN t.COL_DXCC END) as deleted_lotw,
					COUNT(DISTINCT CASE WHEN (t.COL_QSL_RCVD = 'Y' OR t.COL_LOTW_QSL_RCVD = 'Y') AND t.COL_COUNTRY != 'Invalid' AND d.end IS NULL AND t.COL_DXCC > 0 THEN t.COL_DXCC END) as confirmed,
					COUNT(DISTINCT CASE WHEN (t.COL_QSL_RCVD = 'Y' OR t.COL_LOTW_QSL_RCVD = 'Y') AND t.COL_COUNTRY != 'Invalid' AND d.end IS NOT NULL AND t.COL_DXCC > 0 THEN t.COL_DXCC END) as deleted_confirmed
					FROM " . $this->config->item('table_name') . " t
					LEFT JOIN dxcc_entities d ON d.adif = t.col_dxcc
					LEFT JOIN bands b ON b.band = t.COL_BAND
					WHERE t.station_id IN (" . $location_list . ")
					GROUP BY grp
					HAVING grp IS NOT NULL";

				foreach ($dxcc_bands as $band) {
					$bindings[] = strtoupper($band);
				}

				$query_groups = $this->db->query($sql_groups, $bindings);
				foreach ($query_groups->result() as $group_row) {
					$dxcc_groups[$group_row->grp] = [
						'qsos' => (int) $group_row->qsos,
						'worked' => (int) $group_row->worked,
						'deleted' => (int) $group_row->deleted,
						'qsl' => (int) $group_row->qsl,
						'deleted_qsl' => (int) $group_row->deleted_qsl,
						'lotw' => (int) $group_row->lotw,
						'deleted_lotw' => (int) $group_row->deleted_lotw,
						'confirmed' => (int) $group_row->confirmed,
						'deleted_confirmed' => (int) $group_row->deleted_confirmed,
					];
				}
			}

			if ($query->num_rows() > 0) {
				$row = $query->row();
				return [
					// Country stats
					'Unique_Callsigns' => $row->Unique_Callsigns,
					'Countries_Worked' => $row->Countries_Worked,
					'Countries_Deleted_Worked' => $row->Countries_Deleted_Worked,
					'Countries_Worked_QSL' => $row->Countries_Worked_QSL,
					'Countries_Deleted_Worked_QSL' => $row->Countries_Deleted_Worked_QSL,
					'Countries_Worked_LOTW' => $row->Countries_Worked_LOTW,
					'Countries_Deleted_Worked_LOTW' => $row->Countries_Deleted_Worked_LOTW,
					'Countries_Worked_Confirmed' => $row->Countries_Worked_Confirmed,
					'Countries_Deleted_Confirmed' => $row->Countries_Deleted_Confirmed,
					'Countries_Current' => $row->Countries_Current,
					// HF / SAT / VHF+ split
					'DXCC_Groups' => $dxcc_groups,
					// QSL stats
					'QSL_Sent' => $row->QSL_Sent,
					'QSL_Received' => $row->QSL_Received,
					'QSL_Requested' => $row->QSL_Requested,
					'eQSL_Sent' => $row->eQSL_Sent,
					'eQSL_Received' => $row->eQSL_Received,
					'LoTW_Sent' => $row->LoTW_Sent,
					'LoTW_Received' => $row->LoTW_Received,
					'QRZ_Sent' => $row->QRZ_Sent,
					'QRZ_Received' => $row->QRZ_Received,
					'ClubLog_Sent' => $row->ClubLog_Sent,
					'ClubLog_Received' => $row->ClubLog_Received,
					// Today's stats
					'QSL_Sent_today' => $row->QSL_Sent_today,
					'QSL_Received_today' => $row->QSL_Received_today,
					'QSL_Requested_today' => $row->QSL_Requested_today,
					'eQSL_Sent_today' => $row->eQSL_Sent_today,
					'eQSL_Received_today' => $row->eQSL_Received_today,
					'LoTW_Sent_today' => $row->LoTW_Sent_today,
					'LoTW_Received_today' => $row->LoTW_Received_today,
					'QRZ_Sent_today' => $row->QRZ_Sent_today,
					'QRZ_Received_today' => $row->QRZ_Received_today,
					'ClubLog_Sent_today' => $row->ClubLog_Sent_today,
					'ClubLog_Received_today' => $row->ClubLog_Received_today
				];
			}
		}

		// Return zero values if no data
		return [
			'Countries_Worked' => 0,
			'Countries_Deleted_Worked' => 0,
			'Countries_Worked_QSL' => 0,
			'Countries_Deleted_Worked_QSL' => 0,
			'Countries_Worked_LOTW' => 0,
			'Countries_Deleted_Worked_LOTW' => 0,
			'Countries_Worked_Confirmed' => 0,
			'Countries_Deleted_Confirmed' => 0,
			'Countries_Current' => 0,
			'DXCC_Groups' => [],
			'QSL_Sent' => 0,
			'QSL_Received' => 0,
			'QSL_Requested' => 0,
			'eQSL_Sent' => 0,
			'eQSL_Received' => 0,
			'LoTW_Sent' => 0,
			'LoTW_Received' => 0,
			'QRZ_Sent' => 0,
			'QRZ_Received' => 0,
			'QSL_Sent_today' => 0,
			'QSL_Received_today' => 0,
			'QSL_Requested_today' => 0,
			'eQSL_Sent_today' => 0,
			'eQSL_Received_today' => 0,
			'LoTW_Sent_today' => 0,
			'LoTW_Received_today' => 0,
			'QRZ_Sent_today' => 0,
			'QRZ_Received_today' => 0
		];
	}

	/**
	 * Delete a QSO (and its OQRS/QSL/eQSL artefacts) after an ownership check.
	 * Notifies the user's QSO topic and, if the QSO was in a contest session,
	 * the contest logger.
	 *
	 * @param int      $id      QSO primary key (COL_PRIMARY_KEY).
	 * @param int|null $user_id User to authorise against. Defaults to the
	 *                          session user; pass an explicit id for the REST API.
	 */
	function delete($id, $user_id = null) {
		if ($this->check_qso_is_accessible($id, $user_id)) {
			// Get callsign before deleting for cache invalidation. Accessibility
			// was just verified, so read it trusted (works without a session too).
			$qso = $this->get_qso($id, true);
			$callsign = ($qso !== null && $qso->num_rows() > 0) ? $qso->row()->COL_CALL : null;

			// Look up before the delete, contest_qsos cascades with it
			$contest_session_id = $this->contest_session_for_notify($id);

			$this->load->model('qsl_model');
			$this->load->model('eqsl_images');

			$this->qsl_model->del_image_for_qso($id);
			$this->eqsl_images->del_image($id);

			$this->load->is_loaded('Mh') ?: $this->load->library('Mh');
			$this->mh->qso_event('deleted', [$id], $user_id);

			$this->db->where('COL_PRIMARY_KEY', $id);
			$this->db->delete($this->config->item('table_name'));

			$this->db->where('qsoid', $id);
			$this->db->delete("oqrs");

			// qso was accessible so notify qso_changed for the current user_id (can also be a clubstation)
			$this->notify_qso_change($user_id ?? $this->session->userdata('user_id'));
			$this->notify_contest_change($contest_session_id);

			// Invalidate DXCluster cache for this callsign
			$this->dxclustercache->invalidate_for_callsign($callsign);
		} else {
			return;
		}
	}

	/* Used to check if the qso is already in the database */
	function import_check($datetime, $callsign, $band, $mode, $prop_mode, $sat_name, $station_callsign, $station_ids = null) {
		$binding = [];
		$mode = $this->get_main_mode_from_mode($mode);

		$sql = 'SELECT  COL_PRIMARY_KEY, COL_TIME_ON, COL_CALL, COL_BAND, COL_GRIDSQUARE, COL_ANT_PATH from ' . $this->config->item('table_name') . '
		    WHERE COL_TIME_ON >= DATE_ADD(DATE_FORMAT(?, \'%Y-%m-%d %H:%i\' ), INTERVAL -15 MINUTE )
		    AND COL_TIME_ON <= DATE_ADD(DATE_FORMAT(?, \'%Y-%m-%d %H:%i\' ), INTERVAL 15 MINUTE )
		    AND COL_CALL=?
		    AND COL_STATION_CALLSIGN=?
		    AND COL_BAND=?
		    AND COL_MODE=?';

		$binding[] = $datetime;
		$binding[] = $datetime;
		$binding[] = trim($callsign ?? '');
		$binding[] = trim($station_callsign);
		$binding[] = $band;
		$binding[] = $mode;

		// LoTW only respects mutual PROP_MODE SAT for matches. All other modes are ignored during matching
		// https://lotw.arrl.org/lotw-help/key-concepts/#confirmation

		if (($prop_mode ?? '') == 'SAT' && ($sat_name ?? '') != '') {
			$sql.=' AND COL_PROP_MODE=? AND COL_SAT_NAME=?';
			$binding[] = $prop_mode;
			$binding[] = $sat_name;
		}

		if ((isset($station_ids)) && (($station_ids ?? '') != '')) {
			$sql .= ' AND station_id IN (' . $station_ids . ')';
		}

		$query = $this->db->query($sql, $binding);

		if ($query->num_rows() > 0) {
			$ret = $query->row();
			return ["Found", $ret->COL_PRIMARY_KEY, $ret->COL_GRIDSQUARE, $ret->COL_ANT_PATH];
		} else {
			return ["No Match", 0, '', ''];
		}
	}

	function clublog_update($datetime, $callsign, $band, $qsl_status, $station_callsign, $station_ids) {

		if (empty($station_ids) || trim($station_ids) === '') {
			return "No station IDs provided";
		}

		$logbooks_locations_array = array_filter(explode(",", $station_ids), function($id) {
			return trim($id) !== '';
		});

		if (empty($logbooks_locations_array)) {
			return "No valid station IDs";
		}

		$data = array(
			'COL_CLUBLOG_QSO_DOWNLOAD_DATE' => date('Y-m-d H:i:s'),
			'COL_CLUBLOG_QSO_DOWNLOAD_STATUS' => $qsl_status,
		);

		$this->db->where('date_format(COL_TIME_ON, \'%Y-%m-%d %H:%i:%s\') = ', $datetime);
		$this->db->where('COL_CALL', $callsign);
		$this->db->where("replace(replace(COL_BAND,'cm',''),'m','')", $band); // no way to achieve a real bandmatch, so fallback to match without unit. e.g.: "6" was provided by Clublog. Do they mean 6m or 6cm?
		$this->db->where('COL_STATION_CALLSIGN', $station_callsign);
		$this->db->where_in('station_id', $logbooks_locations_array);

		if ($this->db->update($this->config->item('table_name') . ' use index (idx_HRD_COL_CALL_station_id)', $data)) {
			unset($data);
			return "Updated";
		} else {
			unset($data);
			return "Not updated";
		}
	}

	function qrz_update($primarykey, $qsl_date, $qsl_status) {

		$data = array(
			'COL_QRZCOM_QSO_DOWNLOAD_DATE' => $qsl_date,
			'COL_QRZCOM_QSO_DOWNLOAD_STATUS' => $qsl_status,
		);

		$this->db->where('COL_PRIMARY_KEY', $primarykey);

		if ($this->db->update($this->config->item('table_name'), $data)) {
			unset($data);
			return "Updated";
		} else {
			unset($data);
			return "Not updated";
		}
	}

	function lotw_update($datetime, $callsign, $band, $qsl_date, $qsl_status, $state, $qsl_gridsquare, $qsl_vucc_grids, $iota, $cnty, $cqz, $ituz, $station_callsign, $qsoid, $station_ids, $dxcc = null, $country = null, $ant_path = null) {

		$data = array(
			'COL_LOTW_QSLRDATE' => $qsl_date,
			'COL_LOTW_QSL_RCVD' => $qsl_status,
			'COL_LOTW_QSL_SENT' => 'Y'
		);
		if ($state != "") {
			$data['COL_STATE'] = $state;
		}
		if ($iota != "") {
			$data['COL_IOTA'] = $iota;
		}

		if ($cnty != "") {
			$data['COL_CNTY'] = $cnty;
		}

		if ($cqz != "") {
			$data['COL_CQZ'] = $cqz;
		}

		// Sanitize ADIF-supplied DXCC id (" 230" -> "230"); invalid skips the update and keeps the existing COL_DXCC
		$dxcc = $this->normalize_dxcc($dxcc);
		if (($dxcc ?? '') != '') {
			$data['COL_DXCC'] = $dxcc;
		}

		if (($country ?? '') != '') {
			$data['COL_COUNTRY'] = $country;
		}

		if ($ituz != "") {
			$data['COL_ITUZ'] = $ituz;
		}

		// Check if QRZ or ClubLog is already uploaded. If so, set qso to reupload to qrz.com (M) or clublog
		$qsql = "SELECT COL_CLUBLOG_QSO_UPLOAD_STATUS as CL_STATE, COL_QRZCOM_QSO_UPLOAD_STATUS as QRZ_STATE, COL_LOTW_QSL_RCVD as LOTW_STATE FROM " . $this->config->item('table_name') . " WHERE COL_PRIMARY_KEY = ? AND station_id IN (" . $station_ids . ')';
		$query = $this->db->query($qsql, $qsoid);
		$row = $query->row();
		if ((($row->QRZ_STATE ?? '') == 'Y') && (($row->LOTW_STATE ?? '') != $qsl_status)) {	// Set ONLY to Modified if lotw-state differs
			$data['COL_QRZCOM_QSO_UPLOAD_STATUS'] = 'M';
		}
		if ((($row->CL_STATE ?? '') == 'Y')  && (($row->LOTW_STATE ?? '') != $qsl_status)) {	// Set ONLY to Modified if lotw-state differs
			$data['COL_CLUBLOG_QSO_UPLOAD_STATUS'] = 'M';
		}

		if ($qsl_gridsquare != "" || $qsl_vucc_grids != "") {
			$this->db->select('station_profile.station_gridsquare as station_gridsquare');
			$this->db->where('COL_PRIMARY_KEY', $qsoid);
			$this->db->join('station_profile', $this->config->item('table_name') . '.station_id = station_profile.station_id', 'left outer');
			$this->db->where('station_profile.station_id in (' . $station_ids . ')');
			$this->db->limit(1);
			$query = $this->db->get($this->config->item('table_name'));
			$row = $query->row();
			$station_gridsquare = '';
			if (isset($row)) {
				$station_gridsquare = $row->station_gridsquare;
			}
			if (!$this->load->is_loaded('Qra')) {
				$this->load->library('Qra');
			}
			if ($qsl_gridsquare != "") {
				$data['COL_VUCC_GRIDS'] = null;
				$data['COL_GRIDSQUARE'] = $qsl_gridsquare;
				$data['COL_DISTANCE'] = $this->qra->distance($station_gridsquare, $qsl_gridsquare, 'K', $ant_path);
			} elseif ($qsl_vucc_grids != "") {
				$data['COL_GRIDSQUARE'] = null;
				$data['COL_VUCC_GRIDS'] = $qsl_vucc_grids;
				$data['COL_DISTANCE'] = $this->qra->distance($station_gridsquare, $qsl_vucc_grids, 'K', $ant_path);
			}
		}
		$this->db->where('COL_PRIMARY_KEY', $qsoid);
		$this->db->where('station_id in (' . $station_ids . ')');

		$this->db->update($this->config->item('table_name'), $data);

		return "Updated";
	}

	function qrz_last_qsl_date($user_id) {
		$sql = "SELECT date_format(MAX(COALESCE(COL_QRZCOM_QSO_DOWNLOAD_DATE, str_to_date('1900-01-01','%Y-%m-%d'))),'%Y-%m-%d') MAXDATE, COUNT(1) as QSOS
		    FROM " . $this->config->item('table_name') . " INNER JOIN station_profile ON (" . $this->config->item('table_name') . ".station_id = station_profile.station_id)
		    WHERE station_profile.user_id=? and COALESCE(station_profile.qrzapikey,'') <> ''";
		$query = $this->db->query($sql, array($user_id));
		$row = $query->row();
		if (($row->QSOS ?? 0) == 0) {	// Abort / Set LASTQSO to future if no QSO is in Log to prevent processing QRZ-Data
			return '2999-12-31';
		} else {
			return $row->MAXDATE;	// Maxdate is always set, if there's at least one QSO. either to the real qsl-date or to the coalesce 1900-01-01
		}
	}

	/**
	 * Get the date to start LoTW QSL downloads from for a user.
	 * Returns the skip date when no QSOs exist, the latest COL_LOTW_QSLRDATE when confirmed QSOs exist,
	 * or one day before the earliest COL_TIME_ON (clamped to NOW()) when only unconfirmed QSOs exist.
	 *
	 * @param int|string $user_id User ID
	 * @return string MySQL datetime string
	 */
	function lotw_last_qsl_date($user_id) {
		$sql = "SELECT COALESCE(MAX(COL_LOTW_QSLRDATE), LEAST(DATE_SUB(MIN(COL_TIME_ON), INTERVAL 1 DAY), NOW())) AS MAXDATE, COUNT(1) AS QSOS
		    FROM " . $this->config->item('table_name') . " INNER JOIN station_profile ON (" . $this->config->item('table_name') . ".station_id = station_profile.station_id)
		    WHERE station_profile.user_id = ?";
		$query = $this->db->query($sql, array($user_id));
		$row = $query->row();

		if ($row->QSOS == 0) {
			return $this->config->item('lotw_download_skip_date'); // No QSO in Log, set since to future, otherwise this user blocks download
		}
		if ($row->MAXDATE != null) {
			return $row->MAXDATE;
		}

		return '1900-01-01 00:00:00.000';
	}

	/*
	|--------------------------------------------------------------------------
	| Function: dcl_update
	|--------------------------------------------------------------------------
	|
	|	Updates a single QSO with DCL confirmation data (DCL_QSLRDATE, DCL_QSL_RCVD,
	|	DCL_QSL_SENT) and the DOK of the counterparty.
	|
	|	$darc_dok is always written when non-empty (overwrite policy).
	|
	*/
	function dcl_update($qsoid, $qsl_date, $darc_dok, $station_ids) {

		$data = array(
			'COL_DCL_QSLRDATE' => $qsl_date,
			'COL_DCL_QSL_RCVD' => 'Y',
			'COL_DCL_QSL_SENT' => 'Y',
		);

		$dok = strtoupper(trim($darc_dok ?? ''));
		if ($dok != '') {
			$data['COL_DARC_DOK'] = $dok;
		}

		$this->db->where('COL_PRIMARY_KEY', $qsoid);
		$this->db->where_in('station_id', array_map('intval', array_filter(explode(',', $station_ids))));

		$this->db->update($this->config->item('table_name'), $data);

		return "Updated";
	}

	/*
	|--------------------------------------------------------------------------
	| Function: dcl_last_qsl_date
	|--------------------------------------------------------------------------
	|
	|	Returns the date of the last DCL confirmation of a user, used to
	|	download only newer confirmations from DCL.
	|
	*/
	function dcl_last_qsl_date($user_id) {
		$sql = "SELECT MAX(COALESCE(COL_DCL_QSLRDATE, '1900-01-01 00:00:00')) MAXDATE, COUNT(1) as QSOS
		    FROM " . $this->config->item('table_name') . " INNER JOIN station_profile ON (" . $this->config->item('table_name') . ".station_id = station_profile.station_id)
		    WHERE station_profile.user_id=?";
		$query = $this->db->query($sql, array($user_id));
		$row = $query->row();

		if ($row->QSOS == 0) {
			return '2100-01-01 00:00:00.000';	// No QSO in Log, set since to future, otherwise this user blocks download
		}
		if ($row->MAXDATE != null) {
			return $row->MAXDATE;
		}

		return '1900-01-01 00:00:00.000';
	}

	/**
	 * Get grid value from one ADIF record
	 * According to ADIF standard, my_gridsquare, my_gridsquare_ext and my_vucc_grids are used.
	 *
	 * @param array $record ADIF record as associative array
	 * @return string|null Grid value to be used for this record, or null if no
	 */
	function get_adif_grid_value($record) {
		if (isset($record['my_gridsquare']) && $record['my_gridsquare'] !== '') {
			$grid = $record['my_gridsquare'];
			if (strlen(trim($grid)) == 8) {
				$grid .= $record['my_gridsquare_ext'] ?? '';
			}
			return $grid;
		}
		if (isset($record['my_vucc_grids']) && $record['my_vucc_grids'] !== '') {
			return $record['my_vucc_grids'];
		}
		return '';
	}

	/**
	 * Check whether the ADIF grid is consistent with station's
	 *
	 * @param string|null $adif_grid Grid value from ADIF record
	 * @param string|null $station_grid Grid value from station profile
	 * @return bool True if ADIF grid is consistent with station's grid, false otherwise
	 */
	function adif_grid_check_location($adif_grid, $station_grid) {
		$adif_grid = trim(strtoupper($adif_grid ?? ''));
		$station_grid = trim(strtoupper($station_grid ?? ''));

		$adif_is_margin = strpos($adif_grid, ',') !== false;
		$station_is_margin = strpos($station_grid, ',') !== false;

		if ($adif_is_margin && $station_is_margin) {
			// Both are margin
			// Check if they are exactly same
			$adif_grid_parts = explode(',', $adif_grid);
			$station_grid_parts = explode(',', $station_grid);
			sort($adif_grid_parts);
			sort($station_grid_parts);
			return $adif_grid_parts === $station_grid_parts;

		} else if ($adif_is_margin && !$station_is_margin) {
			// ADIF is margin, station is normal grid.
			// Not allowed
			return false;

		} else if (!$adif_is_margin && $station_is_margin) {
			// ADIF is normal grid, station is margin.
			// Check whether ADIF grid is "consistent" with station's margin.
			$station_grid_parts = explode(',', $station_grid);
			foreach ($station_grid_parts as $part) {
				if (str_starts_with($adif_grid, $part)) {
					return true;
				}
			}
			return false;

		} else {
			// Both are normal grids
			return str_starts_with($adif_grid, $station_grid) || str_starts_with($station_grid, $adif_grid);
		}

		return false;
	}

	function import_bulk($records, $station_id = "0", $skipDuplicate = true, $markClublog = false, $markLotw = false, $dxccAdif = false, $markQrz = false, $markEqsl = false, $markHrd = false, $markDcl = false, $skipexport = false, $operatorName = false, $apicall = false, $skipStationCheck = false, $skipGridCheck = false) {
		$custom_errors['errormessage'] = '';
		$critical_errors = [];
		$validation_errors = [];
		$duplicate_errors = [];
		$a_qsos = [];
		$amsat_qsos = [];
		$data = [];
		$today = time();
		if (!$this->stations->check_station_is_accessible($station_id) && $apicall == false) {
			$custom_errors['errormessage'] = 'Station not accessible<br>';
			return $custom_errors;
		}
		$station_id_ok = true;
		$station_profile = $this->stations->profile_clean($station_id);
		$amsat_status_upload = $this->user_model->get_user_amsat_status_upload_by_id($station_profile->user_id);

		$options_object = $this->user_options_model->get_options('eqsl_default_qslmsg', array('option_name' => 'key_station_id', 'option_key' => $station_id), $station_profile->user_id)->result();
		$station_qslmsg = (isset($options_object[0]->option_value)) ? $options_object[0]->option_value : '';

		foreach ($records as $record) {
			$one_error = $this->import($record, $station_id, $skipDuplicate, $markClublog, $markLotw, $dxccAdif, $markQrz, $markEqsl, $markHrd, $markDcl, $skipexport, trim($operatorName), $apicall, $skipStationCheck, true, $station_id_ok, $station_profile, $station_qslmsg, $skipGridCheck);
			if (($one_error['error'] ?? '') != '') {
				$category = $one_error['error_category'] ?? 'other';
				if ($category === 'critical') {
					$critical_errors[] = $one_error['error'];
				} elseif ($category === 'duplicate') {
					$duplicate_errors[] = $one_error['error'];
				} else {
					$validation_errors[] = $one_error['error'];
				}
			} else {	// No Errors / QSO doesn't exist so far
				array_push($a_qsos, $one_error['raw_qso'] ?? '');
				if (isset($record['prop_mode']) && (($record['prop_mode'] ?? '')== 'SAT') && (($record['sat_name'] ?? '') != '') && $amsat_status_upload) {
					$amsat_qsodate = strtotime(($record['qso_date'] ?? '1970-01-01') . ' ' . ($record['time_on'] ?? '00:00:00'));
					$date_diff = $today - $amsat_qsodate;
					if ($date_diff >= -300 && $date_diff <= 518400) { // Five minutes grace time to the future and max 6 days back
						$data = array(
							'COL_TIME_ON' => date('Y-m-d', strtotime($record['qso_date'])) . " " . date('H:i:s', strtotime($record['time_on'])),
							'COL_SAT_NAME' => $record['sat_name'] ?? '',
							'COL_BAND' => $record['band'] ?? '',
							'COL_BAND_RX' => $record['band_rx'] ?? '',
							'COL_MODE' => $record['mode'] ?? '',
							'COL_STATION_CALLSIGN' => trim($station_profile->station_callsign),
							'COL_MY_GRIDSQUARE' => $station_profile->station_gridsquare,
						);
						array_push($amsat_qsos, $data);
					}
				}
			}
		}

		$custom_errors['errormessage'] = implode('', $critical_errors) . implode('', $validation_errors) . implode('', $duplicate_errors);

		$custom_errors['structured_errors'] = [
			'critical' => $critical_errors,
			'validation' => $validation_errors,
			'duplicate' => $duplicate_errors,
		];

		// if there are any static map images for this station, remove them so they can be regenerated
		if (!$this->load->is_loaded('staticmap_model')) {
			$this->load->model('staticmap_model');
		}
		$this->staticmap_model->remove_static_map_image($station_id);

		$records = '';
		gc_collect_cycles();
		$custom_errors['qsocount'] = count($a_qsos);
		if ($custom_errors['qsocount'] > 0) {
			$this->db->insert_batch($this->config->item('table_name'), $a_qsos);
			// Expose the primary key of the first inserted QSO. For a single
			// QSO import (e.g. the REST API) this is the new record's id; read
			// it here before any later inserts (AMSAT) can overwrite it.
			$custom_errors['inserted_id'] = $this->db->insert_id();
			$this->notify_qso_change($station_profile->user_id);
		}
		foreach ($amsat_qsos as $amsat_qso) {
			$this->upload_amsat_status($data);
		}
		return $custom_errors;
	}


	/*
     * $skipDuplicate - used in ADIF import to skip duplicates when importing QSOs
     * $markLoTW - used in ADIF import to mark QSOs as exported to LoTW when importing QSOs
     * $dxccAdif - used in ADIF import to determine if DXCC From ADIF is used, or if Wavelog should try to guess
     * $markQrz - used in ADIF import to mark QSOs as exported to QRZ Logbook when importing QSOs
     * $markHrd - used in ADIF import to mark QSOs as exported to HRDLog.net Logbook when importing QSOs
     * $skipexport - used in ADIF import to skip the realtime upload to QRZ Logbook when importing QSOs from ADIF
     */
	function import($record, $station_id = "0", $skipDuplicate = true, $markClublog = false, $markLotw = false, $dxccAdif = false, $markQrz = false, $markEqsl = false, $markHrd = false, $markDcl = false, $skipexport = false, $operatorName = false, $apicall = false, $skipStationCheck = false, $batchmode = false, $station_id_ok = false, $station_profile = null, $station_qslmsg = null, $skipGridCheck = false) {
		// be sure that station belongs to user
		$this->load->is_loaded('stations') ?: $this->load->model('stations');
		if ($station_id_ok == false) {
			if (!$this->stations->check_station_is_accessible($station_id) && $apicall == false) {
				return 'Station not accessible<br>';
			}
		}

		if ($station_profile == null) {
			$station_profile = $this->stations->profile_clean($station_id);
		}
		$station_profile_call = $station_profile->station_callsign;
		$station_profile_grid = $station_profile->station_gridsquare;
		$adif_grid = $this->get_adif_grid_value($record);

		if (($station_id != 0) && (!(isset($record['station_callsign'])))) {
			$record['station_callsign'] = $station_profile_call;
		}
		if ((!$skipStationCheck) && ($station_id != 0) && (trim(strtoupper($record['station_callsign'])) != trim(strtoupper($station_profile_call)))) {     // Check if station_call from import matches profile ONLY when submitting via GUI.
			$returner['error'] = sprintf(__("Differing station callsign %s while importing QSO with %s for %s: SKIPPED") .
				"<br>",
				'<b>'.htmlentities($record['station_callsign'] ?? '').'</b>',($record['call'] ?? ''),'<b>'.($station_profile_call ?? '').'</b>');
			return ($returner);
				$returner['error_category'] = 'critical';
		}
		if ((!$skipGridCheck) && ($station_id != 0) && ($adif_grid != '') && ($station_profile_grid != '')) {
			if (!$this->adif_grid_check_location($adif_grid, $station_profile_grid)) {
				$returner['error'] = sprintf(__("Differing locator %s while importing QSO with %s for station locator %s: SKIPPED") .
					"<br>",
					'<b>'.htmlentities($adif_grid ?? '').'</b>', ($record['call'] ?? ''), '<b>'.htmlentities($station_profile_grid ?? '').'</b>');
				$returner['error_category'] = 'critical';
				return ($returner);
			}
		}

		$my_error = "";

		if (validateADIFDate($record['qso_date'] ?? '') != true) {
			$qso_date = $record['qso_date'] ?? '';
			$call = $record['call'] ?? '';
			$mode = $record['mode'] ?? '';
			$band = $record['band'] ?? '';
			log_message("debug", "Trying to import QSO with invalid date: " . $qso_date. " for station_id " . $station_id . ". Call: " . $call . " Mode: " . $mode . " Band: " . $band);
			$returner['error']=__("You tried to import a QSO without valid date. This QSO wasn't imported. It's invalid") . ". Call: " . $call . ", Mode: " . $mode . ", Band: " . $band . "<br>";
			$returner['error_category'] = 'validation';
			return($returner);
		}

		// Join date+time
		$time_on = date('Y-m-d', strtotime($record['qso_date'] ?? '1970-01-01')) . " " . date('H:i:s', strtotime($record['time_on'] ?? '00:00:00'));

		if (($record['call'] ?? '') == '') {
			log_message("debug", "Trying to import QSO without Call for station_id " . $station_id . ". QSO Date/Time: " . $time_on . " Mode: " . ($record['mode'] ?? '') . " Band: " . ($record['band'] ?? ''));
			$returner['error'] = sprintf(__("QSO on %s: You tried to import a QSO without any given CALL. This QSO wasn't imported. It's invalid.")."<br>", $time_on);
			$returner['error_category'] = 'validation';
			return($returner);
		}

		if (!$this->is_valid_callsign($record['call'])) {
			log_message("debug", "Trying to import QSO with invalid Call \"" . $record['call'] . "\" for station_id " . $station_id . ". QSO Date/Time: " . $time_on);
			$returner['error'] = sprintf(__("QSO on %s: You tried to import a QSO with an invalid CALL. This QSO wasn't imported. The invalid input is '%s'.")."<br>", $time_on, htmlentities($record['call']));
			$returner['error_category'] = 'validation';
			return($returner);
		}

		if (!empty($record['prop_mode']) && !valid_prop_mode($record['prop_mode'], array_keys($this->config->item('adif_propmodes')))) {
			$returner['error'] = sprintf(__("QSO on %s: You tried to import a QSO with an invalid PROP_MODE. This QSO wasn't imported. The invalid input is '%s'.")."<br>", $time_on, htmlentities((string) $record['prop_mode']));
			$returner['error_category'] = 'validation';
			return($returner);
		}

		if (!empty($record['sat_mode']) && !valid_sat_mode($record['sat_mode'])) {
			$returner['error'] = sprintf(__("QSO on %s: You tried to import a QSO with an invalid SAT_MODE. This QSO wasn't imported. The invalid input is '%s'.")."<br>", $time_on, htmlentities((string) $record['sat_mode']));
			$returner['error_category'] = 'validation';
			return($returner);
		}

		if (!empty($record['my_gridsquare']) && !valid_grid_list($record['my_gridsquare'])) {
			$returner['error'] = sprintf(__("QSO on %s: You tried to import a QSO with an invalid MY_GRIDSQUARE. This QSO wasn't imported. The invalid input is '%s'.")."<br>", $time_on, htmlentities((string) $record['my_gridsquare']));
			$returner['error_category'] = 'validation';
			return($returner);
		}

		if (!empty($record['my_vucc_grids']) && !valid_grid_list($record['my_vucc_grids'])) {
			$returner['error'] = sprintf(__("QSO on %s: You tried to import a QSO with an invalid MY_VUCC_GRIDS. This QSO wasn't imported. The invalid input is '%s'.")."<br>", $time_on, htmlentities((string) $record['my_vucc_grids']));
			$returner['error_category'] = 'validation';
			return($returner);
		}

		if (isset($record['time_off'])) {
			if (isset($record['date_off'])) {
				// date_off and time_off set
				$time_off = date('Y-m-d', strtotime($record['date_off'] ?? '1970-01-01 00:00:00')) . ' ' . date('H:i:s', strtotime($record['time_off'] ?? '1970-01-01 00:00:00'));
			} elseif (strtotime($record['time_off']) < strtotime($record['time_on'] ?? '00:00:00')) {
				// date_off is not set, QSO ends next day
				$time_off = date('Y-m-d', strtotime(($record['qso_date']  ?? '1970-01-01 00:00:00') . ' + 1 day')) . ' ' . date('H:i:s', strtotime($record['time_off'] ?? '1970-01-01 00:00:00'));
			} else {
				// date_off is not set, QSO ends same day
				$time_off = date('Y-m-d', strtotime($record['qso_date'] ?? '1970-01-01 00:00:00')) . ' ' . date('H:i:s', strtotime($record['time_off'] ?? '1970-01-01 00:00:00'));
			}
		} else {
			// date_off and time_off not set, QSO end == QSO start
			$time_off = $time_on;
		}

		// Store Freq
		// Check if 'freq' is defined in the import?
		$band_conversion_failed = false;
		if (isset($record['freq'])) { // record[freq] in MHz
			$freq = floatval($record['freq']) * 1E6; // store in Hz
		} else {
			$freq = 0;
			// Derive from band if possible (mirrors QSO form JS: qso/band_to_freq)
			if (isset($record['band'])) {
				$mode_raw = isset($record['mode']) ? strtoupper(trim($record['mode'])) : 'SSB';
				$derived  = $this->frequency->convert_band(strtolower($record['band']), $mode_raw);
				if ($derived !== null && $derived !== '' && $derived !== false) {
					$freq = (int)$derived;
				} else {
					$band_conversion_failed = true; // unknown band -> reject below
				}
			}
		}

		// Check for RX Freq
		// Derive freq_rx from band_rx ONLY if band_rx exists and freq_rx is missing
		if (isset($record['freq_rx'])) { // record[freq_rx] in MHz
			$freqRX = floatval($record['freq_rx']) * 1E6; // store in Hz
		} else {
			$freqRX = NULL;
			if (isset($record['band_rx'])) {
				$mode_raw = isset($record['mode']) ? strtoupper(trim($record['mode'])) : 'SSB';
				$derived  = $this->frequency->convert_band(strtolower($record['band_rx']), $mode_raw);
				if ($derived !== null && $derived !== '' && $derived !== false) {
					$freqRX = (int)$derived;
				}
				// unknown band_rx -> silent NULL (RX is optional)
			}
		}

		// Store Band
		if (isset($record['band'])) {
			$band = strtolower($record['band']);
		} else {
			if (isset($record['freq'])) {
				if ($freq != "0") {
					$band = $this->frequency->GetBand($freq) ?? '';
				}
			}
		}

		// Reject QSO with unknown (unconfigured) TX band
		if ($band_conversion_failed) {
			log_message("debug", "Unknown band '" . ($record['band'] ?? '') . "' on import for station_id " . $station_id . ". QSO Date/Time: " . $time_on . " Mode: " . ($record['mode'] ?? '') . " Call: " . ($record['call'] ?? ''));
			$returner['error']=sprintf(__("QSO on %s: Band '%s' is not in the band configuration. This QSO wasn't imported."), $time_on, ($record['band'] ?? '')) . '<br>';
			$returner['error_category'] = 'validation';
			return($returner);
		}

		if (($band ?? '') == '') {
			log_message("debug", "Trying to import QSO without Band for station_id " . $station_id . ". QSO Date/Time: " . $time_on . " at ".($record['freq'] ?? 'N/A')." Mode: " . ($record['mode'] ?? '') . " Call: " . ($record['call'] ?? ''));
			$returner['error']=sprintf(__("QSO on %s: You tried to import a QSO without any given Band. This QSO wasn't imported. It's invalid"), $time_on) . '<br>';

			$returner['error_category'] = 'validation';
			return($returner);
		}

		if (isset($record['band_rx'])) {
			$band_rx = strtolower($record['band_rx']);
		} else {
			if (isset($record['freq_rx'])) {
				if ($freq != "0") {
					$band_rx = $this->frequency->GetBand($freqRX);
				}
			} else {
				$band_rx = "";
			}
		}

		if (isset($record['mode'])) {
			if (strlen($record['mode']) <= 12) { // COL_MODE is VARCHAR(12)
				$input_mode = $record['mode'];
			} else {
				log_message('debug', 'ADIF Import: Mode too long: ' . $record['mode'] . ' for QSO with call: ' . $record['call'] . ' at date ' . $record['qso_date']);
				$input_mode = '';
			}
		} else {
			$input_mode = '';
		}

		$mode = $this->get_main_mode_if_submode($input_mode);
		if ($mode == null) {
			$submode = null;
		} else {
			$submode = $input_mode;
			$input_mode = $mode;
		}

		if (empty($submode)) {
			$input_submode = (!empty($record['submode'])) ? $record['submode'] : '';
		} else {
			$input_submode = $submode;
		}

		$input_submode = (($input_submode ?? '') == '') ? null : strtoupper($input_submode);	// Make Sure submode is NULL if empty
		$input_mode = (($input_mode ?? '') == '') ? null : strtoupper($input_mode);	// Make Sure mode is NULL if empty


		// Check if QSO is already in the database
		if (!$skipDuplicate) {
			$skip = false;
		} else {
			if (isset($record['call'])) {
				$this->db->where('COL_CALL', $record['call']);
			}
			$this->db->where("DATE_FORMAT(COL_TIME_ON, '%Y-%m-%d %H:%i') = DATE_FORMAT(\"" . $time_on . "\", '%Y-%m-%d %H:%i')");
			$this->db->where('COL_BAND', $band ?? '');
			$this->db->where('COL_MODE', $input_mode);
			$this->db->where('station_id', $station_id);
			$check = $this->db->get($this->config->item('table_name'));

			// If dupe is not found, set variable to add QSO
			if ($check->num_rows() <= 0) {
				$skip = false;
			} else {
				$skip = true;
			}
		}

		if (!($skip)) {
			// Sanitize ADIF-supplied DXCC id (" 230" -> "230", garbage -> callsign lookup below)
			$record['dxcc'] = $this->normalize_dxcc($record['dxcc'] ?? NULL);

			// DXCC id
			if (isset($record['call'])) {
				if ($dxccAdif != NULL) {
					if (isset($record['dxcc'])) {
						$entity = $this->get_entity($record['dxcc']);
						$dxcc = array($record['dxcc'] ?? '', $entity['name'] ?? '', $entity['cqz'] ?? '', $entity['cont'] ?? '');
					} else {
						if ($this->dxcc_object == null) {
							$this->dxcc_object = new Dxcc();
						}
						$dxcclookupresult = $this->dxcc_object->dxcc_lookup($record['call'], date('Y-m-d', strtotime($record['qso_date'])));
						$dxcc = array($dxcclookupresult['adif'], $dxcclookupresult['entity'], $dxcclookupresult['cqz'], $dxcclookupresult['cont']);
					}
				} else {
					if ($this->dxcc_object == null) {
						$this->dxcc_object = new Dxcc();
					}
					$dxcclookupresult = $this->dxcc_object->dxcc_lookup($record['call'], date('Y-m-d', strtotime($record['qso_date'])));
					$dxcc = array($dxcclookupresult['adif'], $dxcclookupresult['entity'], $dxcclookupresult['cqz'], $dxcclookupresult['cont']);
				}
			} else {
				$dxcc = NULL;
			}

			if (isset($record['cont'])) {
				$cont = $record['cont'];
			} elseif (($dxcc[3] ?? '') != '') {
				$cont = $dxcc[3];
			} else {
				$cont='';
			}

			// Store or find country name
			// dxcc has higher priority to be consistent with qso create and edit
			if (isset($dxcc[1])) {
				$country = ucwords(strtolower($dxcc[1]), "- (/");
			} else if (isset($record['country'])) {
				$country = $record['country'];
			}

			// RST recevied
			if (isset($record['rst_rcvd'])) {
				$rst_rx = $record['rst_rcvd'];
			} else {
				$rst_rx = "";
			}

			// RST Sent
			if (isset($record['rst_sent'])) {
				$rst_tx = $record['rst_sent'];
			} else {
				$rst_tx = "";
			}

			if (isset($record['cqz'])) {
				$cq_zone = $record['cqz'];
			} elseif (isset($dxcc[2])) {
				$cq_zone = $dxcc[2];
			} else {
				$cq_zone = NULL;
			}

		// Sanitise gridsquare input to make sure it is a grid (list)
		$input_gridsquare = (isset($record['gridsquare'])) ? $record['gridsquare'] : NULL;
		if ($input_gridsquare !== NULL && $input_gridsquare !== '' && !valid_grid_list($input_gridsquare)) {
			$record['gridsquare'] = '';
			$input_gridsquare = '';
		}

		// Sanitise vucc-gridsquare input to make sure it is a grid (list)
		$input_vucc_grids = (isset($record['vucc_grids'])) ? $record['vucc_grids'] : NULL;
		if ($input_vucc_grids !== NULL && $input_vucc_grids !== '') {
			if (valid_grid_list($input_vucc_grids)) {
				$input_vucc_grids = preg_replace('/\s+/', '', $input_vucc_grids);
			} else {
				$record['vucc_grids'] = '';
				$input_vucc_grids = '';
			}
		}

			// Sanitise lat input to make sure its 11 chars
			if (isset($record['lat'])) {
				$input_lat = mb_strimwidth($record['lat'], 0, 11);
			} else {
				$input_lat = NULL;
			}

			// Sanitise lon input to make sure its 11 chars
			if (isset($record['lon'])) {
				$input_lon = mb_strimwidth($record['lon'], 0, 11);
			} else {
				$input_lon = NULL;
			}

			// Sanitise my_lat input to make sure its 11 chars
			if (isset($record['my_lat'])) {
				$input_my_lat = mb_strimwidth($record['my_lat'], 0, 11);
			} else {
				$input_my_lat = NULL;
			}

			// Sanitise my_lon input to make sure its 11 chars
			if (isset($record['my_lon'])) {
				$input_my_lon = mb_strimwidth($record['my_lon'], 0, 11);
			} else {
				$input_my_lon = NULL;
			}

			// Sanitise TX_POWER
			if (isset($record['tx_pwr'])) {
				$tx_pwr = filter_var($record['tx_pwr'], FILTER_VALIDATE_FLOAT);
				$tx_pwr = ($tx_pwr === false) ? false : round($tx_pwr, 3);
			} else {
				$tx_pwr = $station_profile->station_power ?? NULL;
			}

			// Sanitise RX Power
			if (isset($record['rx_pwr'])) {
				switch (strtoupper($record['rx_pwr'])) {
					case 'K':
						$rx_pwr = 1000;
						break;
					case 'KW':
						$rx_pwr = 1000;
						break;
					case '1TT':
						$rx_pwr = 100;
						break;
					case 'ETT':
						$rx_pwr = 100;
						break;
					case 'NN':
						$rx_pwr = 99;
						break;
					default:
						$rx_pwr = filter_var($record['rx_pwr'], FILTER_VALIDATE_FLOAT);
				}
			} else {
				$rx_pwr = NULL;
			}

			if (isset($record['a_index'])) {
				$input_a_index = filter_var($record['a_index'], FILTER_SANITIZE_NUMBER_INT);
			} else {
				$input_a_index = NULL;
			}

			if (isset($record['age']) && (is_numeric($record['age']))) {
				$input_age = filter_var($record['age'], FILTER_SANITIZE_NUMBER_INT);
			} else {
				$input_age = NULL;
			}

			if (isset($record['ant_az'])) {
				$input_ant_az = filter_var($record['ant_az'], FILTER_VALIDATE_FLOAT);
				$input_ant_az = fmod($input_ant_az, 360);
			} else {
				$input_ant_az = NULL;
			}

			if (isset($record['ant_el'])) {
				$input_ant_el = filter_var($record['ant_el'], FILTER_VALIDATE_FLOAT);
				$input_ant_el = fmod($input_ant_el, 90);
			} else {
				$input_ant_el = NULL;
			}

			if (isset($record['ant_path'])) {
				$input_ant_path = strtoupper(mb_strimwidth($record['ant_path'], 0, 1));
				if ($input_ant_path != 'G' && $input_ant_path != 'O' && $input_ant_path != 'S' && $input_ant_path != 'L') {
					$input_ant_path = NULL;
				}
			} else {
				$input_ant_path = NULL;
			}

			/**
			 * Validate QSL Fields
			 * qslrdate, qslsdate
			 */

			if (($record['qslrdate'] ?? '') != '') {
				if (validateADIFDate($record['qslrdate']) == true) {
					$input_qslrdate = $record['qslrdate'];
				} else {
					$input_qslrdate = NULL;
					$my_error .= "Error QSO: Date: " . $time_on . " Callsign: " . $record['call'] . " ".__("the qslrdate is invalid (YYYYMMDD)").": " . $record['qslrdate'] . "<br>";
				}
			} else {
				$input_qslrdate = NULL;
			}

			if (($record['qslsdate'] ?? '') != '') {
				if (validateADIFDate($record['qslsdate']) == true) {
					$input_qslsdate = $record['qslsdate'];
				} else {
					$input_qslsdate = NULL;
					$my_error .= "Error QSO: Date: " . $time_on . " Callsign: " . $record['call'] . " ".__("the qslsdate is invalid (YYYYMMDD)").": " . $record['qslsdate'] . "<br>";
				}
			} else {
				$input_qslsdate = NULL;
			}

			if (isset($record['qsl_rcvd'])) {
				// 'V' (verified) is a deprecated import-only value of the QSL Rcvd
				// enumeration (ADIF 3.1.6) — normalize to 'Y' so it never reaches the DB.
				$input_qsl_rcvd = strtoupper($v = mb_strimwidth($record['qsl_rcvd'], 0, 1)) === 'V' ? 'Y' : $v;
			} else {
				$input_qsl_rcvd = "N";
			}

			if (isset($record['qsl_rcvd_via'])) {
				$input_qsl_rcvd_via = mb_strimwidth($record['qsl_rcvd_via'], 0, 1);
			} else {
				$input_qsl_rcvd_via = "";
			}

			if (isset($record['qsl_sent'])) {
				$input_qsl_sent = mb_strimwidth($record['qsl_sent'], 0, 1);
			} else {
				$input_qsl_sent = "N";
			}

			if (isset($record['qsl_sent_via'])) {
				$input_qsl_sent_via = mb_strimwidth($record['qsl_sent_via'], 0, 1);
			} else {
				$input_qsl_sent_via = "";
			}

			// Try to import the QSL Message from the ADIF file, otherwise use the default message from the station profile
			if (isset($record['qslmsg'])) {
				$qslmsg = $record['qslmsg'];
			} else {
				$qslmsg = $station_qslmsg;
			}

			// Only import SIG_INFO and SIG_INFO_INTL if SIG is set. Discard otherwise as we do not now which activity group the reference belongs to
			if (empty($record['sig'])) {
				$sig_info = $sig_info_intl = '';
			} else {
				$sig_info = $record['sig_info'] ?? '';
				$sig_info_intl = $record['sig_info_intl'] ?? '';
			}

			// Validate Clublog-Fields
			if ($markClublog != NULL) {
				$input_clublog_qsl_sent = "Y";
			} elseif (isset($record['clublog_qso_upload_status'])) {
				$input_clublog_qsl_sent = mb_strimwidth($record['clublog_qso_upload_status'], 0, 1);
			} else {
				$input_clublog_qsl_sent = NULL;
			}

			if ($markClublog != NULL) {
				$input_clublog_qslsdate = $date = date("Y-m-d H:i:s", strtotime("now"));
			} elseif (($record['clublog_qso_upload_date'] ?? '') != '') {
				if (validateADIFDate($record['clublog_qso_upload_date']) == true) {
					$input_clublog_qslsdate = $record['clublog_qso_upload_date'];
				} else {
					$input_clublog_qslsdate = NULL;
					$my_error .= "Error QSO: Date: " . $time_on . " Callsign: " . $record['call'] . " ".__("the clublog_qso_upload_date is invalid (YYYYMMDD)").": " . $record['clublog_qso_upload_date'] . "<br>";
				}
			} else {
				$input_clublog_qslsdate = NULL;
			}

			/**
			 * Validate LoTW Fields
			 */
			if (isset($record['lotw_qsl_rcvd'])) {
				$input_lotw_qsl_rcvd = strtoupper($v = mb_strimwidth($record['lotw_qsl_rcvd'], 0, 1)) === 'V' ? 'Y' : $v;
			} else {
				$input_lotw_qsl_rcvd = NULL;
			}

			// lotw_qslrdate can obly be valid if lotw_qsl_rcvd is one of the following values
			// ref: https://www.adif.org.uk/316/ADIF_316.htm#QSO_Field_LOTW_QSLRDATE
			$valid_lotw_rcvd = ['Y', 'I', 'V'];
			if (($record['lotw_qslrdate'] ?? '') != '' && in_array(strtoupper($input_lotw_qsl_rcvd ?? ''), $valid_lotw_rcvd)) {
				if (validateADIFDate($record['lotw_qslrdate']) == true) {
					$input_lotw_qslrdate = $record['lotw_qslrdate'];
				} else {
					$input_lotw_qslrdate = NULL;
				}
			} else {
				$input_lotw_qslrdate = NULL;
			}

			if ($markLotw != NULL) {
				$input_lotw_qsl_sent = "Y";
			} elseif (isset($record['lotw_qsl_sent'])) {
				$input_lotw_qsl_sent = mb_strimwidth($record['lotw_qsl_sent'], 0, 1);
			} else {
				$input_lotw_qsl_sent = NULL;
			}

			// lotw_qslsdate can obly be valid if lotw_qsl_sent is one of the following values
			// ref: https://www.adif.org.uk/316/ADIF_316.htm#QSO_Field_LOTW_QSLSDATE
			$valid_lotw_sent = ['Y', 'Q', 'V'];
			if ($markLotw != NULL) {
				$input_lotw_qslsdate = $date = date("Y-m-d H:i:s", strtotime("now"));
			} elseif (($record['lotw_qslsdate'] ?? '') != '' && in_array(strtoupper($input_lotw_qsl_sent), $valid_lotw_sent)) {
				if (validateADIFDate($record['lotw_qslsdate']) == true) {
					$input_lotw_qslsdate = $record['lotw_qslsdate'];
				} else {
					$input_lotw_qslsdate = NULL;
				}
			} else {
				$input_lotw_qslsdate = NULL;
			}

			/**
			 * Validate eQSL Fields
			 */
			if (isset($record['eqsl_qsl_rcvd'])) {
				$input_eqsl_qsl_rcvd = strtoupper($v = mb_strimwidth($record['eqsl_qsl_rcvd'], 0, 1)) === 'V' ? 'Y' : $v;
			} else {
				$input_eqsl_qsl_rcvd = NULL;
			}

			// eqsl_qslrdate can obly be valid if EQSL_QSL_RCVD is one of the following values
			// ref: https://www.adif.org.uk/316/ADIF_316.htm#QSO_Field_EQSL_QSLRDATE
			$valid_eqsl_rcvd = ['Y', 'I', 'V'];
			if (($record['eqsl_qslrdate'] ?? '') != '' && in_array(strtoupper($input_eqsl_qsl_rcvd ?? ''), $valid_eqsl_rcvd)) {
				if (validateADIFDate($record['eqsl_qslrdate']) == true) {
					$input_eqsl_qslrdate = $record['eqsl_qslrdate'];
				} else {
					$input_eqsl_qslrdate = NULL;
				}
			} else {
				$input_eqsl_qslrdate = NULL;
			}

			if ($markEqsl != NULL) {
				$input_eqsl_qsl_sent = 'Y';
			} elseif (isset($record['eqsl_qsl_sent'])) {
				$input_eqsl_qsl_sent = mb_strimwidth($record['eqsl_qsl_sent'], 0, 1);
			} else {
				$input_eqsl_qsl_sent = NULL;
			}

			// eqsl_qslsdate can obly be valid if eqsl_qsl_sent is one of the following values
			// ref: https://www.adif.org.uk/316/ADIF_316.htm#QSO_Field_EQSL_QSLSDATE
			$valid_eqsl_sent = ['Y', 'Q', 'I'];
			if ($markEqsl != NULL) {
				$input_eqsl_qslsdate = $date = date("Y-m-d H:i:s", strtotime("now"));
			} elseif (($record['eqsl_qslsdate'] ?? '') != '' && in_array(strtoupper($input_eqsl_qsl_sent ?? ''), $valid_eqsl_sent)) {
				if (validateADIFDate($record['eqsl_qslsdate']) == true) {
					$input_eqsl_qslsdate = $record['eqsl_qslsdate'];
				} else {
					$input_eqsl_qslsdate = NULL;
				}
			} else {
				$input_eqsl_qslsdate = NULL;
			}

			// Get active station_id from station profile if one hasn't been provided
			if ($station_id == "" || $station_id == "0") {
				$station_id = $this->stations->find_active();
			}


			if ($operatorName != false) {
				$operatorName = $this->session->userdata('operator_callsign');
			} else {
				$operatorName = (!empty($record['operator'])) ? $record['operator'] : '';
			}

			// If user checked to mark QSOs as uploaded to QRZ or HRDLog Logbook, or else we try to find info in ADIF import.
			if ($markHrd != null) {
				$input_hrdlog_qso_upload_status = 'Y';
				$input_hrdlog_qso_upload_date = date("Y-m-d H:i:s", strtotime("now"));
			} else {
				$input_hrdlog_qso_upload_date = (!empty($record['hrdlog_qso_upload_date'])) ? $record['hrdlog_qso_upload_date'] : null;
				$input_hrdlog_qso_upload_status = (!empty($record['hrdlog_qso_upload_status'])) ? $record['hrdlog_qso_upload_status'] : '';
			}

			if ($markQrz != null) {
				$input_qrzcom_qso_upload_status = 'Y';
				$input_qrzcom_qso_upload_date = date("Y-m-d H:i:s", strtotime("now"));
			} else {
				$input_qrzcom_qso_upload_date = (!empty($record['qrzcom_qso_upload_date'])) ? $record['qrzcom_qso_upload_date'] : null;
				$input_qrzcom_qso_upload_status = (!empty($record['qrzcom_qso_upload_status'])) ? $record['qrzcom_qso_upload_status'] : '';
			}

			$input_qrzcom_qso_download_date = (!empty($record['qrzcom_qso_download_date'])) ? $record['qrzcom_qso_download_date'] : null;
			$input_qrzcom_qso_download_status = (!empty($record['qrzcom_qso_download_status'])) ? $record['qrzcom_qso_download_status'] : '';

			if ($markDcl != null) {
				$input_dcl_qso_upload_status = 'Y';
				$input_dcl_qso_upload_date = date("Y-m-d H:i:s", strtotime("now"));
			} else {
				$input_dcl_qso_upload_date = (!empty($record['dcl_qslsdate'])) ? $record['dcl_qslsdate'] : null;
				$input_dcl_qso_upload_status = (!empty($record['dcl_qsl_sent'])) ? $record['dcl_qsl_sent'] : '';
			}

			$distance=null;
			if ((!empty($record['distance'])) && (is_numeric($record['distance']))) {
				$distance=$record['distance'];
			} else {
				$distance=null;
			}

			// Create array with QSO Data use ?:
			$data = array(
				'COL_A_INDEX' => is_numeric($input_a_index) ? $input_a_index : null,
				'COL_ADDRESS' => (!empty($record['address'])) ? $record['address'] : '',
				'COL_ADDRESS_INTL' => (!empty($record['address_intl'])) ? $record['address_intl'] : '',
				'COL_AGE' => $input_age,
				'COL_ANT_AZ' => $input_ant_az,
				'COL_ANT_EL' => $input_ant_el,
				'COL_ANT_PATH' => $input_ant_path,
				'COL_ARRL_SECT' => (!empty($record['arrl_sect'])) ? $record['arrl_sect'] : '',
				'COL_AWARD_GRANTED' => (!empty($record['award_granted'])) ? $record['award_granted'] : '',
				'COL_AWARD_SUBMITTED' => (!empty($record['award_submitted'])) ? $record['award_submitted'] : '',
				'COL_BAND' => $band ?? '',
				'COL_BAND_RX' => $band_rx ?? '',
				'COL_BIOGRAPHY' => (!empty($record['biography'])) ? $record['biography'] : '',
				'COL_CALL' => trim((!empty($record['call'])) ? strtoupper($record['call']) : ''),
				'COL_CHECK' => (!empty($record['check'])) ? $record['check'] : '',
				'COL_CLASS' => (!empty($record['class'])) ? $record['class'] : '',
				'COL_CLUBLOG_QSO_UPLOAD_DATE' => $input_clublog_qslsdate,
				'COL_CLUBLOG_QSO_UPLOAD_STATUS' => $input_clublog_qsl_sent,
				'COL_CNTY' => (!empty($record['cnty'])) ? $record['cnty'] : '',
				'COL_CNTY_ALT' => (!empty($record['cnty_alt'])) ? $record['cnty_alt'] : '',
				'COL_COMMENT' => (!empty($record['comment'])) ? $record['comment'] : '',
				'COL_COMMENT_INTL' => (!empty($record['comment_intl'])) ? $record['comment_intl'] : '',
				'COL_CONT' => (!empty($cont)) ? $cont : '',
				'COL_CONTACTED_OP' => (!empty($record['contacted_op'])) ? $record['contacted_op'] : '',
				'COL_CONTEST_ID' => (!empty($record['contest_id'])) ? $record['contest_id'] : '',
				'COL_COUNTRY' => $country ?? '',
				'COL_COUNTRY_INTL' => (!empty($record['country_intl'])) ? $record['country_intl'] : '',
				'COL_CQZ' => $cq_zone,
				'COL_CREDIT_GRANTED' => (!empty($record['credit_granted'])) ? $record['credit_granted'] : '',
				'COL_CREDIT_SUBMITTED' => (!empty($record['credit_submitted'])) ? $record['credit_submitted'] : '',
				'COL_DARC_DOK' => (!empty($record['darc_dok'])) ? strtoupper($record['darc_dok']) : '',
				'COL_DISTANCE' => $distance,
				'COL_DXCC' => $dxcc[0],
				'COL_EMAIL' => (!empty($record['email'])) ? $record['email'] : '',
				'COL_EQ_CALL' => (!empty($record['eq_call'])) ? $record['eq_call'] : '',
				'COL_EQSL_QSL_RCVD' => $input_eqsl_qsl_rcvd,
				'COL_EQSL_QSL_SENT' => $input_eqsl_qsl_sent,
				'COL_EQSL_QSLRDATE' => $input_eqsl_qslrdate,
				'COL_EQSL_QSLSDATE' => $input_eqsl_qslsdate,
				'COL_EQSL_STATUS' => (!empty($record['eqsl_status'])) ? $record['eqsl_status'] : '',
				'COL_EQSL_AG' => (!empty($record['eqsl_ag'])) ? $record['eqsl_ag'] : '',
				'COL_FISTS' => (!empty($record['fists'])) ? $record['fists'] : null,
				'COL_FISTS_CC' => (!empty($record['fists_cc'])) ? $record['fists_cc'] : null,
				'COL_FORCE_INIT' => (!empty($record['force_init'])) ? $record['force_init'] : null,
				'COL_FREQ' => $freq,
				'COL_FREQ_RX' => (!empty($record['freq_rx'])) ? $freqRX : null,
				'COL_GRIDSQUARE' => $input_gridsquare,
				'COL_HEADING' => (!empty($record['heading'])) ? $record['heading'] : null,
				'COL_IOTA' => (!empty($record['iota'])) ? $record['iota'] : '',
				'COL_ITUZ' => (!empty($record['ituz'])) ? $record['ituz'] : null,
				'COL_K_INDEX' => (isset($record['k_index']) && is_numeric($record['k_index'])) ? $record['k_index'] : null,
				'COL_LAT' => $input_lat,
				'COL_LON' => $input_lon,
				'COL_LOTW_QSL_RCVD' => $input_lotw_qsl_rcvd,
				'COL_LOTW_QSL_SENT' => $input_lotw_qsl_sent,
				'COL_LOTW_QSLRDATE' => $input_lotw_qslrdate,
				'COL_LOTW_QSLSDATE' => $input_lotw_qslsdate,
				'COL_LOTW_STATUS' => (!empty($record['lotw_status'])) ? $record['lotw_status'] : '',
				'COL_MAX_BURSTS' => (!empty($record['max_bursts'])) ? $record['max_bursts'] : null,
				'COL_MODE' => $input_mode,
				'COL_MS_SHOWER' => (!empty($record['ms_shower'])) ? $record['ms_shower'] : '',
				'COL_MY_ANTENNA' => (!empty($record['my_antenna'])) ? $record['my_antenna'] : '',
				'COL_MY_ANTENNA_INTL' => (!empty($record['my_antenna_intl'])) ? $record['my_antenna_intl'] : '',
				'COL_MY_CITY' => (!empty($record['my_city'])) ? $record['my_city'] : '',
				'COL_MY_CITY_INTL' => (!empty($record['my_city_intl'])) ? $record['my_city_intl'] : '',
				'COL_MY_CNTY' => (!empty($record['my_cnty'])) ? $record['my_cnty'] : '',
				'COL_MY_CNTY_ALT' => (!empty($record['my_cnty_alt'])) ? $record['my_cnty_alt'] : '',
				'COL_MY_COUNTRY' => (!empty($record['my_country'])) ? $record['my_country'] : '',
				'COL_MY_COUNTRY_INTL' => (!empty($record['my_country_intl'])) ? $record['my_country_intl'] : null,
				'COL_MY_DARC_DOK' => (!empty($record['my_darc_dok'])) ? strtoupper($record['my_darc_dok']) : '',
				'COL_MY_DXCC' => $this->normalize_dxcc($record['my_dxcc'] ?? NULL),
				'COL_MY_FISTS' => (!empty($record['my_fists'])) ? $record['my_fists'] : null,
				'COL_MY_GRIDSQUARE' => (!empty($record['my_gridsquare'])) ? $record['my_gridsquare'] : '',
				'COL_MY_IOTA' => (!empty($record['my_iota'])) ? $record['my_iota'] : '',
				'COL_MY_IOTA_ISLAND_ID' => (!empty($record['my_iota_island_id'])) ? $record['my_iota_island_id'] : '',
				'COL_MY_ITU_ZONE' => (!empty($record['my_itu_zone'])) ? $record['my_itu_zone'] : null,
				'COL_MY_LAT' => $input_my_lat,
				'COL_MY_LON' => $input_my_lon,
				'COL_MY_NAME' => (!empty($record['my_name'])) ? $record['my_name'] : '',
				'COL_MY_NAME_INTL' => (!empty($record['my_name_intl'])) ? $record['my_name_intl'] : '',
				'COL_MY_POSTAL_CODE' => (!empty($record['my_postal_code'])) ? $record['my_postal_code'] : '',
				'COL_MY_RIG' => (!empty($record['my_rig'])) ? $record['my_rig'] : '',
				'COL_MY_RIG_INTL' => (!empty($record['my_rig_intl'])) ? $record['my_rig_intl'] : '',
				'COL_MY_SIG' => (!empty($record['my_sig'])) ? $record['my_sig'] : '',
				'COL_MY_SIG_INFO' => (!empty($record['my_sig_info'])) ? $record['my_sig_info'] : '',
				'COL_MY_SIG_INFO_INTL' => (!empty($record['my_sig_info_intl'])) ? $record['my_sig_info_intl'] : '',
				'COL_MY_SIG_INTL' => (!empty($record['my_sig_intl'])) ? $record['my_sig_intl'] : '',
				'COL_MY_SOTA_REF' => (!empty($record['my_sota_ref'])) ? $record['my_sota_ref'] : '',
				'COL_MY_WWFF_REF' => (!empty($record['my_wwff_ref'])) ? $record['my_wwff_ref'] : '',
				'COL_MY_POTA_REF' => (!empty($record['my_pota_ref'])) ? $record['my_pota_ref'] : '',
				'COL_MY_STATE' => (!empty($record['my_state'])) ? $record['my_state'] : '',
				'COL_MY_STREET' => (!empty($record['my_street'])) ? $record['my_street'] : '',
				'COL_MY_STREET_INTL' => (!empty($record['my_street_intl'])) ? $record['my_street_intl'] : '',
				'COL_MY_USACA_COUNTIES' => (!empty($record['my_usaca_counties'])) ? $record['my_usaca_counties'] : '',
				'COL_MY_VUCC_GRIDS' => (!empty($record['my_vucc_grids'])) ? $record['my_vucc_grids'] : '',
				'COL_NAME' => (!empty($record['name'])) ? $record['name'] : '',
				'COL_NAME_INTL' => (!empty($record['name_intl'])) ? $record['name_intl'] : '',
				'COL_NOTES' => (!empty($record['notes'])) ? $record['notes'] : '',
				'COL_NOTES_INTL' => (!empty($record['notes_intl'])) ? $record['notes_intl'] : '',
				'COL_NR_BURSTS' => (!empty($record['nr_bursts'])) ? $record['nr_bursts'] : null,
				'COL_NR_PINGS' => (!empty($record['nr_pings'])) ? $record['nr_pings'] : null,
				'COL_OPERATOR' => $operatorName,
				'COL_OWNER_CALLSIGN' => (!empty($record['owner_callsign'])) ? $record['owner_callsign'] : '',
				'COL_PFX' => (!empty($record['pfx'])) ? $record['pfx'] : '',
				'COL_PRECEDENCE' => (!empty($record['precedence'])) ? $record['precedence'] : '',
				'COL_PROP_MODE' => (!empty($record['prop_mode'])) ? $record['prop_mode'] : '',
				'COL_PUBLIC_KEY' => (!empty($record['public_key'])) ? $record['public_key'] : '',
				'COL_HRDLOG_QSO_UPLOAD_DATE' => $input_hrdlog_qso_upload_date,
				'COL_HRDLOG_QSO_UPLOAD_STATUS' => $input_hrdlog_qso_upload_status,
				'COL_QRZCOM_QSO_UPLOAD_DATE' => $input_qrzcom_qso_upload_date,
				'COL_QRZCOM_QSO_UPLOAD_STATUS' => $input_qrzcom_qso_upload_status,
				'COL_QRZCOM_QSO_DOWNLOAD_DATE' => $input_qrzcom_qso_download_date,
				'COL_QRZCOM_QSO_DOWNLOAD_STATUS' => $input_qrzcom_qso_download_status,
				'COL_DCL_QSLSDATE' => $input_dcl_qso_upload_date,
				'COL_DCL_QSL_SENT' => $input_dcl_qso_upload_status,
				'COL_DCL_QSLRDATE' => (!empty($record['dcl_qslrdate'])) ? $record['dcl_qslrdate'] : null,
				'COL_DCL_QSL_RCVD' => (!empty($record['dcl_qsl_rcvd'])) ? (strtoupper($record['dcl_qsl_rcvd']) === 'V' ? 'Y' : $record['dcl_qsl_rcvd']) : null,
				'COL_QSL_RCVD' => $input_qsl_rcvd,
				'COL_QSL_RCVD_VIA' => $input_qsl_rcvd_via,
				'COL_QSL_SENT' => $input_qsl_sent,
				'COL_QSL_SENT_VIA' => $input_qsl_sent_via,
				'COL_QSL_VIA' => (!empty($record['qsl_via'])) ? $record['qsl_via'] : '',
				'COL_QSLMSG' => $qslmsg,
				'COL_QSLMSG_RCVD' => (!empty($record['qslmsg_rcvd'])) ? $record['qslmsg_rcvd'] : '',
				'COL_QSLRDATE' => $input_qslrdate,
				'COL_QSLSDATE' => $input_qslsdate,
				'COL_QSO_COMPLETE' => (!empty($record['qso_complete'])) ? $record['qso_complete'] : '',
				'COL_QSO_DATE' => (!empty($record['qso_date'])) ? $record['qso_date'] : null,
				'COL_QSO_DATE_OFF' => (!empty($record['qso_date_off'])) ? $record['qso_date_off'] : null,
				'COL_QTH' => (!empty($record['qth'])) ? $record['qth'] : '',
				'COL_QTH_INTL' => (!empty($record['qth_intl'])) ? $record['qth_intl'] : '',
				'COL_REGION' => (!empty($record['region'])) ? $record['region'] : '',
				'COL_RIG' => (!empty($record['rig'])) ? $record['rig'] : '',
				'COL_RIG_INTL' => (!empty($record['rig_intl'])) ? $record['rig_intl'] : '',
				'COL_RST_RCVD' => $rst_rx,
				'COL_RST_SENT' => $rst_tx,
				'COL_RX_PWR' => (is_numeric($rx_pwr) ? $rx_pwr : null),
				'COL_SAT_MODE' => (!empty($record['sat_mode'])) ? $record['sat_mode'] : '',
				'COL_SAT_NAME' => (!empty($record['sat_name'])) ? $record['sat_name'] : '',
				'COL_SFI' => (isset($record['sfi']) && is_numeric($record['sfi'])) ? $record['sfi'] : null,
				'COL_SIG' => (!empty($record['sig'])) ? $record['sig'] : '',
				'COL_SIG_INFO' => $sig_info,
				'COL_SIG_INFO_INTL' => $sig_info_intl,
				'COL_SIG_INTL' => (!empty($record['sig_intl'])) ? $record['sig_intl'] : '',
				'COL_SILENT_KEY' => (!empty($record['silent_key'])) ? $record['silent_key'] : '',
				'COL_SKCC' => (!empty($record['skcc'])) ? $record['skcc'] : '',
				'COL_SOTA_REF' => (!empty($record['sota_ref'])) ? $record['sota_ref'] : '',
				'COL_WWFF_REF' => (!empty($record['wwff_ref'])) ? $record['wwff_ref'] : '',
				'COL_POTA_REF' => (!empty($record['pota_ref'])) ? $record['pota_ref'] : '',
				'COL_SRX' => (!empty($record['srx'])) ? (int)$record['srx'] : null,
				//convert to integer to make sure no invalid entries are imported
				'COL_SRX_STRING' => (!empty($record['srx_string'])) ? $record['srx_string'] : '',
				'COL_STATE' => (!empty($record['state'])) ? strtoupper($record['state']) : '',
				'COL_STATION_CALLSIGN' => trim((!empty($record['station_callsign'])) ? $record['station_callsign'] : ''),
				//convert to integer to make sure no invalid entries are imported
				'COL_STX' => (!empty($record['stx'])) ? (int)$record['stx'] : null,
				'COL_STX_STRING' => (!empty($record['stx_string'])) ? $record['stx_string'] : '',
				'COL_SUBMODE' => $input_submode,
				'COL_SWL' => (!empty($record['swl'])) ? $record['swl'] : null,
				'COL_TEN_TEN' => (!empty($record['ten_ten'])) ? $record['ten_ten'] : null,
				'COL_TIME_ON' => $time_on,
				'COL_TIME_OFF' => $time_off,
				'COL_TX_PWR' => (!empty($tx_pwr)) ? $tx_pwr : null,
				'COL_UKSMG' => (!empty($record['uksmg'])) ? $record['uksmg'] : '',
				'COL_USACA_COUNTIES' => (!empty($record['usaca_counties'])) ? $record['usaca_counties'] : '',
				'COL_VUCC_GRIDS' => $input_vucc_grids,
				'COL_WEB' => (!empty($record['web'])) ? $record['web'] : '',
				'COL_MORSE_KEY_INFO' => (!empty($record['morse_key_info'])) ? $record['morse_key_info'] : '',
				'COL_MORSE_KEY_TYPE' => (!empty($record['morse_key_type'])) ? $record['morse_key_type'] : '',
			);

			// Collect field information from the station profile table thats required for the QSO.
			if ($station_id != "0") {
				$row = $this->station_row($station_id);
				if ($row !== null) {
					$data['station_id'] = $station_id;
					$data = array_merge($data, $this->station_qso_fields($row));
				}
			}

			if ($apicall && (($this->config->item('mqtt_server') ?? '') != '')) {
				$this->load->is_loaded('Mh') ?: $this->load->library('Mh');
				$h_user = $this->stations->get_user_from_station($station_id);
				$event_data = $data;
				$event_data['user_name'] = ($h_user->user_name ?? '');
				$event_data['user_id'] = ($h_user->user_id ?? '');
				$this->mh->wl_event('qso/logged/api/'.($h_user->user_id ?? ''), json_encode($event_data));
				unset($event_data);
				unset($h_user);
			}
			// Save QSO
			if ($batchmode) {
				$raw_qso = $this->add_qso($data, $skipexport, $batchmode);
				$returner['raw_qso'] = $raw_qso;
				$data = '';
				$raw_qso = '';
			} else {
				$this->add_qso($data, $skipexport);
			}

		} else {
			$my_error .= "Date/Time: " . ($time_on ?? 'N/A') . " Callsign: " . ($record['call'] ?? 'N/A') . " Band: " . ($band ?? 'N/A') . " ".__("Duplicate for")." ". ($station_profile_call ?? 'N/A') . "<br>";
		}

		if ($batchmode) {
			$returner['error'] = $my_error ?? '';
			if (($my_error ?? '') != '') { $returner['error_category'] = 'duplicate'; }
		} else {
			if (($my_error ?? '') != '') { $returner['error_category'] = 'duplicate'; }
			$returner = $my_error;
		}
		$record = [];
		return $returner;
	}

	function update_dok($record, $ignoreAmbiguous, $onlyConfirmed, $overwriteDok) {
		$this->load->model('logbooks_model');
		$custom_date_format = $this->session->userdata('user_date_format');
		$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));

		if (isset($record['call'])) {
			$call = strtoupper($record['call']);
		} else {
			return array(3, 'Callsign not found');
		}

		// Join date+time
		$time_on = date('Y-m-d', strtotime($record['qso_date'])) . " " . date('H:i', strtotime($record['time_on']));

		// Store Band
		if (isset($record['band'])) {
			$band = strtolower($record['band']);
		} else {
			if (isset($record['freq']) && !empty($record['freq'])) {
				$band = $this->frequency->GetBand($record['freq']);
			} else {
				$band = '';
			}
		}

		if (isset($record['mode'])) {
			$mode = $record['mode'];
		} else {
			$mode = '';
		}

		if (isset($record['darc_dok'])) {
			$darc_dok = $record['darc_dok'];
		} else {
			$darc_dok = '';
		}

		if ($darc_dok != '') {
		$bindings=[];
			$sql="select COL_PRIMARY_KEY, COL_DARC_DOK, COL_DCL_QSL_RCVD from ".$this->config->item('table_name')."
			where col_call=? and col_band=? and col_mode=? and station_id in ?
			AND COL_TIME_ON >= DATE_ADD(DATE_FORMAT(?, '%Y-%m-%d %H:%i' ), INTERVAL -15 MINUTE) AND COL_TIME_ON <= DATE_ADD(DATE_FORMAT(?, '%Y-%m-%d %H:%i' ), INTERVAL +15 MINUTE)";
			$bindings[]=$call;
			$bindings[]=$band;
			$bindings[]=$mode;
			$bindings[]=$logbooks_locations_array;
			$bindings[]=$time_on;
			$bindings[]=$time_on;
			$check = $this->db->query($sql,$bindings);
			if ($check->num_rows() != 1) {
				if ($ignoreAmbiguous == '1') {
					return array();
				} else {
					return array(2, $result['message'] = "<tr><td>" . date($custom_date_format, strtotime($record['qso_date'])) . "</td><td>" . date('H:i', strtotime($record['time_on'])) . "</td><td class=\"callsign\">" . $call . "</td><td>" . $band . "</td><td>" . $mode . "</td><td></td><td>" . (preg_match('/^[A-Y]\d{2}$/', $darc_dok) ? '<a href="https://www.darc.de/' . $darc_dok . '" target="_blank">' . $darc_dok . '</a>' : (preg_match('/^Z\d{2}$/', $darc_dok) ? '<a href="https://' . $darc_dok . '.vfdb.org" target="_blank">' . $darc_dok . '</a>' : $darc_dok)) . "</td><td>" . __("QSO could not be matched") . "</td></tr>");
				}
			} else {
				$dcl_recvd='';
				$dcl_qsl_status = '';
				// Ref https://confluence.darc.de/pages/viewpage.action?pageId=21037270 for meaning of cmnoiwx
				switch ($record['app_dcl_status'] ?? '') {
					case 'c':
						$dcl_qsl_status = __("confirmed by LoTW/Clublog/eQSL/Contest");
						$dcl_recvd='Y';
						break;
					case 'm':
					case 'n':
					case 'o':
						$dcl_qsl_status = __("confirmed by award manager");
						$dcl_recvd='Y';
						break;
					case 'i':
						$dcl_qsl_status = __("confirmed by cross-check of DCL data");
						$dcl_recvd='Y';
						break;
					case 'w':
						$dcl_qsl_status = __("confirmation pending");
						break;
					case 'x':
						$dcl_qsl_status = __("unconfirmed");
						break;
					default:
						$dcl_qsl_status = __("unknown");
				}
				if ((($dcl_recvd ?? 'N') == 'Y') && (($check->row()->COL_DCL_QSL_RCVD ?? 'N') != 'Y')) {	// If DCL confirmed, but local not --> mark DCL as received
					$this->mark_dcl_rcvd($check->row()->COL_PRIMARY_KEY);
				}
				if ($check->row()->COL_DARC_DOK != $darc_dok) {
					if ($onlyConfirmed == '1') {
						if (($dcl_recvd ?? 'N') == 'Y') {
							if ($check->row()->COL_DARC_DOK == '' || $overwriteDok == '1') {
								$this->set_dok($check->row()->COL_PRIMARY_KEY, $darc_dok);
								return array(0, '');
							} else {
								return array(1, $result['message'] = "<tr><td>" . date($custom_date_format, strtotime($record['qso_date'])) . "</td><td>" . date('H:i', strtotime($record['time_on'])) . "</td><td><a id=\"edit_qso\" class=\"callsign\" href=\"javascript:displayQso(" . $check->row()->COL_PRIMARY_KEY . ")\">" . $call . "</a></td><td>" . $band . "</td><td>" . $mode . "</td><td>" . ($check->row()->COL_DARC_DOK == '' ? 'n/a' : (preg_match('/^[A-Y]\d{2}$/', $check->row()->COL_DARC_DOK) ? '<a href="https://www.darc.de/' . $check->row()->COL_DARC_DOK . '" target="_blank">' . $check->row()->COL_DARC_DOK . '</a>' : (preg_match('/^Z\d{2}$/', $check->row()->COL_DARC_DOK) ? '<a href="https://' . $check->row()->COL_DARC_DOK . '.vfdb.org" target="_blank">' . $check->row()->COL_DARC_DOK . '</a>' : $check->row()->COL_DARC_DOK))) . "</td><td>" . (preg_match('/^[A-Y]\d{2}$/', $darc_dok) ? '<a href="https://www.darc.de/' . $darc_dok . '" target="_blank">' . $darc_dok . '</a>' : (preg_match('/^Z\d{2}$/', $darc_dok) ? '<a href="https://' . $darc_dok . '.vfdb.org" target="_blank">' . $darc_dok . '</a>' : $darc_dok)) . "</td><td>" . $dcl_qsl_status . "</td></tr>");
							}
						} else {
							return array(1, $result['message'] = "<tr><td>" . date($custom_date_format, strtotime($record['qso_date'])) . "</td><td>" . date('H:i', strtotime($record['time_on'])) . "</td><td><a id=\"edit_qso\" class=\"callsign\" href=\"javascript:displayQso(" . $check->row()->COL_PRIMARY_KEY . ")\">" . $call . "</a></td><td>" . $band . "</td><td>" . $mode . "</td><td>" . ($check->row()->COL_DARC_DOK == '' ? 'n/a' : (preg_match('/^[A-Y]\d{2}$/', $check->row()->COL_DARC_DOK) ? '<a href="https://www.darc.de/' . $check->row()->COL_DARC_DOK . '" target="_blank">' . $check->row()->COL_DARC_DOK . '</a>' : (preg_match('/^Z\d{2}$/', $check->row()->COL_DARC_DOK) ? '<a href="https://' . $check->row()->COL_DARC_DOK . '.vfdb.org" target="_blank">' . $check->row()->COL_DARC_DOK . '</a>' : $check->row()->COL_DARC_DOK))) . "</td><td>" . (preg_match('/^[A-Y]\d{2}$/', $darc_dok) ? '<a href="https://www.darc.de/' . $darc_dok . '" target="_blank">' . $darc_dok . '</a>' : (preg_match('/^Z\d{2}$/', $darc_dok) ? '<a href="https://' . $darc_dok . '.vfdb.org" target="_blank">' . $darc_dok . '</a>' : $darc_dok)) . "</td><td>" . $dcl_qsl_status . "</td></tr>");
						}
					} else {
						if ($check->row()->COL_DARC_DOK == '' || $overwriteDok == '1') {
							$this->set_dok($check->row()->COL_PRIMARY_KEY, $darc_dok);
							return array(0, '');
						} else {
							return array(1, $result['message'] = "<tr><td>" . date($custom_date_format, strtotime($record['qso_date'])) . "</td><td>" . date('H:i', strtotime($record['time_on'])) . "</td><td><a id=\"edit_qso\" class=\"callsign\" href=\"javascript:displayQso(" . $check->row()->COL_PRIMARY_KEY . ")\">" . $call . "</a></td><td>" . $band . "</td><td>" . $mode . "</td><td>" . ($check->row()->COL_DARC_DOK == '' ? 'n/a' : (preg_match('/^[A-Y]\d{2}$/', $check->row()->COL_DARC_DOK) ? '<a href="https://www.darc.de/' . $check->row()->COL_DARC_DOK . '" target="_blank">' . $check->row()->COL_DARC_DOK . '</a>' : (preg_match('/^Z\d{2}$/', $check->row()->COL_DARC_DOK) ? '<a href="https://' . $check->row()->COL_DARC_DOK . '.vfdb.org" target="_blank">' . $check->row()->COL_DARC_DOK . '</a>' : $check->row()->COL_DARC_DOK))) . "</td><td>" . (preg_match('/^[A-Y]\d{2}$/', $darc_dok) ? '<a href="https://www.darc.de/' . $darc_dok . '" target="_blank">' . $darc_dok . '</a>' : (preg_match('/^Z\d{2}$/', $darc_dok) ? '<a href="https://' . $darc_dok . '.vfdb.org" target="_blank">' . $darc_dok . '</a>' : $darc_dok)) . "</td><td>" . $dcl_qsl_status . "</td></tr>");
						}
					}
				}
			}
		}
	}

	function update_pota($record) {
		$this->load->model('logbooks_model');
		$custom_date_format = $this->session->userdata('user_date_format');
		$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));

		if (isset($record['call'])) {
			$call = strtoupper($record['call']);
		} else {
			return array(3, 'Callsign not found');
		}

		// Join date+time
		$time_on = date('Y-m-d', strtotime($record['qso_date'])) . " " . date('H:i', strtotime($record['time_on']));

		// Store Band
		if (isset($record['band'])) {
			$band = strtolower($record['band']);
		} else {
			$band = '';
		}

		if (isset($record['mode'])) {
			$mode = $record['mode'];
		} else {
			$mode = '';
		}

		if (isset($record['pota_ref'])) {
			$pota_ref = $record['pota_ref'];
		} else {
			$pota_ref = '';
		}

		if ($pota_ref != '') {
			if (substr(strtoupper($call), -2) == "/P") {
				$sql = "SELECT COL_PRIMARY_KEY, COL_POTA_REF FROM ".$this->config->item('table_name')." WHERE COL_CALL = ? AND COL_TIME_ON >= DATE_ADD(DATE_FORMAT(?, '%Y-%m-%d %H:%i' ), INTERVAL -15 MINUTE) AND COL_TIME_ON <= DATE_ADD(DATE_FORMAT(?, '%Y-%m-%d %H:%i' ), INTERVAL +15 MINUTE) AND COL_BAND = ? AND UPPER(COL_MODE) = ? AND station_id IN ?;";
				$check = $this->db->query($sql, array($call, $time_on, $time_on, $band, strtoupper($mode), $logbooks_locations_array));
			} else {
				$sql = "SELECT COL_PRIMARY_KEY, COL_POTA_REF FROM ".$this->config->item('table_name')." WHERE (COL_CALL = ? OR COL_CALL = ?) AND COL_TIME_ON >= DATE_ADD(DATE_FORMAT(?, '%Y-%m-%d %H:%i' ), INTERVAL -15 MINUTE) AND COL_TIME_ON <= DATE_ADD(DATE_FORMAT(?, '%Y-%m-%d %H:%i' ), INTERVAL +15 MINUTE) AND COL_BAND = ? AND UPPER(COL_MODE) = ? AND station_id IN ?;";
				$check = $this->db->query($sql, array($call, $call."/P", $time_on, $time_on, $band, strtoupper($mode), $logbooks_locations_array));
			}
			if ($check->num_rows() != 1) {
				return array(2, $result['message'] = "<tr><td>" . date($custom_date_format, strtotime($record['qso_date'])) . "</td><td>" . date('H:i', strtotime($record['time_on'])) . "</td><td class=\"callsign\">" . $call . "</td><td>" . $band . "</td><td>" . $mode . "</td><td></td><td><a href='https://pota.app/#/park/".$pota_ref."' _target='_blank'>".$pota_ref."</a></td><td>" . __("QSO could not be matched") . "</td></tr>");
			} else {
				if (str_contains(($check->row()->COL_POTA_REF ?? ''), $pota_ref)) {
					return array(1, $result['message'] = "<tr><td>" . date($custom_date_format, strtotime($record['qso_date'])) . "</td><td>" . date('H:i', strtotime($record['time_on'])) . "</td><td class=\"callsign\">" . $call . "</td><td>" . $band . "</td><td>" . $mode . "</td><td>".$check->row()->COL_POTA_REF."</td><td><a href='https://pota.app/#/park/".$pota_ref."' _target='_blank'>".$pota_ref."</a></td><td>" . __("POTA reference already in log") . "</td></tr>");
				} else {
					$this->set_pota_ref($check->row()->COL_PRIMARY_KEY, $check->row()->COL_POTA_REF, $pota_ref);
					return array(0, $result['message'] = "<tr><td>" . date($custom_date_format, strtotime($record['qso_date'])) . "</td><td>" . date('H:i', strtotime($record['time_on'])) . "</td><td class=\"callsign\">" . $call . "</td><td>" . $band . "</td><td>" . $mode . "</td><td>".$check->row()->COL_POTA_REF."</td><td><a href='https://pota.app/#/park/".$pota_ref."' _target='_blank'>".$pota_ref."</a></td><td>" . __("QSO updated") . " (" . $check->row()->COL_POTA_REF . ($check->row()->COL_POTA_REF != '' ? ',' : "") . $pota_ref . ")</td></tr>");
				}
			}
		}
	}

	function set_dok($key, $dok) {
		$data = array(
			'COL_DARC_DOK' => $dok,
		);

		$this->db->where(array('COL_PRIMARY_KEY' => $key));
		$this->db->update($this->config->item('table_name'), $data);
		return;
	}

	/**
	 * Sets the ADIF contest name (COL_CONTEST_ID) in logbook
	 *
	 * @param int $qso_id The ID of the QSO.
	 * @param int $contest_adif_id The contest adif id, if 0 empty
	 */
	function set_contest($qso_id, $contest_adif_id = 0) {

		if ($contest_adif_id != 0) {
			$sql = "SELECT id, adifname FROM contest WHERE active = 1 AND id = ?;";
			$nameQuery = $this->db->query($sql, [$contest_adif_id]);
			$adifname = $nameQuery->row() ? $nameQuery->row()->adifname : '';
		} else {
			$adifname = '';
		}

		$table_name = $this->config->item('table_name');
		$sql = "UPDATE {$table_name} SET COL_CONTEST_ID = ? WHERE COL_PRIMARY_KEY = ?;";
		$this->db->query($sql, [$adifname, $qso_id]);
		return;
	}

	function mark_dcl_rcvd($key) {
		$data = array(
			'COL_DCL_QSL_RCVD' => 'Y',
		);

		$this->db->where(array('COL_PRIMARY_KEY' => $key));
		$this->db->update($this->config->item('table_name'), $data);
		return;
	}

	function set_pota_ref($key, $existing_pota, $new_pota) {
		if ($existing_pota == '') {
			$data = array(
				'COL_POTA_REF' => $new_pota,
			);
		} else {
			$data = array(
				'COL_POTA_REF' => $existing_pota.",".$new_pota,
			);
		}
		$this->db->where(array('COL_PRIMARY_KEY' => $key));
		$this->db->update($this->config->item('table_name'), $data);
		return;
	}

	function get_main_mode_from_mode($mode) {
		return ($this->get_main_mode_if_submode($mode) == null ? $mode : $this->get_main_mode_if_submode($mode));
	}

	function get_main_mode_if_submode($mode) {
		if (array_key_exists($mode, $this->oop_modes)) {
			return ($this->oop_modes[$mode][0]);
		} else {
			return null;
		}
	}

	public function get_entity($dxcc) {
		$sql = "SELECT `adif`, `name`, `cqz`, `ituz`, `cont`, `lat`, `long` FROM dxcc_entities WHERE adif = ?";
		$query = $this->db->query($sql, $dxcc);

		if ($query->result() > 0) {
			$row = $query->row_array();
			return $row;
		}
		return '';
	}

	public function check_for_station_id() {
		$this->db->select('COL_PRIMARY_KEY, COL_TIME_ON, COL_CALL, COL_MODE, COL_BAND, COL_STATION_CALLSIGN');
		$this->db->where('station_id =', NULL);
		$this->db->or_where("station_id", 0);
		$query = $this->db->get($this->config->item('table_name'));
		if ($query->num_rows() >= 1) {
			return $query->result();
		} else {
			return 0;
		}
	}

	public function loadCallBook($callsign, $use_fullname = false) {
		$callbook = null;
		try {
			if (!$this->load->is_loaded('callbook')) {
				$this->load->library('callbook');
			}

			$callbook = $this->callbook->getCallbookData($callsign);

		} catch (Throwable $e) {
			log_message("error", "Callbook loading failed: " . $e->getMessage());
		}
		return $callbook;
	}

	public function update_station_ids($station_id, $station_callsign, $qsoids) {

		if (! empty($qsoids)) {
			$data = array(
				'station_id' => $station_id,
			);

			$this->db->where_in('COL_PRIMARY_KEY', $qsoids);
			$this->db->group_start();
			$this->db->where(array('station_id' => NULL));
			$this->db->or_where(array('station_id' => 0));	// 0 is also unassigned, compare mig_185
			$this->db->group_end();
			if ($station_callsign == '') {
				$this->db->where(array('col_station_callsign' => NULL));
			} else {
				$this->db->where('col_station_callsign', trim($station_callsign));
			}
			$this->db->update($this->config->item('table_name'), $data);
			if ($this->db->affected_rows() > 0) {
				return TRUE;
			} else {
				return FALSE;
			}
		} else {
			return FALSE;
		}
	}

	public function parse_frequency($frequency) {
		if (is_int($frequency))
			return $frequency;

		if (is_string($frequency)) {
			$frequency = strtoupper($frequency);
			$frequency = str_replace(" ", "", $frequency);
			$frequency = str_replace("HZ", "", $frequency);
			$frequency = str_replace(["K", "M", "G", "T"], ["E3", "E6", "E9", "E12"], $frequency);

			// this double conversion will take a string like "3700e3" and convert it into 3700000
			return (int)(float) $frequency;
		}

		return 0;
	}

	/*
     * This function returns the the whole list of dxcc_entities used in various places
     */
	function fetchDxcc() {
		$sql = "select adif, prefix, name, date(end) Enddate, date(start) Startdate from dxcc_entities";

		$sql .= ' order by prefix';
		$query = $this->db->query($sql);

		return $query->result();
	}

	/*
     * This function returns the whole list of iotas used in various places
     */
	function fetchIota() {
		$sql = "select tag, name from iota";

		$sql .= ' order by tag';
		$query = $this->db->query($sql);

		return $query->result();
	}

	function get_dcl_qsos_to_upload($station_id, $from, $till) {

		$sql = 'select *, dxcc_entities.name as station_country from ' . $this->config->item('table_name') . ' thcv ' .
			' left join station_profile on thcv.station_id = station_profile.station_id' .
			' left outer join dxcc_entities on thcv.col_my_dxcc = dxcc_entities.adif' .
			' where thcv.station_id = ?' .
			' and (COL_DCL_QSL_SENT not in ("Y","I") OR COL_DCL_QSL_SENT is null)'.
			' and COL_TIME_ON>? and COL_TIME_ON<?';
		$binding[] = $station_id;
		$binding[] = date('Y-m-d', $from);
		$binding[] = date('Y-m-d', $till);

		$query = $this->db->query($sql, $binding);
		return $query;
	}

	function get_lotw_qsos_to_upload($station_id, $start_date, $end_date) {

		$this->db->select('COL_PRIMARY_KEY,COL_CALL, COL_BAND, COL_BAND_RX, COL_TIME_ON, COL_RST_RCVD, COL_RST_SENT, COL_MODE, COL_SUBMODE, COL_FREQ, COL_FREQ_RX, COL_GRIDSQUARE, COL_SAT_NAME, COL_PROP_MODE, COL_LOTW_QSL_SENT, station_id');

		$this->db->where("station_id", $station_id);
		$this->db->group_start();
		$this->db->where('COL_LOTW_QSL_SENT', NULL);
		$this->db->or_where_not_in('COL_LOTW_QSL_SENT', array("Y", "I"));
		$this->db->group_end();
		// Only add check for unsupported modes if not empty. Otherwise SQL will fail
		if (!empty($this->config->item('lotw_unsupported_prop_modes'))) {
			$this->db->group_start();
			$this->db->where('COL_PROP_MODE', null);
			$this->db->or_where_not_in('COL_PROP_MODE', $this->config->item('lotw_unsupported_prop_modes'));
			$this->db->group_end();
		}
		$this->db->where('COL_TIME_ON >=', $start_date);
		$this->db->where('COL_TIME_ON <=', $end_date);
		$this->db->order_by("COL_TIME_ON", "desc");

		$query = $this->db->get($this->config->item('table_name'));

		return $query;
	}

	function mark_dcl_sent($qso_id) {

		$data = array(
			'COL_DCL_QSLSDATE' => date("Y-m-d H:i:s"),
			'COL_DCL_QSL_SENT' => 'Y',
		);


		$this->db->where('COL_PRIMARY_KEY', $qso_id);

		$this->db->update($this->config->item('table_name'), $data);

		return "Updated";
	}

	function mark_lotw_sent($qso_id) {

		$data = array(
			'COL_LOTW_QSLSDATE' => date("Y-m-d H:i:s"),
			'COL_LOTW_QSL_SENT' => 'Y',
		);

		$this->db->where('COL_PRIMARY_KEY', $qso_id);
		$this->db->update($this->config->item('table_name'), $data);

		return "Updated";
	}

	function lotw_invalid_sats() {
		$sats = array();
		$this->db->select('COALESCE(NULLIF(name, \'\'), NULLIF(displayname, \'\')) AS satname');
		$this->db->where('lotw', 'N');
		$this->db->having('satname !=', null);
		$query = $this->db->get('satellite');
		if ($query->num_rows() > 0){
			foreach ($query->result() as $row) {
				array_push($sats, $row->satname);
			}
		}
		return $sats;
	}

	function mark_lotw_ignore($station_id) {
		$invalid_sats = $this->lotw_invalid_sats();
		$data = array(
			'COL_LOTW_QSLSDATE' => null,
			'COL_LOTW_QSL_SENT' => 'I',
			'COL_LOTW_QSLRDATE' => null,
			'COL_LOTW_QSL_RCVD' => 'I',
		);
		$this->db->where("station_id", $station_id);
		$this->db->group_start();
			$this->db->where('COL_LOTW_QSL_SENT !=', 'I');
			$this->db->or_where('COL_LOTW_QSL_SENT', null);
		$this->db->group_end();
		$this->db->group_start();
			$this->db->group_start();
				$this->db->where('COL_PROP_MODE', 'SAT');
				$this->db->group_start();
					$this->db->where('COL_SAT_NAME', '');
					$this->db->or_where('COL_SAT_NAME', null);
				$this->db->group_end();
			$this->db->group_end();
			// Only add check for unsupported SATs if not empty. Otherwise SQL will fail
			if (!empty($invalid_sats)) {
				$this->db->or_group_start();
					$this->db->where('COL_PROP_MODE', 'SAT');
					$this->db->where_in('COL_SAT_NAME', $invalid_sats);
				$this->db->group_end();
			}
			// Only add check for unsupported modes if not empty. Otherwise SQL will fail
			if (!empty($this->config->item('lotw_unsupported_prop_modes'))) {
				$this->db->or_group_start();
					$this->db->where_in('COL_PROP_MODE', $this->config->item('lotw_unsupported_prop_modes'));
				$this->db->group_end();
			}
		$this->db->group_end();
		$this->db->update($this->config->item('table_name'), $data);
	}

	function county_qso_details($state, $county, $postdata = array()) {
		$this->load->model('logbooks_model');
		$logbooks_locations_array = $this->logbooks_model->list_logbook_relationships($this->session->userdata('active_station_logbook'));

		// COL_CNTY is stored as "STATE,COUNTY", but $county can arrive bare
		// (map click) or prefixed (state list dialog), so match on the bare
		// name, case-insensitively. Raw SQL because CI3's where() cannot
		// bind arguments inside SUBSTRING_INDEX() (comma parsing fatals).
		$this->load->model('counties');
		$bare_county = $this->counties->bare_county($county);

		$table = $this->config->item('table_name');
		$station_placeholders = implode(',', array_fill(0, count($logbooks_locations_array), '?'));

		// Band/Mode follow the counties award filter so the dialog matches
		// what the map and state list are showing.
		$this->load->library('Genfunctions');
		$binding = array_merge($logbooks_locations_array, [strtoupper($state), strtoupper($bare_county)]);
		$band_condition = $this->counties->band_condition($postdata['band'] ?? 'All', $binding);
		$mode_condition = $this->genfunctions->addModeToQuery($postdata['mode'] ?? 'All', $binding);

		$sql = "select thcv.*, station_profile.*, dxcc_entities.*, lotw_users.*, satellite.displayname as sat_displayname, satellite.name as sat_name
			from $table thcv
			join station_profile on station_profile.station_id = thcv.station_id
			left outer join dxcc_entities on dxcc_entities.adif = thcv.COL_DXCC
			left outer join lotw_users on lotw_users.callsign = thcv.col_call
			left outer join satellite on thcv.col_prop_mode = 'SAT' and thcv.col_sat_name = COALESCE(NULLIF(satellite.name, ''), NULLIF(satellite.displayname, ''))
			where thcv.station_id in ($station_placeholders)
			and UPPER(thcv.COL_STATE) = ?
			and UPPER(TRIM(SUBSTRING_INDEX(thcv.COL_CNTY, ',', -1))) = ?
			$band_condition
			$mode_condition";

		return $this->db->query($sql, $binding);
	}

	public function check_qso_is_accessible($id, $user_id = null) {
		$user_id = $user_id ?? $this->session->userdata('user_id');
		// check if qso belongs to user
		$this->db->select($this->config->item('table_name') . '.COL_PRIMARY_KEY');
		$this->db->join('station_profile', $this->config->item('table_name') . '.station_id = station_profile.station_id');
		$this->db->where('station_profile.user_id', $user_id);
		$this->db->where($this->config->item('table_name') . '.COL_PRIMARY_KEY', $id);
		$query = $this->db->get($this->config->item('table_name'));
		if ($query->num_rows() == 1) {
			return true;
		}
		return false;
	}

	// [JSON PLOT] return array for plot qso for map //
	public function get_plot_array_for_map($qsos_result, $isVisitor = false) {
		if (!$this->load->is_loaded('Qra')) {
			$this->load->library('Qra');
		}

		$json["markers"] = array();

		foreach ($qsos_result as $row) {
			$plot = array('lat' => 0, 'lng' => 0, 'html' => '', 'label' => '', 'confirmed' => 'N');

			if ($isVisitor == true) {
				$plot['label'] = $row->COL_CALL;
			} else {
				$plot['label'] = '<button type="button" class="btn btn-link text-decoration-none p-0 callsign" id="edit_qso" onclick="displayQso('.$row->COL_PRIMARY_KEY.')"><h3>'.$row->COL_CALL.'</h3></button>';
			}

			$plot['html'] = "";
			if ($row->COL_NAME != null) {
				$plot['html'] .= "Name: " . html_escape($row->COL_NAME) . "<br />";
			}
			$date_cat = "Date";

			// Get Date format
			if ($this->session->userdata('user_date_format')) {
				// If Logged in and session exists
				$user_date_format = $this->session->userdata('user_date_format');
			} else {
				// Get Default date format from /config/wavelog.php
				$user_date_format = $this->config->item('qso_date_format');
			}

			$qso_time_on = new DateTime($row->COL_TIME_ON);

			if ($this->uri->segment(1) == 'visitor') {
				$visitor_date_format = $this->config->item('qso_date_format');
				if ($this->config->item('show_time')) {
					$visitor_date_format .= ' H:i';
					$date_cat .= "/Time";
				}
				$qso_time_on = $qso_time_on->format($visitor_date_format);
			} else {
				$qso_time_on = $qso_time_on->format($user_date_format . ' H:i');
				$date_cat .= "/Time";
			}

			$plot['html'] .= $date_cat . ": " . $qso_time_on . "<br />";
			$plot['html'] .= ($row->COL_SAT_NAME != null) ? ("SAT: " . html_escape($row->COL_SAT_NAME) . "<br />") : ("Band: " . html_escape($row->COL_BAND) . "<br />");
			$plot['html'] .= "Mode: " . html_escape($row->COL_SUBMODE == null ? $row->COL_MODE : $row->COL_SUBMODE) . "<br />";

			// check if qso is confirmed //
			if (!$isVisitor) {
				$plot['confirmed'] = ($this->qso_is_confirmed($row) == true) ? "Y" : "N";
			}
			// check lat / lng (depend info source) //
			if ($row->COL_GRIDSQUARE != null) {
				$stn_loc = $this->qra->qra2latlong($row->COL_GRIDSQUARE);
				if (($this->session->userdata('user_locator') ?? '') != '') {
					$xbearing = $this->qra->get_bearing($this->session->userdata('user_locator'),$row->COL_GRIDSQUARE);
				}
			} elseif ($row->COL_VUCC_GRIDS != null) {
				$stn_loc = $this->qra->qra2latlong($row->COL_VUCC_GRIDS);
				if (($this->session->userdata('user_locator') ?? '') != '') {
					$xbearing = $this->qra->get_bearing($this->session->userdata('user_locator'),$row->COL_VUCC_GRIDS);
				}
			} else {
				if (isset($row->lat) && isset($row->long)) {
					$stn_loc = array($row->lat, $row->long);
				} else {
					continue;
				}
			}
			if (isset($xbearing)) {
				$plot['html'].=__("Bearing").': '.$xbearing."&deg;<br/>";
			}
			if (!is_array($stn_loc) || ($stn_loc[0] == 0 && $stn_loc[1] == 0)) {
				continue;
			}
			list($plot['lat'], $plot['lng']) = $stn_loc;
			// add plot //
			$json["markers"][] = $plot;
		}
		return $json;
	}

	// $skip_deprecated hides subdivisions that no longer exist; the QSO editor
	// keeps them so an old QSO still shows its state.
	public function get_states_by_dxcc($dxcc, $skip_deprecated = false) {
		$this->db->where('adif', $dxcc);
		if ($skip_deprecated) {
			$this->db->where('deprecated', 0);
		}
		$this->db->order_by('subdivision', 'ASC');
		return $this->db->get('primary_subdivisions');
	}

	// return if qso is confirmed (depend user option "qsl method") //
	public function qso_is_confirmed($qso) {
		$confirmed = false;
		$user_default_confirmation = $this->session->userdata('user_default_confirmation');
		if (isset($user_default_confirmation)) {
			$qso = (array) $qso;
			if (strpos($user_default_confirmation, 'Q') !== false) {        // QSL
				if (($qso['COL_QSL_RCVD'] ?? null) === 'Y') {
					$confirmed = true;
				}
			}
			if (strpos($user_default_confirmation, 'L') !== false) { // LoTW
				if (($qso['COL_LOTW_QSL_RCVD'] ?? null) === 'Y') {
					$confirmed = true;
				}
			}
			if (strpos($user_default_confirmation, 'E') !== false) { // eQsl
				if (($qso['COL_EQSL_QSL_RCVD'] ?? null) === 'Y') {
					$confirmed = true;
				}
			}
			if (strpos($user_default_confirmation, 'Z') !== false) { // QRZ
				if (($qso['COL_QRZCOM_QSO_DOWNLOAD_STATUS'] ?? null) === 'Y') {
					$confirmed = true;
				}
			}
			if (strpos($user_default_confirmation, 'C') !== false) { // Clublog
				if (($qso['COL_CLUBLOG_QSO_DOWNLOAD_STATUS'] ?? null) === 'Y') {
					$confirmed = true;
				}
			}
		}
		return $confirmed;
	}

	public function get_user_id_from_qso($qso_id) {

		$clean_qsoid = $this->security->xss_clean($qso_id);

		$sql =    'SELECT station_profile.user_id
                FROM ' . $this->config->item('table_name') . '
                INNER JOIN station_profile ON (' . $this->config->item('table_name') . '.station_id = station_profile.station_id)
                WHERE ' . $this->config->item('table_name') . '.COL_PRIMARY_KEY = ?';

		$result = $this->db->query($sql, $clean_qsoid);
		$row = $result->row();

		return $row->user_id;
	}
	function getLongRegion($region = '') {
		switch($region) {
		case 'AI':
			return 'African Italy';
			break;
		case 'BI':
			return 'Bear Island';
			break;
		case 'ET':
			return 'European Turkey';
			break;
		case 'IV':
			return 'ITU Vienna';
			break;
		case 'KO':
			return 'Kosovo';
			break;
		case 'SY':
			return 'Sicily';
			break;
		case 'SI':
			return 'Shetland Islands';
			break;
		default:
			return $region;
			break;
		}
	}


	function getContinent($dxcc) {
		$sql = "SELECT cont FROM dxcc_entities WHERE adif = ?";
		$query = $this->db->query($sql, $dxcc);

		if ($query->num_rows() == 1) {
			return $query->row()->cont;
		}
		return '';
	}

	function getContestQSO(array $station_ids, string $station_callsign, string $contest_id, string $callsign, string $band, string $mode, string $date, string $time)
	{

		//load QSO table
		$this->db->select('*');
		$this->db->from($this->config->item('table_name'));

		//load only for given station_ids
		$this->db->where_in('station_id', $station_ids);

		//load only for the station_callsign given
		$this->db->where('COL_STATION_CALLSIGN', trim(xss_clean($station_callsign)));

		//load only for the given contest id
		$this->db->where('COL_CONTEST_ID', xss_clean($contest_id));

		//load only for this qso partners callsign
		$this->db->where('COL_CALL', xss_clean($callsign));

		//load only for given band (no cleaning necessary because provided by wavelog itself)
		$this->db->where('COL_BAND', $band);

		//load only for specific mode if the mode is determinate. If not, omit it. In most cases, that should be fine. Also provided by wavelog itself, so no cleaning.
		if($mode != '') {
			$this->db->where('COL_MODE', $mode);
		}

		//prepare datetime from format '2099-12-31 13:47' to be usable in a performant query
		$datetime_raw = $date . ' ' . substr($time, 0, 2) . ':' . substr($time, 2, 2);
		$datetime = new DateTime($datetime_raw,new DateTimeZone('UTC'));
		$from_datetime = $datetime->format('Y-m-d H:i:s');
		$datetime->add(new DateInterval('PT1M'));
		$to_datetime = $datetime->format('Y-m-d H:i:s');

		//load only QSOs during this minute
		$this->db->where('COL_TIME_ON >=', $from_datetime);
		$this->db->where('COL_TIME_ON <', $to_datetime);

		//return whatever is left
		return $this->db->get();
	}

	function set_contest_fields($qso_primary_key, ?int $stx, ?string $stxstring, ?int $srx, ?string $srxstring) {

		//assemble data fields from input
		$data = $data = array(
			'COL_STX' => $stx,
			'COL_STX_STRING' => $stxstring == null ? null : substr($stxstring, 0, 32),
			'COL_SRX' => $srx,
			'COL_SRX_STRING' => $srxstring == null ? null : substr($srxstring, 0, 32)
		);

		//narrow db operation down to 1 QSO
		$this->db->where(array('COL_PRIMARY_KEY' => $qso_primary_key));

		//update data and return
		$this->db->update($this->config->item('table_name'), $data);
		return;
	}
}

function validateADIFDate($date, $format = 'Ymd') {
    try {
        $d = DateTime::createFromFormat($format, $date);

        // Check if parsing failed or if the formatted date doesn't match input
        if (!$d || $d->format($format) !== $date) {
            return false;
        }

        return true; // Valid date
    } catch (Exception $e) {
        return false; // Catch unexpected errors
    }
}
