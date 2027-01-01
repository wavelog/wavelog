<?php if (!defined('BASEPATH')) exit('No direct script access allowed');

/*
	Handles Displaying of information for station tools.
*/

class Station extends CI_Controller
{

	function __construct() {
		parent::__construct();
		$this->load->helper(array('form', 'url'));

		if (($this->router->method == 'stationProfileCoords') && $this->user_model->authorize(2) && ((clubaccess_check(3) || clubaccess_check(6)))) { return; }	// Allow Clubmembers and Clubmembers ADIF to access list_locations
		if (!$this->user_model->authorize(2) || !clubaccess_check(9)) { 
			$this->session->set_flashdata('error', __("You're not allowed to do that!")); 
			redirect('dashboard'); 
		}
	}

	public function create()
	{
		$this->load->model('stations');
		$this->load->model('dxcc');
		$data['dxcc_list'] = $this->dxcc->list();

		$this->load->model('logbook_model');
		$data['iota_list'] = $this->logbook_model->fetchIota();

		$this->load->library('form_validation');

		$this->set_station_profile_rules();

		if ($this->form_validation->run() == FALSE) {
			$data['page_title'] = __("Create Station Location");
			$data['station_profile_name'] = $this->input->post('station_profile_name');
			$data['station_callsign'] = str_replace('Ø', '0', ($this->input->post('station_callsign') ?? ''));
			$data['station_power'] = $this->input->post('station_power');
			$data['dxcc'] = $this->input->post('dxcc') ?? $this->input->get('dxcc');
			$data['city'] = $this->input->post('city');
			$data['station_state'] = $this->input->post('station_state') ?? $this->input->get('station_state');
			$data['station_cnty'] = $this->input->post('station_cnty');
			$data['station_cq'] = $this->input->post('station_cq') ?? $this->input->get('station_cq');
			$data['station_itu'] = $this->input->post('station_itu') ?? $this->input->get('station_itu');
			$data['gridsquare'] = $this->input->post('gridsquare') ?? $this->input->get('gridsquare');
			$data['iota'] = $this->input->post('iota') ?? $this->input->get('iota');
			$data['sota'] = $this->input->post('sota') ?? $this->input->get('sota');
			$data['wwff'] = $this->input->post('wwff') ?? $this->input->get('wwff');
			$data['pota'] = $this->input->post('pota') ?? $this->input->get('pota');
			$data['sig'] = $this->input->post('sig') ?? $this->input->get('sig');
			$data['sig_info'] = $this->input->post('sig_info') ?? $this->input->get('sig_info');
			$data['eqslnickname'] = $this->input->post('eqslnickname');
			$data['eqsl_default_qslmsg'] = $this->input->post('eqsl_default_qslmsg');
			$data['clublogignore'] = $this->input->post('clublogignore');
			$data['clublogrealtime'] = $this->input->post('clublogrealtime');
			$data['hrdlog_username'] = $this->input->post('hrdlog_username');
			$data['hrdlog_code'] = $this->input->post('hrdlog_code');
			$data['hrdlogrealtime'] = $this->input->post('hrdlogrealtime');
			$data['qrzapikey'] = $this->input->post('qrzapikey');
			$data['qrzrealtime'] = $this->input->post('qrzrealtime');
			$data['webadifapikey'] = $this->input->post('webadifapikey');
			$data['webadifrealtime'] = $this->input->post('webadifrealtime');
			$data['oqrs'] = $this->input->post('oqrs');
			$data['oqrsemail'] = $this->input->post('oqrsemail');
			$data['oqrstext'] = $this->input->post('oqrstext');
			$data['csrf_token'] = $this->paths->csrf_generate($this->router->class.'_'.$this->router->method);
			$this->load->view('interface_assets/header', $data);
			$this->load->view('station_profile/create');
			$this->load->view('interface_assets/footer');
		} else {
			if (!$this->paths->csrf_verify($this->router->class.'_'.$this->router->method)) {
				$this->session->set_flashdata('error', __("Invalid security token"));
				redirect('station/create');
				return;
			}
			$this->stations->add();
			redirect('stationsetup');
		}
	}

