<?php if ( ! defined('BASEPATH')) exit('No direct script access allowed');

/*
	Handles Displaying of information for station tools.
*/

class Stationsetup extends CI_Controller {

	function __construct()
	{
		parent::__construct();
		$this->load->helper(array('form', 'url'));

		if (($this->router->method == 'list_locations') && $this->user_model->authorize(2) && ((clubaccess_check(3) || clubaccess_check(6)))) { return; }	// Allow Clubmembers and Clubmembers ADIF to access list_locations
		if(!$this->user_model->authorize(2) || !clubaccess_check(9)) { $this->session->set_flashdata('error', __("You're not allowed to do that!")); redirect('dashboard'); }
	}

	/**
	 * Render the Station Setup overview page.
	 *
	 * @return void
	 */
	public function index() {
		$this->load->model('stations');
		$this->load->model('stationsetup_model');
		$this->load->model('Logbook_model');
		$this->load->model('logbooks_model');

		$data['my_logbooks'] = $this->logbooks_model->show_all();

		$data['stations'] = $this->stationsetup_model->get_all_locations();
		$data['current_active'] = $this->stations->find_active();
		$data['is_there_qsos_with_no_station_id'] = $this->Logbook_model->check_for_station_id();
		$data['csrf_token'] = $this->paths->csrf_generate('station_delete');

		$footerData = [];
		$footerData['scripts'] = [
			'assets/js/moment.min.js',
			'assets/js/datetime-moment.js',
			'assets/js/sections/stationsetup.js',
		];

				// Get Date format
		if($this->session->userdata('user_date_format')) {
			// If Logged in and session exists
			$data['custom_date_format'] = $this->session->userdata('user_date_format');
		} else {
			// Get Default date format from /config/wavelog.php
			$data['custom_date_format'] = $this->config->item('qso_date_format');
		}

		switch ($data['custom_date_format']) {
			case "d/m/y": $data['custom_date_format'] = 'DD/MM/YY'; break;
			case "d/m/Y": $data['custom_date_format'] = 'DD/MM/YYYY'; break;
			case "m/d/y": $data['custom_date_format'] = 'MM/DD/YY'; break;
			case "m/d/Y": $data['custom_date_format'] = 'MM/DD/YYYY'; break;
			case "d.m.Y": $data['custom_date_format'] = 'DD.MM.YYYY'; break;
			case "y/m/d": $data['custom_date_format'] = 'YY/MM/DD'; break;
			case "Y-m-d": $data['custom_date_format'] = 'YYYY-MM-DD'; break;
			case "M d, Y": $data['custom_date_format'] = 'MMM DD, YYYY'; break;
			case "M d, y": $data['custom_date_format'] = 'MMM DD, YY'; break;
			default: $data['custom_date_format'] = 'DD/MM/YYYY';
		}

		// Render Page
		$data['page_title'] = __("Station Setup");
		$this->load->view('interface_assets/header', $data);
		$this->load->view('stationsetup/stationsetup');
		$this->load->view('interface_assets/footer', $footerData);
	}

	/**
	 * Delete a station profile via AJAX POST.
	 *
	 * @return void
	 */
	public function DeleteStation_json() {
		if ($this->input->method() !== 'post' || !$this->input->is_ajax_request() || !$this->paths->csrf_verify('station_delete')) {
			$this->output->set_status_header(403)->set_content_type('application/json')->set_output(json_encode(['error' => 'Forbidden']));
			return;
		}
		$data['csrf_token'] = $this->session->userdata('station_delete');
		$id2del=$this->input->post('id2del',true);
		if ($id2del ?? '' != '') {
			$this->load->model('stations');
			if ($this->stations->check_station_is_accessible($id2del)) {
				$this->stations->delete($id2del);
				$data['success']=1;
			} else {
				$data['success']=0;
				$data['flashdata'] = __("Not allowed");
			}
		} else {
			$data['success']=0;
			$data['flashdata']='Error';
		}
		echo json_encode($data);
	}

