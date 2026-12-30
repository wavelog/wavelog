<?php

if (!defined('BASEPATH')) exit('No direct script access allowed');

require_once __DIR__ . '/Api_v2_resource.php';

/**
 * API v2 - Upload resource
 *
 * Uploads the QSOs of one station location of the token owner that are still
 * waiting for Club Log, HRDLog.net or eQSL, with the same model functions as
 * the manual upload pages and the cron jobs. As in the UI, disable_manual_<service>
 * turns a service off. On top of that, a service is contacted at most once per
 * api_upload_cooldown minutes per user, however often the API is called.
 *
 * Route:  /api/v2/upload
 * Scope:  upload:write
 */
class Upload_resource extends Api_v2_resource {

	/** Token scope of this resource (see Api_v2_resource::required_scope()). */
	protected $scope = 'upload';

	/** Supported services, in upload order. */
	const SERVICES = ['clublog', 'hrdlog', 'eqsl'];

	/** At most this many error messages per upload go into a response. */
	const MAX_ERRORS = 20;

	/** Default of the api_upload_cooldown config item, in minutes. */
	const DEFAULT_COOLDOWN = 15;

	/** Cache key held while a Club Log upload through the API runs (see clublog_busy()). */
	const CLUBLOG_LOCK = 'api_v2_upload_clublog';

	/** retry_after while Club Log is busy, in seconds. */
	const CLUBLOG_RETRY = 60;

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
	 * Body: "station_profile_id" (a station location of the token owner) and
	 * "services", a list out of clublog, hrdlog, eqsl.
	 */
	public function create() {
		$this->require_write();
		$this->require_club_level(9);

		$body = $this->body();
		$services = $this->requested_services($body['services'] ?? null);
		$station = $this->target_station($body['station_profile_id'] ?? null);
		$user = $this->owner();
		$cooldown = 60 * (int) ($this->CI->config->item('api_upload_cooldown') ?? self::DEFAULT_COOLDOWN);
		$this->CI->load->is_loaded('cache') ?: $this->CI->load->driver('cache', [
			'adapter' => $this->CI->config->item('cache_adapter') ?? 'file',
			'backup' => $this->CI->config->item('cache_backup') ?? 'file',
			'key_prefix' => $this->CI->config->item('cache_key_prefix') ?? ''
		]);

		$results = [];
		foreach ($services as $service) {
			$result = ['service' => $service];
			if ($this->CI->config->item('disable_manual_' . $service)) {
				$results[] = $result + ['status' => 'disabled'];
				continue;
			}
			if (!$this->configured($service, $station, $user)) {
				$results[] = $result + ['status' => 'not_configured'];
				continue;
			}

			$queue = $this->queue($service, $station, $user);
			$before = count($queue);
			$key = 'api_v2_upload_' . $service . '_' . $user->user_id;
			$last = $this->CI->cache->get($key);
			if ($before > 0 && $cooldown > 0 && $last !== false && time() - $last < $cooldown) {
				$results[] = $result + ['status' => 'cooldown', 'pending' => $before, 'retry_after' => $cooldown - (time() - $last)];
				continue;
			}
			if ($service === 'clublog' && $before > 0 && $this->clublog_busy()) {
				$results[] = $result + ['status' => 'busy', 'pending' => $before, 'retry_after' => self::CLUBLOG_RETRY];
				continue;
			}
			// The cooldown starts only when something is sent, and before the
			// upload, so that a call made while it is running is held back.
			if ($before > 0 && $cooldown > 0) {
				$this->CI->cache->save($key, time(), $cooldown);
			}
			// The lock expires by itself if the request dies during the upload.
			$lock = ($service === 'clublog' && $before > 0);
			if ($lock) {
				$this->CI->cache->save(self::CLUBLOG_LOCK, time(), 120);
			}
			$results[] = $result + $this->run($service, $station, $user, $queue);
			if ($lock) {
				$this->CI->cache->delete(self::CLUBLOG_LOCK);
			}
		}

		$this->CI->api_v2_response->respond(['results' => $results]);
	}

	/**
	 * Uploads one service for the station and reports how many of the QSOs
	 * waiting before the upload still wait (QSOs logged meanwhile do not count).
	 *
	 * @param int[] $queue QSOs (primary keys) waiting before the upload.
	 * @return array Result fields for the response.
	 */
	protected function run($service, $station, $user, $queue) {
		$errors = [];
		if ($queue) {
			// The Club Log upload turns display_errors on, so a PHP warning
			// would end up in the JSON. Drop any output, restore the settings.
			$display_errors = ini_get('display_errors');
			$error_reporting = error_reporting();
			ob_start();
			try {
				$errors = $this->upload($service, $station, $user, $queue);
			} catch (\Throwable $e) {
				log_message('error', 'API v2 upload to ' . $service . ' failed: ' . $e->getMessage());
				$errors = ['Upload failed, see the Wavelog log'];
			} finally {
				ob_end_clean();
				ini_set('display_errors', $display_errors);
				error_reporting($error_reporting);
			}
			// A service that rejects the credentials or the callsign is turned
			// off by the upload itself, which also empties its queue.
			if (!$this->still_configured($service, $station)) {
				array_unshift($errors, 'Wavelog turned off this service for the station location or account, because the service rejected the upload');
			}
		}
		$after = $queue ? count($this->left($service, $station, $user, $queue)) : 0;

		$errors = array_values(array_filter(array_map(function ($m) {
			return trim(preg_replace('/\s+/', ' ', strip_tags((string) $m)));
		}, $errors)));

		return [
			'status'         => empty($errors) ? 'ok' : 'error',
			'pending_before' => count($queue),
			'pending_after'  => $after,
			'errors'         => array_slice($errors, 0, self::MAX_ERRORS),
		];
	}

