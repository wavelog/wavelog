<?php if (!defined('BASEPATH')) exit('No direct script access allowed');

class eqsl extends CI_Controller {

	/* Controls who can access the controller and its functions */
	function __construct() {

		parent::__construct();

		$this->load->helper(array('form', 'url'));

		if (MAINTENANCE_MODE && $this->session->userdata('user_id') == '') {
			echo __("Maintenance Mode is active. Try again later.")."\n";
			redirect('user/login');
		}
	}

	// Default view when loading controller.
	public function index() {

		if (!$this->user_model->authorize(2)) {
			$this->session->set_flashdata('error', __("You're not allowed to do that!"));
			redirect('dashboard');
		}

		$this->load->model('eqsl_images');
		$this->load->library('Genfunctions');
		$folder_name = $this->paths->getUserdataPath('eqsl_card', 'p');
		$data['storage_used'] = $this->genfunctions->sizeFormat($this->genfunctions->folderSize($folder_name));

		// Pagination
		$this->load->library('pagination');
		$config['base_url'] = base_url().'index.php/eqsl/index/';
		$config['total_rows'] = $this->eqsl_images->count_eqsl_qso_list();
		$config['per_page'] = '25';
		$config['num_links'] = 6;
		$config['full_tag_open'] = '';
		$config['full_tag_close'] = '';
		$config['cur_tag_open'] = '<strong class="active"><a href="">';
		$config['cur_tag_close'] = '</a></strong>';

		$this->pagination->initialize($config);

		// Render Page
		$data['page_title'] = __("eQSL Cards");

		$offset = $this->uri->segment(3) ? $this->uri->segment(3) : 0;
		$data['qslarray'] = $this->eqsl_images->eqsl_qso_list($config['per_page'], $offset);

		// Calculate result range for display
		$total_rows = $config['total_rows'];
		$per_page = $config['per_page'];
		$start = $total_rows > 0 ? $offset + 1 : 0;
		$end = min($offset + $per_page, $total_rows);
		$data['result_range'] = sprintf(__("Showing %d to %d of %d entries"), $start, $end, $total_rows);

		$this->load->view('interface_assets/header', $data);
		$this->load->view('eqslcard/index');
		$this->load->view('interface_assets/footer');
	}

	public function import() {
		if (!$this->user_model->authorize(2) || !clubaccess_check(9)) {
			$this->session->set_flashdata('error', __("You're not allowed to do that!"));
			redirect('dashboard');
		}

		$this->load->model('stations');
		$data['station_profile'] = $this->stations->all_of_user();
		$active_station_id = $this->stations->find_active();
		$station_profile = $this->stations->profile($active_station_id);
		$data['active_station_info'] = $station_profile->row();

		$this->load->model('cron_model');
		$data['next_run'] = $this->cron_model->get_next_run("eqsl_sync");

		// Check if eQSL Nicknames have been defined
		$this->load->model('eqslmethods_model');
		$eqsl_locations = $this->eqslmethods_model->all_of_user_with_eqsl_nick_defined();
		if ($eqsl_locations->num_rows() == 0) {
			$this->session->set_flashdata('error', __("eQSL Nicknames in Station Profiles aren't defined!"));
		}

		ini_set('memory_limit', '-1');
		set_time_limit(0);

		$config['upload_path'] = './uploads/';
		$config['allowed_types'] = 'adi|ADI';

		$this->load->library('upload', $config);

		$eqsl_results = array();
		if (($this->input->post('eqslimport') == 'fetch') && (!($this->config->item('disable_manual_eqsl')))) {

			$this->load->library('EqslImporter');

			// Get credentials for eQSL
			$query = $this->user_model->get_by_id($this->session->userdata('user_id'));
			$q = $query->row();
			$eqsl_password = $q->user_eqsl_password;

			// Validate that eQSL credentials are not empty
			if ($eqsl_password == '') {
				$this->session->set_flashdata('warning', __("You have not defined your eQSL.cc credentials!"));
				redirect('eqsl/import');
			}

			$eqsl_force_from_date = (!$this->input->post('eqsl_force_from_date') == "") ? $this->input->post('eqsl_force_from_date') : "";
			foreach ($eqsl_locations->result_array() as $eqsl_location) {
				$this->eqslimporter->from_callsign_and_QTH(
					$eqsl_location['station_callsign'],
					$eqsl_location['eqslqthnickname'],
					$config['upload_path'],
					$eqsl_location['station_id']
				);

				$eqsl_results[] = $this->eqslimporter->fetch($eqsl_password, $eqsl_force_from_date);
			}
		} elseif (($this->input->post('eqslimport') == 'upload')) {
			$station_id4upload = $this->input->post('station_profile');
			if ($this->stations->check_station_is_accessible($station_id4upload)) {
				$station_callsign = $this->stations->profile($station_id4upload)->row()->station_callsign;
				if (!$this->upload->do_upload()) {
					$data['page_title'] = "eQSL Import";
					$data['error'] = $this->upload->display_errors();

					$this->load->view('interface_assets/header', $data);
					$this->load->view('eqsl/import');
					$this->load->view('interface_assets/footer');

					return;
				} else {
					$data = array('upload_data' => $this->upload->data());

					$this->load->library('EqslImporter');
					$this->eqslimporter->from_file('./uploads/' . $data['upload_data']['file_name'], $station_callsign, $station_id4upload);

					$eqsl_results[] = $this->eqslimporter->import();
				}
			} else {
				$this->session->set_flashdata('error', __("Please chose a Station Location"));
				redirect('eqsl/import');
			}
		} else {
			$data['page_title'] = __("eQSL Import");

			$this->load->view('interface_assets/header', $data);
			$this->load->view('eqsl/import');
			$this->load->view('interface_assets/footer');

			return;
		}

		$data['eqsl_results'] = $eqsl_results;
		$data['page_title'] = __("eQSL Import Information");

		$this->load->view('interface_assets/header', $data);
		$this->load->view('eqsl/analysis');
		$this->load->view('interface_assets/footer');
	}

