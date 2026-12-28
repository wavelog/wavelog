<?php

use Wavelog\QSLManager\QSO;

if ( ! defined('BASEPATH')) exit('No direct script access allowed');

class Logbookadvanced extends CI_Controller {

	function __construct()
	{
		parent::__construct();
		$this->load->helper(array('form', 'url', 'psr4_autoloader'));

		if (!$this->user_model->authorize(2)) {
			$this->session->set_flashdata('error', __("You're not allowed to do that!"));
			redirect('dashboard');
		}
		if(!$this->load->is_loaded('DxccFlag')) {
			$this->load->library('DxccFlag');
		}
	}

	function index() {
		$this->load->model('stations');
		$this->load->model('logbookadvanced_model');
		$this->load->model('logbook_model');
		$this->load->model('bands');
		$this->load->model('iota');
		$this->load->model('dxcc');
		$this->load->model('user_options_model');

		$data = [];
		$data['page_title'] = __("Advanced logbook");
		$data['hasDatePicker'] = true;

		$userOptions = $this->user_options_model->get_options('LogbookAdvanced')->result();
		if (isset($userOptions[0])) {
			$data['options'] = $userOptions[0]->option_value;
		}

		$columnOrder = $this->user_options_model->get_options('LogbookAdvanced', array('option_name' => 'column_order', 'option_key' => 'order'))->row();
		$data['column_order'] = ($columnOrder && $this->isColumnOrderJson($columnOrder->option_value)) ? $columnOrder->option_value : '[]';

		$mapoptions['gridsquare_layer'] = $this->user_options_model->get_options('LogbookAdvancedMap',array('option_name'=>'gridsquare_layer','option_key'=>'boolean'))->row();
		$mapoptions['path_lines'] = $this->user_options_model->get_options('LogbookAdvancedMap',array('option_name'=>'path_lines','option_key'=>'boolean'))->row();
		$mapoptions['cqzones_layer'] = $this->user_options_model->get_options('LogbookAdvancedMap',array('option_name'=>'cqzones_layer','option_key'=>'boolean'))->row();
		$mapoptions['ituzones_layer'] = $this->user_options_model->get_options('LogbookAdvancedMap',array('option_name'=>'ituzones_layer','option_key'=>'boolean'))->row();
		$mapoptions['nightshadow_layer'] = $this->user_options_model->get_options('LogbookAdvancedMap',array('option_name'=>'nightshadow_layer','option_key'=>'boolean'))->row();

		$data['mapoptions'] = $mapoptions;
		$data['user_map_custom'] = $this->optionslib->get_map_custom();

		$data['adif_propmodes'] = $this->config->item('adif_propmodes');

		$active_station_id = $this->stations->find_active();
		$station_profile = $this->stations->profile($active_station_id);

		$pageData = [];
		$pageData['datePlaceholder'] = 'DD/MM/YYYY';
		$pageData['modes'] = $this->logbookadvanced_model->get_modes();
		$pageData['dxccarray'] = $this->logbook_model->fetchDxcc();
		$pageData['iotaarray'] = $this->logbook_model->fetchIota();
		$pageData['sats'] = $this->logbookadvanced_model->get_worked_sats();
		$pageData['orbits'] = $this->bands->get_worked_orbits();
		if (!empty($this->session->userdata('user_stations_active_log_only'))) {
			$pageData['station_profile'] = $this->logbooks_model->list_logbooks_linked($this->session->userdata('active_station_logbook'));
		} else {
			$pageData['station_profile'] = $this->stations->all_of_user();
		}
		$pageData['active_station_info'] = $station_profile->row();
		$pageData['homegrid'] = explode(',', $this->stations->find_gridsquare());
		$pageData['active_station_id'] = $active_station_id;

		$pageData['bands'] = $this->logbookadvanced_model->get_worked_bands();

		// Get Date format
		if($this->session->userdata('user_date_format')) {
			// If Logged in and session exists
			$pageData['custom_date_format'] = $this->session->userdata('user_date_format');
		} else {
			// Get Default date format from /config/wavelog.php
			$pageData['custom_date_format'] = $this->config->item('qso_date_format');
		}

		switch ($pageData['custom_date_format']) {
			case "d/m/y": $pageData['custom_date_format'] = 'DD/MM/YY'; break;
			case "d/m/Y": $pageData['custom_date_format'] = 'DD/MM/YYYY'; break;
			case "m/d/y": $pageData['custom_date_format'] = 'MM/DD/YY'; break;
			case "m/d/Y": $pageData['custom_date_format'] = 'MM/DD/YYYY'; break;
			case "d.m.Y": $pageData['custom_date_format'] = 'DD.MM.YYYY'; break;
			case "y/m/d": $pageData['custom_date_format'] = 'YY/MM/DD'; break;
			case "Y-m-d": $pageData['custom_date_format'] = 'YYYY-MM-DD'; break;
			case "M d, Y": $pageData['custom_date_format'] = 'MMM DD, YYYY'; break;
			case "M d, y": $pageData['custom_date_format'] = 'MMM DD, YY'; break;
			default: $pageData['custom_date_format'] = 'DD/MM/YYYY';
		}

		$footerData = [];
		$footerData['scripts'] = [
			'assets/js/moment.min.js',
			'assets/js/datetime-moment.js',
			'assets/js/sections/logbookadvanced.js',
			'assets/js/sections/logbookadvanced_edit.js',
			'assets/js/sections/logbookadvanced_map.js',
			'assets/js/sections/cqmap_geojson.js',
			'assets/js/sections/itumap_geojson.js',
			'assets/js/leaflet/L.Terminator.js',
			'assets/js/leaflet/geocoding.js',
			'assets/js/globe/globe.gl.js',
			'assets/js/bootstrap-multiselect.js',
		];

		$this->load->view('interface_assets/header', $data);
		$this->load->view('logbookadvanced/index', $pageData);
		$this->load->view('interface_assets/footer', $footerData);
	}