	/**
	 * Calls the existing upload function of a service.
	 *
	 * @return string[] Error messages reported by the upload, if any.
	 */
	protected function upload($service, $station, $user, $queue) {
		switch ($service) {
			case 'clublog':
				$this->CI->load->model('clublog_model');
				$message = $this->CI->clublog_model->uploadUser($user->user_id, $user->user_clublog_name, $user->user_clublog_password, $station->station_id);
				// Club Log only reports a text; it is an error if QSOs are left
				// or if the upload turned Club Log off at the station.
				$failed = $this->left($service, $station, $user, $queue) || !$this->still_configured($service, $station);
				return $failed ? [$message] : [];
			case 'hrdlog':
				$this->CI->load->model('hrdlog_model');
				$r = $this->CI->hrdlog_model->mass_upload_qsos($station->station_id, $station->hrdlog_username, $station->hrdlog_code);
				return $r['errormessages'] ?? [];
			case 'eqsl':
				// As Eqslmethods_model::uploadUser(), but for one station location.
				$this->CI->load->model('eqslmethods_model');
				$this->CI->eqslmethods_model->uploadQsosParallel($this->eqsl_queue($station, $user), [
					'user_eqsl_name'     => $this->CI->security->xss_clean($user->user_eqsl_name),
					'user_eqsl_password' => $user->user_eqsl_password,
				], $user->user_id);
				// eQSL only logs its errors; it is an error if QSOs are left.
				return $this->left($service, $station, $user, $queue) ? ['QSOs left in the eQSL queue, see the Wavelog log'] : [];
		}
		return [];
	}

	/**
	 * The QSOs (primary keys) in the upload queue of a service, read with the
	 * same query the upload itself uses.
	 *
	 * @return int[]
	 */
	protected function queue($service, $station, $user) {
		switch ($service) {
			case 'clublog':
				$this->CI->load->model('clublog_model');
				$rows = $this->CI->clublog_model->get_clublog_qsos($station->station_id)->result_array();
				break;
			case 'hrdlog':
				$this->CI->load->model('logbook_model');
				$query = $this->CI->logbook_model->get_hrdlog_qsos($station->station_id);
				$rows = $query ? $query->result_array() : [];
				break;
			case 'eqsl':
				$rows = $this->eqsl_queue($station, $user);
				break;
			default:
				return [];
		}
		return array_map('intval', array_column($rows, 'COL_PRIMARY_KEY'));
	}

	/** The QSOs out of $queue that still wait for the service. */
	protected function left($service, $station, $user, $queue) {
		return array_values(array_intersect($queue, $this->queue($service, $station, $user)));
	}

	/** The QSOs of the station waiting for eQSL, as the eQSL upload reads them. */
	protected function eqsl_queue($station, $user) {
		$this->CI->load->model('eqslmethods_model');
		return array_values(array_filter($this->CI->eqslmethods_model->eqsl_not_yet_sent($user->user_id)->result_array(), function ($qso) use ($station) {
			return $qso['eqsl_station_id'] == $station->station_id;
		}));
	}

	/**
	 * Whether a service is set up for the owner and the station location,
	 * with the conditions the cron jobs and upload pages use. A service the
	 * upload has turned off is no longer set up.
	 */
	protected function configured($service, $station, $user) {
		switch ($service) {
			case 'clublog':
				return ($user->user_clublog_name ?? '') != '' && ($user->user_clublog_password ?? '') != '' && $station->clublogignore == 0;
			case 'hrdlog':
				return ($station->hrdlog_username ?? '') != '' && ($station->hrdlog_code ?? '') != '' && $station->hrdlogrealtime >= 0;
			case 'eqsl':
				return ($user->user_eqsl_name ?? '') != '' && ($user->user_eqsl_password ?? '') != '' && ($station->eqslqthnickname ?? '') != '';
		}
		return false;
	}

	/**
	 * Club Log firewalls the IP address of the whole instance after too many
	 * requests, so only one Club Log upload runs at a time: none while another
	 * API call uploads, or while a Club Log cron job runs (Cron Manager lock).
	 */
	protected function clublog_busy() {
		foreach ([self::CLUBLOG_LOCK, 'cron_lock_' . md5('clublog_upload'), 'cron_lock_' . md5('clublog_download')] as $key) {
			if ($this->CI->cache->get($key)) {
				return true;
			}
		}
		return false;
	}

	/** configured(), read again from the database after an upload. */
	protected function still_configured($service, $station) {
		return $this->configured($service, $this->CI->stations->profile_clean($station->station_id), $this->owner());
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
	 * The station location to upload, which must belong to the token owner.
	 *
	 * @param mixed $station_profile_id Requested id.
	 * @return object station_profile row.
	 */
	protected function target_station($station_profile_id) {
		if (!is_int($station_profile_id) && !(is_string($station_profile_id) && ctype_digit($station_profile_id))) {
			throw new Api_v2_exception('validation_error', '"station_profile_id" is required', 400);
		}
		if (!$this->CI->stations->check_station_against_user((int) $station_profile_id, $this->user_id())) {
			throw new Api_v2_exception('forbidden', 'station_profile_id does not belong to the API key owner', 403);
		}
		return $this->CI->stations->profile_clean((int) $station_profile_id);
	}

	/**
	 * Validates the "services" body field: a non-empty list of known names.
	 *
	 * @param mixed $services
	 * @return string[]
	 */
	protected function requested_services($services) {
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
