<?php if ( ! defined('BASEPATH')) exit('No direct script access allowed');

/*
	Controls the interaction with the unauthenticated HamDB Callbook API.
	Ref.: https://hamdb.org/api
*/

class Hamdb {

	public $callbookname = 'HamDB';

	/**
	 * @param string $callsign Callsign to look up
	 * @param bool $use_fullname Include the surname in the name field
	 * @param bool $reduced Omit location data when retrying a portable callsign
	 * @return array Callbook data with 'source' and optional 'error' key
	 */
	public function search($callsign, $use_fullname = false, $reduced = false) {
		$data = ['source' => $this->sourcename()];
		$ci = & get_instance();

		$ch = curl_init();
		curl_setopt($ch, CURLOPT_URL, 'https://api.hamdb.org/' . rawurlencode($callsign) . '/json/wavelog');
		curl_setopt($ch, CURLOPT_HEADER, false);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
		curl_setopt($ch, CURLOPT_TIMEOUT, 10);
		curl_setopt($ch, CURLOPT_USERAGENT, 'Wavelog/' . $ci->optionslib->get_option('version'));
		$body = curl_exec($ch);
		$httpcode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$curl_error = curl_error($ch);

		if ($body === false || $httpcode != 200) {
			log_message('error', 'HamDB search for ' . $callsign . ' failed: HTTP ' . $httpcode . ' ' . $curl_error);
			$data['error'] = 'Problems with hamdb.org communication';
			return $data;
		}

		$response = json_decode($body, true);
		$status = $response['hamdb']['messages']['status'] ?? null;
		if ($status === 'NOT_FOUND') {
			$data['error'] = 'Callsign not found';
			return $data;
		}

		$record = $response['hamdb']['callsign'] ?? null;
		if ($status !== 'OK' || !is_array($record) || !is_string($record['call'] ?? null) || trim($record['call']) === '') {
			log_message('error', 'HamDB search for ' . $callsign . ': invalid response');
			$data['error'] = 'Invalid HamDB response';
			return $data;
		}

		$fields = [
			'callsign' => 'call', 'fname' => 'fname', 'name_last' => 'name',
			'addr1' => 'addr1', 'addr2' => 'addr2', 'state' => 'state',
			'zip' => 'zip', 'country' => 'country', 'lat' => 'lat', 'lon' => 'lon',
			'grid' => 'grid', 'class' => 'class', 'expdate' => 'expires', 'status' => 'status'
		];
		foreach ($fields as $field => $key) {
			$value = $record[$key] ?? '';
			if (!is_string($value)) {
				log_message('error', 'HamDB search for ' . $callsign . ': invalid field ' . $key);
				return ['source' => $this->sourcename(), 'error' => 'Invalid HamDB response'];
			}
			$data[$field] = in_array(strtoupper($value), ['UNKNOWN', 'NOT_FOUND']) ? '' : $value;
		}

		$data['name'] = $use_fullname === true ? trim($data['fname'] . ' ' . $data['name_last']) : $data['fname'];
		if ($data['name'] === '') {
			// Club records and some registries only supply a single name field.
			$data['name'] = $data['name_last'];
		}
		$data['gridsquare'] = $data['grid'];
		$data['city'] = $data['addr2'];
		$data['long'] = $data['lon'];

		if ($reduced === true) {
			foreach (['addr1', 'addr2', 'state', 'zip', 'country', 'lat', 'lon', 'long', 'grid', 'gridsquare', 'city'] as $field) {
				$data[$field] = '';
			}
		}

		return $data;
	}

	public function sourcename() {
		return $this->callbookname;
	}

}