	function mapParameters() {
		return array(
			'user_id' => (int)$this->session->userdata('user_id'),
			'dateFrom' => xss_clean($this->input->post('dateFrom')),
			'dateTo' => xss_clean($this->input->post('dateTo')),
			'de' => xss_clean($this->input->post('de')),
			'dx' => xss_clean($this->input->post('dx')),
			'mode' => xss_clean($this->input->post('mode')),
			'band' => xss_clean($this->input->post('band')),
			'qslSent' => xss_clean($this->input->post('qslSent')),
			'qslReceived' => xss_clean($this->input->post('qslReceived')),
			'qslSentMethod' => xss_clean($this->input->post('qslSentMethod')),
			'qslReceivedMethod' => xss_clean($this->input->post('qslReceivedMethod')),
			'iota' => xss_clean($this->input->post('iota')),
			'dxcc' => xss_clean($this->input->post('dxcc')),
			'propmode' => xss_clean($this->input->post('propmode')),
			'gridsquare' => xss_clean($this->input->post('gridsquare')),
			'state' => xss_clean($this->input->post('state')),
			'county' => xss_clean($this->input->post('county')),
			'cqzone' => xss_clean($this->input->post('cqzone')),
			'ituzone' => xss_clean($this->input->post('ituzone')),
			'qsoresults' => xss_clean($this->input->post('qsoresults')),
			'sats' => xss_clean($this->input->post('sats')),
			'orbits' => xss_clean($this->input->post('orbits')),
			'lotwSent' => xss_clean($this->input->post('lotwSent')),
			'lotwReceived' => xss_clean($this->input->post('lotwReceived')),
			'eqslSent' => xss_clean($this->input->post('eqslSent')),
			'eqslReceived' => xss_clean($this->input->post('eqslReceived')),
			'dclSent' => xss_clean($this->input->post('dclSent')),
			'dclReceived' => xss_clean($this->input->post('dclReceived')),
			'clublogSent' => xss_clean($this->input->post('clublogSent')),
			'clublogReceived' => xss_clean($this->input->post('clublogReceived')),
			'qslvia' => xss_clean($this->input->post('qslvia')),
			'sota' => xss_clean($this->input->post('sota')),
			'pota' => xss_clean($this->input->post('pota')),
			'wwff' => xss_clean($this->input->post('wwff')),
			'qslimages' => xss_clean($this->input->post('qslimages')),
			'dupes' => xss_clean($this->input->post('dupes')),
			'dupedate' => xss_clean($this->input->post('dupedate')),
			'dupemode' => xss_clean($this->input->post('dupemode')),
			'dupeband' => xss_clean($this->input->post('dupeband')),
			'dupesat' => xss_clean($this->input->post('dupesat')),
			'dupedateval' => xss_clean($this->input->post('dupedateval')),
			'operator' => xss_clean($this->input->post('operator')),
			'contest' => xss_clean($this->input->post('contest')),
			'invalid' => xss_clean($this->input->post('invalid')),
			'continent' => xss_clean($this->input->post('continent')),
			'comment' => xss_clean($this->input->post('comment')),
			'qsoids' => xss_clean($this->input->post('qsoids')),
			'dok' => xss_clean($this->input->post('dok')),
			'qrzSent' => xss_clean($this->input->post('qrzSent')),
			'qrzReceived' => xss_clean($this->input->post('qrzReceived')),
			'distance' => xss_clean($this->input->post('distance')),
			'sortcolumn' => xss_clean($this->input->post('sortcolumn')),
			'sortdirection' => xss_clean($this->input->post('sortdirection')),
			'duration' => xss_clean($this->input->post('duration'))
		);
	}

	/**
	 * Run the advanced logbook search and return the matching QSOs as JSON.
	 * For duplicate searches, each QSO gets an 'isdupe' flag marking the
	 * newer row of a dupe pair (candidate for deletion, keep-oldest).
	 *
	 * @return void Prints a JSON array of QSO objects
	 */
	public function search() {
		$this->load->model('logbookadvanced_model');

		$searchCriteria = $this->mapParameters();
		$results = $this->logbookadvanced_model->searchQsos($searchCriteria);
		$dupeLaterIds = ($searchCriteria['dupes'] ?? '') !== '' ? $this->logbookadvanced_model->getDupeLaterIds() : [];
		$qsos = [];

		foreach ($results as $qso) {
			$qsoArray = $qso->toArray();
			$flag = $this->dxccflag->get($qso->getDXCCId());
			$qsoArray['flag'] = $this->flag_html($flag);
			if ($dupeLaterIds !== []) {
				$qsoArray['isdupe'] = in_array($qso->getQsoID(), $dupeLaterIds);
			}
			$qsos[] = $qsoArray;
		}

		header("Content-Type: application/json");
		print json_encode($qsos);
	}

	public function updateFromCallbook() {
		if(!clubaccess_check(9)) return;

		$this->load->model('logbook_model');
		$this->load->model('logbookadvanced_model');

		$qsoID[] = xss_clean($this->input->post('qsoID'));
		$qso = $this->logbookadvanced_model->getQsosForAdif(json_encode($qsoID), $this->session->userdata('user_id'))->row_array();
		if ($qso === null) {
			header("Content-Type: application/json");
			echo json_encode([]);
			return;
		}

		$callbook = $this->logbook_model->loadCallBook($qso['COL_CALL'], $this->config->item('use_fullname'));
		$gridsquareAccuracyCheck = xss_clean($this->input->post('gridsquareAccuracyCheck'));

		if ($callbook['callsign'] ?? "" !== "") {
			$this->load->model('stations');
			$active_station_id = $this->stations->find_active();
			$station_profile = $this->stations->profile($active_station_id)->row_array();
			$this->logbookadvanced_model->updateQsoWithCallbookInfo($qso['COL_PRIMARY_KEY'], $qso, $callbook, $gridsquareAccuracyCheck, $station_profile['station_gridsquare']);
			$qso = $this->logbookadvanced_model->getQsosForAdif(json_encode($qsoID), $this->session->userdata('user_id'))->row_array();
		}

		$qsoObj = new QSO($qso);		// Redirection via Object to clean/convert QSO (get rid of cols)
		$cleaned_qso = $qsoObj->toArray();	// And back to Array for the JSON

		$flag = $this->dxccflag->get($qsoObj->getDXCCId());
		$cleaned_qso['flag'] = $this->flag_html($flag);

		header("Content-Type: application/json");
		echo json_encode($cleaned_qso);
	}

