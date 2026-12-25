<div class="container px-3 px-lg-4 mt-3 mb-3 dxcal-page">

	<h2><?php echo $page_title; ?></h2>
	<p><?= __("This data comes from"); ?> <a target="_blank" href="https://ng3k.com/">https://ng3k.com/</a></p>


<?php if (empty($rss)) { ?>

	<div class="alert alert-warning"><?= __("No DXpeditions found"); ?></div>

<?php } else {
	// Aggregate stats and group rows by start month
	$onair_rows = 0;
	$needdxcc_rows = 0;
	$unconf_rows = 0;
	$neediota_rows = 0;
	$needed_dxcc_adifs = array();
	$unconfirmed_dxcc_adifs = array();
	$needed_iota_refs = array();
	$sections = array();

	foreach ($rss as $item) {
		$need_dxcc = ($item->dxcc_adif >= 1 && !$item->dxcc_wked);
		$unconf_dxcc = ($item->dxcc_adif >= 1 && $item->dxcc_wked && !$item->dxcc_cnfmd);
		$need_iota = ($item->iota_ref !== null && !$item->iota_wked);

		if ($item->onair) { $onair_rows++; }
		if ($need_dxcc) { $needdxcc_rows++; $needed_dxcc_adifs[$item->dxcc_adif] = true; }
		if ($unconf_dxcc) { $unconf_rows++; $unconfirmed_dxcc_adifs[$item->dxcc_adif] = true; }
		if ($need_iota) { $neediota_rows++; $needed_iota_refs[$item->iota_ref] = true; }

		$month_key = $item->dates[2]->format('Y-m');
		if (!isset($sections[$month_key])) { $sections[$month_key] = array(); }
		$sections[$month_key][] = $item;
	}
?>

	<!-- Stat cards (same kpi-card style as the dashboard) -->
	<div class="row g-3 mb-3">
		<div class="col-6 col-lg-3">
			<div class="card h-100 kpi-card">
				<div class="card-header py-2">
					<h6 class="mb-0"><i class="fas fa-tower-broadcast"></i> <?= __("On air now"); ?></h6>
				</div>
				<div class="card-body p-0">
					<h4 class="fw-bold mb-0 px-3 py-2 dxcal-status-onair"><?php echo $onair_rows; ?></h4>
					<div class="small text-body-secondary px-3 pb-2"><?= __("Active DXpeditions today"); ?></div>
				</div>
			</div>
		</div>
		<div class="col-6 col-lg-3">
			<div class="card h-100 kpi-card">
				<div class="card-header py-2">
					<h6 class="mb-0"><i class="fas fa-star"></i> <?= __("Needed DXCC"); ?></h6>
				</div>
				<div class="card-body p-0">
					<h4 class="fw-bold mb-0 px-3 py-2 text-danger"><?php echo count($needed_dxcc_adifs); ?></h4>
					<div class="small text-body-secondary px-3 pb-2"><?= __("Not worked in active logbook"); ?></div>
				</div>
			</div>
		</div>
		<div class="col-6 col-lg-3">
			<div class="card h-100 kpi-card">
				<div class="card-header py-2">
					<h6 class="mb-0"><i class="fas fa-triangle-exclamation"></i> <?= __("Worked, unconfirmed"); ?></h6>
				</div>
				<div class="card-body p-0">
					<h4 class="fw-bold mb-0 px-3 py-2 text-warning"><?php echo count($unconfirmed_dxcc_adifs); ?></h4>
					<div class="small text-body-secondary px-3 pb-2"><?= __("Entities needing confirmation"); ?></div>
				</div>
			</div>
		</div>
		<div class="col-6 col-lg-3">
			<div class="card h-100 kpi-card">
				<div class="card-header py-2">
					<h6 class="mb-0"><i class="fas fa-earth"></i> <?= __("Total upcoming"); ?></h6>
				</div>
				<div class="card-body p-0">
					<h4 class="fw-bold mb-0 px-3 py-2"><?php echo count($rss); ?></h4>
					<div class="small text-body-secondary px-3 pb-2"><?= sprintf(__('%d needed IOTA refs'), count($needed_iota_refs)); ?></div>
				</div>
			</div>
		</div>
	</div>

	<!-- Filter pills + search -->
	<div class="d-flex flex-wrap gap-2 align-items-center mb-3">
		<div class="d-flex flex-wrap gap-2">
			<button type="button" class="dxcal-filter active" data-filter="all"><?= __("All"); ?> <span class="dxcal-count"><?php echo count($rss); ?></span></button>
			<button type="button" class="dxcal-filter" data-filter="onair"><i class="fas fa-tower-broadcast dxcal-fi-onair"></i> <?= __("On air now"); ?> <span class="dxcal-count"><?php echo $onair_rows; ?></span></button>
			<button type="button" class="dxcal-filter" data-filter="needdxcc"><i class="fas fa-star dxcal-fi-needdxcc"></i> <?= __("Needed DXCC"); ?> <span class="dxcal-count"><?php echo $needdxcc_rows; ?></span></button>
			<button type="button" class="dxcal-filter" data-filter="unconf"><i class="fas fa-triangle-exclamation dxcal-fi-unconf"></i> <?= __("Unconfirmed"); ?> <span class="dxcal-count"><?php echo $unconf_rows; ?></span></button>
			<button type="button" class="dxcal-filter" data-filter="neediota"><i class="fas fa-list dxcal-fi-neediota"></i> <?= __("Needed IOTA"); ?> <span class="dxcal-count"><?php echo $neediota_rows; ?></span></button>
		</div>
		<div class="ms-auto d-flex flex-wrap align-items-center gap-2">
			<div class="input-group input-group-sm dxcal-search">
				<span class="input-group-text"><i class="fas fa-magnifying-glass"></i></span>
				<div class="dxcal-search-input">
					<input type="text" class="form-control" id="dxcal-search" placeholder="<?= __("Search callsign, DXCC, IOTA …"); ?>">
					<button type="button" class="btn dxcal-search-clear" id="dxcal-search-clear" data-bs-toggle="tooltip" data-bs-title="<?= __("Clear"); ?>"><i class="fas fa-xmark"></i></button>
				</div>
			</div>
			<span class="text-body-secondary small text-nowrap" id="dxcal-shown" data-template="<?= __('%d shown'); ?>"><?php echo sprintf(__('%d shown'), count($rss)); ?></span>
		</div>
	</div>

<?php
	foreach ($sections as $month_key => $items) {
		$month_name = __($items[0]->dates[2]->format('F'));
		$month_year = $items[0]->dates[2]->format('Y');
?>
	<div class="card dxcal-month kpi-card" data-month="<?php echo $month_key; ?>">
		<div class="card-header py-2">
			<h6 class="mb-0"><i class="fas fa-calendar-days"></i> <?php echo $month_name . ' ' . $month_year; ?> <span class="badge rounded-pill text-bg-primary dxcal-month-count"><?php echo count($items); ?></span></h6>
		</div>
		<div class="card-body">
			<!-- Column headers (desktop only, repeated per month card to align with rows) -->
			<div class="dxcal-head d-none d-lg-grid mb-2">
				<div><?= __("Dates"); ?></div>
				<div><?= __("DXCC"); ?></div>
				<div><?= __("Callsign"); ?></div>
				<div><?= __("Status"); ?></div>
				<div><?= __("QSL"); ?></div>
				<div><?= __("Notes"); ?></div>
			</div>
<?php
		foreach ($items as $item) {
			$need_dxcc = ($item->dxcc_adif >= 1 && !$item->dxcc_wked);
			$unconf_dxcc = ($item->dxcc_adif >= 1 && $item->dxcc_wked && !$item->dxcc_cnfmd);
			$need_iota = ($item->iota_ref !== null && !$item->iota_wked);

			$search_haystack = mb_strtolower(implode(' ', array($item->call, $item->dxcc, (string) $item->iota_ref, $item->info, $item->qslinfo, $item->source)));
?>
		<div class="dxcal-row"
			data-onair="<?php echo $item->onair ? 1 : 0; ?>"
			data-needdxcc="<?php echo $need_dxcc ? 1 : 0; ?>"
			data-unconf="<?php echo $unconf_dxcc ? 1 : 0; ?>"
			data-neediota="<?php echo $need_iota ? 1 : 0; ?>"
			data-search="<?= htmlspecialchars($search_haystack, ENT_QUOTES, 'UTF-8'); ?>">

			<!-- Dates + operation status -->
			<div class="dxcal-cell-dates">
				<div class="dxcal-dates"><?= htmlspecialchars($item->dates[0], ENT_QUOTES, 'UTF-8'); ?> – <?= htmlspecialchars($item->dates[1], ENT_QUOTES, 'UTF-8'); ?></div>
<?php
			if ($item->onair) {
?>
				<div class="dxcal-date-status dxcal-status-onair"><i class="fas fa-tower-broadcast"></i> <?= __("On air now"); ?></div>
<?php
			} elseif ($item->ended) {
?>
				<div class="dxcal-date-status dxcal-status-ended"><?= __("Ended"); ?></div>
<?php
			} else {
?>
				<div class="dxcal-date-status dxcal-status-upcoming"><?= __("Upcoming"); ?></div>
<?php
			}
?>
			</div>

			<!-- DXCC entity -->
			<div class="dxcal-cell-entity">
				<div class="dxcal-entity">
<?php
			if ($item->dxcc_adif >= 1) {
?>
					<a href="javascript:spawnLookupModal('<?= (int) $item->dxcc_adif; ?>','dxcc')" data-bs-toggle="tooltip" data-bs-title="<?= __("Quick Lookup"); ?>"><?= htmlspecialchars($item->dxcc, ENT_QUOTES, 'UTF-8'); ?></a>
<?php
			} else {
?>
					<?= htmlspecialchars($item->dxcc, ENT_QUOTES, 'UTF-8'); ?>
<?php
			}
?>
				</div>
			</div>

			<!-- Callsign, coloured by call status (same scheme as the dashboard badges),
				followed by the logbook search and external info quick links -->
			<div class="dxcal-cell-call">
				<span class="dxcal-chip <?= $item->call_cnfmd ? 'text-bg-success' : ($item->call_wked ? 'text-bg-warning' : 'text-bg-danger'); ?>"
					data-bs-toggle="tooltip" data-bs-title="<?= $item->call_cnfmd ? __("Callsign worked and confirmed") : ($item->call_wked ? __("Callsign worked") : __("Not worked")); ?>"><?= htmlspecialchars($item->call, ENT_QUOTES, 'UTF-8'); ?></span>
				<a class="dxcal-chip-link" href="javascript:dxcalSearchLogbook('<?= htmlspecialchars($item->call, ENT_QUOTES, 'UTF-8'); ?>')" data-bs-toggle="tooltip" data-bs-title="<?= __("Search in logbook"); ?>"><i class="fas fa-magnifying-glass"></i></a>
				<a class="dxcal-chip-link" target="_blank" href="<?= htmlspecialchars($item->link, ENT_QUOTES, 'UTF-8'); ?>" data-bs-toggle="tooltip" data-bs-title="<?= __("External info"); ?>"><i class="fas fa-arrow-up-right-from-square"></i></a>
			</div>

			<!-- Logbook / IOTA status pills (call status is shown by the callsign pill colour) -->
			<div class="dxcal-cell-status">
<?php
			if ($item->dxcc_adif >= 1) {
				if ($item->dxcc_cnfmd) {
?>
				<a class="dxcal-chip text-bg-success" href="javascript:spawnLookupModal('<?= (int) $item->dxcc_adif; ?>','dxcc')" data-bs-toggle="tooltip" data-bs-title="<?= __("DXCC confirmed"); ?>">✓ <?= __("Confirmed"); ?></a>
<?php
				} elseif ($unconf_dxcc) {
?>
				<a class="dxcal-chip text-bg-warning" href="javascript:spawnLookupModal('<?= (int) $item->dxcc_adif; ?>','dxcc')" data-bs-toggle="tooltip" data-bs-title="<?= __("DXCC worked, not confirmed"); ?>"><?= __("Unconfirmed"); ?></a>
<?php
				} elseif ($need_dxcc) {
?>
				<a class="dxcal-chip text-bg-danger" href="javascript:spawnLookupModal('<?= (int) $item->dxcc_adif; ?>','dxcc')" data-bs-toggle="tooltip" data-bs-title="<?= __("DXCC not worked in active logbook"); ?>">★ <?= __("Needed"); ?></a>
<?php
				}
			}

			if ($item->iota_ref !== null) {
?>
				<div class="dxcal-iota-line">
<?php
				if ($item->iota_cnfmd) {
?>
					<a class="dxcal-chip text-bg-success" href="javascript:spawnLookupModal('<?= htmlspecialchars($item->iota_ref, ENT_QUOTES, 'UTF-8'); ?>','iota')">✓ IOTA <?= htmlspecialchars($item->iota_ref, ENT_QUOTES, 'UTF-8'); ?></a>
<?php
				} elseif ($item->iota_wked) {
?>
					<a class="dxcal-chip text-bg-warning" href="javascript:spawnLookupModal('<?= htmlspecialchars($item->iota_ref, ENT_QUOTES, 'UTF-8'); ?>','iota')">✓ IOTA <?= htmlspecialchars($item->iota_ref, ENT_QUOTES, 'UTF-8'); ?></a>
<?php
				} else {
?>
					<a class="dxcal-chip text-bg-danger" href="javascript:spawnLookupModal('<?= htmlspecialchars($item->iota_ref, ENT_QUOTES, 'UTF-8'); ?>','iota')" data-bs-toggle="tooltip" data-bs-title="<?= __("Island reference not worked in active logbook"); ?>">IOTA <?= htmlspecialchars($item->iota_ref, ENT_QUOTES, 'UTF-8'); ?></a>
<?php
				}
?>
					<a class="dxcal-chip-link" href="https://www.iota-world.org/iotamaps/?grpref=<?= urlencode($item->iota_ref); ?>" target="_blank" data-bs-toggle="tooltip" data-bs-title="<?= __("IOTA World website"); ?>"><i class="fas fa-globe"></i></a>
				</div>
<?php
			}
?>
			</div>

			<!-- QSL info -->
			<div class="dxcal-cell-qsl">
				<div class="dxcal-qsl"><?= htmlspecialchars($item->qslinfo, ENT_QUOTES, 'UTF-8'); ?></div>
				<div class="dxcal-meta"><?= __("Source"); ?>: <?= htmlspecialchars($item->source, ENT_QUOTES, 'UTF-8'); ?></div>
			</div>

			<!-- Notes -->
			<div class="dxcal-cell-notes">
<?php
			if ($item->info != '') {
?>
				<div class="dxcal-info"><?= htmlspecialchars($item->info, ENT_QUOTES, 'UTF-8'); ?></div>
<?php
			}
?>
			</div>
		</div>
<?php
		}
?>
		</div>
	</div>
<?php
	}
?>
	<div class="alert alert-info d-none" id="dxcal-no-match"><?= __("No matching DXpeditions"); ?></div>

<?php
}
?>
</div>
