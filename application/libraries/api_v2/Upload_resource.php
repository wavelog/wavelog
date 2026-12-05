<?php

if (!defined('BASEPATH')) exit('No direct script access allowed');

require_once __DIR__ . '/Api_v2_resource.php';

/**
 * API v2 - Upload resource
 *
 * Uploads the token owner's QSOs that are still waiting for Club Log,
 * HRDLog.net or eQSL, with the same model functions as the manual upload
 * pages and the cron jobs. As in the UI, disable_manual_<service> turns a
 * service off. On top of that, a service is contacted at most once per
 * api_upload_cooldown minutes per user, however often the API is called.
 *
 * Route:  /api/v2/upload
 * Scope:  upload:write
 */
class Upload_resource extends Api_v2_resource {

	/** Token scope of this resource (see Api_v2_resource::required_scope()). */
	protected $scope = 'upload';

	/** Supported services, in upload order. eQSL works per account. */
	const SERVICES = ['clublog', 'hrdlog', 'eqsl'];

	/** At most this many error messages per upload go into a response. */
	const MAX_ERRORS = 20;

	/** Default of the api_upload_cooldown config item, in minutes. */
	const DEFAULT_COOLDOWN = 15;

	/** Registry label for this resource's scope (see scope_definitions()). */
	protected static function scope_labels() {
		return ['write' => __('Upload QSOs to online logbooks')];
	}

	/**
	 * Inside a clubstation the upload pages take officer level, so a member
	 * below that would get a token that can only ever answer 403.
	 */
	public static function is_grantable() {
		return clubaccess_check(9);
	}

	/**
	 * POST /api/v2/upload
	 * Body (optional): "services", a list out of clublog, hrdlog, eqsl
	 * (default: all). Club Log and HRDLog cover all station locations of
	 * the owner, eQSL the whole account.
	 */
	public function create() {
		$this->require_write();
		$this->require_club_level(9);

		$services = $this->requested_services($this->body()['services'] ?? null);
		$user = $this->owner();
		$stations = $this->CI->stations->all_of_user($this->user_id())->result();
		$cooldown = 60 * (int) ($this->CI->config->item('api_upload_cooldown') ?? self::DEFAULT_COOLDOWN);
		$this->CI->load->is_loaded('cache') ?: $this->CI->load->driver('cache', [
			'adapter' => $this->CI->config->item('cache_adapter') ?? 'file',
			'backup' => $this->CI->config->item('cache_backup') ?? 'file',
			'key_prefix' => $this->CI->config->item('cache_key_prefix') ?? ''
		]);

		$results = [];
		foreach ($services as $service) {
			if ($this->CI->config->item('disable_manual_' . $service)) {
				$results[] = ['service' => $service, 'status' => 'disabled'];
				continue;
			}
			if ($service === 'eqsl') {
				$targets = $this->configured($service, null, $user) ? [null] : [];
			} else {
				$targets = array_values(array_filter($stations, function ($station) use ($service, $user) {
					return $this->configured($service, $station, $user);
				}));
			}
			if (empty($targets)) {
				$results[] = ['service' => $service, 'status' => 'not_configured'];
				continue;
			}

			$pending = array_map(function ($station) use ($service, $user) {
				return $this->pending($service, $station, $user);
			}, $targets);
			$key = 'api_v2_upload_' . $service . '_' . $user->user_id;
			$last = $this->CI->cache->get($key);
			if (array_sum($pending) > 0 && $cooldown > 0 && $last !== false && time() - $last < $cooldown) {
				$results[] = ['service' => $service, 'status' => 'cooldown', 'pending' => array_sum($pending), 'retry_after' => $cooldown - (time() - $last)];
				continue;
			}
			// The cooldown starts only when something is sent, and before the
			// upload, so that a call made while it is running is held back.
			if (array_sum($pending) > 0 && $cooldown > 0) {
				$this->CI->cache->save($key, time(), $cooldown);
			}
			foreach ($targets as $i => $station) {
				$results[] = $this->run($service, $station, $user, $pending[$i]);
			}
		}

		$this->CI->api_v2_response->respond(['results' => $results]);
	}