	/**
	 * Empty all QSOs of a station profile via AJAX POST.
	 *
	 * @return void
	 */
	public function EmptyStation_json() {
		if ($this->input->method() !== 'post' || !$this->input->is_ajax_request() || !$this->paths->csrf_verify('station_delete')) {
			$this->output->set_status_header(403)->set_content_type('application/json')->set_output(json_encode(['error' => 'Forbidden']));
			return;
		}
		$data['csrf_token'] = $this->session->userdata('station_delete');
		$id2empty=$this->input->post('id2Empty',true);
		if ($id2empty ?? '' != '') {
			$this->load->model('stations');
			if ($this->stations->check_station_is_accessible($id2empty)) {
				$this->stations->deletelog($id2empty);
				$data['success']=1;
			} else {
				$data['success']=0;
				$data['flashdata'] = __("Not allowed");
			}
		} else {
			$data['success']=0;
			$data['flashdata'] = __("Error");
		}
		echo json_encode($data);
	}

	public function setActiveStation_json() {
		$id2act=$this->input->post('id2setActive',true);
		if ($id2act ?? '' != '') {
			$this->load->model('stations');
			$current=$this->stations->find_active();
			$this->stations->set_active($current, $id2act);
			$data['success']=1;
		} else {
			$data['success']=0;
			$data['flashdata'] = __("Error");
		}
		echo json_encode($data);
	}

	// get active station for quickswitcher
	public function getActiveStation() {
		$active_loc = $this->stations->find_active();
		echo json_encode($active_loc);
	}

	public function setFavorite_json() {
		$id2fav = $this->input->post('id2Favorite', true);
		if ($id2fav ?? '' != '') {
			$this->load->model('stations');
			$this->stations->edit_favourite($id2fav);
			$data['success'] = 1;
		} else {
			$data['success'] = 0;
			$data['flashdata'] = __("Error");
		}
		echo json_encode($data);
	}

	public function setActiveLogbook_json() {
		$id2act=$this->input->post('id2setActive',true);
		if ($id2act ?? '' != '') {
			$this->load->model('logbooks_model');
			$this->logbooks_model->set_logbook_active($id2act);
			$data['success']=1;
		} else {
			$data['success']=0;
			$data['flashdata'] = __("Error");
		}
		echo json_encode($data);
	}

	public function deleteLogbook_json() {
		$id2del=$this->input->post('id2delete',true);
		if ($id2del ?? '' != '') {
			$this->load->model('logbooks_model');
			$this->logbooks_model->delete($id2del);
			$data['success']=1;
		} else {
			$data['success']=0;
			$data['flashdata'] = __("Error");
		}
		echo json_encode($data);
	}

	public function newLogbook_json() {
		$this->load->library('form_validation');

		$this->form_validation->set_rules('stationLogbook_Name', 'Station Logbook Name', 'required');

		if ($this->form_validation->run() == FALSE) {
			$data['flashdata']=validation_errors();
			$data['success']=0;
			echo json_encode($data);
		} else {
			$this->load->model('logbooks_model');
			$newId=$this->logbooks_model->add($this->input->post('stationLogbook_Name', true));
			if ($newId > 0) {
				$data['success']=1;
			} else {
				$data['success']=0;
				$data['flashdata'] = __("Error");
			}
			echo json_encode($data);
		}
	}

	public function newLogbook() {
		$data['page_title'] = __("Create Station Logbook");
		$this->load->view('stationsetup/create', $data);
	}

	public function editContainerName() {
		$this->load->model('stationsetup_model');
		$data['container'] = $this->stationsetup_model->getContainer($this->input->post('id', true))->row();
		$data['page_title'] = __("Edit container name");
		$this->load->view('stationsetup/edit', $data);
	}

	public function saveContainerName() {
		$this->load->model('stationsetup_model');
		$this->stationsetup_model->saveContainer();
	}

	public function editLinkedLocations() {
		$this->load->model('logbooks_model');
		$data['station_locations_list'] = $this->stations->all_of_user();
		$station_logbook_details_query = $this->logbooks_model->logbook($this->input->post('id', true));
		$data['station_logbook_details'] = $station_logbook_details_query->row();
		$data['station_locations_linked'] = $this->logbooks_model->list_logbooks_linked($this->input->post('id', true));
		$data['page_title'] = __("Edit linked locations");
		$this->load->view('stationsetup/linkedlocations', $data);
	}

	public function editVisitorLink() {
		$this->load->model('logbooks_model');
		$station_logbook_details_query = $this->logbooks_model->logbook($this->input->post('id', true));
		$data['station_logbook_details'] = $station_logbook_details_query->row();
		$data['station_locations_list'] = $this->stations->all_of_user();
		$data['page_title'] = __("Edit visitor site");
		$this->load->view('stationsetup/visitor', $data);
	}

