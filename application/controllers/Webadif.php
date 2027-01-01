<?php if ( ! defined('BASEPATH')) exit('No direct script access allowed');

/*	Controller to interact with the webADIF API */
class Webadif extends CI_Controller {

	function __construct() {
		parent::__construct();

		if (!$this->user_model->authorize(2)) {
			$this->session->set_flashdata('error', __("You're not allowed to do that!"));
			redirect('dashboard');
		}
	}

	/*
	 * Upload QSO to webADIF
	 * When called from the url wavelog/webadif/upload, the function loops through all station_id's with a webADIF
	 * api key defined.
	 * All QSOs not previously uploaded, will then be uploaded, one at a time
	 */
	public function upload() {
		$this->setOptions();

		$this->load->model('logbook_model');

		$station_ids = $this->logbook_model->get_station_id_with_webadif_api();

		if ($station_ids) {
			foreach ($station_ids as $station) {
				$webadif_api_key = $station->webadifapikey;
				$webadif_api_url = $station->webadifapiurl;
				if ($this->mass_upload_qsos($station->station_id, $webadif_api_key, $webadif_api_url, true)) {	// When called via cron it is trusted
					echo "QSOs have been uploaded to QO-100 Dx Club.";
					log_message('info', 'QSOs have been uploaded to QO-100 Dx Club.');
				} else {
					echo "No QSOs found for upload.";
					log_message('info', 'No QSOs found for upload.');
				}
			}
		} else {
			echo "No station profiles with a QO-100 Dx Club API Key found.";
			log_message('error', "No station profiles with a QO-100 Dx Club API Key found.");
		}
	}

	function setOptions() {
		$this->config->load('config');
		ini_set('memory_limit', '-1');
		ini_set('display_errors', 1);
		ini_set('display_startup_errors', 1);
		error_reporting(E_ALL);
	}

	/*
	 * Function gets all QSOs from given station_id, that are not previously uploaded to webADIF consumer.
	 * Adif is build for each qso, and then uploaded, one at a time
	 */
	private function mass_upload_qsos($station_id, $webadif_api_key, $webadif_api_url, $trusted = false) {
		$i = 0;
		$data['qsos'] = $this->logbook_model->get_webadif_qsos($station_id, null, null, $trusted);
		$errormessages=array();

		if (!$this->load->is_loaded('AdifHelper')) {
			$this->load->library('AdifHelper');
		}

		if ($data['qsos']) {
			foreach ($data['qsos']->result() as $qso) {
				$adif = $this->adifhelper->getAdifLine($qso);
				$result = $this->logbook_model->push_qso_to_webadif($webadif_api_url, $webadif_api_key, $adif);

				if (($result['status'] ?? '') == 'OK') {
					$this->logbook_model->mark_webadif_qsos_sent([$qso->COL_PRIMARY_KEY]);
					$i++;
				} else {
					$reason = $result['message'] ?? 'unknown error';
					if (($result['status'] ?? '') == 'error') {
						$this->logbook_model->mark_webadif_qsos_failed([$qso->COL_PRIMARY_KEY], $reason);
					}
					$errorMessage = 'QO-100 Dx Club upload failed for qso: Call: ' . $qso->COL_CALL . ' Band: ' . $qso->COL_BAND . ' Mode: ' . $qso->COL_MODE . ' Time: ' . $qso->COL_TIME_ON . ' Reason: ' . $reason;
					log_message('error', $errorMessage);
					$errormessages[] = $errorMessage;
				}
			}
			$result=[];
			$result['status'] = 'OK';
			$result['count'] = $i;
			$result['errormessages'] = $errormessages;
			return $result;
		} else {
			$result=[];
			$result['status'] = 'Error';
			$result['count'] = $i;
			$result['errormessages'] = $errormessages;
			return $result;
		}
	}

	/*
	 * Used for displaying the uid for manually selecting log for upload to webADIF consumer
	 */
	public function export() {
		if(!$this->user_model->authorize(2) || !clubaccess_check(9)) { $this->session->set_flashdata('error', __("You're not allowed to do that!")); redirect('dashboard'); }

		$this->load->model('stations');
		$this->load->model('logbook_model');

		$data['page_title'] = __("QO-100 Dx Club Upload");

		$data['station_profiles'] = $this->stations->stations_with_webadif_api_key();
		$data['station_profile'] = $this->stations->stations_with_webadif_api_key();

		$data['rejected_qsos'] = [];
		foreach ($data['station_profiles']->result() as $station) {
			$rejected = $this->logbook_model->get_webadif_rejected_qsos($station->station_id);
			if ($rejected) {
				$data['rejected_qsos'][$station->station_id] = $rejected;
			}
		}

		$this->load->view('interface_assets/header', $data);
		$this->load->view('webadif/export', $data);
		$this->load->view('interface_assets/footer', $data);
	}

