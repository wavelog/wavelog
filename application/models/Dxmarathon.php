<?php

class Dxmarathon extends CI_Model {

	/*
		DX Marathon (https://www.dxmarathon.com)

		The CQ DX Marathon is a yearlong activity: score one point for each
		country and one point for each CQ zone worked during a calendar
		year. Each country and zone counts only once, regardless of band or
		mode. Only contacts on the 160m - 6m bands (including 60m and the
		WARC bands) are eligible, satellite contacts do not count and QSL
		confirmation is not required.

		The country list is the CQ DX Countries List: the DXCC entities plus
		the WAE regions, which count as separate countries. This mirrors the
		matching of the official submission tool: the ADIF REGION tag takes
		precedence, otherwise the region is derived from specific callsigns
		(UN Vienna), prefixes (European Turkey) and IOTA references (Sicily,
		African Italy Islands, Bear Island, Shetland Islands).
	*/

	// Bands eligible for the DX Marathon (160m - 6m per the rules)
	private $marathon_bands = ['160m', '80m', '60m', '40m', '30m', '20m', '17m', '15m', '12m', '10m', '6m'];

	// The WAE regions scored as separate countries: region code => name and prefix
	private $wae_regions = [
		'IV' => ['name' => 'UN Vienna', 'prefix' => '4U1V'],
		'ET' => ['name' => 'European Turkey', 'prefix' => 'TA1'],
		'SY' => ['name' => 'Sicily', 'prefix' => 'IT9'],
		'AI' => ['name' => 'African Italy Islands', 'prefix' => 'IS0'],
		'BI' => ['name' => 'Bear Island', 'prefix' => 'JW/b'],
		'SI' => ['name' => 'Shetland Islands', 'prefix' => 'GM/s'],
	];

	/*
		Returns all years with QSOs in the log, newest first
	*/
	function get_marathon_years($location_list) {
		$sql = "SELECT DISTINCT YEAR(col_time_on) AS year
			FROM " . $this->config->item('table_name') . "
			WHERE station_id IN (" . $location_list . ")
			AND col_time_on IS NOT NULL
			ORDER BY year DESC";

		$query = $this->db->query($sql);

		$years = [];
		foreach ($query->result() as $row) {
			if ($row->year > 0) {
				$years[] = (int)$row->year;
			}
		}
		return $years;
	}

	/*
		SQL expression resolving each QSO to the country it scores for:
		the WAE region code (REGION tag first, then the callsign / prefix /
		IOTA fallbacks of the official submission tool) or 'D<dxcc adif>'
		for a plain DXCC entity. $alias optionally qualifies the columns.
	*/
	function entity_key_sql($alias = '') {
		$a = ($alias != '') ? $alias . '.' : '';
		return "CASE
			WHEN UPPER({$a}col_region) IN ('IV','ET','SY','AI','BI','SI') THEN UPPER({$a}col_region)
			WHEN UPPER({$a}col_call) IN ('4U1V','4U1VIC','4U1A') THEN 'IV'
			WHEN UPPER({$a}col_call) REGEXP '^TA1([^0-9]|$)' THEN 'ET'
			WHEN UPPER({$a}col_iota) = 'EU-025' THEN 'SY'
			WHEN UPPER({$a}col_iota) = 'AF-019' THEN 'AI'
			WHEN UPPER({$a}col_iota) = 'EU-027' THEN 'BI'
			WHEN UPPER({$a}col_iota) = 'EU-002' THEN 'SI'
			ELSE CONCAT('D', {$a}col_dxcc)
		END";
	}

	/*
		Appends the eligible-band bindings (160m - 6m incl. 60m and the
		WARC bands) and returns the IN condition as SQL. Shared by the
		scoring queries and the QSO popup.
	*/
	function marathon_bands_sql(&$bindings, $alias = 'thcv') {
		$a = ($alias != '') ? $alias . '.' : '';
		$sql = " AND LOWER(" . $a . "col_band) IN (" . implode(',', array_fill(0, count($this->marathon_bands), '?')) . ")";
		$bindings = array_merge($bindings, $this->marathon_bands);
		return $sql;
	}

