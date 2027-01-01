<h5><?= __("Filtering on"); ?> <?php echo html_escape($filter); ?></h5>

<?php
$data['ispopup'] = $ispopup ?? '';
$this->load->view('view_log/partial/log_ajax');
?>
