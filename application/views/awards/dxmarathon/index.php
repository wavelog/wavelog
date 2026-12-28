<script>
	let lang_awards_info_button = "<?= __("Award Info"); ?>";
	let lang_award_info_ln1 = "<?= __("CQ DX Marathon"); ?>";
	let lang_award_info_ln2 = "<?= __("The CQ DX Marathon is a yearlong activity beginning at 00:00 UTC January 1 and ending at 23:59 UTC December 31."); ?>";
	let lang_award_info_ln3 = "<?= __("Score one point for each country and one point for each CQ zone worked during the year. The country list follows the CQ DX Countries List: the DXCC entities plus the WAE regions UN Vienna, European Turkey, Sicily, African Italy Islands, Bear Island and Shetland Islands, which are identified by the REGION tag, otherwise by callsign, prefix or IOTA reference."); ?>";
	let lang_award_info_ln4 = "<?= __("Only contacts on the 160m - 6m bands (including 60m and the WARC bands) are eligible, satellite contacts do not count. QSL confirmation is not required."); ?>";
	let lang_award_info_ln5 = "<?= sprintf(__("For more information, please visit: %s"), "<a href='https://www.dxmarathon.com' target='_blank'>https://www.dxmarathon.com</a>"); ?>";
</script>

<div class="container px-3 px-lg-4 mt-3 mb-3">

	<!-- Award Info Box -->
	<div id="awardInfoButton">
		<h2><?php echo $page_title; ?></h2>
		<button type="button" class="btn btn-sm btn-primary" id="displayAwardInfo"><?= __("Award Info"); ?></button>
	</div>
	<!-- End of Award Info Box -->

	<div class="card mt-3">
		<div class="card-header">
			<?= __("Filters"); ?>
		</div>
		<div class="card-body">
			<form class="form" action="<?php echo site_url('awards/dxmarathon'); ?>" method="post" enctype="multipart/form-data">
				<div class="row g-2 align-items-end">
					<div class="col-sm-6 col-md-3">
						<label class="form-label mb-1" for="year"><?= __("Year"); ?></label>
						<select id="year" name="year" class="form-select form-select-sm">
							<?php foreach ($years as $year_option) {
								echo '<option value="' . $year_option . '"';
								if ($postdata['year'] == $year_option) echo ' selected';
								echo '>' . $year_option . '</option>' . "\n";
							} ?>
						</select>
					</div>
					<div class="col-sm-6 col-md-3">
						<label class="form-label mb-1" for="month"><?= __("Month"); ?></label>
						<select id="month" name="month" class="form-select form-select-sm">
							<option value="0"<?php if ($postdata['month'] == 0) echo ' selected'; ?>><?= __("All"); ?></option>
							<?php
							$month_names = [
								1 => __("January"), 2 => __("February"), 3 => __("March"),
								4 => __("April"), 5 => __("May"), 6 => __("June"),
								7 => __("July"), 8 => __("August"), 9 => __("September"),
								10 => __("October"), 11 => __("November"), 12 => __("December")
							];
							for ($m = 1; $m <= 12; $m++) {
								echo '<option value="' . $m . '"';
								if ($postdata['month'] == $m) echo ' selected';
								echo '>' . $month_names[$m] . '</option>' . "\n";
							}
							?>
						</select>
					</div>
					<div class="col-sm-6 col-md-3">
						<label class="form-label mb-1" for="mode"><?= __("Mode"); ?></label>
						<select id="mode" name="mode" class="form-select form-select-sm">
							<option value="All"<?php if ($postdata['mode'] == 'All') echo ' selected'; ?>><?= __("All"); ?></option>
							<?php
							foreach ($modes->result() as $mode) {
								if ($mode->submode == null) {
									echo '<option value="' . $mode->mode . '"';
									if ($postdata['mode'] == $mode->mode) echo ' selected';
									echo '>' . $mode->mode . '</option>' . "\n";
								} else {
									echo '<option value="' . $mode->submode . '"';
									if ($postdata['mode'] == $mode->submode) echo ' selected';
									echo '>' . $mode->submode . '</option>' . "\n";
								}
							}
							?>
						</select>
					</div>
					<div class="col-sm-6 col-md-3">
						<button type="submit" class="btn btn-sm btn-primary me-1"><?= __("Show"); ?></button>
						<button type="submit" formaction="<?php echo site_url('awards/dxmarathon_export'); ?>" class="btn btn-sm btn-secondary"><?= __("Export ADIF"); ?></button>
					</div>
				</div>
			</form>
		</div>
	</div>

	<?php if (empty($country_array) && empty($zone_array)) {
		echo '<div class="alert alert-danger" role="alert">' . __("No results found for your search criteria. Please try again.") . '</div>';
	} else { ?>

	<div class="mt-4">
		<h3><?= __("Summary"); ?></h3>
		<table style="width:100%" class="table table-sm tablesummary table-bordered table-hover table-striped table-condensed text-center">
			<thead>
				<tr>
					<th><?= __("Countries"); ?></th>
					<th><?= __("CQ zones"); ?></th>
					<th><b><?= __("Score"); ?></b></th>
				</tr>
			</thead>
			<tbody>
				<tr>
					<td><?= count($country_array); ?></td>
					<td><?= count($zone_array); ?></td>
					<td><b><?= $score; ?></b></td>
				</tr>
			</tbody>
		</table>
	</div>

	<div class="mt-4">
		<h3><?= __("CQ zones worked"); ?></h3>
		<?php
		// Legend for the confirmation status columns
		echo '<div class="text-center">';
		echo __('Legend:');
		echo '<pre>'.__("(Q)SL-Paper-Card").", ";
		echo __("(L)oTW").", ";
		echo __("(e)QSL").", ";
		echo __('QR(Z)-"confirmation"').", ";
		echo __("(C)lublog").", ";
		echo __("(W)orked").'</pre>';
		echo "</div>";
		?>
		<table style="width:100%" class="table table-sm tabledxmarathon table-bordered table-hover table-striped table-condensed text-center">
			<thead>
				<tr>
					<th>#</th>
					<th><?= __("CQ Zone"); ?></th>
					<th><?= __("Status"); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php
				$i = 1;
				foreach ($zone_array as $zone) {
					$letters = '';
					if ($zone->qsl) $letters .= 'Q';
					if ($zone->lotw) $letters .= 'L';
					if ($zone->eqsl) $letters .= 'E';
					if ($zone->qrz) $letters .= 'Z';
					if ($zone->clublog) $letters .= 'C';

					echo '<tr>';
					echo '<td>' . $i++ . '</td>';
					echo '<td><a href=\'javascript:displayContacts("' . $zone->cqz . '","All","All","All","' . $postdata['mode'] . '","CQZone","","' . $postdata['datefrom'] . '","' . $postdata['dateto'] . '")\'>' . $zone->cqz . '</a></td>';
					if ($letters != '') {
						echo '<td><div class="bg-success awardsBgSuccess"><a href=\'javascript:displayContacts("' . $zone->cqz . '","All","All","All","' . $postdata['mode'] . '","CQZone","","' . $postdata['datefrom'] . '","' . $postdata['dateto'] . '")\'>' . $letters . '</a></div></td>';
					} else {
						echo '<td><div class="bg-danger awardsBgWarning"><a href=\'javascript:displayContacts("' . $zone->cqz . '","All","All","All","' . $postdata['mode'] . '","CQZone","","' . $postdata['datefrom'] . '","' . $postdata['dateto'] . '")\'>W</a></div></td>';
					}
					echo '</tr>' . "\n";
				}
				?>
			</tbody>
		</table>
	</div>

	<div class="mt-4">
		<h3><?= __("Countries worked"); ?></h3>
		<table style="width:100%" class="table table-sm tabledxmarathon table-bordered table-hover table-striped table-condensed text-center">
			<thead>
				<tr>
					<th>#</th>
					<th class="text-start"><?= __("Entity"); ?></th>
					<th><?= __("Prefix"); ?></th>
					<th><?= __("Status"); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php
				$i = 1;
				foreach ($country_array as $entity) {
					$letters = '';
					if ($entity->qsl) $letters .= 'Q';
					if ($entity->lotw) $letters .= 'L';
					if ($entity->eqsl) $letters .= 'E';
					if ($entity->qrz) $letters .= 'Z';
					if ($entity->clublog) $letters .= 'C';

					// Popup shows the QSOs that scored this country in the selected period
					$qso_link = 'javascript:displayContacts("' . $entity->key . '","All","All","All","' . $postdata['mode'] . '","DXMarathon","","' . $postdata['datefrom'] . '","' . $postdata['dateto'] . '")';

					echo '<tr>';
					echo '<td>' . $i++ . '</td>';
					echo '<td class="text-start"><a href=\'' . $qso_link . '\'>' . htmlspecialchars((string)$entity->name) . '</a></td>';
					echo '<td>' . htmlspecialchars((string)$entity->prefix) . '</td>';
					if ($letters != '') {
						echo '<td><div class="bg-success awardsBgSuccess"><a href=\'' . $qso_link . '\'>' . $letters . '</a></div></td>';
					} else {
						echo '<td><div class="bg-danger awardsBgWarning"><a href=\'' . $qso_link . '\'>W</a></div></td>';
					}
					echo '</tr>' . "\n";
				}
				?>
			</tbody>
		</table>
	</div>

	<?php } ?>

</div>
