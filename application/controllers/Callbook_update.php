<?php if (!defined('BASEPATH')) exit('No direct script access allowed');

/*
	Callbook update controller

	Fills missing station details (name, gridsquare, QTH) in existing QSOs
	from the configured callbook(s). It only ever fills empty fields and never
	overwrites data which is already present in the log.

	Runs as a cronjob (see Cron Manager). Each run looks up a small batch of
	callsigns so the runtime stays well within the cron limits. Every callsign
	that has been looked up (found or not found) is remembered in the cache for
	a configurable number of days, so the next run continues with the next
	callsigns instead of asking the callbook for the same ones again.

	Other callbook errors (not configured, login failed, network/HTTP problems)
	abort the run without remembering any callsign. The job then pauses for a
	configurable time, so wrong credentials do not trigger a login attempt on
	every run (some callbooks block the account after repeated failed logins).
	A manual call with ?force=1 ignores the pause.

	Only the name is filled for callsigns containing a "/" (DL1ABC/P, OZ/DL1ABC,
	DL1ABC/MM, ...): the callbook returns the home address of the operator, but
	the station was operated from somewhere else. For the same reason QSOs with
	VUCC grids (grid line/corner contacts, rovers) never get a gridsquare.

	Optional configuration (config.php):
		$config['callbook_backfill_batch']       = 25;  // callbook lookups per run
		$config['callbook_backfill_retry_days']  = 30;  // days before a callsign is looked up again
		$config['callbook_backfill_error_pause'] = 60;  // minutes to pause after a callbook error, 0 = no pause

	The callbook source(s) and their credentials are the same as for the
	regular callbook lookup ($config['callbook'] in config.php), including
	the fallback order and (if configured) the callbook result cache.
*/

class Callbook_update extends CI_Controller {

	// Upper limit of candidate callsigns inspected per run (cached ones are skipped cheaply)
	const MAX_SCAN = 5000;
	const PAGE_SIZE = 200;
	const PAUSE_KEY = 'callbook_backfill_error_pause';

	function __construct() {
		parent::__construct();

		if (MAINTENANCE_MODE && $this->session->userdata('user_id') == '') {
			echo __("Maintenance Mode is active. Try again later.") . "\n";
			redirect('user/login');
		}

		$this->load->helper('cronauth');
		if (!cronauth_allowed(99)) {
			// return a 403
			$this->output->set_status_header(403);
			exit();
		}
	}

	public function index() {
		$this->backfill();
	}

	/**
	 * Fill missing QSO details from the callbook, one batch per run.
	 *
	 * @return void Prints a plain text log of the run
	 */
	public function backfill() {
		$table = $this->config->item('table_name');

		$batch_size = max(1, (int) ($this->config->item('callbook_backfill_batch') ?? 25));
		$retry_days = (int) ($this->config->item('callbook_backfill_retry_days') ?? 30);
		$retry_ttl = max(1, $retry_days) * 86400;

		$this->load->library('callbook');

		$this->load->is_loaded('cache') ?: $this->load->driver('cache', [
			'adapter' => $this->config->item('cache_adapter') ?? 'file',
			'backup' => $this->config->item('cache_backup') ?? 'file',
			'key_prefix' => $this->config->item('cache_key_prefix') ?? ''
		]);

		$pause_minutes = (int) ($this->config->item('callbook_backfill_error_pause') ?? 60);

		// After a callbook error (e.g. wrong credentials) wait before trying again
		$paused_until = $this->cache->get(self::PAUSE_KEY);
		if ($paused_until !== false && $this->input->get('force') != '1') {
			echo sprintf(__("Callbook backfill paused after a callbook error until %s UTC (call with ?force=1 to run now)."), gmdate('Y-m-d H:i', (int) $paused_until)) . "\n";
			return;
		}
		$this->cache->delete(self::PAUSE_KEY);

		$lookups = 0;
		$updated = 0;
		$not_found = 0;
		$skipped = 0;
		$aborted = '';

		// Page through the candidates until enough callsigns have really been looked up.
		// Callsigns already handled within the retry window are skipped and do not count
		// towards the batch, otherwise the job would get stuck on the first page forever.
		for ($offset = 0; $offset < self::MAX_SCAN && $lookups < $batch_size && $aborted == ''; $offset += self::PAGE_SIZE) {
			$candidates = $this->_get_candidates($table, self::PAGE_SIZE, $offset);
			if (count($candidates) == 0) {
				break;
			}

			foreach ($candidates as $row) {
				$call = trim((string) $row->COL_CALL);
				if ($call == '') { continue; }

				$marker_key = 'callbook_backfill_' . md5(strtoupper($call));
				if ($this->cache->get($marker_key) !== false) {
					$skipped++;
					continue;
				}

				if ($lookups >= $batch_size) {
					break;
				}
				$lookups++;

				$callbook = $this->callbook->getCallbookData($call);
				$error = trim((string) ($callbook['error'] ?? ''));

				if ($error != '') {
					if (stripos($error, 'not found') !== false) {
						// Callsign unknown to the callbook: do not ask again before the retry window expires
						$this->cache->save($marker_key, time(), $retry_ttl);
						$not_found++;
						log_message('debug', 'Callbook backfill for ' . $call . ': not found');
						continue;
					}
					// Anything else (not configured, login failed, network, rate limit, ...) is not the
					// callsign's fault: stop this run without remembering anything and retry next time.
					$aborted = $error;
					log_message('error', 'Callbook backfill aborted at ' . $call . ': ' . $error);
					break;
				}

				$filled = $this->_fill_qsos($table, $call, $callbook);

				// Remember the callsign also when nothing could be filled (e.g. no grid in the
				// callbook profile), the remaining empty fields will not change on the next run.
				$this->cache->save($marker_key, time(), $retry_ttl);

				if (count($filled) > 0) {
					$updated++;
					echo __("Callsign") . ' ' . $call . ': ' . __("updated from callbook") . ' (' . implode(', ', $filled) . ")\n";
					log_message('debug', 'Callbook backfill for ' . $call . ': updated ' . implode(', ', $filled));
				} else {
					$not_found++;
					log_message('debug', 'Callbook backfill for ' . $call . ': no usable data');
				}
			}
		}

		if ($aborted != '') {
			echo __("Callbook backfill aborted, callbook error") . ': ' . $aborted . "\n";
			if ($pause_minutes > 0) {
				$until = time() + $pause_minutes * 60;
				$this->cache->save(self::PAUSE_KEY, $until, $pause_minutes * 60);
				echo sprintf(__("Callbook backfill paused until %s UTC."), gmdate('Y-m-d H:i', $until)) . "\n";
			}
		}
		echo sprintf(__("Callbook backfill: %d callsigns looked up, %d updated, %d without usable data, %d skipped (already checked)."), $lookups, $updated, $not_found, $skipped) . "\n";
	}

