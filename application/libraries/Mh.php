<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once ('./src/phpMQTT.php');

class Mh {
	private $ci;
	private $mqsettings;
	private $mqtt;

	public function __construct() {
		$this->ci = & get_instance();
		$this->mqsettings['server']=($this->ci->config->item('mqtt_server') ?? '');
		$this->mqsettings['port']=($this->ci->config->item('mqtt_port') ?? 1883);
		$this->mqsettings['user']=($this->ci->config->item('mqtt_username') ?? null);
		$this->mqsettings['pass']=($this->ci->config->item('mqtt_password') ?? null);
		$this->mqsettings['prefix']=($this->ci->config->item('mqtt_prefix') ?? 'wavelog/');
	}

	public function connect() {
		$server = $this->mqsettings['server'];
		$port = $this->mqsettings['port'];
		$clientId = uniqid('wl_'); 

		if ($this->mqsettings['server'] != '') {
			try {
				$this->mqtt = @new Wavelog\phpMQTT($server, $port, $clientId);

				if (!@$this->mqtt->connect(true, NULL, $this->mqsettings['user'],$this->mqsettings['pass'])) {
					throw new Exception('Failed to connect to MQTT broker');
				}
				register_shutdown_function([$this, 'disconnect']);
				return true;
			} catch (Exception $e) {
				log_message('error','Error while trying to connect to MQTT: '.$e->getMessage());
				$this->mqtt=false;
				$this->mqsettings['server'] = '';	// broker down: no retry within this request
			}
		}
	}

	public function disconnect() {
		if ($this->mqtt) {
			log_message('debug', 'disconnect from MQTT broker');
			$this->mqtt->close();
		}
	}

	public function wl_event($topic, $message) {
		if ($this->mqsettings['server'] != '') {
			if (!($this->mqtt)) {
				$this->connect();
			}
			if ($this->mqtt) {	// Failsafe. Check if REALLY connected before trying to puv
				log_message('debug', 'published '.$this->mqsettings['prefix'].$topic.' -> '.$message.' to MQTT broker');
				$this->publish($this->mqsettings['prefix'].$topic, $message);
			}
		}
	}

	/**
	 * Publish qso/{action}/{user_id}, one message per QSO. No-op unless mqtt_server is set.
	 * Payload = the QSO's own table row (COL_*, station_id, last_modified) plus user_id and
	 * user_name of the station owner. Only QSO-table columns on purpose: station_profile and
	 * users carry service credentials. Rows must still exist, so call it before a delete.
	 *
	 * Ids are scoped to the station owner the same way the batch SQL is: the session user,
	 * or $user_id for sessionless (API) callers. Foreign ids therefore publish nothing.
	 *
	 * @param string   $action  Topic segment, 'edited' or 'deleted'
	 * @param array    $ids     COL_PRIMARY_KEYs, non-empty
	 * @param int|null $user_id Station owner whose QSOs may be published; null = session user
	 * @return void
	 */
	public function qso_event($action, $ids, $user_id = null) {
		if ($this->mqsettings['server'] == '' || !$ids) return;
		$owners = [];
		$sql = 'SELECT t.* FROM ' . $this->ci->config->item('table_name') . ' t'
			. ' JOIN station_profile s ON s.station_id = t.station_id WHERE s.user_id = ? AND t.COL_PRIMARY_KEY IN ?';
		$rows = $this->ci->db->query($sql, [$user_id ?? $this->ci->session->userdata('user_id'), $ids])->result();
		foreach ($rows as $row) {
			$owners[$row->station_id] ??= $this->ci->stations->get_user_from_station($row->station_id);
			$row->user_id = $owners[$row->station_id]->user_id ?? '';
			$row->user_name = $owners[$row->station_id]->user_name ?? '';
			$this->wl_event('qso/' . $action . '/' . $row->user_id, json_encode($row));
		}
	}

	private function publish($topic, $message) {
		if ($this->mqtt) {
			$this->mqtt->publish($topic, $message, 0);
		} else {
			log_message('error', 'Cannot publish message: MQTT connection not established');
		}
	}
}
