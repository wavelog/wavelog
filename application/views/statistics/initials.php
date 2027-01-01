<div class="container px-3 px-lg-4 mt-3 mb-3">
    <h2><?php echo $page_title; ?></h2>
	<div class="card">
		<div class="card-header">
			<?= __("This page allows you to view the initials of all EME QSOs you have worked. You can select a band and mode to filter the results."); ?>
		</div>
		<div class="card-body">
			<?php if ($worked_bands) { ?>
				<form>
					<!-- Select Basic -->
							<div class="mb-3 d-flex align-items-center row">
								<label class="w-auto control-label" for="band"><?= __("Band") ?></label>
								<div class="w-auto">
									<select id="band" name="band" class="form-select form-select-sm">
										<?php foreach($worked_bands as $band) {
											echo '<option value="' . $band . '">' . $band . '</option>'."\n";
										} ?>
									</select>
								</div>

								<label class="w-auto control-label" for="mode"><?= __("Mode") ?></label>
								<div class="w-auto">
									<select id="mode" name="mode" class="form-select form-select-sm">
										<option value="All" <?php if ($this->input->post('mode') == "All" || $this->input->method() !== 'post') echo ' selected'; ?> ><?= __("All") ?></option>
										<?php
										foreach($modes as $mode){
												echo '<option value="' . html_escape($mode) . '">' . html_escape($mode) . '</option>'."\n";
										}
										?>
									</select>
								</div>
							<label class="w-auto control-label" for="button1id"></label>
							<div class="w-auto">
								<button onclick="showinitials();" type="button" name="button1id" class="btn btn-sm btn-primary"><?= __("Show") ?></button>
							</div>
						</div>
				</form>
				<div class="resulttable"></div>
			<?php } else {
				echo __("No EME QSOs were found.");
			} ?>
		</div>
	</div>
</div>