	/**
	 * Shows the eQSL upload page. On POST (eqslexport == "export") all pending QSOs
	 * of the user are uploaded in parallel and the per-QSO status is rendered afterwards.
	 *
	 * @return void
	 */
	public function export() {
		if (!$this->user_model->authorize(2) || !clubaccess_check(9)) {
			$this->session->set_flashdata('error', __("You're not allowed to do that!"));
			redirect('dashboard');
		}

		// Check if eQSL Nicknames have been defined
		$this->load->model('stations');
		if ($this->stations->are_eqsl_nicks_defined() == 0) {
			$this->session->set_flashdata('error', __('eQSL Nicknames in Station Profiles aren\'t defined!'));
		}

		ini_set('memory_limit', '-1');
		set_time_limit(0);
		$this->load->model('eqslmethods_model');

		$data['page_title'] = __("eQSL QSO Upload");
		$custom_date_format = $this->session->userdata('user_date_format');

		if ((!($this->config->item('disable_manual_eqsl'))) && ($this->input->post('eqslexport') == "export")) {
			// Get credentials for eQSL
			$query = $this->user_model->get_by_id($this->session->userdata('user_id'));
			$q = $query->row();
			$data['user_eqsl_name'] = $q->user_eqsl_name;
			$data['user_eqsl_password'] = $q->user_eqsl_password;

			// Validate that eQSL credentials are not empty
			if ($data['user_eqsl_name'] == '' || $data['user_eqsl_password'] == '') {
				$this->session->set_flashdata('warning', __('You have not defined your eQSL.cc credentials!'));
				redirect('eqsl/import');
			}

			$rows = '';
			// Grab the list of QSOs to send information about,
			// upload them in parallel and render the per-QSO status afterwards
			$qslsnotsent = $this->eqslmethods_model->eqsl_not_yet_sent();
			$qsls = $qslsnotsent->result_array();

			$statuses = $this->eqslmethods_model->uploadQsosParallel($qsls, $data, $this->session->userdata('user_id'));

			foreach ($qsls as $qsl) {
				$status = $statuses[$qsl['COL_PRIMARY_KEY']] ?? null;
				if ($status === null) {
					break;	// Upload was aborted before this QSO was sent
				}

				$rows .= "<tr>";

				if ($status == 'Login Error') {
					$status=__("User/Pass wrong for eQSL");
					$rows .= "<td colspan='6'>".html_escape($status)."</td></tr>";
					break;
				} elseif ($status == 'Nick Error') {
					$status=sprintf(__("No such eQSL QTH Nickname: %s"), $qsl['eqslqthnickname'] ?? '');
					$rows .= "<td colspan='6'>".html_escape($status)."</td></tr>";
					break;
				}

				if($status == 'Error') {
					redirect('eqsl/export');
				}

				$timestamp = strtotime($qsl['COL_TIME_ON']);
				$rows .= "<td>" . date($custom_date_format, $timestamp) . "</td>";
				$rows .= "<td>" . date('H:i', $timestamp) . "</td>";
				$rows .= "<td class='callsign'>" . html_escape($qsl['COL_CALL']) . "</td>";
				$rows .= "<td>" . html_escape($qsl['COL_MODE']) . "</td>";
				if (isset($qsl['COL_SUBMODE'])) {
					$rows .= "<td>" . html_escape($qsl['COL_SUBMODE']) . "</td>";
				} else {
					$rows .= "<td></td>";
				}
				$rows .= "<td>" . html_escape($qsl['COL_BAND']) . "</td>";
				$rows .= "<td>" . html_escape($status) . "</td>";
			}
			$rows .= "</tr>";
			$data['eqsl_table'] = $this->generateResultTable($custom_date_format, $rows);
		} else {
			$qslsnotsent = $this->eqslmethods_model->eqsl_not_yet_sent();
			if ($qslsnotsent->num_rows() > 0) {
				$data['eqsl_table'] = $this->writeEqslNotSent($qslsnotsent->result_array(), $custom_date_format);
			}
		}

		$this->load->view('interface_assets/header', $data);
		$this->load->view('eqsl/export');
		$this->load->view('interface_assets/footer');
	}

