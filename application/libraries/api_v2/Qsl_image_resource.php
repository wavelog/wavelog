<?php

if (!defined('BASEPATH')) exit('No direct script access allowed');

require_once __DIR__ . '/Api_v2_resource.php';

/**
 * API v2 - QSL card images
 *
 *   POST /api/v2/qsl_image   attach a QSL card image to one or more QSOs
 *
 * Body: { "qso_ids": [123, 124], "image": "<base64 JPG, PNG or GIF>" }
 *
 * Returns one { id, qso_id, filename } per QSO. The filename is derived from the
 * image content, so sending the same image for the same QSO again returns the
 * existing entry (200) instead of storing a duplicate (201).
 *
 * Route:  /api/v2/qsl_image
 * Scope:  qsl_image:write
 */
class Qsl_image_resource extends Api_v2_resource {

	/** Largest accepted image in bytes, after base64 decoding. */
	protected const MAX_BYTES = 10 * 1024 * 1024;

	/** Most QSOs one card can be attached to in a single request. */
	protected const MAX_QSOS = 50;

	/** Token scope of this resource (see Api_v2_resource::required_scope()). */
	protected $scope = 'qsl_image';

	/** Registry labels for this resource's scopes (see scope_definitions()). */
	protected static function scope_labels() {
		return [
			'write' => __('Upload QSL card images'),
		];
	}

	/** Follows the same switch as the QSL card pages in the web UI. */
	public static function is_available() {
		$CI =& get_instance();
		return !($CI->config->item('disable_qsl') ?? false);
	}

	/**
	 * POST /api/v2/qsl_image
	 */
	public function create() {
		$body    = $this->body();
		$qso_ids = $this->parse_qso_ids($body['qso_ids'] ?? null);
		$image   = $this->decode_image($body['image'] ?? null);

		// All QSOs are checked before anything is stored.
		$this->CI->load->model('logbook_model');
		$this->CI->load->model('qsl_model');
		foreach ($qso_ids as $qso_id) {
			$this->require_accessible_qso($qso_id);
		}

		$this->CI->load->library('upload_guard');
		$ext  = $this->image_ext($image);
		$path = $this->CI->paths->getUserdataPath('qsl_card', 'p', $this->user_id());
		if (!$path || !$this->CI->upload_guard->has_free_space($path, strlen($image) * count($qso_ids))) {
			throw new Api_v2_exception('insufficient_storage', 'Not enough free disk space to store the QSL card', 507);
		}

		$hash    = hash('sha256', $image);
		$created = false;
		$out     = [];
		foreach ($qso_ids as $qso_id) {
			// One file per QSO: deleting a card in the web UI deletes its file.
			$filename = $qso_id . '_' . $hash . '.' . $ext;
			$row = $this->CI->db->get_where('qsl_images', ['qsoid' => $qso_id, 'filename' => $filename], 1)->row();
			if ($row === null) {
				$id = $this->store($qso_id, $path . '/' . $filename, $image);
				$created = true;
			} else {
				$id = (int) $row->id;
			}
			$out[] = ['id' => $id, 'qso_id' => $qso_id, 'filename' => $filename];
		}

		$this->CI->api_v2_response->respond($out, $created ? 201 : 200);
	}

	/**
	 * Write the image file and its database row; the file is removed again if
	 * the row cannot be stored.
	 *
	 * @param int    $qso_id QSO primary key
	 * @param string $file   Absolute path of the image file
	 * @param string $image  Image bytes
	 * @return int The new qsl_images id.
	 */
	protected function store($qso_id, $file, $image) {
		if (@file_put_contents($file, $image) !== strlen($image)) {
			@unlink($file);
			throw new Api_v2_exception('storage_failed', 'The QSL card could not be stored', 500);
		}
		$id = $this->CI->qsl_model->saveQsl($qso_id, basename($file), $this->user_id());
		if (!$id) {
			@unlink($file);
			throw new Api_v2_exception('storage_failed', 'The QSL card could not be stored', 500);
		}
		return (int) $id;
	}

	/**
	 * Validate the qso_ids field.
	 *
	 * @param mixed $raw
	 * @return int[] Unique, positive QSO ids.
	 */
	protected function parse_qso_ids($raw) {
		$valid = is_array($raw) && count($raw) > 0 && count($raw) <= self::MAX_QSOS;
		foreach ($valid ? $raw : [] as $id) {
			$valid = $valid && is_int($id) && $id > 0;
		}
		if (!$valid) {
			throw new Api_v2_exception('invalid_field', '"qso_ids" must be a list of 1 to ' . self::MAX_QSOS . ' QSO ids', 400);
		}
		return array_values(array_unique($raw));
	}

	/**
	 * Decode the base64 image field and enforce the size limit.
	 *
	 * @param mixed $raw
	 * @return string The decoded image bytes; the type is checked separately.
	 */
	protected function decode_image($raw) {
		if (!is_string($raw) || $raw === '') {
			throw new Api_v2_exception('invalid_image', '"image" must be a base64 encoded JPG, PNG or GIF', 400);
		}
		$image = strlen($raw) > self::MAX_BYTES * 1.4 ? false : base64_decode($raw, true);
		if (strlen($raw) > self::MAX_BYTES * 1.4 || ($image !== false && strlen($image) > self::MAX_BYTES)) {
			throw new Api_v2_exception('image_too_large', 'The image is larger than ' . (self::MAX_BYTES / 1024 / 1024) . ' MB', 413);
		}
		if ($image === false) {
			throw new Api_v2_exception('invalid_image', '"image" is not valid base64', 400);
		}
		return $image;
	}

	/**
	 * The file extension matching the image's real content.
	 *
	 * @param string $image Image bytes
	 * @return string
	 */
	protected function image_ext($image) {
		$tmp = tempnam(sys_get_temp_dir(), 'qsl');
		try {
			$ext = file_put_contents($tmp, $image) === strlen($image)
				? $this->CI->upload_guard->real_image_ext($tmp)
				: null;
		} finally {
			@unlink($tmp);
		}
		if ($ext === null) {
			throw new Api_v2_exception('invalid_image', 'The image is not a valid JPG, PNG or GIF', 400);
		}
		return $ext;
	}

	/**
	 * 404 unless the token may write to this QSO. Club members below officer
	 * level only reach their own QSOs (see Qso_resource::require_own_qso()).
	 *
	 * @param int $qso_id QSO primary key
	 */
	protected function require_accessible_qso($qso_id) {
		$accessible = $this->CI->logbook_model->check_qso_is_accessible($qso_id, $this->user_id());
		if ($accessible && $this->is_restricted_club_member()) {
			$query = $this->CI->logbook_model->get_qso($qso_id, true);
			$row = $query !== null ? $query->row() : null;
			$accessible = $row !== null
				&& strcasecmp((string) $row->COL_OPERATOR, (string) $this->operator_callsign()) === 0;
		}
		if (!$accessible) {
			throw new Api_v2_exception('not_found', 'QSO not found', 404);
		}
	}
}
