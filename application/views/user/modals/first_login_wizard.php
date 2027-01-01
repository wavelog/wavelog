<div class="modal fade bg-black bg-opacity-50" id="firstLoginWizardModal" tabindex="-1" aria-labelledby="firstLoginWizardLabel" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-fullscreen-lg-down" style="max-height: 100vh;">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="firstLoginWizardLabel"><?= __("First Login Wizard") ?></h5>
            </div>
            <form action="<?php echo site_url('user/firstlogin_wizard_form'); ?>" method="post" style="display: inline;">
            <div class="modal-body" id="firstloginwizard_modal_content" style="overflow-y: auto; max-height: 75vh;">
                    <div class="row" style="margin-top: 20px;">
                        <div class="col-md-5" id="logo-container">
                            <img src="<?php echo $this->paths->cache_buster('/assets/logo/wavelog_logo_darkly.png'); ?>" alt="" style="max-width: 100%; height: auto; margin-top: 70px;">
                        </div>

                        <div class="col-md-7">
                            <?php if ($this->session->flashdata('fl_wiz_error') != '') { ?>
                                <div class="alert alert-danger" role="alert">
                                    <?php echo $this->session->flashdata('fl_wiz_error'); ?>
                                </div>
                            <?php } ?>
                            <h4 style="margin-top: 10px;"><?= __("Hello and Welcome to Wavelog!"); ?></h4>
                            <p style="margin-top: 20px;"><?= sprintf(__("Before you can start logging QSOs, we need to set up your first Station Location. You can find more information about how Station Locations and Logbooks work in our %sWiki here%s!"), '<a href="https://docs.wavelog.org/admin-guide/administration/station-setup/" target="_blank">', '</a>'); ?></p>
                            <p><?= __("Please provide some additional information so that Wavelog can create your first Station:"); ?></p>
                            <div class="container">
                                <div class="row mb-3 align-items-center">
                                    <div class="col-md-4">
                                        <label for="station_name" class="form-label mb-0"><?= __("Station Name"); ?></label>
                                    </div>
                                    <div class="col-md-8">
                                        <input type="text" class="form-control" id="station_name" name="station_name" placeholder="<?= __("Home QTH") ?>" required>
                                    </div>
                                </div>
                                <div class="row mb-3 align-items-center">
                                    <div class="col-md-4">
                                        <label for="station_callsign" class="form-label mb-0"><?= __("Station Callsign"); ?></label>
                                    </div>
                                    <div class="col-md-8">
                                        <input type="text" class="form-control uppercase" id="station_callsign" pattern="^\S+$" name="station_callsign" placeholder="4W7EST" required>
                                    </div>
                                </div>
                                <div class="row mb-3 align-items-center">
                                    <div class="col-md-4">
                                        <label for="station_dxcc" class="form-label mb-0"><?= __("Station DXCC"); ?></label>
                                    </div>
                                    <div class="col-md-8">
                                        <select class="form-control" id="station_dxcc" name="station_dxcc" required>
                                            <option value=""><?= __("Please select one"); ?></option>
                                            <?php foreach ($dxcc_list->result() as $dxcc) { ?>
                                                <?php $isDeleted = $dxcc->end !== NULL; ?>
                                                <option value="<?php echo $dxcc->adif; ?>">
                                                    <?php echo ucwords(strtolower($dxcc->name)) . ' - ' . $dxcc->prefix;
                                                    if ($isDeleted) {
                                                        echo ' (' . __("Deleted DXCC") . ')';
                                                    }
                                                    ?>
                                                </option>
                                            <?php } ?>
                                        </select>
                                    </div>
                                </div>
                                <div class="row mb-3 align-items-center">
                                    <div class="col-md-4">
                                        <p><?= __("Station Zones"); ?></p>
                                    </div>
                                    <div class="col-md-8">
                                        <div class="row gx-2">
                                            <div class="col-md-6">
                                                <select class="form-select" id="stationCQZoneInput" name="station_cqz" required>
                                                    <option value=""></option>
                                                    <?php
                                                    for ($i = 1; $i <= 40; $i++) {
                                                        echo '<option value="' . $i . '">' . $i . '</option>';
                                                    }
                                                    ?>
                                                </select>
                                                <small class="form-text text-muted"><?= __("CQ Zone"); ?> (<?= sprintf(_pgettext("zone lookup","%sLookup%s"),"<a href='https://zone-check.eu/?m=cq' target='_blank'>", "</a>"); ?>)</small>
                                            </div>
                                            <div class="col-md-6">
                                                <select class="form-select" id="stationITUZoneInput" name="station_ituz" required>
                                                    <option value=""></option>
                                                    <?php
                                                    for ($i = 1; $i <= 90; $i++) {
                                                        echo '<option value="' . $i . '">' . $i . '</option>';
                                                    }
                                                    ?>
                                                </select>
                                                <small class="form-text text-muted"><?= __("ITU Zone"); ?> (<?= sprintf(_pgettext("zone lookup","%sLookup%s"),"<a href='https://zone-check.eu/?m=itu' target='_blank'>", "</a>"); ?>)</small>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="row mb-3 align-items-center">
                                    <div class="col-md-4">
                                        <label for="station_locator" class="form-label mb-0"><?= __("Station Locator"); ?></label>
                                    </div>
                                    <div class="col-md-8">
                                        <input type="text" class="form-control uppercase" id="station_locator" name="station_locator" placeholder="HM54AP" required>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
            </div>
            <div class="modal-footer">

                <!-- Show more buttons if Clubstation enabled and user has rights -->
                <?php if ($this->config->item('special_callsign') && is_array($this->session->userdata('available_clubstations'))) { ?>
                    <?php if (count($this->session->userdata('available_clubstations')) > 1) { ?> 

                        <!-- If user has more than 1 clubstation, use dropdown -->
                        <div class="dropdown">  
                            <button class="btn btn-secondary dropdown-toggle" type="button" id="skipClubstationDropdown" data-bs-toggle="dropdown" aria-expanded="false">  
                                <?= __("Skip and Open Clubstation"); ?>  
                            </button>  
                            <ul class="dropdown-menu" aria-labelledby="skipClubstationDropdown">  
                                <?php foreach ($this->session->userdata('available_clubstations') as $clubstation) { ?>  
                                    <li>  
                                        <a class="dropdown-item" href="#"   
                                        onclick="clubswitch_modal('<?php echo $clubstation->user_id; ?>', <?php echo html_escape(js_escape($clubstation->user_callsign)); ?>); $('#firstLoginWizardModal').modal('hide'); return false;"  
                                        title="<?= sprintf(__("Switch to %s"), html_escape($clubstation->user_callsign)); ?>">  
                                            <?php echo html_escape($clubstation->user_callsign); ?>  
                                        </a>  
                                    </li>  
                                <?php } ?>  
                            </ul>  
                        </div>  

                    <?php } else { ?>
                        
                        <!-- Only show button, if only one clubstation -->
                        <?php foreach ($this->session->userdata('available_clubstations') as $clubstation) { ?>  
                                <a class="btn btn-secondary" href="#"   
                                onclick="clubswitch_modal('<?php echo $clubstation->user_id; ?>', <?php echo html_escape(js_escape($clubstation->user_callsign)); ?>); $('#firstLoginWizardModal').modal('hide'); return false;"  
                                title="<?= sprintf(__("Switch to %s"), html_escape($clubstation->user_callsign)); ?>">  
                                    <?= __("Skip and Open Clubstation"); ?> <?php echo html_escape($clubstation->user_callsign); ?>  
                                </a>  
                        <?php } ?>  

                    <?php } ?>

                <?php } ?>
                <button type="submit" class="btn btn-success"><?= __("Save and Start Logging"); ?></button>
            </div>
            </form>
        </div>
    </div>