	function generateResultTable($custom_date_format, $rows) {
		if (!$this->user_model->authorize(2)) {
			$this->session->set_flashdata('error', __("You're not allowed to do that!"));
			redirect('dashboard');
		}

		$table = '<table = style="width:100%" class="table-sm table table-bordered table-hover table-striped table-condensed text-center">';
		$table .= "<thead><tr class=\"titles\">";
		$table .= "<th>Date</th>";
		$table .= "<th>Time</th>";
		$table .= "<th>Call</th>";
		$table .= "<th>Mode</th>";
		$table .= "<th>Submode</th>";
		$table .= "<th>Band</th>";
		$table .= "<th>Status</th>";
		$table .= "</tr></thead><tbody>";

		$table .= $rows;
		$table .= "</tbody></table>";

		return $table;
	}

	function writeEqslNotSent($qslsnotsent, $custom_date_format) {
		if (!$this->user_model->authorize(2)) {
			$this->session->set_flashdata('error', __("You're not allowed to do that!"));
			redirect('dashboard');
		}
		$table = '<table = style="width:100%" class="table-sm table qsotable table-bordered table-hover table-striped table-condensed text-center">';
		$table .= "<thead><tr class=\"titles\">";
		$table .= "<th>Date</th>";
		$table .= "<th>Time</th>";
		$table .= "<th>Call</th>";
		$table .= "<th>Mode</th>";
		$table .= "<th>Submode</th>";
		$table .= "<th>Band</th>";
		$table .= "<th>eQSL QTH Nickname</th>";
		$table .= "</tr></thead><tbody>";

		foreach ($qslsnotsent as $qsl) {
			$table .= "<tr>";
			$timestamp = strtotime($qsl['COL_TIME_ON']);
			$table .= "<td>" . date($custom_date_format, $timestamp) . "</td>";
			$table .= "<td>" . date('H:i', $timestamp) . "</td>";
			$table .= "<td><a class=\"callsign\" href=\"javascript:displayQso(" . (int) $qsl['COL_PRIMARY_KEY'] . ")\">" . html_escape(strtoupper($qsl['COL_CALL'])) . "</a></td>";
			$table .= "<td>" . html_escape($qsl['COL_MODE']) . "</td>";

			if (isset($qsl['COL_SUBMODE'])) {
				$table .= "<td>" . html_escape($qsl['COL_SUBMODE']) . "</td>";
			} else {
				$table .= "<td></td>";
			}
			$table .= "<td>" . html_escape($qsl['COL_BAND']) . "</td>";
			$table .= "<td>" . html_escape($qsl['eqslqthnickname']) . "</td>";
			$table .= "</tr>";
		}
		$table .= "</tbody></table>";

		return $table;
	}