	/**
	 * Uploads one service for one station (or the account for eQSL) and
	 * reports the queue before and after.
	 *
	 * @param object|null $station station_profile row, null for eQSL.
	 * @param int         $before  QSOs in the queue before the upload.
	 * @return array Result entry for the response.
	 */
	protected function run($service, $station, $user, $before) {
		$result = ['service' => $service];
		if ($station === null) {
			$result['scope'] = 'account';
		} else {
			$result['station_profile_id'] = (int) $station->station_id;
		}

		$errors = [];
		if ($before > 0) {
			// The Club Log upload turns display_errors on, so a PHP warning
			// would end up in the JSON. Drop any output, restore the settings.
			$display_errors = ini_get('display_errors');
			$error_reporting = error_reporting();
			ob_start();
			try {
				$errors = $this->upload($service, $station, $user);
			} catch (\Throwable $e) {
				log_message('error', 'API v2 upload to ' . $service . ' failed: ' . $e->getMessage());
				$errors = ['Upload failed, see the Wavelog log'];
			} finally {
				ob_end_clean();
				ini_set('display_errors', $display_errors);
				error_reporting($error_reporting);
			}
		}
		$after = ($before > 0) ? $this->pending($service, $station, $user) : 0;

		$errors = array_values(array_filter(array_map(function ($m) {
			return trim(preg_replace('/\s+/', ' ', strip_tags((string) $m)));
		}, $errors)));

		$result['status']         = empty($errors) ? 'ok' : 'error';
		$result['pending_before'] = $before;
		$result['pending_after']  = $after;
		$result['errors']         = array_slice($errors, 0, self::MAX_ERRORS);
		return $result;
	}

	/**
	 * Calls the existing upload function of a service.
	 *
	 * @return string[] Error messages reported by the upload, if any.
	 */
	protected function upload($service, $station, $user) {
		switch ($service) {
			case 'clublog':
				$this->CI->load->model('clublog_model');
				$message = $this->CI->clublog_model->uploadUser($user->user_id, $user->user_clublog_name, $user->user_clublog_password, $station->station_id);
				// Club Log only reports a text; it is an error if QSOs are left.
				return ($this->pending($service, $station, $user) > 0) ? [$message] : [];
			case 'hrdlog':
				$this->CI->load->model('hrdlog_model');
				$r = $this->CI->hrdlog_model->mass_upload_qsos($station->station_id, $station->hrdlog_username, $station->hrdlog_code);
				return $r['errormessages'] ?? [];
			case 'eqsl':
				$this->CI->load->model('eqslmethods_model');
				$this->CI->eqslmethods_model->uploadUser($user->user_id, $user->user_eqsl_name, $user->user_eqsl_password);
				// eQSL only logs its errors; it is an error if QSOs are left.
				return ($this->pending($service, $station, $user) > 0) ? ['QSOs left in the eQSL queue, see the Wavelog log'] : [];
		}
		return [];
	}

	/**
	 * Number of QSOs in the upload queue of a service, read with the same
	 * query the upload itself uses.
	 */
	protected function pending($service, $station, $user) {
		switch ($service) {
			case 'clublog':
				$this->CI->load->model('clublog_model');
				$query = $this->CI->clublog_model->get_clublog_qsos($station->station_id);
				break;
			case 'hrdlog':
				$this->CI->load->model('logbook_model');
				$query = $this->CI->logbook_model->get_hrdlog_qsos($station->station_id);
				break;
			case 'eqsl':
				$this->CI->load->model('eqslmethods_model');
				$query = $this->CI->eqslmethods_model->eqsl_not_yet_sent($user->user_id);
				break;
			default:
				return 0;
		}
		return $query ? (int) $query->num_rows() : 0;
	}

	/**
	 * Whether a service is set up for the owner (and the station location),
	 * with the conditions the cron jobs and upload pages use.
	 */
	protected function configured($service, $station, $user) {
		switch ($service) {
			case 'clublog':
				return ($user->user_clublog_name ?? '') != '' && ($user->user_clublog_password ?? '') != '' && $station->clublogignore == 0;
			case 'hrdlog':
				return ($station->hrdlog_username ?? '') != '' && ($station->hrdlog_code ?? '') != '' && $station->hrdlogrealtime >= 0;
			case 'eqsl':
				return ($user->user_eqsl_name ?? '') != '' && ($user->user_eqsl_password ?? '') != '';
		}
		return false;
	}

	/** The users row of the token owner. */
	protected function owner() {
		$query = $this->CI->user_model->get_by_id($this->user_id());
		if ($query === null || $query->num_rows() < 1) {
			throw new Api_v2_exception('not_found', 'Token owner not found', 404);
		}
		return $query->row();
	}

	/**
	 * Validates the "services" body field.
	 *
	 * @param mixed $services List of service names, or null for all.
	 * @return string[]
	 */
	protected function requested_services($services) {
		if ($services === null) {
			return self::SERVICES;
		}
		if (!is_array($services) || empty($services) || array_keys($services) !== range(0, count($services) - 1)) {
			throw new Api_v2_exception('validation_error', '"services" must be a non-empty array of service names', 400, ['allowed' => self::SERVICES]);
		}
		$services = array_map(function ($s) { return strtolower(trim((string) $s)); }, $services);
		$unknown = array_values(array_diff($services, self::SERVICES));
		if (!empty($unknown)) {
			throw new Api_v2_exception('validation_error', 'Unknown service(s): ' . implode(', ', $unknown), 400, ['unknown' => $unknown, 'allowed' => self::SERVICES]);
		}
		return array_values(array_intersect(self::SERVICES, $services));
	}
}