	function export_to_adif() {
		if(!clubaccess_check(9)) return;

		ini_set('memory_limit', '-1');
		set_time_limit(0);
		$this->load->model('logbookadvanced_model');

		$ids = xss_clean($this->input->post('id'));
		$sortcolumn = xss_clean($this->input->post('sortcolumn'));
		$sortdirection = xss_clean($this->input->post('sortdirection'));
		$user_id = (int)$this->session->userdata('user_id');

		$data['reverse'] = (xss_clean($this->input->post('reverse')) == "true") ? true : false;
		$data['qsos'] = $this->logbookadvanced_model->getQsosForAdif($ids, $user_id, $sortcolumn, $sortdirection);

		$this->load->view('adif/data/exportall', $data);
	}

	function export_to_adif_params() {
		if(!clubaccess_check(9)) return;

		ini_set('memory_limit', '-1');
		set_time_limit(0);
		$this->load->model('logbookadvanced_model');

		$postdata = $this->mapParameters();
		$postdata['de'] = explode(',', $postdata['de']); // The reason for doing this different, is that the parameter is sent in differently than the regular search
		$postdata['qsoresults'] = 'All'; // We want all the QSOs regardless of what is set in the qsoresults, to be able to export all QSOs with the filter critera
		$data['qsos'] = $this->logbookadvanced_model->getSearchResult($postdata);

		$this->load->view('adif/data/exportall', $data);
	}

	function update_qsl() {
		if(!clubaccess_qsl()) return;

		$this->load->model('logbookadvanced_model');

		$ids = xss_clean($this->input->post('id'));
		$user_id = (int)$this->session->userdata('user_id');
		$method = xss_clean($this->input->post('method'));
		$sent = xss_clean($this->input->post('sent'));

		$status = $this->logbookadvanced_model->updateQsl($ids, $user_id, $method, $sent);

		$data = $this->logbookadvanced_model->getQsosForAdif($ids, $user_id);

		$results = $data->result('array');

		$qsos = [];
		foreach ($results as $data) {
			$qsos[] = new QSO($data);
		}

		$q = [];
		foreach ($qsos as $qso) {
			$singleQso = $qso->toArray();
			$flag = $this->dxccflag->get($qso->getDXCCId());
			$singleQso['flag'] = $this->flag_html($flag);
			$q[]=$singleQso;
		}

		header("Content-Type: application/json");
		print json_encode($q);
	}

	function update_qsl_received() {
		if(!clubaccess_qsl()) return;

		$this->load->model('logbookadvanced_model');

		$ids = xss_clean($this->input->post('id'));
		$user_id = (int)$this->session->userdata('user_id');
		$method = xss_clean($this->input->post('method'));
		$sent = xss_clean($this->input->post('sent'));

		$status = $this->logbookadvanced_model->updateQslReceived($ids, $user_id, $method, $sent);

		$data = $this->logbookadvanced_model->getQsosForAdif($ids, $user_id);

		$results = $data->result('array');

		$qsos = [];
		foreach ($results as $data) {
			$qsos[] = new QSO($data);
		}

		$q = [];
		foreach ($qsos as $qso) {
			$singleQso = $qso->toArray();
			$flag = $this->dxccflag->get($qso->getDXCCId());
			$singleQso['flag'] = $this->flag_html($flag);
			$q[]=$singleQso;
		}

		header("Content-Type: application/json");
		print json_encode($q);
	}

	public function startAtLabel() {
		// Offer Label Designer templates as an alternative to the classic
		// text layout in the dialog.
		$this->load->model('Labeldesigner_model');
		$data['label_templates'] = $this->Labeldesigner_model->list_templates();
		$this->load->view('logbookadvanced/startatform', $data);
	}

	public function printQslForm() {
		$this->load->model('Qslpostcard_model');
		$data['templates'] = $this->Qslpostcard_model->list_templates();
		$this->load->view('logbookadvanced/printQsl', $data);
	}

	public function qslSlideshow() {
		$cleanids = json_decode($this->security->xss_clean($this->input->post('ids')));
		$this->load->model('logbookadvanced_model');
		$data['qslimages'] = $this->logbookadvanced_model->getQslsForQsoIds($cleanids);
		$this->load->view('logbookadvanced/qslcarousel', $data);
	}

	public function mapSelectedQsos() {
		$this->load->model('logbookadvanced_model');

		$searchCriteria = array(
			'user_id' => (int)$this->session->userdata('user_id'),
			'dateFrom' => '',
			'dateTo' => '',
			'de' => $this->input->post('de'),
			'dx' => '*',
			'mode' => '',
			'band' => '',
			'qslSent' => '',
			'qslReceived' => '',
			'qslSentMethod' => '',
			'qslReceivedMethod' => '',
			'iota' => '',
			'dxcc' => '',
			'propmode' => '',
			'gridsquare' => '*',
			'state' => '*',
			'county' => '*',
			'cqzone' => 'All',
			'ituzone' => 'All',
			'qsoresults' => count(json_decode($this->input->post('ids',true))),
			'sats' => '',
			'orbits' => '',
			'lotwSent' => '',
			'lotwReceived' => '',
			'eqslSent' => '',
			'eqslReceived' => '',
			'dclSent' => '',
			'dclReceived' => '',
			'clublogSent' => '',
			'clublogReceived' => '',
			'qslvia' => '*',
			'sota' => '*',
			'pota' => '*',
			'wwff' => '*',
			'qslimages' => '',
			'operator' => '*',
			'contest' => '*',
			'continent' => '',
			'comment' => '*',
			'dok' => '*',
			'distance' => '*',
			'qrzSent' => '',
			'qrzReceived' => '',
			'ids' => json_decode(xss_clean($this->input->post('ids'))),
			'qsoids' => xss_clean($this->input->post('qsoids')),
			'sortcolumn' => 'qsotime',
			'sortdirection' => 'desc',
			'duration' => '*'
		);

		$result = $this->logbookadvanced_model->getSearchResultArray($searchCriteria);
		$this->prepareMappedQsos($result);
	}

