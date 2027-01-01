<?php if ( ! defined('BASEPATH')) exit('No direct script access allowed');

class User extends CI_Controller {

	private $pwd_placeholder = '**********';

	public function index()
	{
		$this->load->library('form_validation');

		if (!$this->load->is_loaded('encryption')) {
			$this->load->library('encryption');
		}

		if(!$this->user_model->authorize(99)) { $this->session->set_flashdata('error', __("You're not allowed to do that!")); redirect('dashboard'); }

		$data['results'] = $this->user_model->users();
		$data['clubs'] = $this->user_model->users('is_club');
		$data['clubmode'] = $this->config->item('special_callsign');
		$data['session_uid'] = $this->session->userdata('user_id');

		// Check if impersonating is disabled in the config
		if ($this->config->item('disable_impersonate')) {
			$data['disable_impersonate'] = true;
		} else {
			$data['disable_impersonate'] = false;
		}

		if ($this->config->item('max_login_attempts')) {
			$data['maxattempts'] = $this->config->item('max_login_attempts');
		} else {
			$data['maxattempts'] = 3;
		}

		// Get Date format
		if($this->session->userdata('user_date_format')) {
			// If Logged in and session exists
			$data['custom_date_format'] = $this->session->userdata('user_date_format');
		} else {
			// Get Default date format from /config/wavelog.php
			$data['custom_date_format'] = $this->config->item('qso_date_format');
		}

		$data['has_flossie'] = ($this->config->item('encryption_key') == 'flossie1234555541') ? true : false;

		$footerData = [];
		$footerData['scripts'] = [
			'assets/js/sections/user.js',
		];

		$data['page_title'] = __("User Accounts");

		$this->load->view('interface_assets/header', $data);
		$this->load->view('user/index');
		$this->load->view('interface_assets/footer', $footerData);
	}

	/**
	 * Render an admin actions modal for a given user.
	 *
	 * @return void
	 */
	public function actions_modal() {

		$this->load->library('encryption');
		if(!$this->user_model->authorize(99)) { $this->session->set_flashdata('error', __("You're not allowed to do that!")); redirect('dashboard'); }

		$data['user_id'] = $this->input->post('user_id', true) ?? '';
		$modal = $this->input->post('modal', true) ?? '';

		if($this->session->userdata('user_date_format')) {
			$custom_date_format = $this->session->userdata('user_date_format');
		} else {
			$custom_date_format = $this->config->item('qso_date_format');
		}

		if ($this->config->item('max_login_attempts')) {
			$maxattempts = $this->config->item('max_login_attempts');
		} else {
			$maxattempts = 3;
		}

		if ($this->user_model->exists_by_id($data['user_id']) && $modal != '') {
			$user = $this->user_model->get_by_id($data['user_id'])->row();
			$gettext = new Gettext;

			$data['auth_header_enable'] = $this->config->item('auth_header_enable') ?? false;
			if ($data['auth_header_enable']) {
				$this->config->load('sso', true, true);
			}

			$data['user_id'] = (int) $user->user_id;
			$data['user_name'] = html_escape($user->user_name);
			$data['user_callsign'] = html_escape($user->user_callsign);
			$data['user_email'] = html_escape($user->user_email);
			$data['user_firstname'] = html_escape($user->user_firstname);
			$data['user_lastname'] = html_escape($user->user_lastname);
			$data['user_language'] = $gettext->find_by('folder', $user->user_language)['name_en'];
			$data['is_clubstation'] = $user->clubstation == 1 ? true : false;
			$data['is_locked'] = $user->login_attempts > $maxattempts ? true : false;
			$data['last_seen'] = $user->last_seen;
			$data['custom_date_format'] = $custom_date_format;
			$data['has_flossie'] = ($this->config->item('encryption_key') == 'flossie1234555541') ? true : false;
			$data['auth_header_allow_direct_login'] = $this->config->item('auth_header_allow_direct_login', 'sso') ?? true;

			$this->load->view('user/modals/'.$modal.'_modal', $data);
		} else {
			$this->session->set_flashdata('error', __("Invalid User ID or missing modal!"));
			redirect('user');
		}
	}

	public function unlock($uid) {
		if(!$this->user_model->authorize(99)) { $this->session->set_flashdata('error', __("You're not allowed to do that!")); redirect('dashboard'); }

		if ($this->user_model->exists_by_id($uid)) {
			if ($this->user_model->unlock($uid)) {
				$this->session->set_flashdata('success', __("User unlocked!"));
				redirect('user');
			} else {
				$this->session->set_flashdata('error', __("Failed to unlock user!"));
				redirect('user');
			}
		} else {
			$this->session->set_flashdata('error', __("User not found!"));
			redirect('dashboard');
		}
	}

	public function convert() {
		if(!$this->user_model->authorize(99)) { $this->session->set_flashdata('error', __("You're not allowed to do that!")); redirect('dashboard'); }

		$user_id = $this->input->post('user_id', true) ?? '';
		$convert_to = $this->input->post('convert_to', true) ?? '';

		if ($convert_to !== '0' && $convert_to !== '1') {
			$this->session->set_flashdata('error', __("Invalid Parameter!"));
			redirect('dashboard');
		}

		if ($this->user_model->exists_by_id($user_id)) {
			if ($this->user_model->convert($user_id, $convert_to)) {
				echo json_encode(true);
			} else {
				echo json_encode(false);
			}
		} else {
			log_message('error', 'User Conversion - User ID not found: '.$user_id);
			echo json_encode(false);
		}
	}