	public function saveVisitorLink() {
		$name = $this->input->post('name', true);
		$id = $this->input->post('id', true);

		// Same rule as in the form
		if (!preg_match('/^[a-zA-Z0-9-]+$/D', $name ?? '')) {
			echo json_encode(['success' => 0, 'flashdata' => __("Invalid characters entered in link! Enter only the slug.")]);
			return;
		}

		$this->load->model('stationsetup_model');
		$result = $this->stationsetup_model->is_public_slug_available($name);
		if (!($result)) {
			$current_lb4slug=$this->stationsetup_model->public_slug_exists_logbook_id($name);
			if ($current_lb4slug == $id) {
				$result=true;	// Set to true if we want to update the SAME slug for the SAME Logbook
			}
		}

		if($result == true) {
			$this->stationsetup_model->saveVisitorLink($id, $name);
			$data['success'] = 1;
		} else {
			$data['success'] = 0;
			$data['flashdata'] = __("Error. Link is already in use!");
		}

		echo json_encode($data);
	}

	public function newLocation() {
		$this->load->model('stations');
		$this->load->model('dxcc');
		$data['dxcc_list'] = $this->dxcc->list();

		$this->load->model('logbook_model');
		$data['iota_list'] = $this->logbook_model->fetchIota();

		$data['page_title'] = __("Create Station Location");
		$this->load->view('station_profile/create', $data);
	}

	public function fetchLogbooks() {
		$this->load->model('logbooks_model');
		$hres=[];
		$result = $this->logbooks_model->show_all()->result();
		foreach ($result as $entry) {
			$entry->logbook_name = html_escape($entry->logbook_name);
			$entry->public_slug = html_escape($entry->public_slug);
			$single=(Object)[];
			$single->logbook_id = '<span class="badge bg-info">'.$entry->logbook_id.'</span>';
			$single->logbook_name = $this->lbname2html($entry->logbook_id, $entry->logbook_name);
			$single->logbook_state = $this->lbstate2html($entry->logbook_id);
			$single->logbook_edit = $this->lbedit2html($entry->logbook_id);
			$single->logbook_delete = $this->lbdel2html($entry->logbook_id, $entry->logbook_name);
			$single->logbook_link = $this->lblnk2html($entry->public_slug, $entry->logbook_name, $entry->logbook_id);
			$single->logbook_publicsearch = $this->lbpublicsearch2html($entry->public_search, $entry->logbook_id);
			array_push($hres,$single);
		}
		echo json_encode($hres);
	}

	private function lbname2html($id, $name) {
		return $name . ' <i id="' . $id . '" class="editContainerName fas fa-edit" role="button"></i>';
	}

	private function lbpublicsearch2html($publicsearch, $id) {
		$htmret = ($publicsearch=='1' ? '<span class="badge text-bg-success">Enabled</span>' : '<span class="badge bg-dark">' . __("Disabled") . '</span>');
		$htmret .= '<div class="form-check" style="margin-top: -1.5em"><input id="'.$id.'" class="form-check-input publicSearchCheckbox" type="checkbox"'. ($publicsearch=='1' ? 'checked' : '') . '/></div>';
		return $htmret;

	}

	private function lbstate2html($id) {
		if($this->session->userdata('active_station_logbook') != $id) {
			$htmret='<button id="'.$id.'" class="setActiveLogbook btn btn-outline-primary btn-sm">'.__("Set as Active Logbook").'</button>';
		} else {
			$htmret="<span class='badge text-bg-success'>" . __("Active Logbook") . "</span>";
		}
		return $htmret;
	}

	private function lbdel2html($id, $logbook_name) {
		if($this->session->userdata('active_station_logbook') != $id) {
			$htmret='<button id="'.$id.'" class="deleteLogbook btn btn-outline-danger btn-sm" cnftext="'.sprintf(__("Are you sure you want to delete the station logbook %s? You must re-link any locations linked here to another logbook."), $logbook_name).'"><i class="fas fa-trash-alt"></i></button>';
		} else {
			$htmret='';
		}
		return $htmret;
	}