	/**
	 * Distinct callsigns with at least one fillable empty field, most recently worked first.
	 *
	 * @param string $table QSO table
	 * @param int $limit Page size
	 * @param int $offset Page offset
	 * @return array Rows with COL_CALL
	 */
	private function _get_candidates($table, $limit, $offset) {
		$this->db->select("COL_CALL, MAX(COL_TIME_ON) AS last_time", false)
			->from($table)
			// calls with "/" only ever get a name, so only a missing name makes them a candidate
			->where("(COL_NAME IS NULL OR COL_NAME = ''"
				. " OR (COL_CALL NOT LIKE '%/%' AND ("
				. "((COL_GRIDSQUARE IS NULL OR COL_GRIDSQUARE = '') AND (COL_VUCC_GRIDS IS NULL OR COL_VUCC_GRIDS = ''))"
				. " OR COL_QTH IS NULL OR COL_QTH = '')))", null, false)
			->group_by('COL_CALL')
			->order_by('last_time', 'DESC')
			->order_by('COL_CALL', 'ASC')
			->limit($limit, $offset);
		return $this->db->get()->result();
	}

	/**
	 * Write the callbook data into all QSOs of this callsign, empty fields only.
	 *
	 * @param string $table QSO table
	 * @param string $call Callsign as stored in the log
	 * @param array $callbook Result of Callbook::getCallbookData()
	 * @return array Names of the fields which had data to fill
	 */
	private function _fill_qsos($table, $call, $callbook) {
		$name = trim((string) ($callbook['name'] ?? ''));
		$gridsquare = trim((string) ($callbook['gridsquare'] ?? ''));
		$qth = trim((string) ($callbook['city'] ?? ''));

		// Portable, mobile or guest operation (DL1ABC/P, OZ/DL1ABC, ...): the callbook
		// knows the home address only, so location data would be wrong for this QSO.
		if (strpos($call, '/') !== false) {
			$gridsquare = '';
			$qth = '';
		}

		$filled = [];

		if ($name != '') {
			$this->db->where('COL_CALL', $call)
				->where("(COL_NAME IS NULL OR COL_NAME = '')", null, false)
				->update($table, ['COL_NAME' => $name]);
			if ($this->db->affected_rows() > 0) { $filled[] = 'name'; }
		}

		if ($gridsquare != '') {
			// No home grid for QSOs on VUCC grid lines/corners (rovers, portable operations)
			$this->db->where('COL_CALL', $call)
				->where("(COL_GRIDSQUARE IS NULL OR COL_GRIDSQUARE = '')", null, false)
				->where("(COL_VUCC_GRIDS IS NULL OR COL_VUCC_GRIDS = '')", null, false)
				->update($table, ['COL_GRIDSQUARE' => $gridsquare]);
			if ($this->db->affected_rows() > 0) { $filled[] = 'grid'; }
		}

		if ($qth != '') {
			$this->db->where('COL_CALL', $call)
				->where("(COL_QTH IS NULL OR COL_QTH = '')", null, false)
				->update($table, ['COL_QTH' => $qth]);
			if ($this->db->affected_rows() > 0) { $filled[] = 'qth'; }
		}

		return $filled;
	}
}