	/**
	 * Show and process the create user / clubstation form.
	 *
	 * @return void
	 */
	function add() {
		if(!$this->user_model->authorize(99)) { $this->session->set_flashdata('error', __("You're not allowed to do that!")); redirect('dashboard'); }

		$data['existing_languages'] = $this->config->item('languages');

		$this->load->model('bands');
		$this->load->library('form_validation');
		$this->load->library('Genfunctions');

		$this->form_validation->set_rules('user_name', 'Username', 'required');
		$this->form_validation->set_rules('user_name', 'Username', 'required|callback_check_username');
		$this->form_validation->set_rules('user_email', 'E-mail', 'required');
		$this->form_validation->set_rules('user_clublog_name', 'Clublog Username', 'valid_email');
		$this->form_validation->set_rules('user_password', 'Password', 'required');
		$this->form_validation->set_rules('user_type', 'Type', 'required');
		$this->form_validation->set_rules('user_callsign', 'Callsign', 'required');
		$this->form_validation->set_rules('user_locator', 'Locator', 'required');
		$this->form_validation->set_rules('user_locator', 'Locator', 'callback_check_locator');
		$this->form_validation->set_rules('user_email', 'EMail', 'required|callback_check_email');
		$this->form_validation->set_rules('user_email', 'EMail', 'required|valid_email');
		$this->form_validation->set_rules('user_timezone', 'Timezone', 'required');

		$data['user_add'] = true;
		$data['user_form_action'] = site_url('user/add');
		$data['bands'] = $this->bands->get_user_bands();

		$data['clubstation'] = ($this->input->get('club') ?? '') == '1' ? true : false;

		$data['external_account'] = NULL;
		$data['auth_header_enable'] = $this->config->item('auth_header_enable') ?? false;
		$data['auth_header_allow_direct_login']  = true;
		$data['auth_header_hide_password_field'] = false;
		$data['auth_header_locked_data_badge'] = "Not Visible In Add UI";
		$data['auth_header_locked_data_tip'] = "You should not see this message";
		$data['sso_claim_config'] = [];

		// Get themes list
		$data['themes'] = $this->user_model->getThemes();

		$footerData = [];
		$footerData['scripts'] = [
			'assets/js/sections/user.js',
		];

		// Get timezones
		$data['timezones'] = $this->user_model->timezones();
		$data['user_language'] = 'english';

		// Values for the "dashboard last QSO count" selectbox
		$data['dashboard_last_qso_count_limit'] = DASHBOARD_QSOS_COUNT_LIMIT;
		$data['user_dashboard_last_qso_count'] = DASHBOARD_DEFAULT_QSOS_COUNT;

		// Values for the "QSO page last QSO count" selectbox
		$data['qso_page_last_qso_count_limit'] = QSO_PAGE_QSOS_COUNT_LIMIT;
		$data['user_qso_page_last_qso_count'] = QSO_PAGE_DEFAULT_QSOS_COUNT;

		if ($this->form_validation->run() == FALSE) {
			$data['page_title'] = __("Add User");
			$data['measurement_base'] = $this->config->item('measurement_base');
			$data['csrf_token'] = $this->paths->csrf_generate($this->router->class.'_'.$this->router->method);

			$this->load->view('interface_assets/header', $data);
			if($this->input->post('user_name')) {
				$data['user_name'] = $this->input->post('user_name');
				$data['user_email'] = $this->input->post('user_email');
				$data['user_password'] = $this->input->post('user_password');
				$data['user_type'] = $data['clubstation'] == true ? '3' : $this->input->post('user_type');
				$data['user_firstname'] = $this->input->post('user_firstname') ?? '';
				$data['user_lastname'] = $this->input->post('user_lastname') ?? '';
				$data['user_callsign'] = $this->input->post('user_callsign');
				$data['user_locator'] = $this->input->post('user_locator');
				$data['user_timezone'] = $this->input->post('user_timezone');
				$data['user_measurement_base'] = $this->input->post('user_measurement_base') ?? 'K';
				$data['user_dashboard_map'] = $this->input->post('user_dashboard_map') ?? 'Y';
				$data['user_dashboard_banner'] = $this->input->post('user_dashboard_banner') ?? 'Y';
				$data['user_dashboard_solar'] = $this->input->post('user_dashboard_solar') ?? 'Y';
				$data['user_dxwaterfall_enable'] = $this->input->post('user_dxwaterfall_enable') ?? 'N';
				$data['user_stylesheet'] = $this->input->post('user_stylesheet');
				$data['user_qth_lookup'] = $this->input->post('user_qth_lookup');
				$data['user_sota_lookup'] = $this->input->post('user_sota_lookup');
				$data['user_wwff_lookup'] = $this->input->post('user_wwff_lookup');
				$data['user_pota_lookup'] = $this->input->post('user_pota_lookup');
				$data['user_show_notes'] = $this->input->post('user_show_notes');
				$data['user_column1'] = $this->input->post('user_column1');
				$data['user_column2'] = $this->input->post('user_column2');
				$data['user_column3'] = $this->input->post('user_column3');
				$data['user_column4'] = $this->input->post('user_column4');
				$data['user_column5'] = $this->input->post('user_column5');
				$data['user_show_profile_image'] = $this->input->post('user_show_profile_image');
				$data['user_previous_qsl_type'] = $this->input->post('user_previous_qsl_type');
				$data['user_amsat_status_upload'] = $this->input->post('user_amsat_status_upload');
				$data['user_mastodon_url'] = $this->input->post('user_mastodon_url');
				$data['user_default_band'] = $this->input->post('user_default_band');
				$data['user_default_confirmation'] = ($this->input->post('user_default_confirmation_qsl') !== null ? 'Q' : '').($this->input->post('user_default_confirmation_lotw') !== null ? 'L' : '').($this->input->post('user_default_confirmation_eqsl') !== null ? 'E' : '').($this->input->post('user_default_confirmation_qrz') !== null ? 'Z' : '').($this->input->post('user_default_confirmation_clublog') !== null ? 'C' : '').($this->input->post('user_default_confirmation_dcl') !== null ? 'D' : '');
				$data['user_qso_end_times'] = $this->input->post('user_qso_end_times');
				$data['user_qso_db_search_priority'] = $this->input->post('user_qso_db_search_priority') ?? 'Y';
				$data['user_callbook_prefill'] = $this->input->post('user_callbook_prefill', true) ?? 'default';
				$data['user_quicklog'] = $this->input->post('user_quicklog');
				$data['user_quicklog_enter'] = $this->input->post('user_quicklog_enter');
				$data['user_hamsat_key'] = $this->input->post('user_hamsat_key');
				$data['user_hamsat_workable_only'] = $this->input->post('user_hamsat_workable_only');
				$data['user_iota_to_qso_tab'] = $this->input->post('user_iota_to_qso_tab');
				$data['user_sota_to_qso_tab'] = $this->input->post('user_sota_to_qso_tab');
				$data['user_wwff_to_qso_tab'] = $this->input->post('user_wwff_to_qso_tab');
				$data['user_pota_to_qso_tab'] = $this->input->post('user_pota_to_qso_tab');
				$data['user_sig_to_qso_tab'] = $this->input->post('user_sig_to_qso_tab');
				$data['user_dok_to_qso_tab'] = $this->input->post('user_dok_to_qso_tab');
				$data['user_station_to_qso_tab'] = $this->input->post('user_station_to_qso_tab');
				$data['user_qso_show_map'] = $this->input->post('user_qso_show_map') ?? 1;
				$data['user_language'] = $this->input->post('user_language');
				$data['global_oqrs_text'] = $this->input->post('global_oqrs_text') ?? '';
				$data['oqrs_grouped_search'] = $this->input->post('oqrs_grouped_search') ?? 'off';
				$data['oqrs_grouped_search_show_station_name'] = $this->input->post('oqrs_grouped_search_show_station_name') ?? 'off';
				$data['oqrs_auto_matching'] = $this->input->post('oqrs_auto_matching') ?? 'on';
				$data['oqrs_direct_auto_matching'] = $this->input->post('oqrs_direct_auto_matching') ?? 'on';
				$data['oqrs_delivery_method'] = $this->input->post('oqrs_delivery_method') ?? 'both';
				$this->load->view('user/edit', $data);
			} else {
				$this->load->view('user/edit', $data);
			}
			$this->load->view('interface_assets/footer', $footerData);
		} else {
			if (!$this->paths->csrf_verify($this->router->class.'_'.$this->router->method)) {
				$this->session->set_flashdata('error', __("Invalid security token"));
				redirect('user/add');
				return;
			}

			switch($this->user_model->add($this->input->post('user_name'),
				$this->input->post('user_password'),
				$this->input->post('user_email'),
				$this->input->post('user_type'),
				$this->input->post('user_firstname') ?? '',
				$this->input->post('user_lastname') ?? '',
				$this->input->post('user_callsign'),
				$this->input->post('user_locator'),
				$this->input->post('user_timezone'),
				$this->input->post('user_measurement_base'),
				$this->input->post('user_dashboard_map') ?? 'Y',
				$this->input->post('user_date_format'),
				$this->input->post('user_stylesheet'),
				$this->input->post('user_qth_lookup'),
				$this->input->post('user_sota_lookup'),
				$this->input->post('user_wwff_lookup'),
				$this->input->post('user_pota_lookup'),
				$this->input->post('user_show_notes'),
				$this->input->post('user_column1'),
				$this->input->post('user_column2'),
				$this->input->post('user_column3'),
				$this->input->post('user_column4'),
				$this->input->post('user_column5'),
				$this->input->post('user_show_profile_image'),
				$this->input->post('user_previous_qsl_type'),
				$this->input->post('user_amsat_status_upload'),
				$this->input->post('user_mastodon_url'),
				$this->input->post('user_default_band'),
				($this->input->post('user_default_confirmation_qsl') !== null ? 'Q' : '').($this->input->post('user_default_confirmation_lotw') !== null ? 'L' : '').($this->input->post('user_default_confirmation_eqsl') !== null ? 'E' : '').($this->input->post('user_default_confirmation_qrz') !== null ? 'Z' : '').($this->input->post('user_default_confirmation_clublog') !== null ? 'C' : '').($this->input->post('user_default_confirmation_dcl') !== null ? 'D' : ''),
				$this->input->post('user_qso_end_times'),
				$this->input->post('user_qso_db_search_priority') ?? 'Y',
				$this->input->post('user_quicklog'),
				$this->input->post('user_quicklog_enter'),
				$this->input->post('user_language'),
				$this->input->post('user_hamsat_key'),
				$this->input->post('user_hamsat_workable_only'),
				$this->input->post('user_iota_to_qso_tab'),
				$this->input->post('user_sota_to_qso_tab'),
				$this->input->post('user_wwff_to_qso_tab'),
				$this->input->post('user_pota_to_qso_tab'),
				$this->input->post('user_sig_to_qso_tab'),
				$this->input->post('user_dok_to_qso_tab'),
				$this->input->post('user_station_to_qso_tab'),
				$this->input->post('user_lotw_name'),
				$this->input->post('user_lotw_password'),
				$this->input->post('user_eqsl_name'),
				$this->input->post('user_eqsl_password'),
				$this->input->post('user_clublog_name'),
				$this->input->post('user_clublog_password'),
				$this->input->post('user_winkey'),
				$this->input->post('on_air_widget_enabled'),
				$this->input->post('on_air_widget_display_last_seen'),
				$this->input->post('on_air_widget_show_only_most_recent_radio'),
				$this->input->post('on_air_widget_display_radio_name'),
				$this->input->post('qso_widget_display_qso_time'),
				$this->input->post('user_dashboard_banner') ?? 'Y',
				$this->input->post('user_dashboard_solar') ?? 'Y',
				$this->input->post('global_oqrs_text') ?? '',
				$this->input->post('oqrs_grouped_search') ?? 'off',
				$this->input->post('oqrs_grouped_search_show_station_name') ?? 'off',
				$this->input->post('oqrs_auto_matching') ?? 'on',
				$this->input->post('oqrs_direct_auto_matching') ?? 'on',
				$this->input->post('user_dxwaterfall_enable') ?? 'N',
				$this->input->post('user_qso_show_map') ?? 1,
				$this->input->post('last_lotw_upload_widget_enabled'),
				$this->input->post('clublog_oqrs_sync') ?? '0',
				$this->input->post('user_callbook_prefill', true) ?? 'default',
				$this->input->post('clubstation') == '1' ? true : false)
			) {
				// Check for errors
				case EUSERNAMEEXISTS:
					$data['username_error'] = sprintf(__("Username %s already in use!"), '<b>' . html_escape($this->input->post('user_name')) . '</b>');
					break;
				case EEMAILEXISTS:
					$data['email_error'] = sprintf(__("E-mail %s already in use!"), '<b>' . html_escape($this->input->post('user_email')) . '</b>');
					break;
				case EPASSWORDINVALID:
					$data['password_error'] = __("Invalid Password!");
					break;
				// All okay, return to user screen
				case OK:
					$this->session->set_flashdata('notice', sprintf(__("User %s added!"), '<b>' . html_escape($this->input->post('user_name')) . '</b>'));
					redirect('user');
					return;
			}
			$data['page_title'] = __("Users");
			$data['csrf_token'] = $this->paths->csrf_generate($this->router->class.'_'.$this->router->method);

			$this->load->view('interface_assets/header', $data);
			$data['user_name'] = $this->input->post('user_name');
			$data['user_email'] = $this->input->post('user_email');
			$data['user_password'] = $this->input->post('user_password');
			$data['user_type'] = $this->input->post('user_type');
			$data['user_firstname'] = $this->input->post('user_firstname') ?? '';
			$data['user_lastname'] = $this->input->post('user_lastname') ?? '';
			$data['user_callsign'] = $this->input->post('user_callsign');
			$data['user_locator'] = $this->input->post('user_locator');
			$data['user_measurement_base'] = $this->input->post('user_measurement_base');
			$data['user_dashboard_map'] = $this->input->post('user_dashboard_map') ?? 'Y';
			$data['user_dashboard_banner'] = $this->input->post('user_dashboard_banner') ?? 'Y';
			$data['user_dashboard_solar'] = $this->input->post('user_dashboard_solar') ?? 'Y';
			$data['user_stylesheet'] = $this->input->post('user_stylesheet');
			$data['user_qth_lookup'] = $this->input->post('user_qth_lookup');
			$data['user_sota_lookup'] = $this->input->post('user_sota_lookup');
			$data['user_wwff_lookup'] = $this->input->post('user_wwff_lookup');
			$data['user_pota_lookup'] = $this->input->post('user_pota_lookup');
			$data['user_show_notes'] = $this->input->post('user_show_notes');
			$data['user_column1'] = $this->input->post('user_column1');
			$data['user_column2'] = $this->input->post('user_column2');
			$data['user_column3'] = $this->input->post('user_column3');
			$data['user_column4'] = $this->input->post('user_column4');
			$data['user_column5'] = $this->input->post('user_column5');
			$data['user_show_profile_image'] = $this->input->post('user_show_profile_image');
			$data['user_previous_qsl_type'] = $this->input->post('user_previous_qsl_type');
			$data['user_amsat_status_upload'] = $this->input->post('user_amsat_status_upload');
			$data['user_mastodon_url'] = $this->input->post('user_mastodon_url');
			$data['user_default_band'] = $this->input->post('user_default_band');
			$data['user_default_confirmation'] = ($this->input->post('user_default_confirmation_qsl') !== null ? 'Q' : '').($this->input->post('user_default_confirmation_lotw') !== null ? 'L' : '').($this->input->post('user_default_confirmation_eqsl') !== null ? 'E' : '').($this->input->post('user_default_confirmation_qrz') !== null ? 'Z' : '').($this->input->post('user_default_confirmation_clublog') !== null ? 'C' : '').($this->input->post('user_default_confirmation_dcl') !== null ? 'D' : '');
			$data['user_qso_end_times'] = $this->input->post('user_qso_end_times');
			$data['user_qso_db_search_priority'] = $this->input->post('user_qso_db_search_priority') ?? 'Y';
			$data['user_quicklog'] = $this->input->post('user_quicklog');
			$data['user_quicklog_enter'] = $this->input->post('user_quicklog_enter');
			$data['user_language'] = $this->input->post('user_language');
			$data['global_oqrs_text'] = $this->input->post('global_oqrs_text') ?? '';
			$data['oqrs_grouped_search'] = $this->input->post('oqrs_grouped_search') ?? 'off';
			$data['oqrs_grouped_search_show_station_name'] = $this->input->post('oqrs_grouped_search_show_station_name') ?? 'off';
			$data['oqrs_auto_matching'] = $this->input->post('oqrs_auto_matching') ?? 'on';
			$data['oqrs_direct_auto_matching'] = $this->input->post('oqrs_direct_auto_matching') ?? 'on';
			$data['oqrs_delivery_method'] = $this->input->post('oqrs_delivery_method') ?? 'both';
			$data['user_dxwaterfall_enable'] = $this->input->post('user_dxwaterfall_enable') ?? 'N';
			$this->load->view('user/edit', $data);
			$this->load->view('interface_assets/footer', $footerData);
		}
	}