	public function mapQsos() {
		$this->load->model('logbookadvanced_model');

		$searchCriteria = $this->mapParameters();

		$result = $this->logbookadvanced_model->getSearchResultArray($searchCriteria);
		$this->prepareMappedQsos($result);
	}

	public function prepareMappedQsos($qsos) {
		if ($this->session->userdata('user_measurement_base') == NULL) {
			$measurement_base = $this->config->item('measurement_base');
		}
		else {
			$measurement_base = $this->session->userdata('user_measurement_base');
		}

		// Get Date format
		if($this->session->userdata('user_date_format')) {
			// If Logged in and session exists
			$custom_date_format = $this->session->userdata('user_date_format');
		} else {
			// Get Default date format from /config/wavelog.php
			$custom_date_format = $this->config->item('qso_date_format');
		}

		switch ($measurement_base) {
			case 'M':
				$var_dist = " miles";
				break;
			case 'N':
				$var_dist = " nautic miles";
				break;
			case 'K':
				$var_dist = " kilometers";
				break;
			default:
				log_message('error', 'Invalid measurement base: ' . $measurement_base);
				return;
		}

		// Reverse array so that most recent QSOs get plotted on top of the map
		$qsos = array_reverse($qsos);
		$mappedcoordinates = array();
		foreach ($qsos as $qso) {
			if ($this->isValidMaidenheadGrid($qso['station_gridsquare']) || empty($qso['station_gridsquare'])) {
				if (!empty($qso['COL_GRIDSQUARE'])  || !empty($qso['COL_VUCC_GRIDS'])) {
					$mappedcoordinates[] = $this->calculate($qso, ($qso['station_gridsquare'] ?? ''), ($qso['COL_GRIDSQUARE'] ?? '') == '' ? $qso['COL_VUCC_GRIDS'] : $qso['COL_GRIDSQUARE'], $measurement_base, $var_dist, $custom_date_format);
				} else {
					if (!empty($qso['lat'])  && !empty($qso['long'])) {
						$mappedcoordinates[] = $this->calculateCoordinates($qso, $qso['lat'], $qso['long'], ($qso['station_gridsquare'] ?? ''), $measurement_base, $var_dist, $custom_date_format);
					}
				}
			}
		}

		header("Content-Type: application/json");
		print json_encode($mappedcoordinates);
	}

	function isValidMaidenheadGrid($grid) {
		if (strlen($grid) == 4)  $grid .= "LL";	// Only 4 Chars? Fill with center "LL" as only A-R allowed
		if (strlen($grid) == 6)  $grid .= "55";	// Only 6 Chars? Fill with center "55"
		if (strlen($grid) == 8)  $grid .= "LL";	// Only 8 Chars? Fill with center "LL" as only A-R allowed
		// Regex pattern to match a single valid Maidenhead grid square (with optional extensions)
		$singleGridPattern = '[A-R]{2}[0-9]{2}([A-X]{2})?([0-9]{2})?([A-X]{2})?';

		// Regex to match VUCC grids, allowing multiple grids separated by commas
		$compoundPattern = '/^(' . $singleGridPattern . ')(,' . $singleGridPattern . ')*$/i';

		// Check if the overall format is valid
		if (preg_match($compoundPattern, $grid) !== 1) {
			return false;
		}

		// Split the string by commas to count the number of grid squares
		$gridArray = explode(',', $grid);
		$gridCount = count($gridArray);

		// Validate if the count is 1, 2, or 4
		if ($gridCount === 1 || $gridCount === 2 || $gridCount === 4) {
			return true;
		}

		// Return false if it's not exactly 1, 2, or 4 grids
		return false;
	}

	/**
	 * Build the map payload for a QSO with known gridsquare.
	 *
	 * @param array $qso               QSO row (must contain COL_ANT_PATH)
	 * @param string $locator1         Station (own) gridsquare
	 * @param string $locator2         DX gridsquare
	 * @param string $measurement_base Unit of measurement ('K', 'M' or 'N')
	 * @param string $var_dist         Suffix string for distances
	 * @param string $custom_date_format Date format for the datetime field
	 *
	 * @return array Mapped QSO data for the Leaflet map (incl. antpath)
	 */
	public function calculate($qso, $locator1, $locator2, $measurement_base, $var_dist, $custom_date_format) {
		if(!$this->load->is_loaded('Qra')) {
			$this->load->library('Qra');
		}

		$this->load->model('logbook_model');

		$data['antpath'] = $qso['COL_ANT_PATH'] ?? null;
		$data['callsign'] = $qso['COL_CALL'];
		$data['band'] = $qso['COL_BAND'];
		$data['mode'] = $qso['COL_MODE'];
		$data['gridsquare'] = $locator2;
		$data['mycallsign'] = $qso['station_callsign'];
		$data['datetime'] = date($custom_date_format, strtotime($qso['COL_TIME_ON'])). date(' H:i',strtotime($qso['COL_TIME_ON']));
		$data['satname'] = $qso['COL_SAT_NAME'];
		$data['orbit'] = $qso['orbit'] ?? null;
		$data['sat'] = $this->satpos_for($qso);
		$data['confirmed'] = ($this->logbook_model->qso_is_confirmed($qso)==true) ? true : false;
		$data['dxccFlag'] = $this->dxccflag->get($qso['COL_DXCC']);
		$data['id'] = $qso['COL_PRIMARY_KEY'];

		$latlng2 = $this->qra->qra2latlong($locator2);
		$latlng2[0] = number_format((float)$latlng2[0], 3, '.', '');;
		$latlng2[1] = number_format((float)$latlng2[1], 3, '.', '');;
		$data['latlng2'] = $latlng2;

		if (!empty($locator1)) {
			$data['distance'] = $this->qra->distance($locator1, $locator2, $measurement_base, $qso['COL_ANT_PATH']) . $var_dist;
			$data['bearing'] = $this->qra->get_bearing($locator1, $locator2, $qso['COL_ANT_PATH']) . "&#186;";
			$latlng1 = $this->qra->qra2latlong($locator1);
			$latlng1[0] = number_format((float)$latlng1[0], 3, '.', '');;
			$latlng1[1] = number_format((float)$latlng1[1], 3, '.', '');;

			$data['latlng1'] = $latlng1;

			$data['mygridsquare'] = $locator1;
		}

		return $data;
	}