	/*
	 * Used for ajax-function when selecting log for upload to webADIF consumer
	 */
	public function upload_station() {
		if(!$this->user_model->authorize(2) || !clubaccess_check(9)) { $this->session->set_flashdata('error', __("You're not allowed to do that!")); redirect('dashboard'); }

		$this->setOptions();
		$postData = $this->input->post();
		$this->load->model('stations');
		if (!$this->stations->check_station_is_accessible($postData['station_id'])) {
			return;
		}

		$this->load->model('logbook_model');
		$result = $this->logbook_model->exists_webadif_api_key($postData['station_id']);
		$webadif_api_key = $result->webadifapikey;
		$webadif_api_url = $result->webadifapiurl;
		header('Content-type: application/json');
		$result = $this->mass_upload_qsos($postData['station_id'], $webadif_api_key, $webadif_api_url);
		$rejected_html = '';
		$rejected = $this->logbook_model->get_webadif_rejected_qsos($postData['station_id']);
		if ($rejected) {
			$station_info = $this->stations->profile($postData['station_id'])->row();
			$rejected_html = $this->load->view('webadif/rejected', ['station' => $station_info, 'rejected' => $rejected], TRUE);
		}
		if ($result['status'] == 'OK') {
			$stationinfo = $this->stations->stations_with_webadif_api_key();
			$info = $stationinfo->result();

			$data['status'] = 'OK';
			$data['info'] = $info;
			$data['infomessage'] = $result['count'] . " QSOs are now uploaded to QO-100 Dx Club";
			$data['errormessages'] = $result['errormessages'];
			$data['rejected_html'] = $rejected_html;
			echo json_encode($data);
		} else {
			$data['status'] = 'Error';
			$data['info'] = 'Error: No QSOs found to upload.';
			$data['errormessages'] = $result['errormessages'];
			$data['rejected_html'] = $rejected_html;
			echo json_encode($data);
		}
	}

	/*
	 * Used for ajax-function to reset QSOs that were rejected by the webADIF consumer.
	 * The rejection markers are deleted, so the next upload picks the QSOs up again.
	 */
	public function reset_rejected() {
		if(!$this->user_model->authorize(2) || !clubaccess_check(9)) { $this->session->set_flashdata('error', __("You're not allowed to do that!")); redirect('dashboard'); }

		$postData = $this->input->post();
		$this->load->model('stations');
		if (!isset($postData['station_id']) || !$this->stations->check_station_is_accessible($postData['station_id'])) {
			return;
		}

		$this->load->model('logbook_model');
		$this->logbook_model->reset_webadif_rejected_qsos($postData['station_id']);

		header('Content-type: application/json');
		echo json_encode(['status' => 'OK', 'message' => __("Rejected QSOs were reset. They will be picked up again by the next upload.")]);
	}

	public function mark_webadif() {
		if(!$this->user_model->authorize(2) || !clubaccess_check(9)) { $this->session->set_flashdata('error', __("You're not allowed to do that!")); redirect('dashboard'); }

		// Set memory limit to unlimited to allow heavy usage
		ini_set('memory_limit', '-1');
		$data['page_title'] = __("QO-100 Dx Club Upload");

		$station_id = $this->security->xss_clean($this->input->post('station_profile'));
		$from = $this->security->xss_clean($this->input->post('from'));
		$to = $this->security->xss_clean($this->input->post('to'));

		$this->load->model('logbook_model');

		$data['qsos'] = $this->logbook_model->get_webadif_qsos(
			$station_id,
			$from,
			$to
		);

		if ($data['qsos']!==null) {
			$qsoIDs=[];
			foreach ($data['qsos']->result() as $qso) {
				$qsoIDs[]=$qso->COL_PRIMARY_KEY;
			}
			$batchSize = 500;
			while ($qsoIDs !== []) {
				$slice = array_slice($qsoIDs, 0, $batchSize);
				$qsoIDs = array_slice($qsoIDs, $batchSize);
				$this->logbook_model->mark_webadif_qsos_sent($slice);
			}
		}

		$this->load->view('interface_assets/header', $data);
		$this->load->view('webadif/mark_webadif', $data);
		$this->load->view('interface_assets/footer');
	}
}