	/**
	 * Show and process the account settings form of user segment(3).
	 *
	 * Admins may edit any user, everyone else only their own account.
	 * On a clubstation only officers (level 9) get access.
	 *
	 * @return void Renders the form or redirects after saving.
	 */
	function edit() {
		if ( ($this->session->userdata('user_id') == '') || ((!$this->user_model->authorize(99)) && ($this->session->userdata('user_id') != $this->uri->segment(3))) ) { $this->session->set_flashdata('error', __("You're not allowed to do that!")); redirect('dashboard'); }
		if (!clubaccess_check(9)) { $this->session->set_flashdata('error', __("You're not allowed to do that!")); redirect('dashboard'); }
		$query = $this->user_model->get_by_id($this->uri->segment(3));

		$data['existing_languages'] = $this->config->item('languages');

		$this->load->model('bands');
		$this->load->library('form_validation');
		$this->load->library('Genfunctions');

		$this->form_validation->set_rules('user_name', 'Username', 'required|xss_clean');
		$this->form_validation->set_rules('user_name', 'Username', 'required|callback_check_username');
		$this->form_validation->set_rules('user_email', 'E-mail', 'required|xss_clean');
		$this->form_validation->set_rules('user_clublog_name', 'Clublog Username', 'valid_email');
		if($this->session->userdata('user_type') == 99)
		{
			$this->form_validation->set_rules('user_type', 'Type', 'required|xss_clean');
		}
		$this->form_validation->set_rules('user_firstname', 'First name', 'required|xss_clean');
		$this->form_validation->set_rules('user_lastname', 'Last name', 'required|xss_clean');
		$this->form_validation->set_rules('user_callsign', 'Callsign', 'trim|required|xss_clean');
		$this->form_validation->set_rules('user_locator', 'Locator', 'callback_check_locator');
		$this->form_validation->set_rules('user_email', 'EMail', 'required|callback_check_email');
		$this->form_validation->set_rules('user_email', 'EMail', 'required|valid_email');
		$this->form_validation->set_rules('user_clublog_name', 'Clublog Username', 'valid_email');
		$this->form_validation->set_rules('user_timezone', 'Timezone', 'required');

		$data['user_form_action'] = site_url('user/edit')."/".$this->uri->segment(3);
		$data['clubstation'] = ($query->row()->clubstation == 1) ? true : false;
		$data['callsign_locked'] = $this->user_model->callsign_locked($this->uri->segment(3));
		$data['bands'] = $this->bands->get_user_bands();

		// Get themes list
		$data['themes'] = $this->user_model->getThemes();

		$footerData = [];
		$footerData['scripts'] = [
			'assets/js/sections/user.js',
		];

		// Get timezones
		$data['timezones'] = $this->user_model->timezones();

		// Max value to be present in the "dashboard last QSO count" selectbox
		$data['dashboard_last_qso_count_limit'] = DASHBOARD_QSOS_COUNT_LIMIT;

		// Max value to be present in the "QSO page last QSO count" selectbox
		$data['qso_page_last_qso_count_limit'] = QSO_PAGE_QSOS_COUNT_LIMIT;

		// SSO / OIDC cases
		$data['external_account'] = !empty($query->row()->external_account);
		$data['auth_header_enable'] = $this->config->item('auth_header_enable') ?? false;
		if ($data['auth_header_enable']) {
			// expecting sso.php in the config folder
			$this->config->load('sso', true, true);
		}
		$data['auth_header_allow_direct_login']  = $this->config->item('auth_header_allow_direct_login', 'sso') ?? true;
		$data['auth_header_hide_password_field'] = $this->config->item('auth_header_hide_password_field', 'sso') ?? false;
		$data['auth_header_locked_data_badge'] = $this->config->item('auth_header_locked_data_badge', 'sso') ?: 'IdP';
		$data['auth_header_locked_data_tip'] = $this->config->item('auth_header_locked_data_tip', 'sso') ?: __("Can't be changed. Manage this through your Identity Provider.");
		$data['sso_claim_config'] = $this->config->item('auth_headers_claim_config', 'sso') ?: [];

		$data['page_title'] = __("Edit User");

		// [MAP Custom] GET user options //
		$options_object = $this->user_options_model->get_options('map_custom')->result();
		if (count($options_object)>0) {
			foreach ($options_object as $row) {
				if ($row->option_name=='icon') {
					$option_value = json_decode($row->option_value,true);
					foreach ($option_value as $ktype => $vtype) {
						if($this->input->post('user_map_'.$row->option_key.'_icon')) {
							$data['user_map_'.$row->option_key.'_'.$ktype] = $this->input->post('user_map_'.$row->option_key.'_'.$ktype, true);
						} else {
							$data['user_map_'.$row->option_key.'_'.$ktype] = $vtype;
						}
					}
				} else {
					$data['user_map_'.$row->option_name.'_'.$row->option_key] = $row->option_value;
				}
			}
		} else {
			$data['user_map_qso_icon'] = "fas fa-dot-circle";
			$data['user_map_qso_color'] = "#FF0000";
			$data['user_map_station_icon'] = "0";
			$data['user_map_station_color'] = "#0000FF";
			$data['user_map_qsoconfirm_icon'] = "0";
			$data['user_map_qsoconfirm_color'] = "#00AA00";
			$data['user_map_unworked_color'] = "#FF0000";
			$data['user_map_gridsquare_show'] = "0";
			$data['user_map_nightshadow_show'] = "0";
			$data['user_map_tile_style'] = "map-follow";
		}
		$data['map_icon_select'] = array(
			'station'=>array('0', 'fas fa-home', 'fas fa-broadcast-tower', 'fas fa-user', 'fas fa-dot-circle' ),
			'qso'=>array('fas fa-broadcast-tower', 'fas fa-user', 'fas fa-dot-circle' ),
			'qsoconfirm'=>array('0', 'fas fa-broadcast-tower', 'fas fa-user', 'fas fa-dot-circle', 'fas fa-check-circle' ));

		if ($this->form_validation->run() == FALSE)
		{
			// Prepare data and render the user options view
			$q = $query->row();

			$data['id'] = $q->user_id;

			if($this->input->post('user_name', true)) {
				$data['user_name'] = $this->input->post('user_name', true);
			} else {
				$data['user_name'] = $q->user_name;
			}

			if($this->input->post('user_email', true)) {
				$data['user_email'] = $this->input->post('user_email', true);
			} else {
				$data['user_email'] = $q->user_email;
			}

			if($this->input->post('user_password', true)) {
				$data['user_password'] = $this->input->post('user_password',true);
			} else {
				if ($q->user_password !== '' && $q->user_password !== null) {
					$data['user_password'] = $this->pwd_placeholder;
				} else {
					$data['user_password'] = '';
				}
			}

			if($this->input->post('user_type', true)) {
				$data['user_type'] = $this->input->post('user_type',true);
			} else {
				$data['user_type'] = $q->user_type;
			}

			if($this->input->post('user_callsign', true)) {
				$data['user_callsign'] = $this->input->post('user_callsign', true);
			} else {
				$data['user_callsign'] = $q->user_callsign;
			}

			if($this->input->post('user_locator', true)) {
				$data['user_locator'] = $this->input->post('user_locator', true);
			} else {
				$data['user_locator'] = $q->user_locator;
			}

			if($this->input->post('user_firstname', true)) {
				$data['user_firstname'] = $this->input->post('user_firstname', true);
			} else {
				$data['user_firstname'] = $q->user_firstname;
			}

			if($this->input->post('user_lastname', true)) {
				$data['user_lastname'] = $this->input->post('user_lastname', true);
			} else {
				$data['user_lastname'] = $q->user_lastname;
			}

			if($this->input->post('user_callsign', true)) {
				$data['user_callsign'] = $this->input->post('user_callsign', true);
			} else {
				$data['user_callsign'] = $q->user_callsign;
			}

			if($this->input->post('user_locator', true)) {
				$data['user_locator'] = $this->input->post('user_locator', true);
			} else {
				$data['user_locator'] = $q->user_locator;
			}

			if($this->input->post('user_timezone')) {
				$data['user_timezone'] = $this->input->post('user_timezone', true);
			} else {
				$data['user_timezone'] = $q->user_timezone;
			}

			if($this->input->post('user_lotw_name')) {
				$data['user_lotw_name'] = $this->input->post('user_lotw_name', true);
			} else {
				$data['user_lotw_name'] = $q->user_lotw_name;
			}

			if($this->input->post('user_clublog_name')) {
				$data['user_clublog_name'] = $this->input->post('user_clublog_name', true);
			} else {
				$data['user_clublog_name'] = $q->user_clublog_name;
			}

			if($this->input->post('user_clublog_password')) {
				$data['user_clublog_password'] = $this->input->post('user_clublog_password', true);
			} else {
				if ($q->user_clublog_password !== '' && $q->user_clublog_password !== null) {
					$data['user_clublog_password'] = $this->pwd_placeholder;
				} else {
					$data['user_clublog_password'] = '';
				}
			}

			if($this->input->post('user_lotw_password')) {
				$data['user_lotw_password'] = $this->input->post('user_lotw_password', true);
			} else {
				if ($q->user_lotw_password !== '' && $q->user_lotw_password !== null) {
					$data['user_lotw_password'] = $this->pwd_placeholder;
				} else {
					$data['user_lotw_password'] = '';
				}
			}

			if($this->input->post('user_eqsl_name')) {
				$data['user_eqsl_name'] = $this->input->post('user_eqsl_name', true);
			} else {
				$data['user_eqsl_name'] = $q->user_eqsl_name;
			}

			if($this->input->post('user_eqsl_password')) {
				$data['user_eqsl_password'] = $this->input->post('user_eqsl_password', true);
			} else {
				if ($q->user_eqsl_password !== '' && $q->user_eqsl_password !== null) {
					$data['user_eqsl_password'] = $this->pwd_placeholder;
				} else {
					$data['user_eqsl_password'] = '';
				}
			}

			if($this->input->post('user_measurement_base')) {
				$data['user_measurement_base'] = $this->input->post('user_measurement_base', true);
			} else {
				$data['user_measurement_base'] = $q->user_measurement_base;
			}

			if($this->input->post('user_date_format')) {
				$data['user_date_format'] = $this->input->post('user_date_format', true);
			} else {
				$data['user_date_format'] = $q->user_date_format;
			}

			if($this->input->post('user_language')) {
				$data['user_language'] = $this->input->post('user_language', true);
			} else {
				$data['user_language'] = $q->user_language;
			}


			if($this->input->post('user_stylesheet')) {
				$data['user_stylesheet'] = $this->input->post('user_stylesheet', true);
			} else {
				$data['user_stylesheet'] = $q->user_stylesheet;
			}

			if($this->input->post('user_qth_lookup')) {
				$data['user_qth_lookup'] = $this->input->post('user_qth_lookup', true);
			} else {
				$data['user_qth_lookup'] = $q->user_qth_lookup;
			}

			if($this->input->post('user_sota_lookup')) {
				$data['user_sota_lookup'] = $this->input->post('user_sota_lookup', true);
			} else {
				$data['user_sota_lookup'] = $q->user_sota_lookup;
			}

			if($this->input->post('user_wwff_lookup')) {
				$data['user_wwff_lookup'] = $this->input->post('user_wwff_lookup', true);
			} else {
				$data['user_wwff_lookup'] = $q->user_wwff_lookup;
			}

			if($this->input->post('user_pota_lookup')) {
				$data['user_pota_lookup'] = $this->input->post('user_pota_lookup', true);
			} else {
				$data['user_pota_lookup'] = $q->user_pota_lookup;
			}

			if($this->input->post('user_show_notes')) {
				$data['user_show_notes'] = $this->input->post('user_show_notes', true);
			} else {
				$data['user_show_notes'] = $q->user_show_notes;
			}

			if($this->input->post('user_qso_end_times')) {
				$data['user_qso_end_times'] = $this->input->post('user_qso_end_times', true);
			} else {
				$data['user_qso_end_times'] = $q->user_qso_end_times;
			}

			if($this->input->post('user_quicklog')) {
				$data['user_quicklog'] = $this->input->post('user_quicklog', true);
			} else {
				$data['user_quicklog'] = $q->user_quicklog;
			}

			if($this->input->post('user_quicklog_enter')) {
				$data['user_quicklog_enter'] = $this->input->post('user_quicklog_enter', true);
			} else {
				$data['user_quicklog_enter'] = $q->user_quicklog_enter;
			}

			if($this->input->post('user_show_profile_image')) {
				$data['user_show_profile_image'] = $this->input->post('user_show_profile_image', false);
			} else {
				$data['user_show_profile_image'] = $q->user_show_profile_image;
			}

			if($this->input->post('user_previous_qsl_type')) {
				$data['user_previous_qsl_type'] = $this->input->post('user_previous_qsl_type', false);
			} else {
				$data['user_previous_qsl_type'] = $q->user_previous_qsl_type;
			}

			$data['user_callbook_prefill'] = $this->input->post('user_callbook_prefill', true)
				?? $this->user_options_model->get_options('qso', array('option_name' => 'callbook_prefill', 'option_key' => 'setting'), $this->uri->segment(3))->row()->option_value ?? 'default';
			$data['user_prefill_lookback'] = $this->input->post('user_prefill_lookback', true)
				?? $this->user_options_model->get_options('qso', array('option_name' => 'prefill_lookback', 'option_key' => 'count'), $this->uri->segment(3))->row()->option_value ?? 10;

			if($this->input->post('user_amsat_status_upload')) {
				$data['user_amsat_status_upload'] = $this->input->post('user_amsat_status_upload', false);
			} else {
				$data['user_amsat_status_upload'] = $q->user_amsat_status_upload;
			}

			if($this->input->post('user_mastodon_url')) {
				$data['user_mastodon_url'] = $this->input->post('user_mastodon_url', false);
			} else {
				$data['user_mastodon_url'] = $q->user_mastodon_url;
			}

			if($this->input->post('user_default_band')) {
				$data['user_default_band'] = $this->input->post('user_default_band', false);
			} else {
				$data['user_default_band'] = $q->user_default_band;
			}

			if($this->input->post('user_default_confirmation')) {
				$data['user_default_confirmation'] = ($this->input->post('user_default_confirmation_qsl') !== null ? 'Q' : '').($this->input->post('user_default_confirmation_lotw') !== null ? 'L' : '').($this->input->post('user_default_confirmation_eqsl') !== null ? 'E' : '').($this->input->post('user_default_confirmation_qrz') !== null ? 'Z' : '').($this->input->post('user_default_confirmation_clublog') !== null ? 'C' : '').($this->input->post('user_default_confirmation_dcl') !== null ? 'D' : '');
			} else {
				$data['user_default_confirmation'] = $q->user_default_confirmation;
			}

			if($this->input->post('user_column1')) {
				$data['user_column1'] = $this->input->post('user_column1', true);
			} else {
				$data['user_column1'] = $q->user_column1;
			}

			if($this->input->post('user_column2')) {
				$data['user_column2'] = $this->input->post('user_column2', true);
			} else {
				$data['user_column2'] = $q->user_column2;
			}

			if($this->input->post('user_column3')) {
				$data['user_column3'] = $this->input->post('user_column3', true);
			} else {
				$data['user_column3'] = $q->user_column3;
			}

			if($this->input->post('user_column4')) {
				$data['user_column4'] = $this->input->post('user_column4', true);
			} else {
				$data['user_column4'] = $q->user_column4;
			}

			if($this->input->post('user_column5')) {
				$data['user_column5'] = $this->input->post('user_column5', true);
			} else {
				$data['user_column5'] = $q->user_column5;
			}

			if($this->input->post('user_winkey')) {
				$data['user_winkey'] = $this->input->post('user_winkey', true);
			} else {
				$data['user_winkey'] = $q->winkey;
			}

			if($this->input->post('user_hamsat_key', true)) {
				$data['user_hamsat_key'] = $this->input->post('user_hamsat_key', true);
			} else {
				$hkey_opt=$this->user_options_model->get_options('hamsat',array('option_name'=>'hamsat_key','option_key'=>'api'), $this->uri->segment(3))->result();
				if (count($hkey_opt)>0) {
					$data['user_hamsat_key'] = $hkey_opt[0]->option_value;
				} else {
					$data['user_hamsat_key'] = '';
				}
			}

			if($this->input->post('user_dashboard_map')) {
				$data['user_dashboard_map'] = $this->input->post('user_dashboard_map', true);
			} else {
				$dkey_opt=$this->user_options_model->get_options('dashboard',array('option_name'=>'show_map','option_key'=>'boolean'), $this->uri->segment(3))->result();
				if (count($dkey_opt)>0) {
					$data['user_dashboard_map'] = $dkey_opt[0]->option_value;
				}
			}

			if($this->input->post('user_dashboard_banner')) {
				$data['user_dashboard_banner'] = $this->input->post('user_dashboard_banner', false);
			} else {
				$dkey_opt=$this->user_options_model->get_options('dashboard',array('option_name'=>'show_dashboard_banner','option_key'=>'boolean'), $this->uri->segment(3))->result();
				if (count($dkey_opt)>0) {
					$data['user_dashboard_banner'] = $dkey_opt[0]->option_value;
				}
			}

			// Dashboard solar data information widget
			if($this->input->post('user_dashboard_solar')) {
				$data['user_dashboard_solar'] = $this->input->post('user_dashboard_solar', false);
			} else {
				$dkey_opt=$this->user_options_model->get_options('dashboard',array('option_name'=>'show_dashboard_solar','option_key'=>'boolean'), $this->uri->segment(3))->result();
				if (count($dkey_opt)>0) {
					$data['user_dashboard_solar'] = $dkey_opt[0]->option_value;
				}
			}

			// Dashboard show expeditions
			if($this->input->post('user_dashboard_show_dxpeditions') !== null) {
				$data['user_dashboard_show_dxpeditions'] = $this->input->post('user_dashboard_show_dxpeditions', false);
			} else {
				$dkey_opt=$this->user_options_model->get_options('dashboard',array('option_name'=>'show_dxpeditions','option_key'=>'boolean'), $this->uri->segment(3))->result();
				$data['user_dashboard_show_dxpeditions'] = (count($dkey_opt)>0) ? $dkey_opt[0]->option_value : false;
			}

			// Dashboard show contests
			if($this->input->post('user_dashboard_show_contests') !== null) {
				$data['user_dashboard_show_contests'] = $this->input->post('user_dashboard_show_contests', false);
			} else {
				$dkey_opt=$this->user_options_model->get_options('dashboard',array('option_name'=>'show_contests','option_key'=>'boolean'), $this->uri->segment(3))->result();
				$data['user_dashboard_show_contests'] = (count($dkey_opt)>0) ? $dkey_opt[0]->option_value : false;
			}

			// Dashboard show KPI statistics
			if($this->input->post('user_dashboard_show_kpi_stats') !== null) {
				$data['user_dashboard_show_kpi_stats'] = $this->input->post('user_dashboard_show_kpi_stats', false);
			} else {
				$dkey_opt=$this->user_options_model->get_options('dashboard',array('option_name'=>'show_kpi_stats','option_key'=>'boolean'), $this->uri->segment(3))->result();
				$data['user_dashboard_show_kpi_stats'] = (count($dkey_opt)>0) ? $dkey_opt[0]->option_value : '1';
			}

			// Dashboard right column cards (DXCC, VUCC, QSL, eQSL, QRZ, Club Log, LoTW)
			foreach (['dxcc', 'vucc', 'qslcards', 'eqsl', 'qrz', 'clublog', 'lotw'] as $__card) {
				if($this->input->post('user_dashboard_show_' . $__card) !== null) {
					$data['user_dashboard_show_' . $__card] = $this->input->post('user_dashboard_show_' . $__card, false);
				} else {
					$dkey_opt=$this->user_options_model->get_options('dashboard',array('option_name'=>'show_'.$__card,'option_key'=>'boolean'), $this->uri->segment(3))->result();
					$data['user_dashboard_show_' . $__card] = (count($dkey_opt)>0) ? $dkey_opt[0]->option_value : '1';
				}
			}

			// DX Waterfall enable option
			if($this->input->post('user_dxwaterfall_enable')) {
				$data['user_dxwaterfall_enable'] = $this->input->post('user_dxwaterfall_enable', false);
			} else {
				$dkey_opt=$this->user_options_model->get_options('dxwaterfall',array('option_name'=>'enable','option_key'=>'boolean'), $this->uri->segment(3))->result();
				if (count($dkey_opt)>0) {
					$data['user_dxwaterfall_enable'] = $dkey_opt[0]->option_value;
				}
			}

			if($this->input->post('user_hamsat_workable_only')) {
				$data['user_hamsat_workable_only'] = $this->input->post('user_hamsat_workable_only', false);
			} else {
				$hkey_opt=$this->user_options_model->get_options('hamsat',array('option_name'=>'hamsat_key','option_key'=>'workable'), $this->uri->segment(3))->result();
				if (count($hkey_opt)>0) {
					$data['user_hamsat_workable_only'] = $hkey_opt[0]->option_value;
				}
			}

			if($this->input->post('user_iota_to_qso_tab')) {
				$data['user_iota_to_qso_tab'] = $this->input->post('user_iota_to_qso_tab', false);
			} else {
				$qkey_opt=$this->user_options_model->get_options('qso_tab',array('option_name'=>'iota','option_key'=>'show'), $this->uri->segment(3))->result();
				if (count($qkey_opt)>0) {
					$data['user_iota_to_qso_tab'] = $qkey_opt[0]->option_value;
				}
			}

			if($this->input->post('user_sota_to_qso_tab')) {
				$data['user_sota_to_qso_tab'] = $this->input->post('user_sota_to_qso_tab', false);
			} else {
				$qkey_opt=$this->user_options_model->get_options('qso_tab',array('option_name'=>'sota','option_key'=>'show'), $this->uri->segment(3))->result();
				if (count($qkey_opt)>0) {
					$data['user_sota_to_qso_tab'] = $qkey_opt[0]->option_value;
				}
			}

			if($this->input->post('user_wwff_to_qso_tab')) {
				$data['user_wwff_to_qso_tab'] = $this->input->post('user_wwff_to_qso_tab', false);
			} else {
				$qkey_opt=$this->user_options_model->get_options('qso_tab',array('option_name'=>'wwff','option_key'=>'show'), $this->uri->segment(3))->result();
				if (count($qkey_opt)>0) {
					$data['user_wwff_to_qso_tab'] = $qkey_opt[0]->option_value;
				}
			}

			if($this->input->post('user_pota_to_qso_tab')) {
				$data['user_pota_to_qso_tab'] = $this->input->post('user_pota_to_qso_tab', false);
			} else {
				$qkey_opt=$this->user_options_model->get_options('qso_tab',array('option_name'=>'pota','option_key'=>'show'), $this->uri->segment(3))->result();
				if (count($qkey_opt)>0) {
					$data['user_pota_to_qso_tab'] = $qkey_opt[0]->option_value;
				}
			}

			if($this->input->post('user_sig_to_qso_tab')) {
				$data['user_sig_to_qso_tab'] = $this->input->post('user_sig_to_qso_tab', false);
			} else {
				$qkey_opt=$this->user_options_model->get_options('qso_tab',array('option_name'=>'sig','option_key'=>'show'), $this->uri->segment(3))->result();
				if (count($qkey_opt)>0) {
					$data['user_sig_to_qso_tab'] = $qkey_opt[0]->option_value;
				}
			}

			if($this->input->post('user_dok_to_qso_tab')) {
				$data['user_dok_to_qso_tab'] = $this->input->post('user_dok_to_qso_tab', false);
			} else {
				$qkey_opt=$this->user_options_model->get_options('qso_tab',array('option_name'=>'dok','option_key'=>'show'), $this->uri->segment(3))->result();
				if (count($qkey_opt)>0) {
					$data['user_dok_to_qso_tab'] = $qkey_opt[0]->option_value;
				}
			}
			if($this->input->post('user_station_to_qso_tab')) {
				$data['user_station_to_qso_tab'] = $this->input->post('user_station_to_qso_tab', false);
			} else {
				$qkey_opt=$this->user_options_model->get_options('qso_tab',array('option_name'=>'station','option_key'=>'show'), $this->uri->segment(3))->result();
				if (count($qkey_opt)>0) {
					$data['user_station_to_qso_tab'] = $qkey_opt[0]->option_value;
				}
			}

			if ($this->input->post('user_qso_show_map')) {
				$data['user_qso_show_map'] = $this->input->post('user_qso_show_map', true);
			} else {
				$qkey_opt = $this->user_options_model->get_options('qso_tab', array('option_name' => 'map', 'option_key' => 'show'), $this->uri->segment(3))->result();
				if (count($qkey_opt) > 0) {
					$data['user_qso_show_map'] = $qkey_opt[0]->option_value;
				} else {
					$data['user_qso_show_map'] = 1; // default: show
				}
			}

			if($this->input->post('global_oqrs_text')) {
				$data['global_oqrs_text'] = $this->input->post('global_oqrs_text', false);
			} else {
				$qkey_opt = $this->user_options_model->get_options('oqrs',array('option_name'=>'global_oqrs_text','option_key'=>'text'), $this->uri->segment(3))->result();
				if (count($qkey_opt) > 0) {
					$data['global_oqrs_text'] = $qkey_opt[0]->option_value;
				}
			}

			if($this->input->post('oqrs_grouped_search')) {
				$data['oqrs_grouped_search'] = $this->input->post('oqrs_grouped_search', false);
			} else {
				$qkey_opt = $this->user_options_model->get_options('oqrs',array('option_name'=>'oqrs_grouped_search','option_key'=>'boolean'), $this->uri->segment(3))->result();
				if (count($qkey_opt) > 0) {
					$data['oqrs_grouped_search'] = $qkey_opt[0]->option_value;
				}
			}

			if($this->input->post('oqrs_grouped_search_show_station_name')) {
				$data['oqrs_grouped_search_show_station_name'] = $this->input->post('oqrs_grouped_search_show_station_name', false);
			} else {
				$qkey_opt = $this->user_options_model->get_options('oqrs',array('option_name'=>'oqrs_grouped_search_show_station_name','option_key'=>'boolean'), $this->uri->segment(3))->result();
				if (count($qkey_opt) > 0) {
					$data['oqrs_grouped_search_show_station_name'] = $qkey_opt[0]->option_value;
				}
			}

			if($this->input->post('oqrs_auto_matching')) {
				$data['oqrs_auto_matching'] = $this->input->post('oqrs_auto_matching', false);
			} else {
				$qkey_opt = $this->user_options_model->get_options('oqrs',array('option_name'=>'oqrs_auto_matching','option_key'=>'boolean'), $this->uri->segment(3))->result();
				if (count($qkey_opt) > 0) {
					$data['oqrs_auto_matching'] = $qkey_opt[0]->option_value;
				}
			}

			if($this->input->post('user_qso_db_search_priority')) {
				$data['user_qso_db_search_priority'] = $this->input->post('user_qso_db_search_priority', false);
			} else {
				$qkey_opt=$this->user_options_model->get_options('qso_db_search_priority',array('option_name'=>'enable','option_key'=>'boolean'), $this->uri->segment(3))->result();
				if (count($qkey_opt)>0) {
					$data['user_qso_db_search_priority'] = $qkey_opt[0]->option_value;
				}
			}

			if($this->input->post('oqrs_direct_auto_matching')) {
				$data['oqrs_direct_auto_matching'] = $this->input->post('oqrs_direct_auto_matching', false);
			} else {
				$qkey_opt = $this->user_options_model->get_options('oqrs',array('option_name'=>'oqrs_direct_auto_matching','option_key'=>'boolean'), $this->uri->segment(3))->result();
				if (count($qkey_opt) > 0) {
					$data['oqrs_direct_auto_matching'] = $qkey_opt[0]->option_value;
				}
			}

			if($this->input->post('oqrs_delivery_method')) {
				$data['oqrs_delivery_method'] = $this->input->post('oqrs_delivery_method', false);
			} else {
				$qkey_opt = $this->user_options_model->get_options('oqrs', array('option_name' => 'oqrs_delivery_method', 'option_key' => 'setting'), $this->uri->segment(3))->result();
				if (count($qkey_opt) > 0) {
					$data['oqrs_delivery_method'] = $qkey_opt[0]->option_value;
				}
			}

			// Station locations linked to active logbook
			if($this->input->post('user_stations_active_log_only') !== null) {
				$data['user_stations_active_log_only'] = $this->input->post('user_stations_active_log_only', false);
			} else {
				$dkey_opt=$this->user_options_model->get_options('stations',array('option_name'=>'active_log_only','option_key'=>'boolean'), $this->uri->segment(3))->result();
				$data['user_stations_active_log_only'] = (count($dkey_opt)>0) ? $dkey_opt[0]->option_value : false;
			}

			$data['user_locations_quickswitch'] = ($this->user_options_model->get_options('header_menu', array('option_name'=>'locations_quickswitch'), $this->uri->segment(3))->row()->option_value ?? 'false');
			$data['user_utc_headermenu'] = ($this->user_options_model->get_options('header_menu', array('option_name'=>'utc_headermenu'), $this->uri->segment(3))->row()->option_value ?? 'false');
			$data['user_quick_theme_switcher'] = ($this->user_options_model->get_options('header_menu', array('option_name'=>'quick_theme_switcher'), $this->uri->segment(3))->row()->option_value ?? 'true');
			$data['user_dashboard_last_qso_count'] = ($this->user_options_model->get_options('dashboard', array('option_name'=>'last_qso_count', 'option_key' => 'count'), $this->uri->segment(3))->row()->option_value ?? DASHBOARD_DEFAULT_QSOS_COUNT);
			$data['user_qso_page_last_qso_count'] = ($this->user_options_model->get_options('qso_tab', array('option_name'=>'last_qso_count', 'option_key' => 'count'), $this->uri->segment(3))->row()->option_value ?? QSO_PAGE_DEFAULT_QSOS_COUNT);
			$data['clublog_oqrs_sync'] = ($this->user_options_model->get_options('clublog', array('option_name'=>'oqrs_sync', 'option_key' => 'enabled'), $this->uri->segment(3))->row()->option_value ?? '0');

			$data['on_air_widget_enabled'] = ($this->user_options_model->get_options('widget', array('option_name'=>'on_air', 'option_key' => 'enabled'), $this->uri->segment(3))->row()->option_value ?? "false");
			$data['on_air_widget_display_last_seen'] = ($this->user_options_model->get_options('widget', array('option_name'=>'on_air', 'option_key' => 'display_last_seen'), $this->uri->segment(3))->row()->option_value ?? "false");
			$data['on_air_widget_show_only_most_recent_radio'] = ($this->user_options_model->get_options('widget', array('option_name'=>'on_air', 'option_key' => 'display_only_most_recent_radio'), $this->uri->segment(3))->row()->option_value ?? "true");
			$data['on_air_widget_display_radio_name'] = ($this->user_options_model->get_options('widget', array('option_name'=>'on_air', 'option_key' => 'display_radio_name'), $this->uri->segment(3))->row()->option_value ?? "false");
			$data['on_air_widget_url'] = site_url('widgets/on_air/' . $q->slug);
			$data['qso_widget_display_qso_time'] = ($this->user_options_model->get_options('widget', array('option_name'=>'qso', 'option_key' => 'display_qso_time'), $this->uri->segment(3))->row()->option_value ?? "false");
			$data['last_lotw_upload_widget_enabled'] = ($this->user_options_model->get_options('widget', array('option_name'=>'last_lotw_upload', 'option_key' => 'enabled'), $this->uri->segment(3))->row()->option_value ?? "false");
			$data['last_lotw_upload_widget_url'] = site_url('widgets/lotw_upload/' . $q->slug);
			$data['csrf_token'] = $this->paths->csrf_generate($this->router->class.'_'.$this->router->method);

			$this->load->view('interface_assets/header', $data);
			$this->load->view('user/edit', $data);
			$this->load->view('interface_assets/footer', $footerData);
		} else {
			// Data was submitted for saving - save updated options in DB
			if (!$this->paths->csrf_verify($this->router->class.'_'.$this->router->method)) {
				$this->session->set_flashdata('error', __("Invalid security token"));
				redirect('user/edit/'.$this->uri->segment(3));
				return;
			}

			// SSO / OIDC: Override submitted values for fields managed by the IdP
			$post_data = $this->input->post();
			if (!empty($query->row()->external_account)) {
				$post_data['user_name']  = $query->row()->user_name;
				if (!($this->config->item('auth_header_allow_direct_login', 'sso') ?? true)) {
					$post_data['user_password'] = $this->pwd_placeholder; // placeholder → model skips password update
				}
			}

			switch($this->user_model->edit($post_data)) {
				// Check for errors
				case EUSERNAMEEXISTS:
					$data['username_error'] = 'Username <b>'.html_escape($this->input->post('user_name', true)).'</b> already in use!';
					break;
				case EEMAILEXISTS:
					$data['email_error'] = 'E-mail address <b>'.html_escape($this->input->post('user_email', true)).'</b> already in use!';
					break;
				case EPASSWORDINVALID:
					$data['password_error'] = 'Invalid password!';
					break;
				// All okay, return to user screen
				case OK:
					if ($this->session->userdata('user_id') == $this->uri->segment(3)) { // Editing own User? Set cookie!
						$cookie= array(

							'name'   => $this->config->item('gettext_cookie', 'gettext'),
							'value'  => $this->input->post('user_language', true),
							'expire' => 1000,
							'secure' => FALSE

						);
						$this->input->set_cookie($cookie);
					}

					$user_id = $this->input->post('id', true);

				// [MAP Custom] ADD to user options //
				$array_icon = array('station','qso','qsoconfirm', 'unworked');
				$_icon_allow = $data['map_icon_select'];
				$_icon_defaults = array(
					'station'    => '0',
					'qso'        => 'fas fa-dot-circle',
					'qsoconfirm' => '0',
					'unworked'   => '0',
				);
				$_color_defaults = array(
					'station'    => '#0000FF',
					'qso'        => '#E5A50A',
					'qsoconfirm' => '#90EE90',
					'unworked'   => '#CC372D',
				);
				$_hex_re = '/^#[0-9a-fA-F]{6}$/';
				foreach ($array_icon as $icon) {
					$_raw_icon  = $this->input->post('user_map_'.$icon.'_icon', true);
					$_raw_color = $this->input->post('user_map_'.$icon.'_color', true);
					if (isset($_icon_allow[$icon]) && is_array($_icon_allow[$icon])) {
						$_icon = in_array($_raw_icon, $_icon_allow[$icon], true) ? $_raw_icon : $_icon_defaults[$icon];
					} else {
						$_icon = $_icon_defaults[$icon];
					}
					$_color = preg_match($_hex_re, $_raw_color ?? '') ? $_raw_color : $_color_defaults[$icon];
					$data_options['user_map_'.$icon.'_icon']  = $_icon;
					$data_options['user_map_'.$icon.'_color'] = $_color;
				}
				if (!empty($data_options['user_map_qso_icon'])) {
					foreach ($array_icon as $icon) {
						$json = json_encode(array('icon'=>$data_options['user_map_'.$icon.'_icon'], 'color'=>$data_options['user_map_'.$icon.'_color']));
						$this->user_options_model->set_option('map_custom','icon',array($icon=>$json), $user_id);
					}
					$_gridshow = $this->input->post('user_map_gridsquare_show', true);
					$_gridshow = ($_gridshow === '1' || $_gridshow === 1) ? '1' : '0';
					$this->user_options_model->set_option('map_custom','gridsquare',array('show'=>$_gridshow), $user_id);
					$_nightshadowshow = $this->input->post('user_map_nightshadow_show', true);
					$_nightshadowshow = ($_nightshadowshow === '1' || $_nightshadowshow === 1) ? '1' : '0';
					$this->user_options_model->set_option('map_custom','nightshadow',array('show'=>$_nightshadowshow), $user_id);
					$_tile = $this->input->post('user_map_tile_style', true) ?? '';
					$_tile = array_key_exists($_tile, map_style_options()) ? $_tile : 'map-follow';
					$this->user_options_model->set_option('map_custom','tile',array('style' => $_tile),$user_id);
				} else {
					$this->user_options_model->del_option('map_custom','icon', null, $user_id);
					$this->user_options_model->del_option('map_custom','gridsquare', null, $user_id);
					$this->user_options_model->del_option('map_custom','nightshadow', null, $user_id);
					$this->user_options_model->del_option('map_custom','tile', null, $user_id);
				}
					$this->user_options_model->set_option('header_menu', 'locations_quickswitch', array('boolean'=>$this->input->post('user_locations_quickswitch', true)), $user_id);
					$this->user_options_model->set_option('header_menu', 'utc_headermenu', array('boolean'=>$this->input->post('user_utc_headermenu', true)), $user_id);
					$this->user_options_model->set_option('header_menu', 'quick_theme_switcher', array('boolean'=>$this->input->post('user_quick_theme_switcher', true)), $user_id);

					$this->user_options_model->set_option('oqrs', 'global_oqrs_text', array('text'=>$this->input->post('global_oqrs_text', true)), $user_id);
					$this->user_options_model->set_option('oqrs', 'oqrs_grouped_search', array('boolean'=>$this->input->post('oqrs_grouped_search', true)), $user_id);
					$this->user_options_model->set_option('oqrs', 'oqrs_grouped_search_show_station_name', array('boolean'=>$this->input->post('oqrs_grouped_search_show_station_name', true)), $user_id);
					$this->user_options_model->set_option('oqrs', 'oqrs_auto_matching', array('boolean'=>$this->input->post('oqrs_auto_matching', true)), $user_id);
					$this->user_options_model->set_option('oqrs', 'oqrs_direct_auto_matching', array('boolean'=>$this->input->post('oqrs_direct_auto_matching', true)), $user_id);
					$this->user_options_model->set_option('oqrs', 'oqrs_delivery_method', array('setting'=>$this->input->post('oqrs_delivery_method', true) ?? 'both'), $user_id);
					$this->user_options_model->set_option('qso', 'callbook_prefill', array('setting' => in_array($p = $this->input->post('user_callbook_prefill', true), array('default', 'logbook', 'none'), true) ? $p : 'default'), $user_id);
					$this->user_options_model->set_option('qso', 'prefill_lookback', array('count' => max(0, min(10, (int) $this->input->post('user_prefill_lookback', true)))), $user_id);
					$this->user_options_model->set_option('dashboard', 'show_dxpeditions', array('boolean'=>($this->input->post('user_dashboard_show_dxpeditions') == '1' ? '1' : '0')), $user_id);
					$this->user_options_model->set_option('dashboard', 'show_contests', array('boolean'=>($this->input->post('user_dashboard_show_contests') == '1' ? '1' : '0')), $user_id);
					$this->user_options_model->set_option('dashboard', 'show_kpi_stats', array('boolean'=>($this->input->post('user_dashboard_show_kpi_stats') == '1' ? '1' : '0')), $user_id);
					foreach (['dxcc', 'vucc', 'qslcards', 'eqsl', 'qrz', 'clublog', 'lotw'] as $__card) {
						$this->user_options_model->set_option('dashboard', 'show_'.$__card, array('boolean'=>($this->input->post('user_dashboard_show_' . $__card) == '1' ? '1' : '0')), $user_id);
					}
					$this->user_options_model->set_option('stations', 'active_log_only', array('boolean'=>($this->input->post('user_stations_active_log_only') == '1' ? '1' : '0')), $user_id);

					if($this->session->userdata('user_id') == $user_id) {
						$this->session->set_flashdata('success', sprintf(__("User %s edited"), html_escape($this->input->post('user_name', true))));
						redirect('user/edit/'.$this->uri->segment(3));
					} else {
						$this->session->set_flashdata('success', sprintf(__("User %s edited"), html_escape($this->input->post('user_name', true))));
						redirect('user');
					}
					return;
			}

			$data['csrf_token'] = $this->paths->csrf_generate($this->router->class.'_'.$this->router->method);
			$this->load->view('interface_assets/header', $data);
			$data['user_name'] = $this->input->post('user_name', true);
			$data['user_email'] = $this->input->post('user_email', true);
			$data['user_password'] = $this->input->post('user_password', true);
			$data['user_type'] = $this->input->post('user_type', true);
			$data['user_firstname'] = $this->input->post('user_firstname', true);
			$data['user_lastname'] = $this->input->post('user_lastname', true);
			$data['user_callsign'] = $this->input->post('user_callsign', true);
			$data['user_locator'] = $this->input->post('user_locator', true);
			$data['user_timezone'] = $this->input->post('user_timezone', true);
			$data['user_stylesheet'] = $this->input->post('user_stylesheet');
			$data['user_qth_lookup'] = $this->input->post('user_qth_lookup');
			$data['user_sota_lookup'] = $this->input->post('user_sota_lookup');
			$data['user_wwff_lookup'] = $this->input->post('user_wwff_lookup');
			$data['user_pota_lookup'] = $this->input->post('user_pota_lookup');
			$data['user_show_notes'] = $this->input->post('user_show_notes');
			$data['user_column1'] = $this->input->post('user_column1');
			$data['user_column2'] = $this->input->post('user_column2');
			$data['user_column3'] = $this->input->post('user_column3');
			$data['user_column4'] = $this->input->post('user_column4');
			$data['user_column4'] = $this->input->post('user_column4');
			$data['user_column5'] = $this->input->post('user_column5');
			$data['user_show_profile_image'] = $this->input->post('user_show_profile_image');
			$data['user_previous_qsl_type'] = $this->input->post('user_previous_qsl_type');
			$data['user_amsat_status_upload'] = $this->input->post('user_amsat_status_upload');
			$data['user_mastodon_url'] = $this->input->post('user_mastodon_url');
			$data['user_default_band'] = $this->input->post('user_default_band');
			$data['user_default_confirmation'] = ($this->input->post('user_default_confirmation_qsl') !== null ? 'Q' : '').($this->input->post('user_default_confirmation_lotw') !== null ? 'L' : '').($this->input->post('user_default_confirmation_eqsl') !== null ? 'E' : '').($this->input->post('user_default_confirmation_qrz') !== null ? 'Z' : '').($this->input->post('user_default_confirmation_clublog') !== null ? 'C' : '').($this->input->post('user_default_confirmation_dcl') !== null ? 'D' : '');
			$data['user_qso_end_times'] = $this->input->post('user_qso_end_times');
			$data['user_quicklog'] = $this->input->post('user_quicklog');
			$data['user_quicklog_enter'] = $this->input->post('user_quicklog_enter');
			$data['user_locations_quickswitch'] = $this->input->post('user_locations_quickswitch', true);
			$data['user_utc_headermenu'] = $this->input->post('user_utc_headermenu', true);
			$data['user_quick_theme_switcher'] = $this->input->post('user_quick_theme_switcher', true);
			$data['user_language'] = $this->input->post('user_language');
			$data['user_winkey'] = $this->input->post('user_winkey');
			$data['user_hamsat_key'] = $this->input->post('user_hamsat_key');
			$data['user_hamsat_workable_only'] = $this->input->post('user_hamsat_workable_only');
			$data['user_dashboard_last_qso_count'] = $this->input->post('user_dashboard_last_qso_count', true);
			$data['user_qso_page_last_qso_count'] = $this->input->post('user_qso_page_last_qso_count', true);
			$data['on_air_widget_enabled'] = $this->input->post('on_air_widget_enabled', true);
			$data['on_air_widget_display_last_seen'] = $this->input->post('on_air_widget_display_last_seen', true);
			$data['on_air_widget_show_only_most_recent_radio'] = $this->input->post('on_air_widget_show_only_most_recent_radio', true);
			$data['on_air_widget_display_radio_name'] = $this->input->post('on_air_widget_display_radio_name', true);
			$data['qso_widget_display_qso_time'] = $this->input->post('qso_widget_display_qso_time', true);
			$data['global_oqrs_text'] = $this->input->post('global_oqrs_text', true);
			$data['oqrs_grouped_search'] = $this->input->post('oqrs_grouped_search', true);
			$data['oqrs_grouped_search_show_station_name'] = $this->input->post('oqrs_grouped_search_show_station_name', true);
			$data['oqrs_auto_matching'] = $this->input->post('oqrs_auto_matching', true);
			$data['oqrs_direct_auto_matching'] = $this->input->post('oqrs_direct_auto_matching', true);
			$data['oqrs_delivery_method'] = $this->input->post('oqrs_delivery_method', true);
			$data['user_qso_db_search_priority'] = $this->input->post('user_qso_db_search_priority', true);
			$data['user_callbook_prefill'] = $this->input->post('user_callbook_prefill', true) ?? 'default';
			$data['user_prefill_lookback'] = $this->input->post('user_prefill_lookback', true) ?? 10;
			$data['last_lotw_upload_widget_enabled'] = $this->input->post('last_lotw_upload_widget_enabled', true);

			$this->load->view('user/edit', $data);
			$this->load->view('interface_assets/footer', $footerData);
		}
	}