	/**
	 * Build the map payload for a QSO with given lat/long (no gridsquare).
	 *
	 * @param array $qso               QSO row (must contain COL_ANT_PATH)
	 * @param float $lat                DX latitude
	 * @param float $long               DX longitude
	 * @param string $mygrid            Station (own) gridsquare
	 * @param string $measurement_base Unit of measurement ('K', 'M' or 'N')
	 * @param string $var_dist         Suffix string for distances
	 * @param string $custom_date_format Date format for the datetime field
	 *
	 * @return array Mapped QSO data for the Leaflet map (incl. antpath)
	 */
	public function calculateCoordinates($qso, $lat, $long, $mygrid, $measurement_base, $var_dist, $custom_date_format) {
		if(!$this->load->is_loaded('Qra')) {
			$this->load->library('Qra');
		}

		$this->load->model('logbook_model');

		$data['antpath'] = $qso['COL_ANT_PATH'] ?? null;

		if (!empty($mygrid)) {
			$latlng1 = $this->qra->qra2latlong($mygrid);
			$latlng1[0] = number_format((float)$latlng1[0], 3, '.', '');;
			$latlng1[1] = number_format((float)$latlng1[1], 3, '.', '');;
			$data['latlng1'] = $latlng1;
		}
		$latlng2[0] = $lat;
		$latlng2[1] = $long;
		$latlng2[0] = number_format((float)$latlng2[0], 3, '.', '');;
		$latlng2[1] = number_format((float)$latlng2[1], 3, '.', '');;

		$data['latlng2'] = $latlng2;
		$data['callsign'] = $qso['COL_CALL'];
		$data['band'] = $qso['COL_BAND'];
		$data['mode'] = $qso['COL_MODE'];
		$data['mygridsquare'] = $mygrid;
		$data['mycallsign'] = $qso['station_callsign'];
		$data['datetime'] = date($custom_date_format, strtotime($qso['COL_TIME_ON'])). date(' H:i',strtotime($qso['COL_TIME_ON']));
		$data['satname'] = $qso['COL_SAT_NAME'];
		$data['orbit'] = $qso['orbit'] ?? null;
		$data['sat'] = $this->satpos_for($qso);
		$data['confirmed'] = ($this->logbook_model->qso_is_confirmed($qso)==true) ? true : false;
		$data['dxccFlag'] = $this->dxccflag->get($qso['COL_DXCC']);
		$data['id'] = $qso['COL_PRIMARY_KEY'];

		return $data;
	}

	/**
	 * Determine the sub-satellite point for a SAT QSO.
	 *
	 * Returns null for non-SAT QSOs, unknown satellites or when the stored
	 * TLE is too far from the QSO time to give a reliable position.
	 *
	 * @param array $qso QSO row with COL_SAT_NAME and COL_TIME_ON
	 *
	 * @return array|null Sub-satellite data (lat, lng, alt, footprint) or null
	 */
	private function satpos_for($qso) {
		if (empty($qso['COL_SAT_NAME'])) {
			return null;
		}
		static $tles = null;
		if ($tles === null) {
			$this->load->model('satellite_model');
			$tles = [];
			foreach ($this->satellite_model->get_all_satellites_with_tle() as $sat_tle) {
				$tles[$sat_tle->satname] = $sat_tle;
				$tles[$sat_tle->displayname] = $sat_tle;
			}
		}
		if (!isset($tles[$qso['COL_SAT_NAME']])) {
			return null;
		}
		$this->load->library('satpredict');
		return $this->satpredict->subsat_point($tles[$qso['COL_SAT_NAME']], $qso['COL_TIME_ON']);
	}

	public function userOptions() {
		if(!clubaccess_check(9)) return;

		$this->load->model('user_options_model');
		$userOptions = $this->user_options_model->get_options('LogbookAdvanced')->result();
		if (isset($userOptions[0])) {
			$data['options'] = $options = json_decode($userOptions[0]->option_value);
		} else {
			$data['options'] = null;
		}

		$mapoptions['gridsquare_layer'] = $this->user_options_model->get_options('LogbookAdvancedMap',array('option_name'=>'gridsquare_layer','option_key'=>'boolean'))->row();
		$mapoptions['path_lines'] = $this->user_options_model->get_options('LogbookAdvancedMap',array('option_name'=>'path_lines','option_key'=>'boolean'))->row();
		$mapoptions['cqzones_layer'] = $this->user_options_model->get_options('LogbookAdvancedMap',array('option_name'=>'cqzones_layer','option_key'=>'boolean'))->row();
		$mapoptions['ituzones_layer'] = $this->user_options_model->get_options('LogbookAdvancedMap',array('option_name'=>'ituzones_layer','option_key'=>'boolean'))->row();
		$mapoptions['nightshadow_layer'] = $this->user_options_model->get_options('LogbookAdvancedMap',array('option_name'=>'nightshadow_layer','option_key'=>'boolean'))->row();

		$data['mapoptions'] = $mapoptions;

		$this->load->view('logbookadvanced/useroptions', $data);
	}