	/*
		Returns all countries worked in the given period with the
		confirmation sources that confirmed them. WAE regions take
		precedence over their base DXCC entity.
	*/
	function get_countries($location_list, $postdata) {
		$bindings = [];

		$sql = "SELECT " . $this->entity_key_sql('thcv') . " AS entity_key,
			MAX(dxcc_entities.name) AS dxcc_name,
			MAX(dxcc_entities.prefix) AS dxcc_prefix,
			MAX(case when thcv.col_lotw_qsl_rcvd = 'Y' then 1 else 0 end) as lotw,
			MAX(case when thcv.col_qsl_rcvd = 'Y' then 1 else 0 end) as qsl,
			MAX(case when thcv.col_eqsl_qsl_rcvd = 'Y' then 1 else 0 end) as eqsl,
			MAX(case when thcv.COL_QRZCOM_QSO_DOWNLOAD_STATUS = 'Y' then 1 else 0 end) as qrz,
			MAX(case when thcv.COL_CLUBLOG_QSO_DOWNLOAD_STATUS = 'Y' then 1 else 0 end) as clublog
			FROM " . $this->config->item('table_name') . " thcv
			JOIN dxcc_entities ON thcv.col_dxcc = dxcc_entities.adif
			WHERE station_id IN (" . $location_list . ")
			AND thcv.col_dxcc > 0
			AND dxcc_entities.end IS NULL";

		$sql .= $this->marathon_conditions($bindings, $postdata);

		$sql .= " GROUP BY entity_key";

		$query = $this->db->query($sql, $bindings);

		$countries = [];
		foreach ($query->result() as $row) {
			if (isset($this->wae_regions[$row->entity_key])) {
				$name = $this->wae_regions[$row->entity_key]['name'];
				$prefix = $this->wae_regions[$row->entity_key]['prefix'];
			} else {
				// DXCC entity names are stored uppercase in the database
				$name = ucwords(strtolower((string)$row->dxcc_name), "- (/");
				$prefix = (string)$row->dxcc_prefix;
			}
			$countries[] = (object)[
				'key' => $row->entity_key,
				'name' => $name,
				'prefix' => $prefix,
				'lotw' => $row->lotw,
				'qsl' => $row->qsl,
				'eqsl' => $row->eqsl,
				'qrz' => $row->qrz,
				'clublog' => $row->clublog,
			];
		}

		usort($countries, function ($a, $b) { return strcmp($a->name, $b->name); });
		return $countries;
	}

	/*
		Returns all CQ zones worked in the given period, with the
		confirmation sources that confirmed them
	*/
	function get_cq_zones($location_list, $postdata) {
		$bindings = [];

		$sql = "SELECT thcv.col_cqz AS cqz,
			MAX(case when thcv.col_lotw_qsl_rcvd = 'Y' then 1 else 0 end) as lotw,
			MAX(case when thcv.col_qsl_rcvd = 'Y' then 1 else 0 end) as qsl,
			MAX(case when thcv.col_eqsl_qsl_rcvd = 'Y' then 1 else 0 end) as eqsl,
			MAX(case when thcv.COL_QRZCOM_QSO_DOWNLOAD_STATUS = 'Y' then 1 else 0 end) as qrz,
			MAX(case when thcv.COL_CLUBLOG_QSO_DOWNLOAD_STATUS = 'Y' then 1 else 0 end) as clublog
			FROM " . $this->config->item('table_name') . " thcv
			WHERE station_id IN (" . $location_list . ")
			AND thcv.col_cqz BETWEEN 1 AND 40";

		$sql .= $this->marathon_conditions($bindings, $postdata);

		$sql .= " GROUP BY thcv.col_cqz
			ORDER BY thcv.col_cqz";

		$query = $this->db->query($sql, $bindings);
		return $query->result();
	}

	/*
		Returns all QSOs eligible for the DX Marathon in the given period,
		with station data attached, for the ADIF export. The export keeps
		the REGION and IOTA fields, so the official submission tool can do
		the same entity matching as the scoring above. If $onlyop is set,
		only QSOs operated by that callsign are returned (club members).
	*/
	function get_marathon_qsos($location_list, $postdata, $onlyop = null) {
		$bindings = [];

		$sql = "SELECT thcv.*, station_profile.*, dxcc_entities.name AS station_country
			FROM " . $this->config->item('table_name') . " thcv
			JOIN station_profile ON station_profile.station_id = thcv.station_id
			LEFT OUTER JOIN dxcc_entities ON station_profile.station_dxcc = dxcc_entities.adif
			WHERE thcv.station_id IN (" . $location_list . ")";

		if ($onlyop) {
			$sql .= " AND UPPER(thcv.col_operator) = ?";
			$bindings[] = $onlyop;
		}

		// Same conditions as the scoring queries: year/month, mode, eligible bands, no SAT
		$sql .= $this->marathon_conditions($bindings, $postdata);

		$sql .= " ORDER BY thcv.COL_TIME_ON ASC";

		return $this->db->query($sql, $bindings);
	}

	/*
		Builds the shared marathon WHERE conditions:
		selected year/month, optional mode filter, eligible bands,
		no satellite contacts.
	*/
	private function marathon_conditions(&$bindings, $postdata) {
		$sql = '';

		// Date range of the selected year/month
		$sql .= " AND thcv.col_time_on >= ?";
		$bindings[] = $postdata['datefrom'] . ' 00:00:00';
		$sql .= " AND thcv.col_time_on <= ?";
		$bindings[] = $postdata['dateto'] . ' 23:59:59';

		// Mode filter
		if ($postdata['mode'] != 'All') {
			$sql .= " AND (thcv.col_mode = ? OR thcv.col_submode = ?)";
			$bindings[] = $postdata['mode'];
			$bindings[] = $postdata['mode'];
		}

		// Eligible bands: 160m - 6m (incl. 60m and WARC bands)
		$sql .= $this->marathon_bands_sql($bindings, 'thcv');

		// Satellite contacts are not eligible
		$sql .= " AND (thcv.col_prop_mode != 'SAT' OR thcv.col_prop_mode IS NULL)";

		return $sql;
	}
}