	function profile() {
		if(!$this->user_model->authorize(2)) { $this->session->set_flashdata('error', __("You're not allowed to do that!")); redirect('dashboard'); }
		$query = $this->user_model->get_by_id($this->session->userdata('user_id'));
		$q = $query->row();
		$data['page_title'] = __("Profile");
		$data['user_name'] = $q->user_name;
		$data['user_type'] = $q->user_type;
		$data['user_email'] = $q->user_email;
		$data['user_firstname'] = $q->user_firstname;
		$data['user_lastname'] = $q->user_lastname;
		$data['user_callsign'] = $q->user_callsign;
		$data['user_locator'] = $q->user_locator;

		$this->load->view('interface_assets/header', $data);
		$this->load->view('user/profile');
		$this->load->view('interface_assets/footer');
	}

	function delete() {
		if(!$this->user_model->authorize(99)) { $this->session->set_flashdata('error', __("You're not allowed to do that!")); redirect('dashboard'); }
		$query = $this->user_model->get_by_id($this->uri->segment(3));

		$this->load->library('form_validation');

		$this->form_validation->set_rules('id', 'user_id', 'required');

		$data = $query->row();
		$data->page_title = __("Delete User");

		if ($this->form_validation->run() == FALSE) {
			$data->csrf_token = $this->paths->csrf_generate($this->router->class.'_'.$this->router->method);

			$this->load->view('interface_assets/header', $data);
			$this->load->view('user/delete');
			$this->load->view('interface_assets/footer');
		} else {
			if (!$this->paths->csrf_verify($this->router->class.'_'.$this->router->method)) {
				$this->session->set_flashdata('error', __("Invalid security token"));
				redirect('user');
				return;
			}

			if($this->user_model->delete($data->user_id)) {
				$this->session->set_flashdata('notice', __("User deleted"));
				redirect('user');
			} else {
				$this->session->set_flashdata('notice', '<b>' . __("Database error:") . '</b> ' . __("Could not delete user!"));
				redirect('user');
			}
		}
	}