	public function edit($id) {
		$id = $this->security->xss_clean($id);
		$this->load->model('stations');
		if ($this->stations->check_station_is_accessible($id)) {
			$data = $this->load_station_for_editing($id);
			$data['page_title'] = __("Edit Station Location: ") . html_escape($data['my_station_profile']->station_profile_name);

			$this->set_station_profile_rules();
			if ($this->form_validation->run() == FALSE) {
				$data['csrf_token'] = $this->paths->csrf_generate($this->router->class.'_'.$this->router->method);
				$this->load->view('interface_assets/header', $data);
				$this->load->view('station_profile/edit');
				$this->load->view('interface_assets/footer');
			} else {
				if (!$this->paths->csrf_verify($this->router->class.'_'.$this->router->method)) {
					$this->session->set_flashdata('error', __("Invalid security token"));
					redirect('station/edit/' . $id);
					return;
				}

				if ($this->stations->edit()) {
					$data['notice'] = sprintf(__("Station Location %s updated"), $this->input->post('station_profile_name', true));
				}
				// Also clean up static map images
				if (!$this->load->is_loaded('staticmap_model')) {
					$this->load->model('staticmap_model');
				}
				$this->staticmap_model->remove_static_map_image($id);
				redirect('stationsetup');
			}
		} else {
			redirect('stationsetup');
		}
	}

	public function copy($id) {
		$id = $this->security->xss_clean($id);
		$this->load->model('stations');
		if ($this->stations->check_station_is_accessible($id)) {
			$data = $this->load_station_for_editing($id);
			$data['page_title'] = __("Duplicate Station Location:") . html_escape($data['my_station_profile']->station_profile_name);

			// we NULLify station_id and station_profile_name to make sure we are creating a new station
			$data['copy_from'] = $data['my_station_profile']->station_id;
			$data['my_station_profile']->station_id = NULL;
			$data['my_station_profile']->station_profile_name = '';
			$this->set_station_profile_rules();

			if ($this->form_validation->run() == FALSE) {
				$this->load->view('interface_assets/header', $data);
				$this->load->view('station_profile/edit');
				$this->load->view('interface_assets/footer');
			} else {
				$this->stations->add();

				redirect('stationsetup');
			}
		} else {
			redirect('stationsetup');
		}
	}

	public function edit_favourite($id) {
		$id = $this->security->xss_clean($id);
		$this->load->model('stations');
		$this->stations->edit_favourite($id);

		redirect('stationsetup');
	}

	function load_station_for_editing($id): array {
		$id = $this->security->xss_clean($id);
		$this->load->library('form_validation');

		$this->load->model('stations');
		$this->load->model('dxcc');
		$this->load->model('logbook_model');

		$data['iota_list'] = $this->logbook_model->fetchIota();

		$item_id_clean = $this->security->xss_clean($id);

		$data['my_station_profile'] = $this->stations->profile_full($item_id_clean);

		$data['dxcc_list'] = $this->dxcc->list();

		return $data;
	}


	function reassign_profile($id) {
		$id = $this->security->xss_clean($id);
		// $id is the profile that needs reassigned to QSOs // ONLY Admin can do that!
		$this->load->model('stations');
		if ($this->user_model->authorize(99)) {
			$this->stations->reassign($id);
		}

		//$this->stations->logbook_session_data();
		redirect('stationsetup');
	}

	function set_active($current, $new, $is_ajax = null) {
		$current = $this->security->xss_clean($current);
		$new = $this->security->xss_clean($new);
		$this->load->model('stations');
		$this->stations->set_active($current, $new);

		if ($is_ajax != null) {
			return;
		}

		redirect('stationsetup');
	}

	/**
	 * Validate a destructive station POST request (method, CSRF token, and station ID).
	 * Redirects to stationsetup on failure.
	 *
	 * @return string|null Sanitized station ID on success, null on failure
	 */
	private function validate_station_post_id() {
		if ($this->input->method() !== 'post') {
			$this->session->set_flashdata('error', __("Invalid request method"));
			redirect('stationsetup');
			return null;
		}
		if (!$this->paths->csrf_verify('station_delete')) {
			$this->session->set_flashdata('error', __("Invalid security token"));
			redirect('stationsetup');
			return null;
		}
		$id = $this->input->post('id', TRUE);
		if (empty($id)) {
			redirect('stationsetup');
			return null;
		}
		return $id;
	}