	public function setUserOptions() {
		if(!clubaccess_check(9)) return;

		$json_string['datetime']['show'] = $this->def_boolean($this->input->post('datetime'),'true');
		$json_string['de']['show'] = $this->def_boolean($this->input->post('de'),'true');
		$json_string['dx']['show'] = $this->def_boolean($this->input->post('dx'),'true');
		$json_string['mode']['show'] = $this->def_boolean($this->input->post('mode'),'true');
		$json_string['rstr']['show'] = $this->def_boolean($this->input->post('rstr'));
		$json_string['rsts']['show'] = $this->def_boolean($this->input->post('rsts'));
		$json_string['band']['show'] = $this->def_boolean($this->input->post('band'));
		$json_string['myrefs']['show'] = $this->def_boolean($this->input->post('myrefs'));
		$json_string['name']['show'] = $this->def_boolean($this->input->post('name'));
		$json_string['qslvia']['show'] = $this->def_boolean($this->input->post('qslvia'));
		$json_string['qsl']['show'] = $this->def_boolean($this->input->post('qsl'));
		$json_string['lotw']['show'] = $this->def_boolean($this->input->post('lotw'));
		$json_string['eqsl']['show'] = $this->def_boolean($this->input->post('eqsl'));
		$json_string['clublog']['show'] = $this->def_boolean($this->input->post('clublog'));
		$json_string['qslmsgs']['show'] = $this->def_boolean($this->input->post('qslmsgs'));
		$json_string['qslmsgr']['show'] = $this->def_boolean($this->input->post('qslmsgr'));
		$json_string['dxcc']['show'] = $this->def_boolean($this->input->post('dxcc'));
		$json_string['state']['show'] = $this->def_boolean($this->input->post('state'));
		$json_string['county']['show'] = $this->def_boolean($this->input->post('county'));
		$json_string['cqzone']['show'] = $this->def_boolean($this->input->post('cqzone'));
		$json_string['ituzone']['show'] = $this->def_boolean($this->input->post('ituzone'));
		$json_string['iota']['show'] = $this->def_boolean($this->input->post('iota'));
		$json_string['pota']['show'] = $this->def_boolean($this->input->post('pota'));
		$json_string['operator']['show'] = $this->def_boolean($this->input->post('operator'));
		$json_string['comment']['show'] = $this->def_boolean($this->input->post('comment'));
		$json_string['propagation']['show'] = $this->def_boolean($this->input->post('propagation'));
		$json_string['contest']['show'] = $this->def_boolean($this->input->post('contest'));
		$json_string['gridsquare']['show'] = $this->def_boolean($this->input->post('gridsquare'));
		$json_string['sota']['show'] = $this->def_boolean($this->input->post('sota'));
		$json_string['dok']['show'] = $this->def_boolean($this->input->post('dok'));
		$json_string['sig']['show'] = $this->def_boolean($this->input->post('sig'));
		$json_string['sig_info']['show'] = $this->def_boolean($this->input->post('sig_info'));
		$json_string['wwff']['show'] = $this->def_boolean($this->input->post('wwff'));
		$json_string['continent']['show'] = $this->def_boolean($this->input->post('continent'));
		$json_string['qrz']['show'] = $this->def_boolean($this->input->post('qrz'));
		$json_string['profilename']['show'] = $this->def_boolean($this->input->post('profilename'));
		$json_string['stationpower']['show'] = $this->def_boolean($this->input->post('stationpower'));
		$json_string['distance']['show'] = $this->def_boolean($this->input->post('distance'));
		$json_string['antennaazimuth']['show'] = $this->def_boolean($this->input->post('antennaazimuth'));
		$json_string['antennaelevation']['show'] = $this->def_boolean($this->input->post('antennaelevation'));
		$json_string['region']['show'] = $this->def_boolean($this->input->post('region'));
		$json_string['qth']['show'] = $this->def_boolean($this->input->post('qth'));
		$json_string['frequency']['show'] = $this->def_boolean($this->input->post('frequency'));
		$json_string['dcl']['show'] = $this->def_boolean($this->input->post('dcl'));
		$json_string['last_modification']['show'] = $this->def_boolean($this->input->post('last_modification'));
		$json_string['duration']['show'] = $this->def_boolean($this->input->post('duration'));

		$obj['column_settings']= json_encode($json_string);

		$this->load->model('user_options_model');
		$this->user_options_model->set_option('LogbookAdvanced', 'LogbookAdvanced', $obj);


		$this->user_options_model->set_option('LogbookAdvancedMap', 'gridsquare_layer',  array('boolean' => $this->def_boolean(xss_clean($this->input->post('gridsquare_layer')))));
		$this->user_options_model->set_option('LogbookAdvancedMap', 'path_lines',  array('boolean' => $this->def_boolean(xss_clean($this->input->post('path_lines')))));
		$this->user_options_model->set_option('LogbookAdvancedMap', 'cqzones_layer',  array('boolean' => $this->def_boolean(xss_clean($this->input->post('cqzone_layer')))));
		$this->user_options_model->set_option('LogbookAdvancedMap', 'ituzones_layer',  array('boolean' => $this->def_boolean(xss_clean($this->input->post('ituzone_layer')))));
		$this->user_options_model->set_option('LogbookAdvancedMap', 'nightshadow_layer',  array('boolean' => $this->def_boolean(xss_clean($this->input->post('nightshadow_layer')))));
	}

	/**
	 * Save the column order of the advanced logbook table for the logged-in user.
	 *
	 * @return void Outputs {"success": true|false} as JSON
	 */
	public function saveColumnOrder() {
		$raw = $this->input->post('order');
		$success = false;
		if (is_string($raw) && $this->isColumnOrderJson($raw)) {
			$this->load->model('user_options_model');
			$success = (bool) $this->user_options_model->set_option('LogbookAdvanced', 'column_order', array('order' => $raw));
		}
		header('Content-Type: application/json');
		echo json_encode(array('success' => $success));
	}

	/**
	 * Validate a column order JSON payload.
	 *
	 * @param string $json raw payload string
	 * @return bool true if payload is a valid column order
	 */
	private function isColumnOrderJson($json) {
		$arr = json_decode((string) $json);
		if (!is_array($arr) || count($arr) < 1 || count($arr) > 200) {
			return false;
		}
		$len = count($arr);
		foreach ($arr as $v) {
			if (!is_int($v) || $v < 0 || $v >= $len) {
				return false;
			}
		}
		return count(array_unique($arr, SORT_REGULAR)) === $len;
	}

	private function def_boolean($value, $default_value='false') {
		if ((($value ?? '') == '') || (($value != 'false') && ($value != 'true'))) {
			$value = $default_value;
		}
		return $value;
	}

	public function editDialog() {
		if(!clubaccess_check(3)) return;

		$this->load->model('bands');
		$this->load->model('modes');
		$this->load->model('logbookadvanced_model');
		$this->load->model('contest_admin_model');

		$data['stateDxcc'] = $this->logbookadvanced_model->getPrimarySubdivisonsDxccs();

		$data['modes'] = $this->modes->all();
		$data['bands'] = $this->bands->get_user_bands_for_qso_entry();
		$data['contests'] = $this->contest_admin_model->getActiveContests();
		$this->load->view('logbookadvanced/edit', $data);
	}