	/*
	 * FUNCTION: theme_switch
	 *
	 * Lightweight JSON endpoint used by the header theme switcher. Validates the
	 * requested theme against the themes table, then updates the current user's
	 * stylesheet in both the DB and the session. Any logged-in user may change
	 * their own theme — no need to open the profile/settings page.
	 */
	public function theme_switch() {
		header('Content-Type: application/json');


		if (!$this->user_model->authorize(2)) {
			echo json_encode(array('status' => 'error', 'message' => __("You're not allowed to do that!")));
			return;
		}

		$foldername = $this->input->post('theme', true);

		if ($foldername === null || $foldername === '') {
			echo json_encode(array('status' => 'error', 'message' => 'No theme selected.'));
			return;
		}

		// Only trust foldernames that actually exist in the themes table
		$this->load->model('Themes_model');
		$valid = false;
		foreach ($this->Themes_model->getThemes() as $t) {
			if ($t->foldername === $foldername) {
				$valid = true;
				break;
			}
		}

		if (!$valid) {
			echo json_encode(array('status' => 'error', 'message' => 'Unknown theme.'));
			return;
		}

		$user_id = $this->session->userdata('user_id');

		if ($this->user_model->set_user_stylesheet($user_id, $foldername)) {
			$this->session->set_userdata('user_stylesheet', $foldername);
			echo json_encode(array('status' => 'success', 'foldername' => $foldername));
		} else {
			echo json_encode(array('status' => 'error', 'message' => 'Could not save theme.'));
		}
	}

