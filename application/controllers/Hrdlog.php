<?php if (!defined('BASEPATH')) exit('No direct script access allowed');

/*
	Controller to interact with the hrdlog.net API
*/

class Hrdlog extends CI_Controller {

    /*
     * Upload QSO to hrdlog.net
     * When called from the url wavelog/hrdlog/upload, the function loops through all station_id's with a hrdlog code defined.
     * All QSOs not previously uploaded, will then be uploaded, one at a time
     */

	function __construct() {
		parent::__construct();

		if (MAINTENANCE_MODE && $this->session->userdata('user_id') == '') {
			echo __("Maintenance Mode is active. Try again later.")."\n";
			redirect('user/login');
		}
	}

    public function upload() {
		$this->load->helper('cronauth');
		if (!cronauth_allowed(3)) {
			// return a 403
			$this->output->set_status_header(403);
			exit();
		}
		$this->load->model('Hrdlog_model');
		$this->Hrdlog_model->upload();
        
    }

    /*
     * Used for displaying the uid for manually selecting log for upload to hrdlog
     */
    public function export() {
		if(!$this->user_model->authorize(2) || !clubaccess_check(9)) { $this->session->set_flashdata('error', __("You're not allowed to do that!")); redirect('dashboard'); }

        $this->load->model('stations');

        $data['page_title'] = "HRDlog.net Logbook";

        $data['station_profiles'] = $this->stations->all_of_user();
        $data['station_profile'] = $this->stations->stations_with_hrdlog_code();

        $this->load->view('interface_assets/header', $data);
        $this->load->view('hrdlog/export');
        $this->load->view('interface_assets/footer');
    }

    /*
     * Used for ajax-function when selecting log for upload to hrdlog
     */
    public function upload_station() {
		if(!$this->user_model->authorize(2) || !clubaccess_check(9)) { $this->session->set_flashdata('error', __("You're not allowed to do that!")); redirect('dashboard'); }

	    if (!($this->config->item('disable_manual_hrdlog'))) {
			$this->load->model('stations');
			$this->load->model('Hrdlog_model');
			
		    $this->Hrdlog_model->setOptions();

		    $postData = $this->input->post();
			if (!$this->stations->check_station_is_accessible($postData['station_id'] ?? 0)) {
				return;
			}

		    $this->load->model('logbook_model');

			//checks for credentials. Returns "false" if credentials are there, but upload was disabled
		    $result = $this->logbook_model->exists_hrdlog_credentials($postData['station_id']);

			//check for credential errors before accessing them
			if($result == false){
				$data['status'] = 'Credential_Error';
			    $data['infomessage'] = __("HRD Log upload for this station is disabled.");
			    $data['errormessages'] = array(__("HRD Log upload for this station is disabled."));
			    echo json_encode($data);
				return;
			}

			//read hrd credentials
		    $hrdlog_username = $result->hrdlog_username;
		    $hrdlog_code = $result->hrdlog_code;

			//set header
			header('Content-type: application/json');
		    
			//perform upload
			$result = $this->Hrdlog_model->mass_upload_qsos($postData['station_id'], $hrdlog_username, $hrdlog_code);
		    
			//return success
			if ($result['status'] == 'OK') {
			    $stationinfo = $this->stations->stations_with_hrdlog_code();
			    $info = $stationinfo->result();

			    $data['status'] = 'OK';
			    $data['info'] = $info;
			    $data['infomessage'] =  sprintf(_ngettext("%d QSO is now uploaded to HRDlog", "%d QSOs are now uploaded to HRDlog", $result['count']), $result['count']);
			    $data['errormessages'] = $result['errormessages'];
			    echo json_encode($data);
		    } else {
			    $data['status'] = 'Error';
			    $data['info'] = __("No QSOs found to upload.");
			    $data['errormessages'] = $result['errormessages'];
			    echo json_encode($data);
		    }
	    } else {
		    redirect('dashboard');
	    }
    }

    public function mark_hrdlog() {
		if(!$this->user_model->authorize(2) || !clubaccess_check(9)) { $this->session->set_flashdata('error', __("You're not allowed to do that!")); redirect('dashboard'); }

	    // As far as i did research, this one is ONLY Called by "Mark-QSO" at the UI
	    $this->load->model('hrdlog_model');
	    $this->load->model('stations');
	    $station_id = $this->security->xss_clean($this->input->post('station_profile'));

	    $data['qsos']=[];
	    if ($this->stations->check_station_is_accessible($station_id)) {	// Hard Exit if station_profile not accessible
		    $data['qsos']=$this->hrdlog_model->mass_mark_hrdlog_sent($station_id,$this->security->xss_clean($this->input->post('from')),$this->security->xss_clean($this->input->post('to')));
	    }
	    $this->load->view('interface_assets/header', $data);
	    $this->load->view('hrdlog/mark_hrdlog', $data);
	    $this->load->view('interface_assets/footer');
    }
}