	public function saveBatchEditQsos() {
		if(!clubaccess_check(3)) return;

		$ids = xss_clean($this->input->post('ids'));
		$column = xss_clean($this->input->post('column'));
		$value = xss_clean($this->input->post('value'));
		$value2 = xss_clean($this->input->post('value2'));
		$value3 = xss_clean($this->input->post('value3'));
		$value4 = xss_clean($this->input->post('value4'));

		// Club Member may only edit QSOs he made himself; officers and normal users are unaffected 
		$requested_ids = json_decode($ids, true) ?? [];
		$qsl_column = in_array($column, ['qslsent', 'qslreceived', 'qslsentmethod', 'qslreceivedmethod'], true);
		$ids_array = ($qsl_column && clubaccess_qsl()) ? array_values($requested_ids) : clubaccess_filter_qso_ids($requested_ids);
		if (empty($ids_array)) {
			header("Content-Type: application/json");
			print json_encode([]);
			return;
		}
		$ids = json_encode($ids_array);

		$this->load->model('logbookadvanced_model');
		$this->logbookadvanced_model->saveEditedQsos($ids, $column, $value, $value2, $value3, $value4);

		$data = $this->logbookadvanced_model->getQsosForAdif($ids, $this->session->userdata('user_id'));

		$results = $data->result('array');

		$qsos = [];
		foreach ($results as $data) {
			$qsos[] = new QSO($data);
		}

		$q = [];
		// Get Date format
		if($this->session->userdata('user_date_format')) {
			// If Logged in and session exists
			$custom_date_format = $this->session->userdata('user_date_format');
		} else {
			// Get Default date format from /config/wavelog.php
			$custom_date_format = $this->config->item('qso_date_format');
		}

		foreach ($qsos as $qso) {
			$singleQso = $qso->toArray();
			$flag = $this->dxccflag->get($qso->getDXCCId());
			if ($flag != null) {
				$singleQso['flag'] = ' '.$flag;
			} else {
				$singleQso['flag'] = '';
			}
			$q[]=$singleQso;
		}

		header("Content-Type: application/json");
		print json_encode($q);
	}

	public function batchDeleteQsos() {
		if(!clubaccess_check(3)) return;

		$ids = xss_clean($this->input->post('ids'));

		$requested_ids = json_decode($ids, true) ?? [];
		// Club Member (3/6) may only delete QSOs he made himself; officers and normal users are unaffected 
		$ids_array = clubaccess_filter_qso_ids($requested_ids);
		if (!empty($ids_array)) {
			$this->load->model('logbookadvanced_model');
			$this->logbookadvanced_model->deleteQsos(json_encode($ids_array));
		}

		header("Content-Type: application/json");
		print json_encode([
			'deleted'   => array_values($ids_array),
			'requested' => count($requested_ids),
		]);
	}

	public function getSubdivisionsForDxcc() {
		$dxcc = xss_clean($this->input->post('dxcc'));

		$this->load->model('logbookadvanced_model');
		$result = $this->logbookadvanced_model->getSubdivisons($dxcc);

		header("Content-Type: application/json");
		print json_encode($result);
	}

	public function helpDialog() {
		$this->load->view('logbookadvanced/help');
	}

	public function stateDialog() {
		$this->load->library('Geojson');

		// Get supported countries from Geojson library
		$supported_states = $this->geojson::SUPPORTED_STATES;
		$country_names = array();

		foreach ($supported_states as $dxcc => $info) {
			if ($info['enabled']) {
				$country_names[] = $info['name'];
			}
		}

		sort($country_names);
		$data['supported_countries'] = implode(', ', $country_names);

		$this->load->view('logbookadvanced/statedialog', $data);
	}

	public function distanceDialog() {
		$this->load->view('logbookadvanced/distancedialog');
	}

	public function mergeDialog() {
		if(!clubaccess_check(9)) return;

		$qsoIds = $this->input->post('qsoIds', true);
		if (!is_array($qsoIds) || count($qsoIds) !== 2) {
			show_error('Invalid QSO IDs');
		}

		$this->load->model('logbookadvanced_model');

		// Get both QSOs
		$qso1 = $this->logbookadvanced_model->getQsoForMerge($qsoIds[0]);
		$qso2 = $this->logbookadvanced_model->getQsoForMerge($qsoIds[1]);

		if (!$qso1 || !$qso2) {
			show_error('QSO not found');
		}

		$data['qso1'] = $qso1;
		$data['qso2'] = $qso2;
		$data['qsoIds'] = $qsoIds;

		$this->load->view('logbookadvanced/mergedialog', $data);
	}

	public function mergeQsos() {
		if(!clubaccess_check(9)) return;

		$qsoIds = $this->input->post('qsoIds', true);
		$mergeData = $this->input->post('mergeData', true);

		if (!is_array($qsoIds) || count($qsoIds) !== 2) {
			header("Content-Type: application/json");
			echo json_encode(['success' => false, 'message' => 'Invalid QSO IDs']);
			return;
		}

		$this->load->model('logbookadvanced_model');

		$result = $this->logbookadvanced_model->mergeQsos($qsoIds[0], $qsoIds[1], $mergeData);

		header("Content-Type: application/json");
		echo json_encode($result);
	}

	public function fixCqZones() {
		if(!clubaccess_check(9)) return;

		$ids = xss_clean($this->input->post('ids'));

		$this->load->model('logbookadvanced_model');
		$result = $this->logbookadvanced_model->fixCqZones($ids);

		header("Content-Type: application/json");
		print json_encode($result);
	}

	public function fixItuZones() {
		if(!clubaccess_check(9)) return;

		$ids = xss_clean($this->input->post('ids'));

		$this->load->model('logbookadvanced_model');
		$result = $this->logbookadvanced_model->fixItuZones($ids);

		header("Content-Type: application/json");
		print json_encode($result);
	}