	function login($firstlogin = false) {

		// Due the fact there was a new session generated, we need to get flash messages from a temporary cookie
		$tmpdata = json_decode($this->input->cookie(config_item('cookie_prefix') . 'tmp_msg') ?? '') ?? false;
		if ($tmpdata) {
			$this->session->set_flashdata($tmpdata[0], $tmpdata[1]);
			$this->input->set_cookie('tmp_msg', '', -3600, '');
		}

		// Check our version and run any migrations
		if (!$this->load->is_loaded('Migration')) {
			$this->load->library('Migration');
		}
		if (!$this->load->is_loaded('Encryption')) {
			$this->load->library('Encryption');
		}
		$this->migration->current();

		if($firstlogin == true) {
			$this->session->set_flashdata('success', __("Congrats! Wavelog was successfully installed. You can now login for the first time."));
		}

		$query = $this->user_model->get($this->input->post('user_name', true));

		$this->load->library('form_validation');

		$this->form_validation->set_rules('user_name', 'Username', 'required');
		$this->form_validation->set_rules('user_password', 'Password', 'required');

		$data['user'] = $query->row();

		// Read the cookie keep_login and allow the login
		if ($this->input->cookie(config_item('cookie_prefix') . 'keep_login') || $this->input->cookie(config_item('cookie_prefix') . 're_login')) {

			try {

				if ($this->config->item('encryption_key') == 'flossie1234555541') {
					throw new Exception("Encryption Key is still default. Change config['encryption_key'] to another value then flossie...");
				}

				// process the incoming string
				$incoming_string = $this->input->cookie(config_item('cookie_prefix') . 'keep_login') ?? $this->input->cookie(config_item('cookie_prefix') . 're_login');
				$i_str_parts_a = explode(base64_encode($this->config->item('base_url')), $incoming_string);
				$uid = base64_decode($i_str_parts_a[1] ?? '');
				if (!ctype_digit($uid)) {
					throw new Exception("User ID in the cookie is not a number.");
				}
				$a = $i_str_parts_a[0];

				// process the string to compare with
				$compare_string = $this->user_model->keep_cookie_hash($uid);
				$i_str_parts_b = explode(base64_encode($this->config->item('base_url')), $compare_string);
				$b = $i_str_parts_b[0];

				$user = $this->user_model->get_by_id($uid)->row();
				$user_type = $user->user_type;

				// direct login to clubstations are not allowed, especially not with a keeplogin cookie
				if ($user->clubstation == 1) {
					log_message('debug', "User ID: [$uid] Login rejected because of a external clubstation login attempt with a modified cookie. Attack?");
					$this->session->set_flashdata('error', __("This is not allowed!"));
					$this->output->set_header('X-Login-Status: failed');
					$this->output->_display();
					redirect('user/login');
				}

				// compare both strings the hard way and log in if they match
				if ($this->user_model->check_keep_hash($a, $b)) {

					// check if maintenance mode is active or the user is an admin
					if (!MAINTENANCE_MODE || $user_type == 99) {

						// if everything is fine we can log in the user
						$this->user_model->update_session($uid);
						$this->user_model->set_last_seen($uid);
						log_message('info', "User ID: [$uid] logged in successfully with 'Keep Login'.");
						$this->input->set_cookie('re_login', '', -3600, ''); // delete re_login cookie in case this was a re-login from a clubstation or impersonated user
						redirect('dashboard');

					} else {

						// user not allowed to log in
						log_message('debug', "User ID: [$uid] Login rejected because of an active maintenance mode (and he is no admin).");

						// Delete keep_login cookie
						$this->input->set_cookie('keep_login', '', -3600, '');
						$this->input->set_cookie('re_login', '', -3600, '');

						redirect('user/login');
					}
				} else {
					// user not allowed to log in
					log_message('debug', "User ID: [$uid] Login rejected because of non matching hash key ('Keep Login').");

					// Delete keep_login cookie
					$this->input->set_cookie('keep_login', '', -3600, '');
					$this->input->set_cookie('re_login', '', -3600, '');
					$this->session->set_flashdata('error', __("Login failed. Try again."));
					$this->output->set_header('X-Login-Status: failed');
					$this->output->_display();
					redirect('user/login');
				}
			} catch (Exception $e) {
				// Something went wrong with the cookie
				log_message('error', "User ID: [".($uid ?? 'unknown')."]; 'Keep Login' failed. Cookie deleted. Message: ".$e);

				// Delete keep_login cookie
				$this->input->set_cookie('keep_login', '', -3600, '');
				$this->input->set_cookie('re_login', '', -3600, '');
				$this->output->set_header('X-Login-Status: failed');
				$this->session->set_flashdata('error', __("Login failed. Try again."));
				$this->output->_display();
				redirect('user/login');
			}

		}

		if ($this->form_validation->run() == FALSE) {
			$data['page_title'] = __("Login");
			$data['https_check'] = $this->https_check();

			$data['auth_header_enable'] = $this->config->item('auth_header_enable') ?? false;
			if ($data['auth_header_enable']) {
				// expecting sso.php in the config folder
				$this->config->load('sso', true, true);
			}
			$data['auth_header_text'] = $this->config->item('auth_header_text', 'sso') ?: '';
			$data['hide_login_form'] = ($data['auth_header_enable'] && !($this->config->item('auth_header_allow_direct_login', 'sso') ?? true));

			$this->load->view('interface_assets/mini_header', $data);
			$this->load->view('user/login');
			$this->load->view('interface_assets/footer');

		} else {
			$login_attempt = $this->user_model->login();
			if($login_attempt === 1) {
				$this->user_model->update_session($data['user']->user_id);
				$cookie= array(

					'name'   => $this->config->item('gettext_cookie', 'gettext'),
					'value'  => $data['user']->user_language,
					'expire' => 1000,
					'secure' => FALSE

				);
				$this->input->set_cookie($cookie);

				// Create a keep_login cookie
				if ($this->input->post('keep_login') == '1') {

					$encrypted_string = $this->user_model->keep_cookie_hash($data['user']->user_id);

					$cookie = array(
						'name'   => 'keep_login',
						'value'  => $encrypted_string,
						'expire' => 2592000,  // 30 days
						'secure' => TRUE,
						'httponly' => TRUE
					);
					$this->input->set_cookie($cookie);
				}
				$this->user_model->set_last_seen($data['user']->user_id);
				redirect('dashboard');

			} else if ($login_attempt === 2) {
				$this->session->set_flashdata('warning', __("You can't login to a clubstation directly. Use your personal account instead."));
				redirect('user/login');
			} else if ($login_attempt === 3) {
				$this->session->set_flashdata('warning', __("Your account is locked, due to too many failed login-attempts. Please reset your password."));
				redirect('user/login');
			} else if ($login_attempt === 4) {
				$this->session->set_flashdata('error', __("Direct login is disabled. Please use the SSO option to log in."));
				redirect('user/login');
			} else {
				if(MAINTENANCE_MODE) {
					$this->session->set_flashdata('notice', __("Sorry. This instance is currently in maintenance mode. If this message appears unexpectedly or keeps showing up, please contact an administrator. Only administrators are currently allowed to log in."));
					redirect('user/login');
				} else {
					$this->session->set_flashdata('error', __("Incorrect username or password!"));
					$this->output->set_header('X-Login-Status: failed');
					$this->output->_display();
					redirect('user/login');
				}
			}
		}
	}