	private function lblnk2html($public_slug, $logbook_name, $id) {
		$htmret = '<button class="btn btn-outline-primary btn-sm editVisitorLink" id="' . $id . '" title="' . __("Edit Visitor Link") . '"><i class="fas fa-edit"></i></button> ';
		if($public_slug != '') {
			$htmret .= '<a target="_blank" href="'.site_url('visitor')."/".$public_slug.'" class="btn btn-outline-primary btn-sm" title="'.__("View Public Page for Logbook: ") . $logbook_name.'"><i class="fas fa-globe"></i></a>';
			$htmret .= ' <button id="' . $id . '" class="deletePublicSlug btn btn-outline-danger btn-sm" title="' . __("Delete Public Slug") . '" cnftext="' . __("Are you sure you want to delete the public slug?") . '"><i class="fas fa-trash-alt"></i></button>';
			$htmret .= ' <button id="' . $id . '" class="editExportmapOptions btn btn-outline-primary btn-sm" title="' . __("Edit Export Map Options") . '"><i class="fas fa-globe-europe"></i></button>';
		}
		return $htmret;
	}

	private function lbedit2html($id) {
		return '<button class="btn btn-outline-primary btn-sm editLinkedLocations" id="' . $id . '"><i class="fas fa-edit"></i></button>';
	}

	public function fetchLocations() {
		$this->load->model('stations');
		$this->load->model('stationsetup_model');
		$this->load->model('Logbook_model');

		$result = $this->stationsetup_model->get_all_locations()->result();
		$current_active = $this->stations->find_active();
		$data['is_there_qsos_with_no_station_id'] = $this->Logbook_model->check_for_station_id();

		$quickswitch_enabled = ($this->user_options_model->get_options('header_menu', array('option_name'=>'locations_quickswitch'))->row()->option_value ?? 'false');

		$hres=[];
		foreach ($result as $entry) {
			$entry->station_profile_name = html_escape($entry->station_profile_name);
			$entry->station_callsign = html_escape($entry->station_callsign);
			$entry->station_gridsquare = html_escape($entry->station_gridsquare);
			$single=(Object)[];
			$single->station_id = $this->stationid2html($entry->station_id);
			$single->station_name = $entry->station_profile_name;
			$single->station_callsign = $entry->station_callsign;
			$single->station_country = $this->stationcountry2html($entry->station_country, $entry->dxcc_end);
			$single->station_gridsquare = $entry->station_gridsquare;
			$single->station_badge = $this->stationbadge2html($entry->station_active, $entry->qso_total, $current_active, $entry->station_profile_name,$entry->station_id);
			$single->station_edit = $this->stationedit2html($entry->station_id);
			$single->station_emptylog = $this->stationemptylog2html($entry->station_id);
			$single->station_copylog = $this->stationcopy2html($entry->station_id);
			$single->station_delete = $this->stationdelete2html($entry->station_id, $entry->station_profile_name, $entry->station_active);
			$single->station_favorite = $this->stationfavorite2html($entry->station_id, $quickswitch_enabled);
			$single->station_linked = $this->stationlinked2html($entry->linked);
			$single->station_lastqso = $this->stationformattedlastqsodate2html($entry->lastqsodate);
			array_push($hres,$single);
		}
		echo json_encode($hres);
	}

	private function stationformattedlastqsodate2html($lastqsodate) {
		$CI =& get_instance();
		// Get Date format
		if($CI->session->userdata('user_date_format')) {
			// If Logged in and session exists
			$custom_date_format = $CI->session->userdata('user_date_format');
		} else {
			// Get Default date format from /config/wavelog.php
			$custom_date_format = $CI->config->item('qso_date_format');
		}
		if ($lastqsodate == null) return '';

		return date($custom_date_format . " H:i", strtotime($lastqsodate ?? '1970-01-01 00:00:00'));
	}

	private function stationlinked2html($linked) {
		if ($linked == 1) {
			return '<i class="fa fa-check text-success" aria-hidden="true"></i><span class="d-none">yes</span>';
		}
		return '<i class="fa fa-times text-danger" aria-hidden="true"></i>';
	}

	private function stationfavorite2html($id, $quickswitch_enabled) {
		if ($quickswitch_enabled == 'false') {
			return '';
		}

		$locationFavorite = ($this->user_options_model->get_options('station_location', array('option_name'=>'is_favorite', 'option_key'=>$id))->row()->option_value ?? 'false');
		if ($locationFavorite == 'true') {
			$favStarClasses = 'class="setFavorite fas fa-star btn btn-sm" style="color: #ffc82b;"';
		} else {
			$favStarClasses = 'class="setFavorite far fa-star btn btn-sm" style="color: #a58118;"';
		}
		return '<button id ="' . $id .'" title="mark/unmark as favorite" ' . $favStarClasses . ' </a>';
	}

	private function stationid2html($station_id) {
		return '<span class="badge bg-info">'.$station_id.'</span>';
	}