	/**
	 * Output an eQSL card image, fetched from eQSL.cc on first access and cached on disk
	 *
	 * @param int $id QSO primary key (COL_PRIMARY_KEY)
	 * @param int|null $width Thumbnail width in px (null for original size)
	 * @return void
	 */
	function image($id, $width=null) {
		if (!$this->user_model->authorize(2)) {
			$this->session->set_flashdata('error', __("You're not allowed to do that!"));
			redirect('dashboard');
		}
		$this->load->library('Genfunctions');
		$etag=$this->genfunctions->gen_check_etag("wl_eqsl_cacher_".$id,$width);
		if ($etag == '0') { // Cached on Client side
			return; 
		}
		$this->load->library('electronicqsl');
		$this->load->model('Eqsl_images');

		if ($this->Eqsl_images->get_image($id) == "No Image") {
			$this->load->model('logbook_model');
			$qso_query = $this->logbook_model->get_qso($id);

			// Check if QSO exists and is accessible
			if (!$qso_query || $qso_query->num_rows() == 0) {
				show_error(__('QSO not found or not accessible'), 404);
				return;
			}

			$qso = $qso_query->row();

			$qso_timestamp = strtotime($qso->COL_TIME_ON);
			$callsign = $qso->COL_CALL;
			$band = $qso->COL_BAND;
			$mode = $qso->COL_MODE;
			$year = date('Y', $qso_timestamp);
			$month = date('m', $qso_timestamp);
			$day = date('d', $qso_timestamp);
			$hour = date('H', $qso_timestamp);
			$minute = date('i', $qso_timestamp);

			$query = $this->user_model->get_by_id($this->session->userdata('user_id'));
			if ($query->num_rows() == 0) {
				show_error(__('User not found'), 404);
				return;
			}
			$q = $query->row();
			$username = $qso->COL_STATION_CALLSIGN;
			$password = $q->user_eqsl_password;

			// Check if eQSL password is set
			if (empty($password)) {
				$this->output_error_image(__('eQSL password not configured for this user'));
				return;
			}

			$image_url = $this->electronicqsl->card_image($username, urlencode($password), $callsign, $band, $mode, $year, $month, $day, $hour, $minute);

			// Use curl for better error handling instead of file_get_contents
			$ch = curl_init();
			curl_setopt($ch, CURLOPT_URL, $image_url);
			curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
			curl_setopt($ch, CURLOPT_TIMEOUT, 30);
			curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
			curl_setopt($ch, CURLOPT_USERAGENT, 'Wavelog-eQSL/1.0');
			$file = curl_exec($ch);
			$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

			if ($file === false || $http_code != 200) {
				$this->output_error_image(__('Failed to fetch eQSL image data'));
				return;
			}

			// eQSL replies with plain text starting "Error: ..." (HTTP 200) e.g. on invalid login.
			// Success pages start with an HTML comment and contain an <img> tag instead.
			if (preg_match('/^\s*Error:/i', $file)) {
				$error = rtrim(preg_replace('/^\s*Error: /', '', $file));
				if (stripos($error, 'password') !== false || stripos($error, 'username') !== false) {
					$this->output_error_image(__('Check credentials. Login to eQSL denied'));
				} else {
					$this->output_error_image(__('eQSL image not available') . ': ' . $error);
				}
				return;
			}

			$dom = new domDocument;
			// Suppress warnings for malformed HTML
			libxml_use_internal_errors(true);
			$dom->loadHTML($file);
			libxml_clear_errors();
			$dom->preserveWhiteSpace = false;
			$images = $dom->getElementsByTagName('img');

			if (!isset($images) || count($images) == 0) {
				$h3 = $dom->getElementsByTagName('h3');
				if (isset($h3) && ($h3->item(0) !== null)) {
					$error_message = $h3->item(0)->nodeValue;
				} else {
					$error_message = "Rate Limited";
				}
				$this->output_error_image(__('eQSL image not available') . ': ' . $error_message);
				return;
			}

			foreach ($images as $image) {
				$image_src = "https://www.eqsl.cc" . $image->getAttribute('src');

				// Use curl for downloading the actual image
				$ch = curl_init();
				curl_setopt($ch, CURLOPT_URL, $image_src);
				curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
				curl_setopt($ch, CURLOPT_TIMEOUT, 30);
				curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
				curl_setopt($ch, CURLOPT_USERAGENT, 'Wavelog-eQSL/1.0');
				$content = curl_exec($ch);
				$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

				if ($content === false || $http_code != 200) {
					$this->output_error_image(__('Failed to download eQSL image'));
					return;
				}

				$filename = uniqid() . '.jpg';
				$eqsl_path = $this->paths->getUserdataPath('eqsl_card', 'p');

				// Make sure storing the downloaded card won't fill up the disk
				$this->load->library('upload_guard');
				if (!$this->upload_guard->has_free_space($eqsl_path, strlen($content))) {
					$this->output_error_image(__('Not enough free disk space to store the eQSL card'));
					return;
				}

				$image_path = $eqsl_path . '/' . $filename;
				$save_result = file_put_contents($image_path, $content);

				if ($save_result !== false) {
					$this->Eqsl_images->save_image($id, $filename);
				} else {
					log_message('error', 'Failed to save eQSL image to: ' . $image_path);
				}

				$this->genfunctions->output_image_with_width($content, $width, $etag);	// This must be 1st time (because it's freshly fetched from eQSL) - so add the etag
				return; // Only process the first image found
			}
		} else {
			// Load server-cached image if etag isn't 0
			if ($etag != '0') {
				$image_file = $this->paths->getUserdataPath('eqsl_card', 'p') . '/' . $this->Eqsl_images->get_image($id);
				$content = file_get_contents($image_file);
				if ($content !== false) {
					$this->genfunctions->output_image_with_width($content, $width, $etag);
				} else {
					$this->output_error_image(__('Failed to load cached eQSL image'));
				}
			}
		}
	}