	function logout($custom_message = null, $hard_logout = true, $enable_idp = true) {

		$user_name = $this->session->userdata('user_name');

		// Delete keep_login cookie
		if ($hard_logout) {
			$this->input->set_cookie('re_login', '', -3600, '');
			$this->input->set_cookie('keep_login', '', -3600, '');
		}

		$this->user_model->clear_session();

		if ($custom_message != null && is_array($custom_message)) {
			$this->input->set_cookie('tmp_msg', json_encode([$custom_message[0], $custom_message[1]]), 10, '');
		} else {
			$this->input->set_cookie('tmp_msg', json_encode(['notice', sprintf(__("User %s logged out."), $user_name)]), 10, '');
		}

		if ($this->config->item('auth_header_enable') && $enable_idp) {
			$this->config->load('sso', true, true);
			$logout = $this->config->item('auth_header_url_logout', 'sso') ?: null;
			if ($logout !== null) {
				redirect($logout);
			}
		}

		redirect('user/login');
	}

	/**
	 * First Login Wizard
	 *
	 * Form Data to create the first station location
	 */
	function firstlogin_wizard_form() {
		if(!$this->user_model->authorize(3)) { $this->session->set_flashdata('error', __("You're not allowed to do that!")); redirect('dashboard'); }

		$this->load->library('form_validation');
		$this->form_validation->set_rules('station_name', __("Station Name"), 'required');
		$this->form_validation->set_rules('station_callsign', __("Station Callsign"), 'required');
		$this->form_validation->set_rules('station_dxcc', __("Station DXCC"), 'required');
		$this->form_validation->set_rules('station_cqz', __("Station CQ Zone"), 'required');
		$this->form_validation->set_rules('station_ituz', __("Station ITU Zone"), 'required');
		$this->form_validation->set_rules('station_locator', __("Station Locator"), 'required');

		$stationdata = [
			'user_id' => $this->session->userdata('user_id'),
			'station_name' => $this->input->post('station_name', true),
			'station_callsign' => str_replace('Ø', '0', trim($this->input->post('station_callsign', true))),
			'station_dxcc' => $this->input->post('station_dxcc', true),
			'station_cqz' => $this->input->post('station_cqz', true),
			'station_ituz' => $this->input->post('station_ituz', true),
			'station_locator' => $this->input->post('station_locator', true),
		];

		if (!$this->check_locator($stationdata['station_locator'])) {
			$this->session->set_flashdata('fl_wiz_error', sprintf(__("Please check value for grid locator (%s)"), strtoupper($stationdata['station_locator'])));
			redirect('dashboard');
		}

		if ($this->form_validation->run() == FALSE) {
			redirect('dashboard'); // Redirect to dashboard if form validation fails to show the wizard again
		} else {
			if ($this->user_model->firstlogin_wizard($stationdata)) {
				$this->session->set_flashdata('success', sprintf(__("Station created successfully! Welcome to Wavelog! To complete your station setup, click %shere%s."), '<a href="'.site_url('stationsetup').'"><u>', '</u></a>'));
				redirect('dashboard');
			} else {
				$this->session->set_flashdata('error', __("Station setup failed! Please set up your station manually."));
				redirect('stationsetup');
			}
		}

	}

	/**
	 * Function: forgot_password
	 *
	 * Allows users to input an email address and a password will be sent to that address.
	 *
	 */
	function forgot_password() {

		if (file_exists('.demo')) {

			$this->session->set_flashdata('error', __("Password Reset is disabled on the Demo!"));
			redirect('user/login');

		} else {

			$this->load->helper(array('form', 'url'));

			$this->load->library('form_validation');

			$this->form_validation->set_rules('email', 'Email', 'required');
			$this->form_validation->set_rules('email', 'Email', 'required|valid_email');

			if ($this->form_validation->run() == FALSE)
			{
				$data['page_title'] = __("Forgot Password");
				$this->load->view('interface_assets/mini_header', $data);
				$this->load->view('user/forgot_password');
				$this->load->view('interface_assets/footer');
			}
			else
			{
				// Check email address exists
				$email = $this->input->post('email', TRUE);

				$check_email = $this->user_model->check_email_address($email);

				if($check_email == TRUE) {
					// Generate password reset code 50 characters long
					$this->load->helper('string');
					$reset_code = random_string('alnum', 50);

					$this->user_model->set_password_reset_code($email, $reset_code);

					// Send email with reset code

					$this->data['reset_code'] = $reset_code;
					$this->load->library('email');

					if($this->optionslib->get_option('emailProtocol') == "smtp") {
						$config = Array(
							'protocol' => $this->optionslib->get_option('emailProtocol'),
							'smtp_crypto' => $this->optionslib->get_option('smtpEncryption'),
							'smtp_host' => $this->optionslib->get_option('smtpHost'),
							'smtp_port' => $this->optionslib->get_option('smtpPort'),
							'smtp_user' => $this->optionslib->get_option('smtpUsername'),
							'smtp_pass' => $this->optionslib->get_option('smtpPassword'),
							'crlf' => "\r\n",
							'newline' => "\r\n"
						);

						$this->email->initialize($config);
					}

					$message = $this->email->load('email/forgot_password', $this->data, $this->user_model->get_by_email($email)->row()->user_language);

					$this->email->from($this->optionslib->get_option('emailAddress'), $this->optionslib->get_option('emailSenderName'));
					$this->email->to($email);

					$this->email->subject($message['subject']);
					$this->email->message($message['body']);

					if (! $this->email->send())
					{
						// Redirect to login page with message
						$this->session->set_flashdata('warning', __("Email settings are incorrect."));
						redirect('user/login');
					} else {
						// Redirect to login page with message
						$this->session->set_flashdata('notice', __("Password Reset Processed."));
						redirect('user/login');
					}
				} else {
					// No account found just return to login page
					$this->session->set_flashdata('notice', __("Password Reset Processed."));
					redirect('user/login');
				}
			}
		}
	}

