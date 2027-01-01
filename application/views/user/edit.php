<div class="container">
	<br>
	<div class="d-flex justify-content-between align-items-center flex-wrap">
		<h3>
		  <?php if (isset($user_add)) {
			if ($clubstation) {
				echo __("Create Clubstation Account");
			} else {
				echo __("Create User Account");
			}
		  } else {
			echo __("Edit Account")." <small class=\"text-muted\">".html_escape($user_name)."</small>";
		  }
		  ?>

		</h3>
		<!-- Settings search box gets injected here by assets/js/sections/user.js -->
		<div id="wl-settings-search-slot"></div>
	</div>

	<?php if($this->session->flashdata('success')) { ?>
		<!-- Display Success Message -->
		<div class="alert alert-success">
		  <?php echo $this->session->flashdata('success'); ?>
		</div>
	<?php } ?>

	<?php if($this->session->flashdata('message')) { ?>
		<!-- Display Message -->
		<div class="alert-message error">
		  <?php echo $this->session->flashdata('message'); ?>
		</div>
	<?php } ?>

	<?php if(validation_errors()) { ?>
    <div class="alert alert-danger">
 		<?php echo validation_errors(); ?>
    </div>
	<?php } ?>

	<?php $this->load->helper('form'); ?>

	<form method="post" action="<?php echo $user_form_action; ?>" name="users" autocomplete="off">
	<input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>" />
	<div class="accordion user_edit">
		<!-- ZONE 1 / User General Information -->
		<div class="accordion-item">
			<h2 class="accordion-header" id="panelsStayOpen-H_user_general">
				<button class="accordion-button" type="button" data-bs-toggle="collapse" data-bs-target="#panelsStayOpen-B_user_general" aria-expanded="true" aria-controls="panelsStayOpen-B_user_general">
				<?= __("General Information"); ?></button>
			</h2>
			<div id="panelsStayOpen-B_user_general" class="accordion-collapse collapse show" aria-labelledby="panelsStayOpen-H_user_general">
				<div class="accordion-body">
					<div class="row">
						<!-- Account Information -->
						<div class="col-md">
							<div class="card">
								<div class="card-header"><?= __("Account"); ?></div>
								<div class="card-body">
									<?php
										// Returns true if the field is managed by the IdP and the user cannot change it
										$idp_locked = function($field) use ($external_account, $sso_claim_config) {
											return $external_account && isset($sso_claim_config[$field]) && empty($sso_claim_config[$field]['allow_manual_change']);
										};
										$idp_badge = '<span class="badge bg-secondary ms-1" data-bs-toggle="tooltip" title="' . $auth_header_locked_data_tip . '"><i class="fa fa-lock"></i> ' . $auth_header_locked_data_badge . '</span>';
									?>

									<div class="mb-3">
										<label>
											<?= __("Username"); ?>
											<?php if ($idp_locked('user_name')) { echo $idp_badge; } ?>
										</label>
										<?php if ($idp_locked('user_name')) { ?>
											<input class="form-control-plaintext fw-bold" name="user_name" value="<?= htmlspecialchars($user_name ?? '') ?>" readonly/>
										<?php } else { ?>
											<input class="form-control" type="text" name="user_name" value="<?php if(isset($user_name)) { echo html_escape($user_name); } ?>" <?php if (isset($user_name) && $user_name == 'demo' && file_exists('.demo') && $this->session->userdata('user_type') !== '99') { echo 'disabled'; } ?> />
											<?php if(isset($username_error)) { echo "<small class=\"badge bg-danger\">".$username_error."</small>"; } ?>
										<?php } ?>
									</div>

									<div class="mb-3">
										<label>
											<?= __("Email Address"); ?>
											<?php if ($idp_locked('user_email')) { echo $idp_badge; } ?>
										</label>
										<?php if ($idp_locked('user_email')) { ?>
											<input class="form-control-plaintext fw-bold" name="user_email" value="<?= htmlspecialchars($user_email ?? '') ?>" readonly/>
										<?php } else { ?>
											<input class="form-control" type="text" name="user_email" value="<?php if(isset($user_email)) { echo html_escape($user_email); } ?>" />
											<?php if(isset($email_error)) { echo "<small class=\"badge bg-danger\">".$email_error."</small>"; } ?>
										<?php } ?>
									</div>

									<?php if (!$auth_header_enable || ($auth_header_allow_direct_login && (!$external_account || !$auth_header_hide_password_field))){ ?>
									<div class="mb-3">
										<label><?= __("Password"); ?></label>
										<div class="input-group">
											<input class="form-control" type="password" name="user_password" value="<?php if(isset($user_password)) { echo html_escape($user_password); } ?>" />
											<span class="input-group-btn"><button class="btn btn-default btn-pwd-showhide" type="button"><i class="fa fa-eye-slash"></i></button></span>
										</div>
										<?php if($clubstation) { ?>
											<small class="text-muted"><?= __("Don't share this password with operators!"); ?></small>
										<?php } ?>
										<?php if(isset($password_error)) {
											echo "<small class=\"badge bg-danger\">".$password_error."</small>";
											} else if (!isset($user_add)) { ?>
										<?php } ?>
									</div>
									<?php } ?>

									<hr/>
									<div class="mb-3">
										<label><?= __("User Role"); ?></label>
										<?php if($this->session->userdata('user_type') == 99) { ?>
											<select class="form-select" name="user_type">
											<?php
												if ($clubstation) {
													echo '<option value="3" selected="selected">' . __("Clubstation") . '</option>';
												} else {
													$levels = $this->config->item('auth_level');
													foreach ($levels as $key => $value) {
														echo '<option value="'. $key . '" '. (($user_type ?? '') == $key ? "selected=\"selected\"":""). '>' . $value . '</option>';
													}
												}
											?>
											</select>
										<?php } else {
											$l = $this->config->item('auth_level');
											echo "<br><b>" . $l[$user_type] . "</b>";
										}?>
										<?php if ($clubstation) { ?>
											<input type="hidden" name="clubstation" value="1" />
										<?php } ?>
									</div>
								</div>
							</div>
						</div>

						<!-- Personal Information -->
						<div class="col-md">
							<div class="card">
								<div class="card-header"><?php if ($clubstation) { echo __("Callsign Owner"); } else { echo __("Personal");} ?></div>
								<div class="card-body">
									<div class="mb-3">
										<label>
											<?= __("First Name"); ?>
											<?php if ($idp_locked('user_firstname')) { echo $idp_badge; } ?>
										</label>
										<?php if ($idp_locked('user_firstname')) { ?>
											<input class="form-control-plaintext fw-bold" name="user_firstname" value="<?= htmlspecialchars($user_firstname ?? '') ?>" readonly/>
										<?php } else { ?>
											<input class="form-control" type="text" name="user_firstname" value="<?php if(isset($user_firstname)) { echo html_escape($user_firstname); } ?>" />
											<?php if(isset($firstname_error)) { echo "<small class=\"badge bg-danger\">".$firstname_error."</small>"; } ?>
										<?php } ?>
									</div>

									<div class="mb-3">
										<label>
											<?= __("Last Name"); ?>
											<?php if ($idp_locked('user_lastname')) { echo $idp_badge; } ?>
										</label>
										<?php if ($idp_locked('user_lastname')) { ?>
											<input class="form-control-plaintext fw-bold" name="user_lastname" value="<?= htmlspecialchars($user_lastname ?? '') ?>" readonly/>
										<?php } else { ?>
											<input class="form-control" type="text" name="user_lastname" value="<?php if(isset($user_lastname)) { echo html_escape($user_lastname); } ?>" />
											<?php if(isset($lastname_error)) { echo "<small class=\"badge bg-danger\">".$lastname_error."</small>"; } ?>
										<?php } ?>
									</div>
								</div>
							</div>
						</div>
						<!-- Ham Radio Information -->
						<div class="col-md">
							<div class="card">
								<div class="card-header"><?= __("Ham Radio"); ?></div>
								<div class="card-body">
									<div class="mb-3">
										<label>
											<?php if ($clubstation) { echo __("Special/Club Callsign"); } else { echo __("Callsign"); } ?>
											<?php if ($idp_locked('user_callsign')) { echo $idp_badge; } ?>
										</label>
										<?php if ($idp_locked('user_callsign')) { ?>
											<input class="form-control-plaintext fw-bold uppercase" name="user_callsign" value="<?= htmlspecialchars($user_callsign ?? '') ?>" readonly/>
										<?php } elseif ($callsign_locked ?? false) { ?>
											<input class="form-control-plaintext fw-bold uppercase" name="user_callsign" value="<?= html_escape($user_callsign ?? '') ?>" readonly/>
											<small class="form-text text-muted"><?= __("You are a member of a clubstation. Only an administrator can change your callsign."); ?></small>
										<?php } else { ?>
											<input class="form-control uppercase" type="text" name="user_callsign" pattern="^\S+$" value="<?php if(isset($user_callsign)) { echo html_escape($user_callsign); } ?>" />
											<?php if(isset($callsign_error)) { echo "<small class=\"badge bg-danger\">".$callsign_error."</small>"; } ?>
										<?php } ?>
									</div>

									<div class="mb-3">
										<label>
											<?= __("Gridsquare"); ?>
											<?php if ($idp_locked('user_locator')) { echo $idp_badge; } ?>
										</label>
										<?php if ($idp_locked('user_locator')) { ?>
											<input class="form-control-plaintext fw-bold uppercase" name="user_locator" value="<?= htmlspecialchars($user_locator ?? '') ?>" readonly/>
										<?php } else { ?>
											<input class="form-control uppercase" type="text" name="user_locator" value="<?php if(isset($user_locator)) { echo html_escape($user_locator); } ?>" />
											<?php if(isset($locator_error)) { echo "<small class=\"badge bg-danger\">".$locator_error."</small>"; } ?>
										<?php } ?>
									</div>
								</div>
							</div>
						</div>
					</div>
				</div>
			</div>
		</div>
		<!-- ZONE 2 / Wavelog -->
		<div class="accordion-item">
			<h2 class="accordion-header" id="panelsStayOpen-H_wavelog_general">
				<button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#panelsStayOpen-B_wavelog_general" aria-expanded="false" aria-controls="panelsStayOpen-B_wavelog_general">
				<?= __("Wavelog Preferences"); ?></button>
			</h2>
			<div id="panelsStayOpen-B_wavelog_general" class="accordion-collapse collapse" aria-labelledby="panelsStayOpen-H_wavelog_general">
				<div class="accordion-body">
					<div class="row mb-3">
						<!-- Wavelog Preferences -->
						<div class="col-md">
							<div class="card">
								<div class="card-header"><?= __("General"); ?></div>
								<div class="card-body">
									<div class="mb-3">
										<label><?= __("Theme").' / '.__("Stylesheet"); ?></label>
										<?php if(!isset($user_stylesheet)) { $user_stylesheet='darkly'; }?>
										<select class="form-select" id="user_stylesheet" name="user_stylesheet" required>
											<?php
											foreach ($themes as $theme) {
												echo '<option value="' . $theme->foldername . '" ' . (( $user_stylesheet == $theme->foldername)?'selected="selected"':"") . '>' . $theme->name . '</option>';
											}
											?>
										</select>
									</div>
									<hr/>
									<div class="mb-3">
										<label for="user_language"><?= __("Wavelog Language"); ?></label>
										<?php
										foreach ($existing_languages as $lang) {
											$options[$lang['folder']] = $this->genfunctions->country2flag($lang['flag']). " " . __($lang['name_en']);
										}
										echo form_dropdown('user_language', $options, $user_language);
										?>
										<small id="language_Help" class="form-text text-muted"><?= __("Choose Wavelog language."); ?></small>
									</div>
									<div class="mb-3">
										<label><?= __("Timezone"); ?></label>
										<?php
										if(!isset($user_timezone)) { $user_timezone='151'; }
										echo form_dropdown('user_timezone', $timezones, $user_timezone);
										?>
									</div>

									<div class="mb-3">
										<label for="SelectDateFormat"><?= __("Date Format"); ?></label>
										<?php if(!isset($user_date_format)) { $user_date_format='d/m/y'; }?>
										<select name="user_date_format" class="form-select" id="SelectDateFormat" aria-describedby="SelectDateFormatHelp">
											<option value="d/m/y" <?php if($user_date_format == "d/m/y") { echo "selected=\"selected\""; } ?>><?php echo date('d/m/y'); ?> - ( DD/MM/YY )</option>
											<option value="d/m/Y" <?php if($user_date_format == "d/m/Y") { echo "selected=\"selected\""; } ?>><?php echo date('d/m/Y'); ?> - ( DD/MM/YYYY )</option>
											<option value="m/d/y" <?php if($user_date_format == "m/d/y") { echo "selected=\"selected\""; } ?>><?php echo date('m/d/y'); ?> - ( MM/DD/YY )</option>
											<option value="m/d/Y" <?php if($user_date_format == "m/d/Y") { echo "selected=\"selected\""; } ?>><?php echo date('m/d/Y'); ?> - ( MM/DD/YYYY )</option>
											<option value="d.m.Y" <?php if($user_date_format == "d.m.Y") { echo "selected=\"selected\""; } ?>><?php echo date('d.m.Y'); ?> - ( DD.MM.YYYY )</option>
											<option value="y/m/d" <?php if($user_date_format == "y/m/d") { echo "selected=\"selected\""; } ?>><?php echo date('y/m/d'); ?> - ( YY/MM/DD )</option>
											<option value="Y-m-d" <?php if($user_date_format == "Y-m-d") { echo "selected=\"selected\""; } ?>><?php echo date('Y-m-d'); ?> - ( YYYY-MM-DD )</option>
											<option value="M d, Y" <?php if($user_date_format == "M d, Y") { echo "selected=\"selected\""; } ?>><?php echo date('M d, Y'); ?> - ( MMM DD, YYYY )</option>
											<option value="M d, y" <?php if($user_date_format == "M d, y") { echo "selected=\"selected\""; } ?>><?php echo date('M d, y'); ?> - ( MMM DD, YY )</option>
											<option value="d M y" <?php if($user_date_format == "d M y") { echo "selected=\"selected\""; } ?>><?php echo date('d M y'); ?> - ( DD MMM YY )</option>
										</select>
										<small id="SelectDateFormatHelp" class="form-text text-muted"><?= __("Select how you would like dates shown when logged into your account."); ?></small>
									</div>

									<div class="mb-3">
										<label for="user_measurement_base"><?= __("Measurement preference"); ?></label>
										<?php if(!isset($user_measurement_base)) { $user_measurement_base='M'; }?>
										<select class="form-select" id="user_measurement_base" name="user_measurement_base" aria-describedby="user_measurement_base_Help" required>
											<option value=''></option>
											<option value='K' <?php if($user_measurement_base == "K") { echo "selected=\"selected\""; } ?>><?= __("Kilometers"); ?></option>
											<option value='M' <?php if($user_measurement_base == "M") { echo "selected=\"selected\""; } ?>><?= __("Miles"); ?></option>
											<option value='N' <?php if($user_measurement_base == "N") { echo "selected=\"selected\""; } ?>><?= __("Nautical miles"); ?></option>
										</select>
										<small id="user_measurement_base_Help" class="form-text text-muted"><?= __("Choose which unit distances will be shown in"); ?></small>
									</div>
								</div>
							</div>
						</div>

						<div class="col-md">
							<!-- Logbook fields Setting -->
							<div class="card">
								<div class="card-header"><?= __("Logbook fields"); ?></div>
								<div class="card-body">
									<div class="mb-3">
										<label for="column1"><?= __("Choose column 1"); ?></label>
										<?php if(!isset($user_column1)) { $user_column1='Mode'; }?>
										<select class="form-select" id="column1" name="user_column1">
											<option value="Band" <?php if ($user_column1 == "Band") { echo " selected =\"selected\""; } ?>><?= __("Band"); ?></option>
											<option value="Frequency" <?php if ($user_column1 == "Frequency") { echo " selected =\"selected\""; } ?>><?= __("Frequency"); ?></option>
											<option value="Mode" <?php if ($user_column1 == "Mode") { echo " selected =\"selected\""; } ?>><?= __("Mode"); ?></option>
											<option value="RSTS" <?php if ($user_column1 == "RSTS") { echo " selected =\"selected\""; } ?>><?= __("RST (S)"); ?></option>
											<option value="RSTR" <?php if ($user_column1 == "RSTR") { echo " selected =\"selected\""; } ?>><?= __("RST (R)"); ?></option>
											<option value="Country" <?php if ($user_column1 == "Country") { echo " selected =\"selected\""; } ?>><?= __("Country"); ?></option>
											<option value="IOTA" <?php if ($user_column1 == "IOTA") { echo " selected =\"selected\""; } ?>><?= __("IOTA"); ?></option>
											<option value="SOTA" <?php if ($user_column1 == "SOTA") { echo " selected =\"selected\""; } ?>><?= __("SOTA"); ?></option>
											<option value="WWFF" <?php if ($user_column1 == "WWFF") { echo " selected =\"selected\""; } ?>><?= __("WWFF"); ?></option>
											<option value="POTA" <?php if ($user_column1 == "POTA") { echo " selected =\"selected\""; } ?>><?= __("POTA"); ?></option>
											<option value="DOK" <?php if ($user_column1 == "DOK") { echo " selected =\"selected\""; } ?>><?= __("DOK"); ?></option>
											<option value="State" <?php if ($user_column1 == "State") { echo " selected =\"selected\""; } ?>><?= __("State"); ?></option>
											<option value="Grid" <?php if ($user_column1 == "Grid") { echo " selected =\"selected\""; } ?>><?= __("Gridsquare"); ?></option>
											<option value="Distance" <?php if ($user_column1 == "Distance") { echo " selected =\"selected\""; } ?>><?= __("Distance"); ?></option>
											<option value="Operator" <?php if ($user_column1 == "Operator") { echo " selected =\"selected\""; } ?>><?= __("Operator"); ?></option>
											<option value="Name" <?php if ($user_column1 == "Name") { echo " selected =\"selected\""; } ?>><?= __("Name"); ?></option>
											<option value="Bearing" <?php if ($user_column1 == "Bearing") { echo " selected =\"selected\""; } ?>><?= __("Bearing"); ?></option>
										</select>
									</div>

									<div class="mb-3">
										<label for="column2"><?= __("Choose column 2"); ?></label>
										<?php if(!isset($user_column2)) { $user_column2='RSTS'; }?>
										<select class="form-select" id="column2" name="user_column2">
											<option value="Band" <?php if ($user_column2 == "Band") { echo " selected =\"selected\""; } ?>><?= __("Band"); ?></option>
											<option value="Frequency" <?php if ($user_column2 == "Frequency") { echo " selected =\"selected\""; } ?>><?= __("Frequency"); ?></option>
											<option value="Mode" <?php if ($user_column2 == "Mode") { echo " selected =\"selected\""; } ?>><?= __("Mode"); ?></option>
											<option value="RSTS" <?php if ($user_column2 == "RSTS") { echo " selected =\"selected\""; } ?>><?= __("RST (S)"); ?></option>
											<option value="RSTR" <?php if ($user_column2 == "RSTR") { echo " selected =\"selected\""; } ?>><?= __("RST (R)"); ?></option>
											<option value="Country" <?php if ($user_column2 == "Country") { echo " selected =\"selected\""; } ?>><?= __("Country"); ?></option>
											<option value="IOTA" <?php if ($user_column2 == "IOTA") { echo " selected =\"selected\""; } ?>><?= __("IOTA"); ?></option>
											<option value="SOTA" <?php if ($user_column2 == "SOTA") { echo " selected =\"selected\""; } ?>><?= __("SOTA"); ?></option>
											<option value="WWFF" <?php if ($user_column2 == "WWFF") { echo " selected =\"selected\""; } ?>><?= __("WWFF"); ?></option>
											<option value="POTA" <?php if ($user_column2 == "POTA") { echo " selected =\"selected\""; } ?>><?= __("POTA"); ?></option>
											<option value="DOK" <?php if ($user_column2 == "DOK") { echo " selected =\"selected\""; } ?>><?= __("DOK"); ?></option>
											<option value="State" <?php if ($user_column2 == "State") { echo " selected =\"selected\""; } ?>><?= __("State"); ?></option>
											<option value="Grid" <?php if ($user_column2 == "Grid") { echo " selected =\"selected\""; } ?>><?= __("Gridsquare"); ?></option>
											<option value="Distance" <?php if ($user_column2 == "Distance") { echo " selected =\"selected\""; } ?>><?= __("Distance"); ?></option>
											<option value="Operator" <?php if ($user_column2 == "Operator") { echo " selected =\"selected\""; } ?>><?= __("Operator"); ?></option>
											<option value="Name" <?php if ($user_column2 == "Name") { echo " selected =\"selected\""; } ?>><?= __("Name"); ?></option>
											<option value="Bearing" <?php if ($user_column2 == "Bearing") { echo " selected =\"selected\""; } ?>><?= __("Bearing"); ?></option>
										</select>
									</div>

									<div class="mb-3">
										<label for="column3"><?= __("Choose column 3"); ?></label>
										<?php if(!isset($user_column3)) { $user_column3='RSTR'; }?>
										<select class="form-select" id="column3" name="user_column3">
											<option value="Band" <?php if ($user_column3 == "Band") { echo " selected =\"selected\""; } ?>><?= __("Band"); ?></option>
											<option value="Frequency" <?php if ($user_column3 == "Frequency") { echo " selected =\"selected\""; } ?>><?= __("Frequency"); ?></option>
											<option value="Mode" <?php if ($user_column3 == "Mode") { echo " selected =\"selected\""; } ?>><?= __("Mode"); ?></option>
											<option value="RSTS" <?php if ($user_column3 == "RSTS") { echo " selected =\"selected\""; } ?>><?= __("RST (S)"); ?></option>
											<option value="RSTR" <?php if ($user_column3 == "RSTR") { echo " selected =\"selected\""; } ?>><?= __("RST (R)"); ?></option>
											<option value="Country" <?php if ($user_column3 == "Country") { echo " selected =\"selected\""; } ?>><?= __("Country"); ?></option>
											<option value="IOTA" <?php if ($user_column3 == "IOTA") { echo " selected =\"selected\""; } ?>><?= __("IOTA"); ?></option>
											<option value="SOTA" <?php if ($user_column3 == "SOTA") { echo " selected =\"selected\""; } ?>><?= __("SOTA"); ?></option>
											<option value="WWFF" <?php if ($user_column3 == "WWFF") { echo " selected =\"selected\""; } ?>><?= __("WWFF"); ?></option>
											<option value="POTA" <?php if ($user_column3 == "POTA") { echo " selected =\"selected\""; } ?>><?= __("POTA"); ?></option>
											<option value="DOK" <?php if ($user_column3 == "DOK") { echo " selected =\"selected\""; } ?>><?= __("DOK"); ?></option>
											<option value="State" <?php if ($user_column3 == "State") { echo " selected =\"selected\""; } ?>><?= __("State"); ?></option>
											<option value="Grid" <?php if ($user_column3 == "Grid") { echo " selected =\"selected\""; } ?>><?= __("Gridsquare"); ?></option>
											<option value="Distance" <?php if ($user_column3 == "Distance") { echo " selected =\"selected\""; } ?>><?= __("Distance"); ?></option>
											<option value="Operator" <?php if ($user_column3 == "Operator") { echo " selected =\"selected\""; } ?>><?= __("Operator"); ?></option>
											<option value="Name" <?php if ($user_column3 == "Name") { echo " selected =\"selected\""; } ?>><?= __("Name"); ?></option>
											<option value="Bearing" <?php if ($user_column3 == "Bearing") { echo " selected =\"selected\""; } ?>><?= __("Bearing"); ?></option>
										</select>
									</div>

									<div class="mb-3">
										<label for="column4"><?= __("Choose column 4"); ?></label>
										<?php if(!isset($user_column4)) { $user_column4='Band'; }?>
										<select class="form-select" id="column4" name="user_column4">
											<option value="Band" <?php if ($user_column4 == "Band") { echo " selected =\"selected\""; } ?>><?= __("Band"); ?></option>
											<option value="Frequency" <?php if ($user_column4 == "Frequency") { echo " selected =\"selected\""; } ?>><?= __("Frequency"); ?></option>
											<option value="Mode" <?php if ($user_column4 == "Mode") { echo " selected =\"selected\""; } ?>><?= __("Mode"); ?></option>
											<option value="RSTS" <?php if ($user_column4 == "RSTS") { echo " selected =\"selected\""; } ?>><?= __("RST (S)"); ?></option>
											<option value="RSTR" <?php if ($user_column4 == "RSTR") { echo " selected =\"selected\""; } ?>><?= __("RST (R)"); ?></option>
											<option value="Country" <?php if ($user_column4 == "Country") { echo " selected =\"selected\""; } ?>><?= __("Country"); ?></option>
											<option value="IOTA" <?php if ($user_column4 == "IOTA") { echo " selected =\"selected\""; } ?>><?= __("IOTA"); ?></option>
											<option value="SOTA" <?php if ($user_column4 == "SOTA") { echo " selected =\"selected\""; } ?>><?= __("SOTA"); ?></option>
											<option value="WWFF" <?php if ($user_column4 == "WWFF") { echo " selected =\"selected\""; } ?>><?= __("WWFF"); ?></option>
											<option value="POTA" <?php if ($user_column4 == "POTA") { echo " selected =\"selected\""; } ?>><?= __("POTA"); ?></option>
											<option value="DOK" <?php if ($user_column4 == "DOK") { echo " selected =\"selected\""; } ?>><?= __("DOK"); ?></option>
											<option value="State" <?php if ($user_column4 == "State") { echo " selected =\"selected\""; } ?>><?= __("State"); ?></option>
											<option value="Grid" <?php if ($user_column4 == "Grid") { echo " selected =\"selected\""; } ?>><?= __("Gridsquare"); ?></option>
											<option value="Distance" <?php if ($user_column4 == "Distance") { echo " selected =\"selected\""; } ?>><?= __("Distance"); ?></option>
											<option value="Operator" <?php if ($user_column4 == "Operator") { echo " selected =\"selected\""; } ?>><?= __("Operator"); ?></option>
											<option value="Name" <?php if ($user_column4 == "Name") { echo " selected =\"selected\""; } ?>><?= __("Name"); ?></option>
											<option value="Bearing" <?php if ($user_column4 == "Bearing") { echo " selected =\"selected\""; } ?>><?= __("Bearing"); ?></option>
										</select>
									</div>

									<div class="mb-3">
										<label for="column5"><?= __("Choose column 5 (only for logbook)"); ?></label>
										<?php if(!isset($user_column5)) { $user_column5='Country'; }?>
										<select class="form-select" id="column5" name="user_column5">
											<option value="" <?php if ($user_column5 == "") { echo " selected =\"selected\""; } ?>></option>
											<option value="Band" <?php if ($user_column5 == "Band") { echo " selected =\"selected\""; } ?>><?= __("Band"); ?></option>
											<option value="Frequency" <?php if ($user_column5 == "Frequency") { echo " selected =\"selected\""; } ?>><?= __("Frequency"); ?></option>
											<option value="Mode" <?php if ($user_column5 == "Mode") { echo " selected =\"selected\""; } ?>><?= __("Mode"); ?></option>
											<option value="RSTS" <?php if ($user_column5 == "RSTS") { echo " selected =\"selected\""; } ?>><?= __("RST (S)"); ?></option>
											<option value="RSTR" <?php if ($user_column5 == "RSTR") { echo " selected =\"selected\""; } ?>><?= __("RST (R)"); ?></option>
											<option value="Country" <?php if ($user_column5 == "Country") { echo " selected =\"selected\""; } ?>><?= __("Country"); ?></option>
											<option value="IOTA" <?php if ($user_column5 == "IOTA") { echo " selected =\"selected\""; } ?>><?= __("IOTA"); ?></option>
											<option value="SOTA" <?php if ($user_column5 == "SOTA") { echo " selected =\"selected\""; } ?>><?= __("SOTA"); ?></option>
											<option value="WWFF" <?php if ($user_column5 == "WWFF") { echo " selected =\"selected\""; } ?>><?= __("WWFF"); ?></option>
											<option value="POTA" <?php if ($user_column5 == "POTA") { echo " selected =\"selected\""; } ?>><?= __("POTA"); ?></option>
											<option value="DOK" <?php if ($user_column5 == "DOK") { echo " selected =\"selected\""; } ?>><?= __("DOK"); ?></option>
											<option value="State" <?php if ($user_column5 == "State") { echo " selected =\"selected\""; } ?>><?= __("State"); ?></option>
											<option value="Grid" <?php if ($user_column5 == "Grid") { echo " selected =\"selected\""; } ?>><?= __("Gridsquare"); ?></option>
											<option value="Distance" <?php if ($user_column5 == "Distance") { echo " selected =\"selected\""; } ?>><?= __("Distance"); ?></option>
											<option value="Operator" <?php if ($user_column5 == "Operator") { echo " selected =\"selected\""; } ?>><?= __("Operator"); ?></option>
											<option value="Name" <?php if ($user_column5 == "Name") { echo " selected =\"selected\""; } ?>><?= __("Name"); ?></option>
											<option value="Location" <?php if ($user_column5 == "Location") { echo " selected =\"selected\""; } ?>><?= __("Station Location"); ?></option>
											<option value="Bearing" <?php if ($user_column5 == "Bearing") { echo " selected =\"selected\""; } ?>><?= __("Bearing"); ?></option>
											<option value="Propagation" <?php if ($user_column5 == "Propagation") { echo " selected =\"selected\""; } ?>><?= __("Propagation"); ?></option>
										</select>
									</div>
								</div>
							</div>
							<!-- Active Logbook locations -->
							<div class="card">
								<div class="card-header"><?= __("Station Location Options"); ?></div>
								<div class="card-body">
									<?php if(!isset($user_stations_active_log_only)) { $user_stations_active_log_only='0'; }?>
									<div class="d-flex align-items-start gap-2 mb-3">
										<input type="hidden" name="user_stations_active_log_only" value="0">
										<div class="form-check form-switch mt-1">
											<input class="form-check-input" type="checkbox" role="switch" id="stationsActiveLogOnly" name="user_stations_active_log_only" value="1" <?php if ($user_stations_active_log_only == 1) { echo 'checked'; } ?>>
										</div>
										<div>
											<label class="d-block mb-0" for="stationsActiveLogOnly"><?= __("Only show station locations linked to active logbook"); ?></label>
										</div>
									</div>
								</div>
							</div>
						</div>

						<!-- QSO Logging Options -->
						<div class="col-md">
							<div class="card">
								<div class="card-header"><?= __("QSO Logging Options"); ?></div>
								<div class="card-body">
									<?php if(!isset($user_qso_end_times)) { $user_qso_end_times='0'; }?>
									<div class="d-flex align-items-start gap-2 mb-3">
										<input type="hidden" name="user_qso_end_times" value="0">
										<div class="form-check form-switch mt-1">
											<input class="form-check-input" type="checkbox" role="switch" id="logendtimes" name="user_qso_end_times" value="1" <?php if ($user_qso_end_times == 1) { echo 'checked'; } ?>>
										</div>
										<div>
											<label class="d-block mb-0" for="logendtimes"><?= __("Log End Times for QSOs Separately"); ?></label>
											<small id="SelectDateFormatHelp" class="form-text text-muted"><?= __("Choose yes here if you want to log QSO start and end times separately. If set to 'No' the end time will be the same as start time."); ?></small>
										</div>
									</div>

									<hr />
									<?php if(!isset($user_qso_db_search_priority)) { $user_qso_db_search_priority='Y'; }?>
									<div class="d-flex align-items-start gap-2 mb-3">
										<input type="hidden" name="user_qso_db_search_priority" value="N">
										<div class="form-check form-switch mt-1">
											<input class="form-check-input" type="checkbox" role="switch" id="db_search_priority" name="user_qso_db_search_priority" value="Y" <?php if ($user_qso_db_search_priority == 'Y') { echo 'checked'; } ?>>
										</div>
										<div>
											<label class="d-block mb-0" for="db_search_priority"><?= __("Prioritize database search over external lookup"); ?></label>
											<small id="SelectDateFormatHelp" class="form-text text-muted"><?= __('When set to "Yes", callsign lookup will first use data from your previous QSOs before querying external services. Set to "No" to always use external lookup services instead.'); ?></small>
										</div>
									</div>
								<?php if(!isset($user_callbook_prefill)) { $user_callbook_prefill='default'; }?>
								<div class="mb-3">
									<label class="d-block mb-1"><?= __("Prefill fields from callbook while logging"); ?></label>
									<small class="form-text text-muted d-block mb-2"><?= __('Controls which sources populate the QSO fields (name, QTH, locator, etc.) when entering a callsign. DXCC lookup, the previous QSOs table and the callbook profile panel are always shown.'); ?></small>
									<div class="form-check">
										<input class="form-check-input" type="radio" name="user_callbook_prefill" id="callbook_prefill_default" value="default" <?php if ($user_callbook_prefill == 'default') { echo 'checked'; } ?>>
										<label class="form-check-label" for="callbook_prefill_default"><?= __("Callbook and previous QSOs (default)"); ?></label>
									</div>
									<div class="form-check">
										<input class="form-check-input" type="radio" name="user_callbook_prefill" id="callbook_prefill_logbook" value="logbook" <?php if ($user_callbook_prefill == 'logbook') { echo 'checked'; } ?>>
										<label class="form-check-label" for="callbook_prefill_logbook"><?= __("Only previous QSOs"); ?></label>
									</div>
									<div class="form-check">
										<input class="form-check-input" type="radio" name="user_callbook_prefill" id="callbook_prefill_none" value="none" <?php if ($user_callbook_prefill == 'none') { echo 'checked'; } ?>>
										<label class="form-check-label" for="callbook_prefill_none"><?= __("No prefill"); ?></label>
									</div>
								</div>
								<?php
								$prefill_lookback_locked = ($this->uri->segment(2) == 'add');
								if ($prefill_lookback_locked || !isset($user_prefill_lookback)) { $user_prefill_lookback = 10; } ?>
								<div class="mb-3">
									<label class="d-block mb-1" for="prefill_lookback"><?= __("Previous QSOs scanned for prefill"); ?></label>
									<small class="form-text text-muted d-block mb-2"><?= __('How many past QSOs with a callsign are checked for name, QTH, locator etc. 0 = callbook only (if configured).'); ?></small>
									<select class="form-select" id="prefill_lookback" name="user_prefill_lookback"<?php if ($prefill_lookback_locked) { echo ' disabled'; } ?>>
										<?php for ($i = 0; $i <= 10; $i++) {
											$selected_attribute_value = $user_prefill_lookback == $i ? " selected =\"selected\"" : "";
											printf("<option value=\"{$i}\"{$selected_attribute_value}>{$i}</option>");
										} ?>
									</select>
								</div>

								<hr />
								<?php if(!isset($user_show_profile_image)) { $user_show_profile_image='0'; }?>
									<div class="d-flex align-items-start gap-2 mb-3">
										<input type="hidden" name="user_show_profile_image" value="0">
										<div class="form-check form-switch mt-1">
											<input class="form-check-input" type="checkbox" role="switch" id="profileimages" name="user_show_profile_image" value="1" <?php if ($user_show_profile_image == 1) { echo 'checked'; } ?>>
										</div>
										<div>
											<label class="d-block mb-0" for="profileimages"><?= __("Show profile picture of QSO partner from qrz.com/hamqth.com profile in the log QSO section."); ?></label>
											<small class="form-text text-muted"><?= __("Please set your qrz.com/hamqth.com credentials in the general config file."); ?></small>
										</div>
									</div>

									<hr />
									<?php if(!isset($user_qth_lookup)) { $user_qth_lookup='0'; }?>
									<div class="d-flex align-items-start gap-2 mb-3">
										<input type="hidden" name="user_qth_lookup" value="0">
										<div class="form-check form-switch mt-1">
											<input class="form-check-input" type="checkbox" role="switch" id="qthlookup" name="user_qth_lookup" value="1" <?php if ($user_qth_lookup == 1) { echo 'checked'; } ?>>
										</div>
										<div>
											<label class="d-block mb-0" for="qthlookup"><?= __("Location auto lookup."); ?></label>
											<small class="form-text text-muted"><?= __("If set, gridsquare is fetched based on location name."); ?></small>
										</div>
									</div>

									<?php if(!isset($user_sota_lookup)) { $user_sota_lookup='0'; }?>
									<div class="d-flex align-items-start gap-2 mb-3">
										<input type="hidden" name="user_sota_lookup" value="0">
										<div class="form-check form-switch mt-1">
											<input class="form-check-input" type="checkbox" role="switch" id="sotalookup" name="user_sota_lookup" value="1" <?php if ($user_sota_lookup == 1) { echo 'checked'; } ?>>
										</div>
										<div>
											<label class="d-block mb-0" for="sotalookup"><?= __("SOTA auto lookup gridsquare and name for summit."); ?></label>
											<small class="form-text text-muted"><?= __("If set, name and gridsquare is fetched from the API and filled in location and locator."); ?></small>
										</div>
									</div>

									<?php if(!isset($user_wwff_lookup)) { $user_wwff_lookup='0'; }?>
									<div class="d-flex align-items-start gap-2 mb-3">
										<input type="hidden" name="user_wwff_lookup" value="0">
										<div class="form-check form-switch mt-1">
											<input class="form-check-input" type="checkbox" role="switch" id="wwfflookup" name="user_wwff_lookup" value="1" <?php if ($user_wwff_lookup == 1) { echo 'checked'; } ?>>
										</div>
										<div>
											<label class="d-block mb-0" for="wwfflookup"><?= __("WWFF auto lookup gridsquare and name for reference."); ?></label>
											<small class="form-text text-muted"><?= __("If set, name and gridsquare is fetched from the API and filled in location and locator."); ?></small>
										</div>
									</div>

									<?php if(!isset($user_pota_lookup)) { $user_pota_lookup='0'; }?>
									<div class="d-flex align-items-start gap-2 mb-3">
										<input type="hidden" name="user_pota_lookup" value="0">
										<div class="form-check form-switch mt-1">
											<input class="form-check-input" type="checkbox" role="switch" id="potalookup" name="user_pota_lookup" value="1" <?php if ($user_pota_lookup == 1) { echo 'checked'; } ?>>
										</div>
										<div>
											<label class="d-block mb-0" for="potalookup"><?= __("POTA auto lookup gridsquare and name for park."); ?></label>
											<small class="form-text text-muted"><?= __("If set, name and gridsquare is fetched from the API and filled in location and locator."); ?></small>
										</div>
									</div>
									<div class="mb-3">
										<label for="qso-page-last-qso-count"><?= __("Number of previous contacts displayed on QSO page."); ?></label>
										<select class="form-select" id="qso-page-last-qso-count" name="user_qso_page_last_qso_count">
											<?php for ($i = 5 ; $i <= $qso_page_last_qso_count_limit; $i += 5) {
												$selected_attribute_value = $user_qso_page_last_qso_count == $i ? " selected =\"selected\"" : "";
												printf("<option value=\"{$i}\"{$selected_attribute_value}>{$i}</option>");
											} ?>
										</select>
									</div>
									<hr />
									<!--- DX Waterfall -->
									<div class="mb-3">
											<label for="user_dxwaterfall_enable"><?= __("DX Waterfall"); ?></label>
											<?php if(!isset($user_dxwaterfall_enable)) { $user_dxwaterfall_enable='N'; }?>
											<select class="form-select" id="user_dxwaterfall_enable" name="user_dxwaterfall_enable" aria-describedby="user_dxwaterfall_enable_Help" required>
												<option value='Y' <?php if($user_dxwaterfall_enable == "Y") { echo "selected=\"selected\""; } ?>><?= __("Enabled"); ?></option>
												<option value='E' <?php if($user_dxwaterfall_enable == "E") { echo "selected=\"selected\""; } ?>><?= __("Enabled").' '.__("squelched"); ?></option>
												<option value='N' <?php if($user_dxwaterfall_enable == "N") { echo "selected=\"selected\""; } ?>><?= __("Disabled"); ?></option>
											</select>
											<small id="user_dxwaterfall_enable_Help" class="form-text text-muted"><?= __("Show an interactive DX Cluster 'Waterfall' on the QSO logging page."); ?></small>
									</div>
								</div>
							</div>
						</div>
					</div>

					<div class="row mb-3">
						<!-- Menu Options -->
						<div class="col-md">
							<div class="card">
								<div class="card-header"><?= __("Menu Options"); ?></div>
								<div class="card-body">
									<?php if(!isset($user_show_notes)) { $user_show_notes='0'; }?>
									<div class="d-flex align-items-start gap-2 mb-3">
										<input type="hidden" name="user_show_notes" value="0">
										<div class="form-check form-switch mt-1">
											<input class="form-check-input" type="checkbox" role="switch" id="shownotes" name="user_show_notes" value="1" <?php if ($user_show_notes == 1) { echo 'checked'; } ?>>
										</div>
										<div>
											<label class="d-block mb-0" for="shownotes"><?= __("Show notes in the main menu."); ?></label>
										</div>
									</div>

									<hr/>

									<?php if(!isset($user_quicklog)) { $user_quicklog='0'; }?>
									<div class="d-flex align-items-start gap-2 mb-3">
										<input type="hidden" name="user_quicklog" value="0">
										<div class="form-check form-switch mt-1">
											<input class="form-check-input" type="checkbox" role="switch" id="quicklog" name="user_quicklog" value="1" <?php if ($user_quicklog == 1) { echo 'checked'; } ?>>
										</div>
										<div>
											<label class="d-block mb-0" for="quicklog"><?= __("Quicklog Field"); ?></label>
											<small id="SelectDateFormatHelp" class="form-text text-muted"><?= __("With this feature, you can log callsigns using the search field in the header."); ?></small>
										</div>
									</div>

									<div class="mb-3">
										<label for="quicklog_enter"><?= __("Quicklog - Action on press Enter"); ?></label>
										<?php if(!isset($user_quicklog_enter)) { $user_quicklog_enter='0'; }?>
										<select class="form-select" id="quicklog_enter" name="user_quicklog_enter">
											<option value="1" <?php if ($user_quicklog_enter == 1) { echo " selected =\"selected\""; } ?>><?= __("Search Callsign"); ?></option>
											<option value="0" <?php if ($user_quicklog_enter == 0) { echo " selected =\"selected\""; } ?>><?= __("Log Callsign"); ?></option>
										</select>
										<small id="SelectDateFormatHelp" class="form-text text-muted"><?= __("What action should be performed when Enter is pressed in the quicklog field?"); ?></small>
									</div>
									<?php if ($this->session->userdata('user_id') == $this->uri->segment(3)) { ?>
									<hr/>

									<div class="d-flex align-items-start gap-2 mb-3">
										<input type="hidden" name="user_locations_quickswitch" value="false">
										<div class="form-check form-switch mt-1">
											<input class="form-check-input" type="checkbox" role="switch" id="locations_quickswitch" name="user_locations_quickswitch" value="true" <?php if ($user_locations_quickswitch == 'true') { echo 'checked'; } ?>>
										</div>
										<div>
											<label class="d-block mb-0" for="locations_quickswitch"><?= __("Station Locations Quickswitch"); ?></label>
											<small id="SelectDateFormatHelp" class="form-text text-muted"><?= __("Show the Station Locations Quickswitch in the main menu. You can add locations by adding them to favourites at the station setup page."); ?></small>
										</div>
									</div>

									<div class="d-flex align-items-start gap-2 mb-3">
										<input type="hidden" name="user_utc_headermenu" value="false">
										<div class="form-check form-switch mt-1">
											<input class="form-check-input" type="checkbox" role="switch" id="utc_headermenu" name="user_utc_headermenu" value="true" <?php if ($user_utc_headermenu == 'true') { echo 'checked'; } ?>>
										</div>
										<div>
											<label class="d-block mb-0" for="utc_headermenu"><?= __("UTC Time in Menu"); ?></label>
											<small id="SelectDateFormatHelp" class="form-text text-muted"><?= __("Show the current UTC Time in the menu"); ?></small>
										</div>
									</div>

									<div class="d-flex align-items-start gap-2 mb-3">
										<input type="hidden" name="user_quick_theme_switcher" value="false">
										<div class="form-check form-switch mt-1">
											<input class="form-check-input" type="checkbox" role="switch" id="quick_theme_switcher" name="user_quick_theme_switcher" value="true" <?php if ($user_quick_theme_switcher == 'true') { echo 'checked'; } ?>>
										</div>
										<div>
											<label class="d-block mb-0" for="quick_theme_switcher"><?= __("Quick Theme Switcher"); ?></label>
											<small id="SelectDateFormatHelp" class="form-text text-muted"><?= __("Show the quick theme switcher in the header menu."); ?></small>
										</div>
									</div>
									<?php } ?>
								</div>
							</div>
						</div>

						<!-- Map Setting -->
						<?php if ($this->session->userdata('user_id') == $this->uri->segment(3)) { ?>
						<div class="col-md">
							<div class="card">
								<div class="card-header"><?= __("Map Settings"); ?></div>
								<div class="card-body">
									<div class="row"> <!-- Station -->
										<div class="mb-3 col-md-4">
											<label>&nbsp;</label><br/><label><?= __("Station"); ?></label>
										</div>
										<div class="mb-3 col-md-3">
											<label><?= __("Icon"); ?></label><br/>
											<div class="icon_selectBox" data-boxcontent="station">
											<input type="hidden" name="user_map_station_icon" value="<?php echo html_escape($user_map_station_icon); ?>">
											<div class="form-select icon_overSelect"><?php echo (($user_map_station_icon=="0")?substr(__("Not display"),0,10).'.':("<i class='".html_escape($user_map_station_icon)."'></i>")); ?></div>
											</div>
											<div class="col-md-3 icon_selectBox_data" data-boxcontent="station">
												<?php foreach($map_icon_select['station'] as $val) {
													echo "<label data-value='".$val."'>".(($val=="0")?__("Not displayed"):("<i class='".$val."'></i>"))."</label>";
												} ?>
											</div>
										</div>
										<div class="mb-3 col-md-2">
											<label><?= __("Colors"); ?></label><br/><input type="color" class="form-control user_icon_color" name="user_map_station_color" id="user_map_station_color" value="<?php echo html_escape($user_map_station_color); ?>" style="padding:initial;<?php echo ($user_map_station_icon=="0")?'display:none;':''; ?>" data-icon="station" /></div>
									</div>
									<div class="row"> <!-- QSO (default) -->
										<div class="mb-3 col-md-4">
											<label><?= __("QSO (worked, not confirmed)"); ?></label>
										</div>
										<div class="mb-3 col-md-3">
											<div class="icon_selectBox" data-boxcontent="qso">
											<input type="hidden" name="user_map_qso_icon" value="<?php echo html_escape($user_map_qso_icon ?? "fas fa-dot-circle"); ?>">
											<div class="form-select icon_overSelect"><?php echo "<i class='".html_escape($user_map_qso_icon ?? "fas fa-dot-circle")."'></i>"; ?></div>
											</div>
											<div class="col-md-3 icon_selectBox_data" data-boxcontent="qso">
												<?php foreach($map_icon_select['qso'] as $val) {
													echo "<label data-value='".$val."'><i class='".$val."'></i></label>";
												} ?>
											</div>
										</div>
										<div class="mb-3 col-md-2">
											<input type="color" class="form-control user_icon_color" name="user_map_qso_color" id="user_map_qso_color" value="<?php echo html_escape($user_map_qso_color ?? "#E5A50A"); ?>" style="padding:initial;" data-icon="qso" />
										</div>
									</div>
									<div class="row"> <!-- QSO (confirmed) -->
										<div class="mb-3 col-md-4">
											<label><?= __("QSO (confirmed)"); ?></label>
											<small class="form-text text-muted"><?= __("(If 'No', displayed as 'QSO (worked, not confirmed)')"); ?></small>
										</div>
										<div class="mb-3 col-md-3">
											<div class="icon_selectBox" data-boxcontent="qsoconfirm">
											<input type="hidden" name="user_map_qsoconfirm_icon" value="<?php echo html_escape($user_map_qsoconfirm_icon ?? "0"); ?>">
											<div class="form-select icon_overSelect"><?php echo ((!isset($user_map_qsoconfirm_icon) || $user_map_qsoconfirm_icon=="0")?__("No"):("<i class='".html_escape($user_map_qsoconfirm_icon ?? "")."'></i>")); ?></div>
											</div>
											<div class="col-md-3 icon_selectBox_data" data-boxcontent="qsoconfirm">
												<?php foreach($map_icon_select['qsoconfirm'] as $val) {
													echo "<label data-value='".$val."'>".(($val=="0")?__("No"):("<i class='".$val."'></i>"))."</label>";
												} ?>
											</div>
										</div>
										<div class="md-3 col-md-2">
											<input type="color" class="form-control user_icon_color" name="user_map_qsoconfirm_color" id="user_map_qsoconfirm_color" value="<?php echo html_escape($user_map_qsoconfirm_color ?? "#90EE90"); ?>" style="padding:initial;<?php echo (!isset($user_map_qsoconfirm_icon) || $user_map_qsoconfirm_icon=="0")?'display:none;':''; ?>" data-icon="qsoconfirm" />
										</div>
									</div>
									<div class="row"> <!-- Unworked (zones) color -->
										<div class="mb-3 col-md-4">
											<label><?= __("Unworked (e.g. Zones)"); ?></label>
											<small class="form-text text-muted"><?= __("(Color for unworked zones)"); ?></small>
										</div>
										<div class="mb-3 col-md-3">
										</div>
										<div class="md-3 col-md-2">
											<input type="color" class="form-control user_icon_color" name="user_map_unworked_color" id="user_map_unworked_color" value="<?php echo html_escape($user_map_unworked_color ?? "#CC372D"); ?>" style="padding:initial;" data-icon="unworked" />
										</div>
									</div>
									<?php if(!isset($user_map_gridsquare_show)) { $user_map_gridsquare_show='1'; }?>
									<div class="d-flex align-items-start gap-2 mb-3">
										<input type="hidden" name="user_map_gridsquare_show" value="0">
										<div class="form-check form-switch mt-1">
											<input class="form-check-input" type="checkbox" role="switch" id="user_map_gridsquare_show" name="user_map_gridsquare_show" value="1" <?php if ($user_map_gridsquare_show == 1) { echo 'checked'; } ?>>
										</div>
										<label class="d-block mb-0" for="user_map_gridsquare_show"><?= __("Show Locator"); ?></label>
									</div>
									<?php if(!isset($user_map_nightshadow_show)) { $user_map_nightshadow_show='0'; }?>
									<div class="d-flex align-items-start gap-2 mb-3">
										<input type="hidden" name="user_map_nightshadow_show" value="0">
										<div class="form-check form-switch mt-1">
											<input class="form-check-input" type="checkbox" role="switch" id="user_map_nightshadow_show" name="user_map_nightshadow_show" value="1" <?php if ($user_map_nightshadow_show == 1) { echo 'checked'; } ?>>
										</div>
										<label class="d-block mb-0" for="user_map_nightshadow_show"><?= __("Night Shadow"); ?></label>
									</div>
									<?php if(!isset($user_map_tile_style)) { $user_map_tile_style = 'map-follow'; } ?>
									<div class="mb-3">	<!-- Custom Map Tile Style -->
										<label for="user_map_tile_style"><?= __("Map Tile Style"); ?></label>
										<?php $styles = map_style_options(); $current = $user_map_tile_style ?? 'map-follow'; ?>
											<select class="form-select"	id="user_map_tile_style" name="user_map_tile_style" >
												<?php foreach ($styles as $slug => $label): ?>
													<option value="<?= html_escape($slug); ?>" <?= $current == $slug ? 'selected' : ''; ?> ><?= html_escape($label); ?></option>
												<?php endforeach; ?>
											</select>
										<small class="form-text text-muted"><?= __("Choose the map tile rendering method; this will override the theme settings."); ?></small>
									</div>
								</div>
							</div>
						</div>
						<?php } ?>
					</div>

					<div class="row mb-3">
						<!-- Previous QSL -->
						<div class="col-md">
							<div class="card">
								<div class="card-header"><?= __("Previous QSL Type"); ?></div>
								<div class="card-body">
									<div class="row">
										<div class="mb-3">
											<label for="profileimages"><?= __("Select the type of QSL to show in the previous QSOs section."); ?></label>
											<?php if(!isset($user_previous_qsl_type)) { $user_previous_qsl_type='0'; }?>
											<select class="form-select" id="previousqsltype" name="user_previous_qsl_type">
												<option value="0" <?php if ($user_previous_qsl_type == 0) { echo " selected =\"selected\""; } ?>><?= __("QSL"); ?></option>
												<option value="1" <?php if ($user_previous_qsl_type == 1) { echo " selected =\"selected\""; } ?>><?= __("LoTW"); ?></option>
												<option value="2" <?php if ($user_previous_qsl_type == 2) { echo " selected =\"selected\""; } ?>><?= __("eQSL"); ?></option>
												<option value="4" <?php if ($user_previous_qsl_type == 4) { echo " selected =\"selected\""; } ?>><?= __("QRZ"); ?></option>
												<option value="8" <?php if ($user_previous_qsl_type == 8) { echo " selected =\"selected\""; } ?>><?= __("Clublog"); ?></option>
												<option value="16" <?php if ($user_previous_qsl_type == 16) { echo " selected =\"selected\""; } ?>><?= __("DCL"); ?></option>
											</select>
										</div>
									</div>

								</div>
							</div>
							<!-- Dashboard Settings -->
							<div class="card">
								<div class="card-header"><?= __("Dashboard Settings"); ?></div>
								<div class="card-body">
									<div class="row">
										<div class="mb-3">
											<label for="dashboard-last-qso-count"><?= __("Select the number of latest QSOs to be displayed on dashboard."); ?></label>
											<select class="form-select" id="dashboard-last-qso-count" name="user_dashboard_last_qso_count">
												<?php for ($i = 5 ; $i <= $dashboard_last_qso_count_limit; $i += 5) {
													$selected_attribute_value = $user_dashboard_last_qso_count == $i ? " selected =\"selected\"" : "";
													printf("<option value=\"{$i}\"{$selected_attribute_value}>{$i}</option>");
												} ?>
											</select>
											<small id="SelectDateFormatHelp" class="form-text text-muted"><?= __("Choose the number of latest QSOs to be displayed on dashboard."); ?></small>
										</div>

										<div class="mb-3">
											<label for="user_dashboard_map"><?= __("Show Dashboard Map"); ?></label>
											<?php if(!isset($user_dashboard_map)) { $user_dashboard_map='Y'; }?>
											<select class="form-select" id="user_dashboard_map" name="user_dashboard_map" aria-describedby="user_dashboard_map_Help" required>
												<option value='Y' <?php if($user_dashboard_map == "Y") { echo "selected=\"selected\""; } ?>><?= __("Map on top"); ?></option>
												<option value='map_at_left' <?php if($user_dashboard_map == "map_at_left") { echo "selected=\"selected\""; } ?>><?= __("Map at left"); ?></option>
												<option value='map_at_right' <?php if($user_dashboard_map == "map_at_right") { echo "selected=\"selected\""; } ?>><?= __("Map at right"); ?></option>
												<option value='N' <?php if($user_dashboard_map == "N") { echo "selected=\"selected\""; } ?>><?= __("No"); ?></option>
											</select>
											<small id="user_dashboard_map_Help" class="form-text text-muted"><?= __("Choose whether to show map on dashboard or not"); ?></small>
										</div>

										<?php
										if(!isset($user_dashboard_solar)) { $user_dashboard_solar='N'; }
										if ($user_dashboard_solar === 'Y') { $user_dashboard_solar = 'bottom'; } // legacy "on" maps to bottom
										?>
										<div class="mb-3">
											<label for="user_dashboard_solar"><?= __("Dashboard solar and propagation data"); ?></label>
											<select class="form-select" id="user_dashboard_solar" name="user_dashboard_solar" aria-describedby="user_dashboard_solar_Help" required>
												<option value='top' <?php if($user_dashboard_solar == 'top') { echo "selected=\"selected\""; } ?>><?= __("Top"); ?></option>
												<option value='bottom' <?php if($user_dashboard_solar == 'bottom') { echo "selected=\"selected\""; } ?>><?= __("Bottom"); ?></option>
												<option value='N' <?php if($user_dashboard_solar == 'N') { echo "selected=\"selected\""; } ?>><?= __("Off"); ?></option>
											</select>
											<small id="user_dashboard_solar_Help" class="form-text text-muted"><?= __("Show solar and propagation data on the dashboard above the active expeditions cards (Top), at the bottom of the dashboard (Bottom), or hide it (Off)."); ?></small>
										</div>

										<?php if(!isset($user_dashboard_banner)) { $user_dashboard_banner='Y'; }?>
										<div class="d-flex align-items-start gap-2 mb-3">
											<input type="hidden" name="user_dashboard_banner" value="false">
											<div class="form-check form-switch mt-1">
												<input class="form-check-input" type="checkbox" role="switch" id="user_dashboard_banner" name="user_dashboard_banner" value="true" <?php if ($user_dashboard_banner == 'true' || $user_dashboard_banner == 'Y') { echo 'checked'; } ?>>
											</div>
											<div>
												<label class="d-block mb-0" for="user_dashboard_banner"><?= __("Dashboard Notification Banner"); ?></label>
												<small id="user_dashboard_banner_Help" class="form-text text-muted"><?= __("This allows to disable the global notification banner on the dashboard."); ?></small>
											</div>
										</div>

										<?php if(!isset($user_dashboard_show_kpi_stats)) { $user_dashboard_show_kpi_stats='1'; }?>
										<div class="d-flex align-items-start gap-2 mb-3">
											<input type="hidden" name="user_dashboard_show_kpi_stats" value="0">
											<div class="form-check form-switch mt-1">
												<input class="form-check-input" type="checkbox" role="switch" id="dashboardShowKpiStats" name="user_dashboard_show_kpi_stats" value="1" <?php if ($user_dashboard_show_kpi_stats == 1) { echo 'checked'; } ?>>
											</div>
											<div>
												<label class="d-block mb-0" for="dashboardShowKpiStats"><?= __("Dashboard KPI statistics"); ?></label>
												<small id="dashboardShowKpiStats_Help" class="form-text text-muted"><?= __("This switches the display of the KPI statistics (Total QSOs, QSOs this year/month/today, Current Streak, Unique callsigns) on the dashboard."); ?></small>
											</div>
										</div>

										<?php if(!isset($user_dashboard_show_dxpeditions)) { $user_dashboard_show_dxpeditions='1'; }?>
										<div class="d-flex align-items-start gap-2 mb-3">
											<input type="hidden" name="user_dashboard_show_dxpeditions" value="0">
											<div class="form-check form-switch mt-1">
												<input class="form-check-input" type="checkbox" role="switch" id="dashboardShowDxpeditions" name="user_dashboard_show_dxpeditions" value="1" <?php if ($user_dashboard_show_dxpeditions == 1) { echo 'checked'; } ?>>
											</div>
											<div>
												<label class="d-block mb-0" for="dashboardShowDxpeditions"><?= __("Active Expeditions"); ?></label>
											</div>
										</div>
										<?php if(!isset($user_dashboard_show_contests)) { $user_dashboard_show_contests='1'; }?>
										<div class="d-flex align-items-start gap-2 mb-3">
											<input type="hidden" name="user_dashboard_show_contests" value="0">
											<div class="form-check form-switch mt-1">
												<input class="form-check-input" type="checkbox" role="switch" id="dashboardShowContests" name="user_dashboard_show_contests" value="1" <?php if ($user_dashboard_show_contests == 1) { echo 'checked'; } ?>>
											</div>
											<div>
												<label class="d-block mb-0" for="dashboardShowContests"><?= __("Active Contests"); ?></label>
											</div>
										</div>
										<?php foreach ([
											'dxcc'     => __("DXCCs Breakdown"),
											'qslcards' => __("QSL Cards"),
											'lotw'     => __("LoTW"),
											'eqsl'     => __("eQSL Cards"),
											'qrz'      => 'QRZ.com',
											'clublog'  => __("Club Log"),
											'vucc'     => __("VUCC-Grids"),
										] as $__pref => $__label): ?>
											<?php if(!isset(${'user_dashboard_show_'.$__pref})) { ${'user_dashboard_show_'.$__pref} = '1'; } ?>
											<div class="d-flex align-items-start gap-2 mb-3">
												<input type="hidden" name="user_dashboard_show_<?php echo $__pref; ?>" value="0">
												<div class="form-check form-switch mt-1">
													<input class="form-check-input" type="checkbox" role="switch" id="dashboardShow<?php echo ucfirst($__pref); ?>" name="user_dashboard_show_<?php echo $__pref; ?>" value="1" <?php if (${'user_dashboard_show_'.$__pref} == 1) { echo 'checked'; } ?>>
												</div>
												<div>
													<label class="d-block mb-0" for="dashboardShow<?php echo ucfirst($__pref); ?>"><?php echo $__label; ?></label>
												</div>
											</div>
										<?php endforeach; ?>
									</div>
								</div>
							</div>
						</div>
						<div class="col-md">
							<div class="card">
								<div class="card-header"><?= __("Show Fields on QSO Tab"); ?></div>
								<div class="card-body">
									<?php if(!isset($user_qso_show_map)) { $user_qso_show_map = 1; } ?>
									<div class="d-flex align-items-start gap-2 mb-3">
										<input type="hidden" name="user_qso_show_map" value="0">
										<div class="form-check form-switch mt-1">
											<input class="form-check-input" type="checkbox" role="switch" id="qsoShowMap" name="user_qso_show_map" value="1" <?php if ($user_qso_show_map == 1) { echo 'checked'; } ?>>
										</div>
										<div>
											<label class="d-block mb-0" for="qsoShowMap"><?= __("Show map at QSO-Window"); ?></label>
										</div>
									</div>
									<div class="row">
										<div class="mb-3">
											<label for="references_select"><?= __("The enabled items will be shown on the QSO tab rather than the General tab."); ?></label>
											<div class="form-check form-switch">
												<input name="user_iota_to_qso_tab" class="form-check-input" type="checkbox" role="switch" id="iotaToQsoTab" <?php if ($user_iota_to_qso_tab ?? false) { echo 'checked'; } ?>>
												<label class="form-check-label" for="iotaToQsoTab" ><?= __("IOTA Reference"); ?></label>
											</div>
											<div class="form-check form-switch">
												<input name="user_sota_to_qso_tab" class="form-check-input" type="checkbox" role="switch" id="sotaToQsoTab" <?php if ($user_sota_to_qso_tab ?? false) { echo 'checked'; } ?>>
												<label class="form-check-label" for="sotaToQsoTab" ><?= __("SOTA Reference"); ?></label>
											</div>
											<div class="form-check form-switch">
												<input name="user_wwff_to_qso_tab" class="form-check-input" type="checkbox" role="switch" id="wwffToQsoTab" <?php if ($user_wwff_to_qso_tab ?? false) { echo 'checked'; } ?>>
												<label class="form-check-label" for="wwffToQsoTab" ><?= __("WWFF Reference"); ?></label>
											</div>
											<div class="form-check form-switch">
												<input name="user_pota_to_qso_tab" class="form-check-input" type="checkbox" role="switch" id="potaToQsoTab" <?php if ($user_pota_to_qso_tab ?? false) { echo 'checked'; } ?>>
												<label class="form-check-label" for="potaToQsoTab" ><?= __("POTA Reference(s)"); ?></label>
											</div>
											<div class="form-check form-switch">
												<input name="user_sig_to_qso_tab" class="form-check-input" type="checkbox" role="switch" id="sigToQsoTab" <?php if ($user_sig_to_qso_tab ?? false) { echo 'checked'; } ?>>
												<label class="form-check-label" for="sigToQsoTab" ><?= __("SIG"); ?> / <?= __("SIG Info"); ?></label>
											</div>
											<div class="form-check form-switch">
												<input name="user_dok_to_qso_tab" class="form-check-input" type="checkbox" role="switch" id="dokToQsoTab" <?php if ($user_dok_to_qso_tab ?? false) { echo 'checked'; } ?>>
												<label class="form-check-label" for="dokToQsoTab" ><?= __("DOK"); ?></label>
											</div>
											<div class="form-check form-switch">
												<input name="user_station_to_qso_tab" class="form-check-input" type="checkbox" role="switch" id="stationToQsoTab" <?php if ($user_station_to_qso_tab ?? false) { echo 'checked'; } ?>>
												<label class="form-check-label" for="stationToQsoTab" ><?= __("Station Location"); ?></label>
											</div>
										</div>
									</div>
									<button type="button" onclick="clearRefSwitches();" class="btn btn-primary"><i class="fas fa-recycle"></i> <?= __("Reset"); ?></button>
								</div>
							</div>
						</div>
					</div>

					<?php if (!($this->config->item('disable_oqrs') ?? false)) { ?>

					<div class="row mb-3">
						<div class="col-md">
							<div class="card">
								<div class="card-header"><?= __("Online QSL request (OQRS) settings"); ?></div>
									<div class="card-body">
										<div class="row">
											<div class="mb-3">
												<label for="global_oqrs_text"><?= __("Global text"); ?></label>
												<input type="text" name="global_oqrs_text" class="form-control" id="global_oqrs_text" aria-describedby="global_oqrs_text" value="<?php echo html_escape($global_oqrs_text ?? ''); ?>">
												<small id="global_oqrs_text_help" class="form-text text-muted"><?= __("This text is an optional text that can be displayed on top of the OQRS page."); ?></small>
											</div>
											<?php if(!isset($oqrs_grouped_search)) { $oqrs_grouped_search='off'; }?>
											<div class="d-flex align-items-start gap-2 mb-3">
												<input type="hidden" name="oqrs_grouped_search" value="off">
												<div class="form-check form-switch mt-1">
													<input class="form-check-input" type="checkbox" role="switch" id="oqrs_grouped_search" name="oqrs_grouped_search" value="on" <?php if ($oqrs_grouped_search == 'on') { echo 'checked'; } ?>>
												</div>
												<div>
													<label class="d-block mb-0" for="oqrs_grouped_search"><?= __("Grouped search"); ?></label>
													<small id="oqrs_grouped_search_help" class="form-text text-muted"><?= __("When this is on, all station locations with OQRS active, will be searched at once."); ?></small>
												</div>
											</div>

											<?php if(!isset($oqrs_grouped_search_show_station_name)) { $oqrs_grouped_search_show_station_name='off'; }?>
											<div class="d-flex align-items-start gap-2 mb-3">
												<input type="hidden" name="oqrs_grouped_search_show_station_name" value="off">
												<div class="form-check form-switch mt-1">
													<input class="form-check-input" type="checkbox" role="switch" id="oqrs_grouped_search_show_station_name" name="oqrs_grouped_search_show_station_name" value="on" <?php if ($oqrs_grouped_search_show_station_name == 'on') { echo 'checked'; } ?>>
												</div>
												<div>
													<label class="d-block mb-0" for="oqrs_grouped_search_show_station_name"><?= __("Show station location name in grouped search results"); ?></label>
													<small id="oqrs_grouped_search_show_station_name_help" class="form-text text-muted"><?= __("If grouped search is ON, you can decide if the name of the station location shall be shown in the results table."); ?></small>
												</div>
											</div>

											<?php if(!isset($oqrs_auto_matching)) { $oqrs_auto_matching='on'; }?>
											<div class="d-flex align-items-start gap-2 mb-3">
												<input type="hidden" name="oqrs_auto_matching" value="off">
												<div class="form-check form-switch mt-1">
													<input class="form-check-input" type="checkbox" role="switch" id="oqrs_auto_matching" name="oqrs_auto_matching" value="on" <?php if ($oqrs_auto_matching == 'on') { echo 'checked'; } ?>>
												</div>
												<div>
													<label class="d-block mb-0" for="oqrs_auto_matching"><?= __("Automatic OQRS matching"); ?></label>
													<small id="oqrs_auto_matching_help" class="form-text text-muted"><?= __("If this is on, automatic OQRS matching will happen, and the system will try to match incoming requests with existing logs automatically."); ?></small>
												</div>
											</div>

											<?php if(!isset($oqrs_direct_auto_matching)) { $oqrs_direct_auto_matching='on'; }?>
											<div class="d-flex align-items-start gap-2 mb-3">
												<input type="hidden" name="oqrs_direct_auto_matching" value="off">
												<div class="form-check form-switch mt-1">
													<input class="form-check-input" type="checkbox" role="switch" id="oqrs_direct_auto_matching" name="oqrs_direct_auto_matching" value="on" <?php if ($oqrs_direct_auto_matching == 'on') { echo 'checked'; } ?>>
												</div>
												<div>
													<label class="d-block mb-0" for="oqrs_direct_auto_matching"><?= __("Automatic OQRS matching for direct requests"); ?></label>
													<small id="oqrs_direct_auto_matching_help" class="form-text text-muted"><?= __("If this is on, automatic OQRS matching for direct request will happen."); ?></small>
												</div>
											</div>

											<div class="mb-3">
												<label for="oqrs_delivery_method"><?= __("QSL delivery methods offered via OQRS"); ?></label>
												<select name="oqrs_delivery_method" class="form-select" id="oqrs_delivery_method">
													<option value="both"   <?php if(($oqrs_delivery_method ?? 'both') == "both")   echo 'selected'; ?>><?= __("Bureau and Direct"); ?></option>
													<option value="bureau" <?php if(($oqrs_delivery_method ?? 'both') == "bureau") echo 'selected'; ?>><?= __("Bureau only"); ?></option>
													<option value="direct" <?php if(($oqrs_delivery_method ?? 'both') == "direct") echo 'selected'; ?>><?= __("Direct only"); ?></option>
												</select>
												<small class="form-text text-muted"><?= __("Restrict which QSL delivery methods requesters can choose on your public OQRS page."); ?></small>
											</div>
										</div>
									</div>
							</div>
						</div>
					</div>

					<?php }	?>
				</div>
			</div>
		</div>
		<!-- ZONE 3 / Default Values -->
		<div class="accordion-item">
			<h2 class="accordion-header" id="panelsStayOpen-H_default_value">
				<button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#panelsStayOpen-B_default_value" aria-expanded="false" aria-controls="panelsStayOpen-B_default_value">
					<?= __("Default Values");?></button>
			</h2>
			<div id="panelsStayOpen-B_default_value" class="accordion-collapse collapse" aria-labelledby="panelsStayOpen-H_default_value">
				<div class="accordion-body">
					<div class="row">
						<!-- Default -->
						<div class="col-md">
							<div class="card">
								<!--<div class="card-header"><?= __("Settings for Default Band and Confirmation"); ?></div>-->
								<div class="card-body">
									<div class="mb-3">
										<label for="user_default_band"><?= __("Default Band"); ?></label>
										<?php if(!isset($user_default_band)) { $user_default_band='All'; }?>
										<select id="user_default_band" class="form-select" name="user_default_band">
											<option value="All"><?= __("All"); ?></option>;
											<?php foreach($bands as $band) {
												echo '<option value="'.$band.'" '.(($user_default_band == $band)?' selected="selected"':'').'>'.$band.'</option>'."\n";
											} ?>
										</select>
									</div>
									<div class="mb-3">
										<label class="my-1 me-2"><?= __("Default QSL-Methods"); ?></label>
										<div class="form-check-inline">
											<?php echo '<input class="form-check-input" type="checkbox" name="user_default_confirmation_qsl" id="user_default_confirmation_qsl"';
											if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'Q') !== false) {
												echo ' checked';
											} else if (!isset($user_default_confirmation)) {
												echo ' checked';
											}
											echo '>'; ?>
											<label class="form-check-label" for="user_default_confirmation_qsl"><?= __("QSL"); ?></label>
										</div>
										<div class="form-check-inline">
											<?php echo '<input class="form-check-input" type="checkbox" name="user_default_confirmation_lotw" id="user_default_confirmation_lotw"';
											if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'L') !== false) {
												echo ' checked';
											} else if (!isset($user_default_confirmation)) {
												echo ' checked';
											}
											echo '>'; ?>
											<label class="form-check-label" for="user_default_confirmation_lotw"><?= __("LoTW"); ?></label>
										</div>
										<div class="form-check-inline">
											<?php echo '<input class="form-check-input" type="checkbox" name="user_default_confirmation_eqsl" id="user_default_confirmation_eqsl"';
											if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'E') !== false) {
												echo ' checked';
											}
											echo '>'; ?>
											<label class="form-check-label" for="user_default_confirmation_eqsl"><?= __("eQSL"); ?></label>
										</div>
										<div class="form-check-inline">
											<?php echo '<input class="form-check-input" type="checkbox" name="user_default_confirmation_qrz" id="user_default_confirmation_qrz"';
											if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'Z') !== false) {
												echo ' checked';
											}
											echo '>'; ?>
											<label class="form-check-label" for="user_default_confirmation_qrz"><?= __("QRZ.com"); ?></label>
										</div>
										<div class="form-check-inline">
											<?php echo '<input class="form-check-input" type="checkbox" name="user_default_confirmation_clublog" id="user_default_confirmation_clublog"';
											if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'C') !== false) {
												echo ' checked';
											}
											echo '>'; ?>
											<label class="form-check-label" for="user_default_confirmation_clublog"><?= __("Clublog"); ?></label>
										</div>
										<div class="form-check-inline">
											<?php echo '<input class="form-check-input" type="checkbox" name="user_default_confirmation_dcl" id="user_default_confirmation_dcl"';
											if (isset($user_default_confirmation) && strpos($user_default_confirmation, 'D') !== false) {
												echo ' checked';
											}
											echo '>'; ?>
											<label class="form-check-label" for="user_default_confirmation_dcl"><?= __("DCL"); ?></label>
										</div>
									</div>
								</div>
							</div>
						</div>
					</div>
				</div>
			</div>
		</div>
		<!-- ZONE 4 / Third Party Services -->
		<div class="accordion-item">
			<h2 class="accordion-header" id="panelsStayOpen-H_confirmation_account">
				<button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#panelsStayOpen-B_confirmation_account" aria-expanded="false" aria-controls="panelsStayOpen-B_confirmation_account">
				<?= __("Third Party Services"); ?></button>
			</h2>
			<div id="panelsStayOpen-B_confirmation_account" class="accordion-collapse collapse" aria-labelledby="panelsStayOpen-H_confirmation_account">
				<div class="accordion-body">
					<div class="row">
						<!-- Logbook of the World -->
						<div class="col-md">
							<div class="card">
								<div class="card-header"><?= __("Logbook of the World"); ?></div>
								<div class="card-body">
									<div class="mb-3">
										<label><?= __("Logbook of The World (LoTW) Username"); ?></label>
										<input class="form-control" type="text" name="user_lotw_name" id="user_lotw_name" value="<?php if(isset($user_lotw_name)) { echo html_escape($user_lotw_name); } ?>" />
										<?php if(isset($userlotwname_error)) { echo "<small class=\"badge bg-danger\">".$userlotwname_error."</small>"; } ?>
									</div>

									<div class="mb-3">
										<label><?= __("Logbook of The World (LoTW) Password"); ?></label>
										<div class="input-group">
											<input class="form-control" type="password" id="user_lotw_password" name="user_lotw_password" value="<?php if(isset($user_lotw_password)) { echo html_escape($user_lotw_password); } ?>" />
											<span class="input-group-btn"><button class="btn btn-default btn-pwd-showhide" type="button"><i class="fa fa-eye-slash"></i></button></span>
											<button class="btn btn-secondary ld-ext-right" type="button" id="lotw_test_btn"><?= __("Test Login"); ?><div class="ld ld-ring ld-spin"></div></button>
										</div>
										<div class="alert mt-3" style="display: none;" id="lotw_test_txt"></div>
										<?php if(isset($lotwpassword_error)) {
											echo "<small class=\"badge bg-danger\">".$lotwpassword_error."</small>";
											} else if (!isset($user_add)) { ?>
										<?php } ?>
									</div>
								</div>
							</div>
						</div>

						<!-- eQSL -->
						<div class="col-md">
							<div class="card">
								<div class="card-header"><?= __("eQSL"); ?> <span class="badge text-bg-warning"><?= sprintf(__("Trouble? Check the %swiki%s."), '<a href="https://docs.wavelog.org/user-guide/qsl/eqsl/" target="_blank">', '</a>'); ?></span></div>
								<div class="card-body">
									<div class="mb-3">
										<label><?= __("eQSL.cc Username"); ?></label>
										<input class="form-control" type="text" name="user_eqsl_name" value="<?php if(isset($user_eqsl_name)) { echo html_escape($user_eqsl_name); } ?>" />
											<?php if(isset($eqslusername_error)) { echo "<small class=\"badge bg-danger\">".$eqslusername_error."</small>"; } ?>
									</div>

									<div class="mb-3">
										<label><?= __("eQSL.cc Password"); ?></label>
										<div class="input-group">
											<input class="form-control" type="password" name="user_eqsl_password" value="<?php if(isset($user_eqsl_password)) { echo html_escape($user_eqsl_password); } ?>" />
											<span class="input-group-btn"><button class="btn btn-default btn-pwd-showhide" type="button"><i class="fa fa-eye-slash"></i></button></span>
										</div>
										<?php if(isset($eqslpassword_error)) {
											echo "<small class=\"badge bg-danger\">".$eqslpassword_error."</small>";
											} else if (!isset($user_add)) { ?>
										<?php } ?>
									</div>
								</div>
							</div>
						</div>

						<!-- Club Log -->
						<div class="col-md">
							<div class="card">
								<div class="card-header"><?= __("Club Log"); ?></div>
								<div class="card-body">
									<div class="mb-3">
										<label><?= __("Club Log Email"); ?></label>
										<input class="form-control" type="email" name="user_clublog_name" id="user_clublog_name" value="<?php if(isset($user_clublog_name)) { echo html_escape($user_clublog_name); } ?>" />
										<?php if(isset($userclublogname_error)) { echo "<small class=\"badge bg-danger\">".$userclublogname_error."</small>"; } ?>
									</div>

									<div class="mb-3">
										<label><?= __("Club Log Password"); ?></label>
										<div class="input-group">
											<input class="form-control" type="password" name="user_clublog_password" id="user_clublog_password" value="<?php if(isset($user_clublog_password)) { echo html_escape($user_clublog_password); } ?>" />
											<span class="input-group-btn"><button class="btn btn-default btn-pwd-showhide" type="button"><i class="fa fa-eye-slash"></i></button></span>
											<button class="btn btn-secondary ld-ext-right" type="button" id="clublog_test_btn"><?= __("Test Login"); ?><div class="ld ld-ring ld-spin"></div></button>
										</div>
										<div class="alert mt-3" style="display: none;" id="clublog_test_txt"></div>
										<small class="form-text text-muted"><?= sprintf(__("If you have 2FA enabled at Clublog, you have to generate an App. Password to use Clublog in Wavelog. Visit %syour clublog settings page%s to do so."), '<a target="_blank" href="https://clublog.org/edituser.php?tab=7">', '</a>'); ?></small>
										<?php if(isset($clublogpassword_error)) {
											echo "<small class=\"badge bg-danger\">".$clublogpassword_error."</small>";
											} else if (!isset($user_add)) { ?>
										<?php } ?>
									</div>

									<div class="mb-3 form-check form-switch">
										<input class="form-check-input" type="checkbox" role="switch" id="clublog_oqrs_sync" name="clublog_oqrs_sync" value="1" <?php if (($clublog_oqrs_sync ?? '0') == 1) { echo 'checked'; } ?>>
										<label class="form-check-label" for="clublog_oqrs_sync"><?= __("Fetch Club Log OQRS requests"); ?></label>
										<small class="form-text text-muted d-block"><?= __("If enabled, OQRS requests made via Club Log are fetched during the Club Log sync and matching QSOs are marked as requested."); ?></small>
									</div>
								</div>
							</div>
						</div>
					</div>
				</div>
			</div>
		</div>
		<!-- ZONE 5 / Widgets -->
		<div class="accordion-item">
			<h2 class="accordion-header" id="panelsStayOpen-H_widget_settings">
				<button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#panelsStayOpen-B_widget_settings" aria-expanded="false" aria-controls="panelsStayOpen-B_widget_settings">
				<?= __("Widgets");?></button>
			</h2>
			<div id="panelsStayOpen-B_widget_settings" class="accordion-collapse collapse" aria-labelledby="panelsStayOpen-H_widget_settings">
				<div class="accordion-body">
					<div class="row">
						<!-- On-Air Widget Settings -->
						<div class="col-md">
							<div class="card">
								<div class="card-header"><?= __("On-Air widget"); ?></div>
								<div class="card-body">
									<?php if(!isset($on_air_widget_enabled)) { $on_air_widget_enabled='false'; }?>
									<div class="d-flex align-items-start gap-2 mb-3">
										<input type="hidden" name="on_air_widget_enabled" value="false">
										<div class="form-check form-switch mt-1">
											<input class="form-check-input" type="checkbox" role="switch" id="on_air_widget_enabled" name="on_air_widget_enabled" value="true" <?php if ($on_air_widget_enabled == 'true') { echo 'checked'; } ?>>
										</div>
										<div>
											<label class="d-block mb-0"><?= __("Enabled"); ?></label>
											<small class="form-text text-muted">
												<?= sprintf(__("Note: In order to use this widget, you need to have at least one CAT radio configured and working.")); ?>
												<?php if (isset($on_air_widget_url)) {
													// when adding user, the $on_air_widget_url url is not yet availalable, hence the if condition here
													print("<br>");
													printf(__("If enabled, widget will be available at %s."), "<a href='$on_air_widget_url' target='_blank'>$on_air_widget_url</a>");
												} ?>
											</small>
										</div>
									</div>
									<?php if(!isset($on_air_widget_display_last_seen)) { $on_air_widget_display_last_seen='false'; }?>
									<div class="d-flex align-items-start gap-2 mb-3">
										<input type="hidden" name="on_air_widget_display_last_seen" value="false">
										<div class="form-check form-switch mt-1">
											<input class="form-check-input" type="checkbox" role="switch" id="on_air_widget_display_last_seen" name="on_air_widget_display_last_seen" value="true" <?php if ($on_air_widget_display_last_seen == 'true') { echo 'checked'; } ?>>
										</div>
										<div>
											<label class="d-block mb-0"><?= __('Display "Last seen" time'); ?></label>
											<small class="form-text text-muted"><?= __("This setting control whether the 'Last seen' time is displayed in widget or not."); ?></small>
										</div>
									</div>
									<?php if(!isset($on_air_widget_display_radio_name)) { $on_air_widget_display_radio_name='false'; }?>
									<div class="d-flex align-items-start gap-2 mb-3">
										<input type="hidden" name="on_air_widget_display_radio_name" value="false">
										<div class="form-check form-switch mt-1">
											<input class="form-check-input" type="checkbox" role="switch" id="on_air_widget_display_radio_name" name="on_air_widget_display_radio_name" value="true" <?php if ($on_air_widget_display_radio_name == 'true') { echo 'checked'; } ?>>
										</div>
										<div>
											<label class="d-block mb-0"><?= __("Display radio name"); ?></label>
											<small class="form-text text-muted"><?= __("This setting controls whether the radio's name is displayed in the widget or not."); ?></small>
										</div>
									</div>
									<div class="mb-3">
										<label><?= __("Display only most recently updated radio"); ?></label>
										<?php if(!isset($on_air_widget_show_only_most_recent_radio)) { $on_air_widget_show_only_most_recent_radio='true'; }?>
										<select class="form-select" name="on_air_widget_show_only_most_recent_radio" id="on_air_widget_show_only_most_recent_radio">
										<option value="true" <?php if ($on_air_widget_show_only_most_recent_radio == "true") { echo 'selected="selected"'; } ?>><?= __("Yes"); ?></option>
										<option value="false" <?php if ($on_air_widget_show_only_most_recent_radio == "false") { echo 'selected="selected"'; } ?>><?= __("No, show all radios"); ?></option>
										</select>
										<small class="form-text text-muted"><?= __("If you have multiple CAT radios configured, this setting controls whether the widget should display all on-air radios of the user, or just the most recently updated one. In case you have only one radio, this setting has no effect."); ?></small>
									</div>
								</div>
							</div>
						</div>
					</div>
					<div class="row">
						<!-- QSOs Widget Settings -->
						<div class="col-md">
							<div class="card">
								<div class="card-header"><?= __("QSOs widget"); ?></div>
								<div class="card-body">
									<?php if(!isset($qso_widget_display_qso_time)) { $qso_widget_display_qso_time='false'; }?>
									<div class="d-flex align-items-start gap-2 mb-3">
										<input type="hidden" name="qso_widget_display_qso_time" value="false">
										<div class="form-check form-switch mt-1">
											<input class="form-check-input" type="checkbox" role="switch" id="qso_widget_display_qso_time" name="qso_widget_display_qso_time" value="true" <?php if ($qso_widget_display_qso_time == 'true') { echo 'checked'; } ?>>
										</div>
										<div>
											<label class="d-block mb-0"><?= __('Display exact QSO time'); ?></label>
											<small class="form-text text-muted"><?= __("This setting control whether exact QSO time should displayed in the QSO widget or not."); ?></small>
										</div>
									</div>
								</div>
							</div>
						</div>
					</div>
					<div class="row">
						<!-- Last LoTW Upload Widget Settings -->
						<div class="col-md">
							<div class="card">
								<div class="card-header"><?= __("Last LoTW Upload widget"); ?></div>
								<div class="card-body">
									<?php if(!isset($last_lotw_upload_widget_enabled)) { $last_lotw_upload_widget_enabled='false'; }?>
									<div class="d-flex align-items-start gap-2 mb-3">
										<input type="hidden" name="last_lotw_upload_widget_enabled" value="false">
										<div class="form-check form-switch mt-1">
											<input class="form-check-input" type="checkbox" role="switch" id="last_lotw_upload_widget_enabled" name="last_lotw_upload_widget_enabled" value="true" <?php if ($last_lotw_upload_widget_enabled == 'true') { echo 'checked'; } ?>>
										</div>
										<div>
											<label class="d-block mb-0"><?= __("Enabled"); ?></label>
											<small class="form-text text-muted">
												<?php if (isset($last_lotw_upload_widget_url)) {
													// when adding user, the $last_lotw_upload_widget_url url is not yet availalable, hence the if condition here
													printf(__("If enabled, widget will be available at %s."), "<a href='$last_lotw_upload_widget_url' target='_blank'>$last_lotw_upload_widget_url</a>");
												} ?>
											</small>
										</div>
									</div>
								</div>
							</div>
						</div>
					</div>
				</div>
			</div>
		</div>
		<!-- ZONE 6 / Miscellaneous -->
		<div class="accordion-item">
			<h2 class="accordion-header" id="panelsStayOpen-H_miscellaneous">
				<button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#panelsStayOpen-B_miscellaneous" aria-expanded="false" aria-controls="panelsStayOpen-B_miscellaneous">
				<?= __("Miscellaneous");?></button>
			</h2>
			<div id="panelsStayOpen-B_miscellaneous" class="accordion-collapse collapse" aria-labelledby="panelsStayOpen-H_miscellaneous">
				<div class="accordion-body">
					<div class="row">
						<!-- AMSAT Upload -->
						<div class="col-md">
							<div class="card">
								<div class="card-header"><?= __("AMSAT Status Upload"); ?></div>
								<div class="card-body">
									<?php if(!isset($user_amsat_status_upload)) { $user_amsat_status_upload='0'; }?>
									<div class="d-flex align-items-start gap-2 mb-3">
										<input type="hidden" name="user_amsat_status_upload" value="0">
										<div class="form-check form-switch mt-1">
											<input class="form-check-input" type="checkbox" role="switch" id="amsatstatusupload" name="user_amsat_status_upload" value="1" <?php if ($user_amsat_status_upload == 1) { echo 'checked'; } ?>>
										</div>
										<div>
											<label class="d-block mb-0" for="amsatsatatusupload"><?= __("Upload status of SAT QSOs to"); ?> <a href="https://status.amsat.org/" target="_blank">https://status.amsat.org/</a>.</label>
										</div>
									</div>
								</div>
							</div>
						</div>

						<!-- Mastodon -->
						<div class="col-md">
							<div class="card">
								<div class="card-header"><?= __("Mastodonserver"); ?></div>
								<div class="card-body">
									<div class="mb-3">
									<label><?= __("URL of Mastodonserver"); ?></label>
										<input class="form-control" type="text" name="user_mastodon_url" value="<?php if(isset($user_mastodon_url)) { echo html_escape($user_mastodon_url); } ?>" />
										<small class="form-text text-muted"><?= sprintf(__("Main URL of your Mastodon server, e.g. %s"), "<a href='https://radiosocial.de/' target='_blank'>https://radiosocial.de</a>"); ?></small>
									</div>
								</div>
							</div>
						</div>

						<!-- Winkeyer -->
						<div class="col-md">
							<div class="card">
								<div class="card-header"><?= __("Winkeyer"); ?></div>
								<div class="card-body">
									<?php if(!isset($user_winkey)) { $user_winkey='0'; }?>
									<div class="d-flex align-items-start gap-2 mb-3">
										<input type="hidden" name="user_winkey" value="0">
										<div class="form-check form-switch mt-1">
											<input class="form-check-input" type="checkbox" role="switch" id="user_winkeyer" name="user_winkey" value="1" <?php if ($user_winkey == 1) { echo 'checked'; } ?>>
										</div>
										<div>
											<label class="d-block mb-0"><?= __("Winkeyer Features Enabled"); ?></label>
											<small class="form-text text-muted"><?= sprintf(__("Winkeyer support in Wavelog is very experimental. Read the wiki first at %s before enabling."), "<a href='https://docs.wavelog.org/user-guide/integrations/winkey/' target='_blank'>https://docs.wavelog.org/user-guide/integrations/winkey/</a>"); ?></small>
										</div>
									</div>
								</div>
							</div>
						</div>
					</div>

					<div class="row">
						<!-- Hams.at Settings -->
						<div class="col-md">
							<div class="card">
								<div class="card-header"><?= __("Hams.at"); ?></div>
								<div class="card-body">
									<div class="mb-3">
									<label><?= __("Private Feed Key"); ?></label>
										<input class="form-control" type="text" name="user_hamsat_key" value="<?php if(isset($user_hamsat_key)) { echo html_escape($user_hamsat_key); } ?>" pattern="^\s*([a-f0-9]{8}-)([a-f0-9]{4}-){3}()[a-f0-9]{12}\s*$" />
										<small class="form-text text-muted"><?= sprintf(_pgettext("Hint for Hamsat API Key; uses Link", "See your profile at %s."), "<a href='https://hams.at/users/settings' target='_blank'>https://hams.at/users/settings</a>"); ?></small>
									</div>
									<?php if(!isset($user_hamsat_workable_only)) { $user_hamsat_workable_only='0'; }?>
									<div class="d-flex align-items-start gap-2 mb-3">
										<input type="hidden" name="user_hamsat_workable_only" value="0">
										<div class="form-check form-switch mt-1">
											<input class="form-check-input" type="checkbox" role="switch" id="user_hamsat_workable_only" name="user_hamsat_workable_only" value="1" <?php if ($user_hamsat_workable_only == 1) { echo 'checked'; } ?>>
										</div>
										<div>
											<label class="d-block mb-0"><?= __("Show Workable Passes Only"); ?></label>
											<small class="form-text text-muted"><?= __("If enabled shows only workable passes based on the gridsquare set in your hams.at account. Requires private feed key to be set."); ?></small>
										</div>
									</div>
								</div>
							</div>
						</div>

					</div>
				</div>
			</div>
		</div>
	</div>
	<input type="hidden" name="id" value="<?php echo html_escape($this->uri->segment(3)); ?>" />
	<button type="submit" class="btn btn-primary mb-5 mt-3"><i class="fas fa-save"></i> <?= __("Save Account"); ?></button>
</form>
</div>

<script>
	// Search-box UI strings for assets/js/sections/user.js, localized via __()/gettext.
	var lang_account_search_placeholder = "<?= __("Search settings"); ?>";
	var lang_account_search_clear       = "<?= __("Clear"); ?>";
	var lang_account_search_none        = "<?= __("No settings match your search."); ?>";
</script>