	private function stationbadge2html($station_active, $qso_total, $current_active, $station_profile_name, $id) {
		$returntext = '';
		if($station_active != 1) {
			$returntext .= '<button id="'.$id.'" class="setActiveStation btn btn-outline-secondary btn-sm" cnftext="'. sprintf(__("Are you sure you want to make the station profile %s the active station?"), $station_profile_name) .'">' . __("Set Active") . '</button><br/>';
		} else {
			$returntext .= '<span class="badge bg-success text-bg-success">' . __("Active Station") . '</span><br/>';
		}

		$returntext .='<span class="badge bg-dark">' . $qso_total .' '. __("QSO") . '</span>';
		return $returntext;
	}

	private function stationedit2html($id) {
		return '<a href="' . site_url('station/edit')."/" . $id . '" title="' . __("Edit") . '" class="btn btn-outline-primary btn-sm"><i class="fas fa-edit"></i></a>';
	}

	private function stationemptylog2html($id) {
		return '<button id="'. $id . '" class="EmptyStation btn btn-danger btn-sm" title="' . __("Empty Log") . '" cnftext="' . __("Are you sure you want to delete all QSOs within this station profile?") . '"><i class="fas fa-trash-alt"></i></button>';
	}

	private function stationcopy2html($id) {
		return '<a href="' . site_url('station/copy') . "/" . $id . '" title="' . __("Copy") . '" class="btn btn-outline-primary btn-sm"><i class="fas fa-copy"></i></a>';
	}

	private function stationdelete2html($id, $station_profile_name, $station_active) {
		if($station_active != 1) {
			return '<button id="'.$id . '" class="DeleteStation btn btn-danger btn-sm" title="' . __("Delete") . '" cnftext="' . sprintf(__("Are you sure you want delete station profile '%s'? This will delete all QSOs within this station profile."), $station_profile_name) . '"><i class="fas fa-trash-alt"></i></button>';
		}

		return '';
	}

	private function stationcountry2html($station_country, $dxcc_end) {
		$returntext = $station_country == '' ? __("Please select one") : $station_country;
		if ($dxcc_end != NULL) {
			$returntext .= ' <span class="badge bg-danger">'.__("Deleted DXCC").'</span>';
		}

		return $returntext;
	}

	public function remove_publicslug() {
		$id = $this->input->post('id',true);
		if ($id ?? '' != '') {
				$this->load->model('stationsetup_model');
				$this->stationsetup_model->remove_public_slug($id);
				$data['success']=1;
		} else {
			$data['success']=0;
			$data['flashdata'] = __("Not allowed");
		}
		echo json_encode($data);
	}

	public function togglePublicSearch() {
		$id = $this->input->post('id',true);
		$publicSearch = $this->input->post('checked',true);
		if ($id ?? '' != '') {
				$this->load->model('stationsetup_model');
				$this->stationsetup_model->togglePublicSearch($id, $publicSearch);
				$data['success']=1;
		} else {
			$data['success']=0;
			$data['flashdata'] = __("Not allowed");
		}
		echo json_encode($data);
	}

	public function unLinkLocations() {
		$containerid = $this->input->post('containerid',true);
		$locationid = $this->input->post('locationid',true);
		$this->load->model('stationsetup_model');
		$this->stationsetup_model->unLinkLocations($containerid, $locationid);
		$data['success']=1;
		echo json_encode($data);
	}

	public function linkLocations() {
		$containerid = $this->input->post('containerid',true);
		$locationid = $this->input->post('locationid',true);

		$this->load->model('stationsetup_model');

		if(!$this->stationsetup_model->relationship_exists($containerid, $locationid)) {
			// If no link exists, create
			$this->stationsetup_model->create_logbook_location_link($containerid, $locationid);
			$data['success']=1;
			$data['locationdata'] = $this->stationsetup_model->locationInfo($locationid)->result();
		} else {
			$data['success']=0;
			$data['flashdata'] = __("Error");
		}
		echo json_encode($data);
	}