	/**
	 * Output an error message as a JPEG image (eQSL card size)
	 *
	 * Needed because the eqsl/image/ endpoint is displayed inside fancybox
	 * (type "image"), where an HTML error page would fail to load and only
	 * show a generic "content cannot be loaded" modal.
	 *
	 * @param string $text The error message to render
	 * @return void
	 */
	private function output_error_image($text) {
		// Translations may contain HTML entities; GD's builtin font is single-byte latin1
		$text = @iconv('UTF-8', 'ISO-8859-1//TRANSLIT', html_entity_decode($text, ENT_QUOTES, 'UTF-8'));
		if ($text === false) {
			$text = 'eQSL error';
		}

		$im = imagecreatetruecolor(528, 336);
		$bg = imagecolorallocate($im, 255, 255, 255);
		$fg = imagecolorallocate($im, 190, 0, 0);
		imagefill($im, 0, 0, $bg);

		$lines = explode("\n", wordwrap($text, 50, "\n"));
		$line_height = 20; // imagestring font 5
		$y = max(10, (int)round((336 - count($lines) * $line_height) / 2));
		foreach ($lines as $line) {
			$x = max(10, (int)round((528 - strlen($line) * 9) / 2)); // font 5 is ~9px per char
			imagestring($im, 5, $x, $y, $line, $fg);
			$y += $line_height;
		}

		header('Content-Type: image/jpeg');
		header('Cache-Control: no-store');
		imagejpeg($im, null, 90);
		imagedestroy($im);
	}

	function bulk_download_image($id) {
		if (!$this->user_model->authorize(2)) {
			$this->session->set_flashdata('error', __("You're not allowed to do that!"));
			redirect('dashboard');
		}
		$this->load->model('Eqsl_images');

		$this->load->model('logbook_model');
		$qso_query = $this->logbook_model->get_qso($id);
		$qso = $qso_query->row();
		$qso_timestamp = strtotime($qso->COL_TIME_ON);
		$callsign = $qso->COL_CALL;
		$band = $qso->COL_BAND;
		$mode = $qso->COL_MODE;
		$year = date('Y', $qso_timestamp);
		$month = date('m', $qso_timestamp);
		$day = date('d', $qso_timestamp);
		$hour = date('H', $qso_timestamp);
		$minute = date('i', $qso_timestamp);

		$query = $this->user_model->get_by_id($this->session->userdata('user_id'));
		$q = $query->row();
		$username = $qso->COL_STATION_CALLSIGN;
		$password = $q->user_eqsl_password;
		$error = '';

		$image_url = $this->electronicqsl->card_image($username, urlencode($password), $callsign, $band, $mode, $year, $month, $day, $hour, $minute);
		$file = file_get_contents($image_url, true);
		if (strpos($file, 'Error') !== false) {
			$error = rtrim(preg_replace('/^\s*Error: /', '', $file));
			return $error;
		}

		$dom = new domDocument;
		$dom->loadHTML($file);
		$dom->preserveWhiteSpace = false;
		$images = $dom->getElementsByTagName('img');

		if (!isset($images) || count($images) == 0) {
			$h3 = $dom->getElementsByTagName('h3');
			if (isset($h3)) {
				$error = $h3->item(0)->nodeValue;
			} else {
				$error = "Rate Limited";
			}
			return $error;
		}

		session_write_close();
		foreach ($images as $image) {
			$content = file_get_contents("https://www.eqsl.cc" . $image->getAttribute('src'));
			if ($content === false) {
				$error = "No response";
				return $error;
			}
			$filename = uniqid() . '.jpg';
			if ($this->Eqsl_images->get_image($id) == "No Image") {
				$eqsl_path = $this->paths->getUserdataPath('eqsl_card', 'p');
				$this->load->library('upload_guard');
				if (!$this->upload_guard->has_free_space($eqsl_path, strlen($content))) {
					$error = __('Not enough free disk space to store the eQSL card');
					return $error;
				}
				if (file_put_contents($eqsl_path . '/' . $filename, $content) !== false) {
					$this->Eqsl_images->save_image($id, $filename);
				}
			}
		}
	}