	/**
	 * Delete a station profile and its QSOs (POST-only, CSRF-protected).
	 *
	 * @return void
	 */
	public function delete() {
		if (($id = $this->validate_station_post_id()) === null) {
			return;
		}
		$this->load->model('stations');
		if ($this->stations->check_station_is_accessible($id)) {
			$this->stations->delete($id);
		}
		redirect('stationsetup');
	}

	/**
	 * Delete all QSOs and stored QSL/eQSL images for a station profile (POST-only, CSRF-protected).
	 *
	 * @return void
	 */
	public function deletelog() {
		if (($id = $this->validate_station_post_id()) === null) {
			return;
		}
		$this->load->model('stations');
		if ($this->stations->check_station_is_accessible($id)) {
			$this->stations->deletelog($id);
		}
		redirect('stationsetup');
	}

	public function stationProfileCoords($id) {
		$id = $this->security->xss_clean($id);
		$this->load->model('stations');
		if ($this->stations->check_station_is_accessible($id)) {
			$coords = $this->stations->lookupProfileCoords($id);
			print json_encode($coords);
		}
	}

	/**
	 * Set form validation rules for station profile create/edit/copy.
	 * Limits mirror the station_profile table schema (install.sql) so that
	 * oversized user input fails validation instead of throwing a
	 * database "Data too long for column" exception.
	 *
	 * Requires the form_validation library to be loaded by the caller.
	 *
	 * @return void
	 */
	private function set_station_profile_rules() {
		$this->form_validation->set_rules('station_profile_name', 'Station Profile Name', 'required|max_length[200]');
		$this->form_validation->set_rules('station_callsign', 'Station Callsign', 'max_length[50]');
		$this->form_validation->set_rules('dxcc', 'DXCC', 'required|is_natural_no_zero');
		$this->form_validation->set_rules('station_cq', 'CQ Zone', 'is_natural_no_zero');
		$this->form_validation->set_rules('station_itu', 'ITU Zone', 'is_natural_no_zero');
		$this->form_validation->set_rules('station_power', 'Station Power', 'numeric|less_than[32768]');
		$this->form_validation->set_rules('gridsquare', 'Locator', 'max_length[100]|callback_check_locator');
		$this->form_validation->set_rules('city', 'City', 'max_length[100]');
		$this->form_validation->set_rules('station_state', 'State', 'max_length[4]');
		$this->form_validation->set_rules('station_ca_state', 'Canada State', 'max_length[4]');
		$this->form_validation->set_rules('station_cnty', 'County', 'max_length[200]');
		$this->form_validation->set_rules('iota', 'IOTA', 'max_length[100]');
		$this->form_validation->set_rules('sota', 'SOTA', 'max_length[10]');
		$this->form_validation->set_rules('wwff', 'WWFF', 'max_length[50]');
		$this->form_validation->set_rules('pota', 'POTA', 'max_length[50]');
		$this->form_validation->set_rules('sig', 'Signature', 'max_length[50]');
		$this->form_validation->set_rules('sig_info', 'Signature Info', 'max_length[50]');
		$this->form_validation->set_rules('eqslnickname', 'eQSL Nickname', 'max_length[255]');
		$this->form_validation->set_rules('qrzapikey', 'QRZ API Key', 'max_length[20]');
		$this->form_validation->set_rules('hrdlog_username', 'HRDLog Username', 'max_length[20]');
		$this->form_validation->set_rules('hrdlog_code', 'HRDLog Code', 'max_length[20]');
		$this->form_validation->set_rules('webadifapikey', 'WebADIF API Key', 'max_length[50]');
	}

	function check_locator($grid = '') {
		if ($grid == '') {
			return true;
		}
		$this->load->library('Qra');
		if ($this->qra->validate_grid($grid)) {
			return true;
		} else {
			$this->form_validation->set_message('check_locator', sprintf(__("Please check value for grid locator (%s)"), html_escape(strtoupper($grid))));
			return false;
		}
	}

}