	public function fixStateProgress() {
		if(!clubaccess_check(9)) return;

		$this->load->model('logbook_model');
		$this->load->model('logbookadvanced_model');

		$qsoID = xss_clean($this->input->post('qsoID'));

		// Process single QSO state fix
		$result = $this->logbookadvanced_model->fixStateSingle($qsoID);

		// Get updated QSO data if successful
		if ($result['success']) {
			$qsoID_array = [$qsoID];
			$qso = $this->logbookadvanced_model->getQsosForAdif(json_encode($qsoID_array), $this->session->userdata('user_id'))->row_array();

			if ($qso !== null) {
				$qsoObj = new QSO($qso);
				$cleaned_qso = $qsoObj->toArray();

				$flag = $this->dxccflag->get($qsoObj->getDXCCId());
				if ($flag != null) {
					$cleaned_qso['flag'] = ' ' . $flag;
				} else {
					$cleaned_qso['flag'] = '';
				}

				$result['qso'] = $cleaned_qso;
			}
		}

		header("Content-Type: application/json");
		echo json_encode($result);
	}

	public function callbookDialog() {
		$this->load->view('logbookadvanced/callbookdialog');
	}

	function dupeSearchDialog() {
		if(!clubaccess_check(9)) return;

		$this->load->view('logbookadvanced/dupesearchdialog');
	}

	function getQsos() {
		if(!clubaccess_check(9)) return;

		$qsoID[] = $this->input->post('id', true);

		$this->load->model('logbookadvanced_model');
		$qso = $this->logbookadvanced_model->getQsosForAdif(json_encode($qsoID), $this->session->userdata('user_id'))->row_array();

		$qsoObj = new QSO($qso);		// Redirection via Object to clean/convert QSO (get rid of cols)
		$cleaned_qso = $qsoObj->toArray();	// And back to Array for the JSON

		$flag = $this->dxccflag->get($qsoObj->getDXCCId());
		if ($flag != null) {
			$cleaned_qso['flag'] = ' ' . $flag;
		} else {
			$cleaned_qso['flag'] = '';
		}

		header("Content-Type: application/json");
		echo json_encode($cleaned_qso);
	}

	private function flag_html($flag) {
		if ($flag != null) {
			return ' <span class="flag-emoji">'.$flag.'</span>';
		} else {
			return '';
		}
	}


	public function attachContestDialog() {

		$qsoIds = $this->input->post('qsoIds', true);
		$data['qsoIds'] = $qsoIds;

		$this->load->model('contesting_model');
		$data['contests'] = $this->contesting_model->get_user_contests();
		$data['custom_date_format'] = $this->session->userdata('user_date_format');

		$this->load->view('logbookadvanced/attachContest', $data);
	}

	/**
	 * Attach selected QSOs owned by the current user to a contest session.
	 *
	 * @return void Outputs JSON status payload.
	 */
	public function attachContestQsos() {

		$this->load->model('contesting_model');
		$this->load->model('logbook_model');

		$qsoIds = $this->input->post('qsoIds', true);
		$contestId = filter_var($this->input->post('selected_contest', true), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

		if (!is_array($qsoIds) || count($qsoIds) < 1) {
			header("Content-Type: application/json");
			echo json_encode(['success' => false, 'message' => 'Invalid QSO IDs']);
			return;
		}

		// Check if permission on contest
		if ($contestId === false || !$this->contesting_model->check_user_contest($contestId)) {
			header("Content-Type: application/json");
			echo json_encode(['success' => false, 'message' => 'Invalid contest']);
			return;
		}

		$contest_adif_id = $this->contesting_model->get_session_info($contestId)['contest_id'];
		$error_count = 0;
		foreach ($qsoIds as $qsoID) {
			$qsoID = filter_var($qsoID, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

			// Check if user owns QSO and has club permission
			if ($qsoID === false || !$this->logbook_model->check_qso_is_accessible($qsoID) || !clubaccess_check(3, $qsoID)) {
				$error_count += 1;
				continue;
			}

			// Update Contest
			$this->contesting_model->link_qso($qsoID, $contestId);

			// Update QSO
			$this->logbook_model->set_contest($qsoID, $contest_adif_id);
		}


		if ($error_count > 0) {
			$error_message = "Error on " . (string) $error_count . " records, success on " . (string) (count($qsoIds) - $error_count);
			header("Content-Type: application/json");
			echo json_encode(['success' => false, 'message' => $error_message]);
			return;
		}

		header("Content-Type: application/json");
		echo json_encode(['success' => true]);
		return;

	}

	public function detachContestDialog() {

		$qsoIds = $this->input->post('qsoIds', true);
		$data['qsoIds'] = $qsoIds;

		$this->load->view('logbookadvanced/detachContest', $data);
	}

	/**
	 * Detach selected QSOs owned by the current user from their linked contest sessions.
	 *
	 * @return void Outputs JSON status payload.
	 */
	public function detachContestQsos() {

		$this->load->model('contesting_model');
		$this->load->model('logbook_model');

		$qsoIds = $this->input->post('qsoIds', true);

		if (!is_array($qsoIds) || count($qsoIds) < 1) {
			header("Content-Type: application/json");
			echo json_encode(['success' => false, 'message' => 'Invalid QSO IDs']);
			return;
		}


		$error_count = 0;
		foreach ($qsoIds as $qsoID) {
			$qsoID = filter_var($qsoID, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

			// Check if user owns QSO and has club permission
			if ($qsoID === false || !$this->logbook_model->check_qso_is_accessible($qsoID) || !clubaccess_check(3, $qsoID)) {
				$error_count += 1;
				continue;
			}

			// Check if permission on contest
			$contestId = $this->contesting_model->get_linked_contest($qsoID);
			if ($contestId != 0 && !$this->contesting_model->check_user_contest($contestId)) {
				$error_count += 1;
				continue;
			}

			// Update Contest
			$this->contesting_model->unlink_qso($qsoID, $contestId);

			// Update QSO
			$this->logbook_model->set_contest($qsoID, 0);

		}

		if ($error_count > 0) {
			$error_message = "Error on " . (string) $error_count . " records, success on " . (string) (count($qsoIds) - $error_count);
			header("Content-Type: application/json");
			echo json_encode(['success' => false, 'message' => $error_message]);
			return;
		}

		header("Content-Type: application/json");
		echo json_encode(['success' => true]);
		return;

	}
}