</div>

<script>
(function() {
    var checkJQuery = setInterval(function() {
        if (window.jQuery) {
            clearInterval(checkJQuery);
            $(document).ready(function() {
                $("#station_callsign").on("focusout", function() {
                    if ($(this).val().length >= 3) {
                        var callsign = $(this).val().toUpperCase().replaceAll('Ø', '0');
                        var urlCallsign = callsign.replace(/\//g, "-");

                        var url = base_url + "index.php/logbook/json/" + urlCallsign + "/0/0";

                        $.getJSON(url, function(result) {
                            if (callsign === result.callsign) {
                                if (result.dxcc && result.dxcc.adif) {
                                    if ($("#station_dxcc").data('multiselect')) {
                                        $("#station_dxcc").multiselect('deselectAll', false);
                                        $("#station_dxcc").multiselect('select', result.dxcc.adif.toString());
                                        $("#station_dxcc").multiselect('refresh');
                                    } else {
                                        $("#station_dxcc").val(result.dxcc.adif);
                                        $("#station_dxcc").trigger('change');
                                    }
                                }
                                if (result.dxcc && result.dxcc.cqz) {
                                    $("#stationCQZoneInput").val(result.dxcc.cqz);
                                } else {
                                    $("#stationCQZoneInput").val("");
                                }
                                if (result.callsign_ituz) {
                                    $("#stationITUZoneInput").val(result.callsign_ituz);
                                } else {
                                    $("#stationITUZoneInput").val("");
                                }
                            }
                        }).fail(function() {
                        });
                    }
                });
            });
        }
    }, 100);
})();
</script>