	// Send an E-Mail to the user. Function is similar to forgot_password() but will be called by an AJAX
	public function admin_send_password_reset() {

		header('Content-Type: application/json');

		if ($this->input->is_ajax_request()) { // just additional, to make sure request is from ajax
			if ($this->input->post('submit_allowed')) {


				if(!$this->user_model->authorize(99)) { $this->session->set_flashdata('error', __("You're not allowed to do that!")); redirect('dashboard'); }

				$query = $this->user_model->get_by_id($this->input->post('user_id'));

				$this->load->library('form_validation');

				$this->form_validation->set_rules('id', 'user_id', 'required');

				$data = $query->row();

				if ($this->form_validation->run() != FALSE)
				{
					$this->session->set_flashdata('notice', 'Something went wrong! User has no user_id.');
					redirect('user');
				}
				else
				{
					// Check email address exists

					$check_email = $this->user_model->check_email_address($data->user_email);

					// Is local login allowed
					$auth_header_enable = $this->config->item('auth_header_enable') ?? false;
					if ($auth_header_enable) {
						$this->config->load('sso', true, true);
					}
					$auth_header_allow_direct_login  = $this->config->item('auth_header_allow_direct_login', 'sso') ?? true;

					if($check_email == TRUE && $auth_header_allow_direct_login) {
						// Generate password reset code 50 characters long
						$this->load->helper('string');
						$reset_code = random_string('alnum', 50);
						$this->user_model->set_password_reset_code(($data->user_email), $reset_code);

						// Send email with reset code and first Name of the User

						$this->data['reset_code'] = $reset_code;
						$this->data['user_firstname'] = $data->user_firstname; // We can call the user by his first name in the E-Mail
						$this->data['user_callsign'] = $data->user_callsign;
						$this->data['user_name'] = $data->user_name;
						$this->load->library('email');

						if($this->optionslib->get_option('emailProtocol') == "smtp") {
							$config = Array(
								'protocol' => $this->optionslib->get_option('emailProtocol'),
								'smtp_crypto' => $this->optionslib->get_option('smtpEncryption'),
								'smtp_host' => $this->optionslib->get_option('smtpHost'),
								'smtp_port' => $this->optionslib->get_option('smtpPort'),
								'smtp_user' => $this->optionslib->get_option('smtpUsername'),
								'smtp_pass' => $this->optionslib->get_option('smtpPassword'),
								'crlf' => "\r\n",
								'newline' => "\r\n"
							);

							$this->email->initialize($config);
						}

						$message = $this->email->load('email/admin_reset_password', $this->data,  $data->user_language);

						$this->email->from($this->optionslib->get_option('emailAddress'), $this->optionslib->get_option('emailSenderName'));
						$this->email->to($data->user_email);
						$this->email->subject($message['subject']);
						$this->email->message($message['body']);

						if (! $this->email->send())
						{
        					echo json_encode(false);
						} else {
        					echo json_encode(true);
						}
					} else {
        				echo json_encode(false);
					}
				}
			}
		}
	}

	function reset_password($reset_code = NULL) {
		$data['reset_code'] = $reset_code;
		if($reset_code != NULL) {
			$this->load->helper(array('form', 'url'));

			$this->load->library('form_validation');

			$this->form_validation->set_rules('password', 'Password', 'required');
			$this->form_validation->set_rules('password_confirm', 'Password Confirmation', 'required|matches[password]');

			if ($this->form_validation->run() == FALSE)
			{
				$data['page_title'] = __("Reset Password");
				$this->load->view('interface_assets/mini_header', $data);
				$this->load->view('user/reset_password');
				$this->load->view('interface_assets/footer');
			}
			else
			{
				// Lets reset the password!

				$this->user_model->reset_password($this->input->post('password', true), $reset_code);
				$this->session->set_flashdata('notice', 'Password Reset.');
				redirect('user/login');
			}
		} else {
			redirect('user/login');
		}
	}

	/**
	 * Form validation callback checking whether a username is available.
	 *
	 * @param string $username Candidate username.
	 * @return bool
	 */
	function check_username($username) {
		if (!($this->user_model->authorize(99)) &&  ($this->session->userdata('user_name') != $username) && ($this->user_model->exists($username) > 0)) {
			$this->form_validation->set_message('check_username', sprintf(__("Couldn't set account to this username. Please try another one than \"%s\"."), html_escape($username)));
			return FALSE;
		} else {
			return TRUE;
		}
	}

	/**
	 * Form validation callback checking whether an email address is available.
	 *
	 * @param string $mail Candidate email address.
	 * @return bool
	 */
	function check_email($mail) {
		if (($this->session->userdata('user_email') != $mail) && ($this->user_model->exists_by_email($mail) > 0)) {
			$this->form_validation->set_message('check_email', sprintf(__("Couldn't set account to this email. Please try another address than \"%s\"."), html_escape($mail)));
			return FALSE;
		} else {
			return TRUE;
		}
	}

	/**
	 * Form validation callback validating a Maidenhead grid locator.
	 *
	 * @param string $grid Candidate grid locator (optional, falls back to POST).
	 * @return bool
	 */
	function check_locator($grid = '') {
		if (empty($grid)) {
			$grid = $this->input->post('locator', TRUE);
		}
		// Allow empty locator
		if (preg_match('/^$/', $grid ?? '')) return true;
		$this->load->library('Qra');
		if ($this->qra->validate_grid($grid)) {
			return true;
		} else {
			$this->form_validation->set_message('check_locator', sprintf(__("Please check value for grid locator (%s)"), html_escape(strtoupper($grid))));
			return false;
		}
	}

   	function https_check() {
		if (isset($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) === 'on') {
			return true;
		}
		if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
			return true;
		}
		if (!empty($_SERVER['HTTP_X_FORWARDED_SSL']) && strtolower($_SERVER['HTTP_X_FORWARDED_SSL']) === 'on') {
			return true;
		}
		return false;
	}

	public function impersonate() {

		// Check if impersonating is disabled in the config
		if ($this->config->item('disable_impersonate')) {
			$this->session->set_flashdata('error', sprintf(__("You currently can't impersonate another user. You need to set %s to %s in your config.php!"), "'disable_impersonate'", "'false'"));
			redirect('dashboard');
		}

		// Load the encryption library
		if (!$this->load->is_loaded('encryption')) {
			$this->load->library('encryption');
		}

		// Precheck: If the encryption key is still default, we can't impersonate another user for security reasons
		if ($this->config->item('encryption_key') == 'flossie1234555541') {
			$this->session->set_flashdata('error', __("You currently can't impersonate another user. Please change the encryption_key in your config.php file first!"));
			redirect('dashboard');
		}

		// Prepare the hash
		$raw_hash = $this->encryption->decrypt($this->input->post('hash', TRUE) ?? '');
		if (!$raw_hash) {
			$this->session->set_flashdata('error', __("Invalid Hash"));
			redirect('dashboard');
		}
		$hash_parts = explode('/', $raw_hash);
		$source_uid = $hash_parts[0];
		$target_uid = $hash_parts[1];
		$timestamp = $hash_parts[2];

		/**
		 * Security Checks
		 */
		// make sure the timestamp is not too old
		if (time() - $timestamp > 600) {  // 10 minutes
			$this->session->set_flashdata('error', __("The impersonation hash is too old. Please try again."));
			redirect('dashboard');
		}

		// is the source user still logged in?
		// We fetch the source user from database to also make sure the user exists. We could use source_uid directly, but this is more secure
		if ($this->session->userdata('user_id') !=  $this->user_model->get_by_id($source_uid)->row()->user_id) {
			$this->session->set_flashdata('error', __("You can't impersonate another user while you're not logged in as the source user"));
			redirect('dashboard');
		}

		// in addition to the check if the user is logged in, we also can check if the session id matches the cookie
		if ($this->session->session_id != $this->input->cookie($this->config->item('sess_cookie_name'), TRUE)) {
			$this->session->set_flashdata('error', __("There was a problem with your session. Please try again."));
			redirect('dashboard');
		}

		// make sure the target user exists
		$target_user = $this->user_model->get_by_id($target_uid)->row();
		if (!$target_user) {
			$this->session->set_flashdata('error', __("The requested user to impersonate does not exist"));
			redirect('dashboard');
		}

		// before we can impersonate a user, we need to make sure the current user is allowed to do so
		$clubswitch = $this->input->post('clubswitch', TRUE) ?? '';
		$custom_sessiondata = [];
		$source_user = $this->user_model->get_by_id($source_uid)->row();
		if ($clubswitch == 1) {
			$this->load->model('club_model');
			if (!$this->club_model->club_authorize(3, $target_uid, $source_uid) || !$this->user_model->authorize(3)) {
				$this->session->set_flashdata('error', __("You're not allowed to do that!"));
				redirect('dashboard');
			} else {
				$targetclub = array_filter($this->session->userdata('available_clubstations'), function($club) use ($target_uid) {
					return $club->user_id == $target_uid;
				});
				$p_level = !empty($targetclub) ? reset($targetclub)->p_level : null;
				if ($p_level != null) {
					$custom_sessiondata['p_level'] = $p_level;
				} else {
					$this->session->set_flashdata('error', __("Could not determine the correct permission level for the clubstation. Try again after re-login."));
					redirect('dashboard');
				}
			}
		} else {
			if(!$source_user || !$this->user_model->authorize(99)) {
				$this->session->set_flashdata('error', __("You're not allowed to do that!"));
				redirect('dashboard');
			} else {
				$custom_sessiondata['p_level'] = 99;  // if the user is an admin he also should have full rights in the clubstations
			}
		}
		$custom_sessiondata['src_call'] = $source_user->user_callsign;
		$custom_sessiondata['src_user_type'] = $source_user->user_type;
		$custom_sessiondata['src_hash'] = $this->input->post('hash', TRUE) ?? '';

		/**
		 * Impersonate the user
		 */
		// Update the session with the new user_id
		// TODO: Find a solution for sessiondata 'radio', so a user would be able to use e.g. his own radio while impersonating another user
		// Due the fact that the user is now impersonating another user, he can't use his default radio anymore
		$this->session->set_userdata('source_uid', $source_uid);
		$this->user_model->update_session($target_uid, null, true, $custom_sessiondata);

		// Redirect to the dashboard, the user should now be logged in as the other user
		redirect('dashboard');
	}

	public function stop_impersonate_modal() {
		if(!$this->user_model->authorize(3)) { $this->session->set_flashdata('error', __("You're not allowed to do that!")); redirect('dashboard'); }

		$this->load->view('user/modals/stop_impersonate_modal');
	}

	public function stop_impersonate() {

		// there is no source_uid, there is probably something fishy going on. So we clear the session at this point
		$source_uid = $this->session->userdata('source_uid') ?? false;
		$post_chk = $this->input->post('stopImpersonate', TRUE) ?? false;
		if (!$source_uid || $post_chk != 1) {
			$this->logout(['error', __("Ups.. Something went wrong. Try to log back in.")]);
			exit;
		}

		// is the current user a clubstation we need to check if the source user was allowed to impersonate the clubstation
		$club = $this->user_model->get_by_id($this->session->userdata('user_id'))->row();
		$current_is_club = $club->clubstation == 1 ? true : false;
		$source_user = $this->user_model->get_by_id($source_uid)->row();

		if ($current_is_club) {
			$this->load->model('club_model');
			if (!$this->club_model->club_authorize(3, $this->session->userdata('user_id'), $source_uid)) {
				$this->logout(['error', __("Ups.. Something went wrong. Try to log back in.")]);
				exit;
			}
		} else {
			// if the current user is not a clubstation, we need to check if the source user was allowed to impersonate the current user (has to be an admin)
			if($source_user->user_type != 99) {
				$this->logout(['error', __("Ups.. Something went wrong. Try to log back in.")]);
				exit;
			}
		}

		// Validate the impersonate hash
		$this->load->library('encryption');
		$raw_hash = $this->encryption->decrypt($this->session->userdata('cd_src_hash') ?? false);
		if (!$raw_hash) {
			$this->logout(['error', __("Ups.. Something went wrong. Try to log back in.")]);
			exit;
		}
		$hash_parts = explode('/', $raw_hash);
		$src_in_hash = $hash_parts[0];
		$tgt_in_hash = $hash_parts[1];
		$timestamp = $hash_parts[2];
		if ($src_in_hash != $source_uid || $tgt_in_hash != $this->session->userdata('user_id')) {
			$this->logout(['error', __("Ups.. Something went wrong. Try to log back in.")]);
			exit;
		}

		// The timestamp can't be older then 2 hours
		if (time() - $timestamp > 7200) {
			$this->logout(['notice', __("The ability to return quickly has been disabled after the security hash expired. Please log in again.")]);
			exit;
		}

		// Create a keep login cookie which will be used to log back in as the source user
		$encrypted_string = $this->user_model->keep_cookie_hash($source_uid);
		$cookie = array(
			'name'   => 're_login',  // we use a different cookie name to avoid conflicts with the regular keep_login cookie
			'value'  => $encrypted_string,
			'expire' => 20,  // seconds should be enough
			'secure' => FALSE,
			'httponly' => TRUE
		);
		$this->input->set_cookie($cookie);

		// log out on the regular way
		$msg = ['notice', sprintf(__("You have been logged out of the account %s. Welcome back, %s, to your personal account!"), $club->user_callsign, $source_user->user_callsign)];
		$this->logout($msg, false, false);
	}
}