	public function editExportmapOptions() {
		$this->load->model('stationsetup_model');

		$this->load->model('bands');

		$data['bands'] = $this->bands->get_user_bands();

		$container = $this->stationsetup_model->getContainer($this->input->post('id', true))->row();
		$slug = $container->public_slug;
		$data['logbookid'] = $this->input->post('id', true);
		$data['slug'] = $slug;

		$exportmapoptions['gridsquare_layer'] = $this->user_options_model->get_options('ExportMapOptions',array('option_name'=>'gridsquare_layer','option_key'=>$slug))->row();
		$exportmapoptions['path_lines'] = $this->user_options_model->get_options('ExportMapOptions',array('option_name'=>'path_lines','option_key'=>$slug))->row();
		$exportmapoptions['cqzone_layer'] = $this->user_options_model->get_options('ExportMapOptions',array('option_name'=>'cqzone_layer','option_key'=>$slug))->row();
		$exportmapoptions['qsocount'] = $this->user_options_model->get_options('ExportMapOptions',array('option_name'=>'qsocount','option_key'=>$slug))->row();
		$exportmapoptions['nightshadow_layer'] = $this->user_options_model->get_options('ExportMapOptions',array('option_name'=>'nightshadow_layer','option_key'=>$slug))->row();
		$exportmapoptions['band'] = $this->user_options_model->get_options('ExportMapOptions',array('option_name'=>'band','option_key'=>$slug))->row();

		$data['exportmapoptions'] = $exportmapoptions;

		$data['page_title'] = __("Edit Export Map options");
		$this->load->view('stationsetup/exportmapoptions', $data);
	}

	/**
	 * Saves the export map options (layers, QSO count, band) for a logbook of the logged-in user.
	 * The band is whitelisted against the user's active bands; anything else is stored as '' (all bands).
	 *
	 * @return void
	 */
	public function saveExportmapOptions() {
		$this->load->model('stationsetup_model');
		$container = $this->stationsetup_model->getContainer($this->input->post('id', true))->row();
		$slug = $container->public_slug;

		$this->load->model('user_options_model');

		$this->user_options_model->set_option('ExportMapOptions', 'gridsquare_layer',  array($slug => xss_clean($this->input->post('gridsquare_layer'))));
		$this->user_options_model->set_option('ExportMapOptions', 'path_lines',  array($slug => xss_clean($this->input->post('path_lines'))));
		$this->user_options_model->set_option('ExportMapOptions', 'cqzone_layer',  array($slug => xss_clean($this->input->post('cqzone_layer'))));
		$this->user_options_model->set_option('ExportMapOptions', 'nightshadow_layer',  array($slug => xss_clean($this->input->post('nightshadow_layer'))));
		$this->user_options_model->set_option('ExportMapOptions', 'qsocount',  array($slug => xss_clean($this->input->post('qsocount'))));
		$this->load->model('bands');
		$band = $this->input->post('band', true);
		$band = in_array($band, $this->bands->get_user_bands(), true) ? $band : '';
		$this->user_options_model->set_option('ExportMapOptions', 'band',  array($slug => $band));
	}

	public function list_locations() {
		$this->load->model('stationsetup_model');
		$data['locations'] = $this->stationsetup_model->list_all_locations();
		$data['page_title'] = __("Station location list");
		$data['cd_p_level'] = ($this->session->userdata('cd_p_level') ?? 0);
		$data['stations_active_log_only'] = !empty($this->session->userdata('user_stations_active_log_only'));
		$this->load->view('interface_assets/header', $data);
		$this->load->view('stationsetup/locationlist');
		$this->load->view('interface_assets/footer');
	}

	public function export_locations() {
		$this->load->model('stationsetup_model');

		$locations = $this->stationsetup_model->list_all_locations();

		// Output as JSON
		$this->output
			->set_content_type('application/json')
			->set_output(json_encode($locations));
	}

	public function import_locations(){
		if (empty($_FILES['file']['tmp_name'])) {
			$this->output
	->set_content_type('application/json')
	->set_output(json_encode(['status' => 'error', 'message' => 'No file uploaded']));
			return;
		}

		$fileContent = file_get_contents($_FILES['file']['tmp_name']);
		$locations = json_decode($fileContent, true);

		if ($locations === null) {
			$this->output
	->set_content_type('application/json')
	->set_output(json_encode(['status' => 'error', 'message' => 'Invalid JSON file']));
			return;
		}

		// Load your model
		$this->load->model('stationsetup_model');

		$imported = $this->stationsetup_model->import_locations_parse($locations);
		if (($imported[0] ?? '0') == 'limit') {
			$this->output->set_content_type('application/json')->set_output(json_encode(['status' => 'success', 'message' => ($imported[1] ?? '0')." locations imported. Maximum limit of 1000 locations reached."]));
		} else {
			$this->output
	->set_content_type('application/json')
	->set_output(json_encode(['status' => 'success', 'message' => ($imported[1] ?? '0')." locations imported."]));
		}
	}

}