	public function tools() {
		// Check logged in
		if (!$this->user_model->authorize(2) || !clubaccess_check(9)) {
			$this->session->set_flashdata('error', __("You're not allowed to do that!"));
			redirect('dashboard');
		}

		$data['page_title'] = __("eQSL Tools");

		// Load frontend
		$this->load->view('interface_assets/header', $data);
		$this->load->view('eqsl/tools');
		$this->load->view('interface_assets/footer');
	}

	public function download() {
		// Check logged in
		if (!$this->user_model->authorize(2) || !clubaccess_check(9)) {
			$this->session->set_flashdata('error', __("You're not allowed to do that!"));
			redirect('dashboard');
		}
		$errors = 0;
		$this->load->library('electronicqsl');

		if ($this->input->post('eqsldownload') == 'download' && $this->config->item('enable_eqsl_massdownload')) {
			ini_set('memory_limit', '-1');
			set_time_limit(0);

			// Use new parallel library
			$this->load->library('EqslBulkDownloader');
			$this->load->model('eqslmethods_model');

			// Get and limit QSOs to 50
			$qsos = $this->eqslmethods_model->eqsl_not_yet_downloaded()->result_array();
			if (count($qsos) > 150) {
				$qsos = array_slice($qsos, 0, 150);
				$this->session->set_flashdata('warning', __('Limited to first 150 QSOs for this request. Please run again.'));
			}

			// Execute parallel download
			$results = $this->eqslbulkdownloader->downloadBatch($qsos);
			$data['eqsl_results'] = $results['errors'];
			$data['eqsl_stats'] = __("Successfully downloaded: ") . $results['success_count'] . __(" / Errors: ") . $results['error_count'];
			$data['page_title'] = "eQSL Download Information";

			// Check for rate limit
			if ($results['error_count'] > 0) {
				foreach ($results['errors'] as $err) {
					if ($err['status'] === 'Rate Limited') {
						$this->session->set_flashdata('warning', __('eQSL rate limit reached. Please wait before running again.'));
						break;
					}
				}
			}

			$this->load->view('interface_assets/header', $data);
			$this->load->view('eqsl/result');
			$this->load->view('interface_assets/footer');

		} else {

			$data['page_title'] = __("eQSL Card Image Download");
			$this->load->model('eqslmethods_model');

			$data['custom_date_format'] = $this->session->userdata('user_date_format');
			$data['qslsnotdownloaded'] = $this->eqslmethods_model->eqsl_not_yet_downloaded();

			$this->load->view('interface_assets/header', $data);
			$this->load->view('eqsl/download');
			$this->load->view('interface_assets/footer');
		}
	}

	public function mark_all_sent() {
		// Check logged in
		if (!$this->user_model->authorize(2) || !clubaccess_check(9)) {
			$this->session->set_flashdata('error', __("You're not allowed to do that!"));
			redirect('dashboard');
		}

		// mark all eqsls as sent
		$this->load->model('eqslmethods_model');
		$this->eqslmethods_model->mark_all_as_sent();

		$this->session->set_flashdata('success', __("All eQSLs marked as uploaded"));

		redirect('eqsl/tools');
	}

	/*
	 * Used for CRON job
	 */
	public function sync() {
		$this->load->helper('cronauth');
		if (!cronauth_allowed(3)) {
			// return a 403
			$this->output->set_status_header(403);
			exit();
		}
		// set the last run in cron table for the correct cron id
		$this->load->model('cron_model');
		$this->cron_model->set_last_run($this->router->class . '_' . $this->router->method);

		$this->load->model('eqslmethods_model');
		$this->eqslmethods_model->sync();
	}
} // end class
