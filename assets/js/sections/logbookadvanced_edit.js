function editQsos() {
	const id_list = getSelectedIds();

	if (id_list.length === 0) {
		BootstrapDialog.alert({
			title: 'INFO',
			message: 'You need to select at least 1 row to use batch edit!',
			type: BootstrapDialog.TYPE_INFO,
			closable: false,
			draggable: false,
			callback: function (result) {
			}
		});
		return;
	}

	$('#editButton').prop("disabled", true);

	$.ajax({
		url: base_url + 'index.php/logbookadvanced/editDialog',
		type: 'post',
		success: function (html) {
			BootstrapDialog.show({
				title: 'Batch edit for QSOs',
				size: BootstrapDialog.SIZE_WIDE,
				cssClass: 'options',
				nl2br: false,
				message: html,
				onshown: function(dialog) {
					prepareEditDialog();
					$('#saveButton').prop("disabled", true);
				},
				buttons: [{
					label: lang_admin_save,
					cssClass: 'btn-primary btn-sm',
					id: 'saveButton',
					action: function (dialogItself) {
						var column = $("#editColumn").val();
						if (column == 'date') {
							var value = $("#editDate").val();
							if (value.length == 0) {
								return;
							}
						}
						if (column == 'county' && ($("#editDxccState").val() == '' || $("#editDxccStateList").val() == '')) return;
					saveBatchEditQsos(id_list);

						$('#editButton').prop("disabled", false);
						$('#closeButton').prop("disabled", true);

						dialogItself.close();
					}
				},
				{
					label: lang_admin_close,
					cssClass: 'btn-sm',
					id: 'closeButton',
					action: function (dialogItself) {
						$('#editButton').prop("disabled", false);
						dialogItself.close();
					}
				}],
				onhide: function(dialogRef){
					$('#editButton').prop("disabled", false);
				},
			});
		}
	});
}

function prepareEditDialog() {
	$('#editDxcc').html($('#dxcc').html());
	$('#editDxcc option[value=""]').remove();

	$('#editIota').html($('#iota').html());

	$('#editStationLocation').html($('#de').html());
	$('#editStationLocation option[value="All"]').remove();
	$('#editStationLocation option:first').prop('selected', true);

	propagationCopy();

	/*
	Populate the Satellite Names in edit dropdown
	*/
	$.getJSON(site_url + "/satellite/satellite_data", function( data ) {

		// Build the options array
		var items = [];
		$.each( data, function( key, val ) {
			items.push(
				'<option value="' + key + '">' + key + '</option>'
			);
		});

		// Add to the datalist
		$('#editSatellite').append(items.join( "" ));
		var option = $('<option>');
		option.val('').text('-');
		$('#editSatellite').prepend(option);
		$('#editSatellite').val('').trigger('chosen:updated');
	});

	$('#editColumn').change(function(){
		var type = $('#editColumn').val();
		changeEditType(type);
	});

	$('#editDxccState').change(function(){
		$('#editCountySelect').empty().hide();
		updateStateDropdown('#editDxccState', '#editDxccStateListLabel', $('#editColumn').val() == 'county' ? '#editCountyDiv' : '', '#editCountyInput', '#editDxccStateList');
	});

	$('#editDxccStateList').change(function(){
		if (!['6', '110', '291'].includes($('#editDxccState').val())) return;
		var state = $(this).val();
		$('#editCountySelect').show();
		$.getJSON(base_url + 'index.php/lookup/get_county', { state: $('option:selected', this).text() }, function(d) {
			$('#editCountySelect').empty().append(new Option('-', '')).append($.map(d, function(c) { return new Option(c.name, state + ',' + c.name); }));
		});
	});

	$('#clearSig').change(function(){
		if ($("#clearSig").prop("checked")) {
			$('#editSig').prop("disabled", true);
			$('#editSig').val("");
		} else {
			$('#editSig').prop("disabled", false);
		}
	});

	$('#clearSigInfo').change(function(){
		if ($("#clearSigInfo").prop("checked")) {
			$('#editSigInfo').prop("disabled", true);
			$('#editSigInfo').val("");
		} else {
			$('#editSigInfo').prop("disabled", false);
		}
	});
}

function propagationCopy() {
	promise = fixPropagation().then(propAppend);
}

function fixPropagation() {
	d = new $.Deferred();
	$('#editPropagation').html($('#selectPropagation').html());
	$('#editPropagation option[value=""]').remove();
	d.resolve();
	return d.promise()
}

function propAppend() {
	d = new $.Deferred();
	var option = $('<option>');
	option.val('').text('-');
	$('#editPropagation').prepend(option);
	$('#editPropagation').val('').trigger('chosen:updated');
	d.resolve();
	return d.promise()
}

function saveBatchEditQsos(id_list) {
	var column = $("#editColumn").val();
	var value;
	var value2;
	var value3;
	var value4;

	if (column == 'cqz') {
		value = $("#editCqz").val();
	}
	if (column == 'ituz') {
		value = $("#editItuz").val();
	}
	if (column == 'dxcc') {
		value = $("#editDxcc").val();
	}
	if (column == 'iota') {
		value = $("#editIota").val();
	}
	if (column == 'state' || column == 'county') {
		value = $("#editDxccStateList").val();
	}
	if (column == 'county') {
		value2 = $("#editCountySelect").val() ?? $("#editCountyInput").val();
	}
	if (column == 'propagation') {
		value = $("#editPropagation").val();
	}
	if (column == 'station') {
		value = $("#editStationLocation").val();
	}
	if (column == 'date') {
		value = $("#editDate").val();
	}
	if (column == 'band') {
		value = $("#editBand").val();
		value2 = $("#editBandRx").val();
	}
	if (column == 'frequency') {
		value = $("#editFrequency").val();
		value2 = $("#editFrequencyRx").val();
	}
	if (column == 'mode') {
		value = $("#editMode").val();
	}
	if (column == 'satellite') {
		value = $("#editSatellite").val();
		value2 = $("#editSatelliteMode").val();
		value3 = $("#editBand").val();
		value4 = $("#editBandRx").val();
	}
	if (column == 'contest') {
		value = $("#editContest").val();
	}
	if (column == 'qslsent' || column == 'qslreceived') {
		value = $("#editQsl").val();
	}
	if (column == 'lotwsent' || column == 'lotwreceived') {
		value = $("#editLoTW").val();
	}
	if (column == 'qrzsent' || column == 'qrzreceived') {
		value = $("#editQrz").val();
	}
	if (column == 'dclsent' || column == 'dclreceived') {
		value = $("#editDcl").val();
	}
	if (column == 'eqslsent' || column == 'eqslreceived') {
		value = $("#editEqsl").val();
	}
	if (column == 'clublogsent' || column == 'clublogreceived') {
		value = $("#editClublog").val();
	}
	if (column == 'continent') {
		value = $("#editContinent").val();
	}
	if (column == 'region') {
		value = $("#editRegion").val();
	}
	if (column == 'sota' || column == 'pota' || column == 'wwff' || column == 'gridsquare' || column == 'comment' || column == 'operator' || column == 'qslvia' || column == 'qslmsg' || column == 'stationpower' || column == 'stxstring' || column == 'rsts' || column == 'rstr' || column == 'name' || column == 'qth') {
		value = $("#editTextInput").val();
	}
	if (column == 'distance') {
		value = $("#editDistanceInput").val();
	}
	if (column == 'dok') {
		value = $("#editDokInput").val();
	}
	if (column == 'gridsquare') {
		value = $("#editGridsquareInput").val();
	}
	if (column == 'qslsentmethod' || column == 'qslreceivedmethod') {
		value = $("#editQslMethod").val();
	}
	if (column == 'sig') {
		value = $("#editSig").val();
		value2 = $("#clearSig").prop('checked');
		value3 = $("#editSigInfo").val();
		value4 = $("#clearSigInfo").prop('checked');
	}

	$.ajax({
		url: base_url + 'index.php/logbookadvanced/saveBatchEditQsos',
		type: 'post',
		data: {
			ids: JSON.stringify(id_list, null, 2),
			column: column,
			value: value,
			value2: value2,
			value3: value3,
			value4: value4
		},
		success: function (data) {
			if (data != []) {
				$.each(data, function(k, v) {
					updateRow(this);
					unselectQsoID(this.qsoID);
				});
			}

			var applied = Array.isArray(data) ? data.length : 0;
			var skipped = id_list.length - applied;
			if (skipped > 0) {
				BootstrapDialog.alert({
					title: lang_gen_advanced_logbook_warning,
					message: lang_lba_edit_skipped.replace('%d', skipped).replace('%d', id_list.length),
					type: BootstrapDialog.TYPE_WARNING,
				});
			}
		}
	});
}

function changeEditType(type) {
	$('#editCqz').hide();
	$('#editItuz').hide();
	$('#editIota').hide();
	$('#editDxcc').hide();
	$('#editState').hide();
	$('#editPropagation').hide();
	$('#editStationLocation').hide();
	$('#editTextInput').hide();
	$('#editDate').hide();
	$('#editBand').hide();
	$('#editBandTxLabel').hide();
	$('#editMode').hide();
	$('#editSatellite').hide();
	$('#editSatelliteMode').hide();
	$('#editSatelliteModeLabel').hide();
	$('#editBandRx').hide();
	$('#editBandRxLabel').hide();
	$('#editDxccState').hide();
	$('#editDxccStateList').hide();
	$('#editDxccStateListLabel').hide();
	$('#editCountyDiv').hide();
	$('#editContest').hide();
	$('#editLoTW').hide();
	$('#editContinent').hide();
	$('#editQrz').hide();
	$('#editDcl').hide();
	$('#saveButton').prop("disabled", false);
	$('#editEqsl').hide();
	$('#editRegion').hide();
	$('#editClublog').hide();
	$('#editDistanceInputLabel').hide();
	$('#editDistanceInput').hide();
	$('#editDokInput').hide();
	$('#editGridsquareInput').hide();
	$('#editQsl').hide();
	$('#editQslMethod').hide();
	$('#editFrequency').hide();
	$('#editFrequencyRx').hide();
	$('#editFrequencyTxLabel').hide();
	$('#editFrequencyRxLabel').hide();
	$('#editSig').hide();
	$('#clearSig').hide();
	$('#clearSigLabel').hide();
	$('#editSigLabel').hide();
	$('#editSigInfo').hide();
	$('#clearSigInfo').hide();
	$('#clearSigInfoLabel').hide();
	$('#editSigInfoLabel').hide();
	if (type == "dxcc") {
		$('#editDxcc').show();
	} else if (type == "iota") {
		$('#editIota').show();
	} else if (type == "cqz") {
		$('#editCqz').show();
	} else if (type == "ituz") {
		$('#editItuz').show();
	} else if (type == "state" || type == "county") {
		$('#editDxccState').show();
		$('#editDxccStateList').show();
		$('#editDxccStateListLabel').show();
		if (type == "county") $('#editDxccState').trigger('change');
	} else if (type == "propagation") {
		$('#editPropagation').show();
	} else if (type == "station") {
		$('#editStationLocation').show();
	} else if (type == "band") {
		$('#editBand').show();
		$('#editBandTxLabel').show();
		$('#editBandRx').show();
		$('#editBandRxLabel').show();
	} else if (type == "mode") {
		$('#editMode').show();
	} else if (type == "date") {
		$('#editDate').show();
	} else if (type == "satellite") {
		$('#editSatellite').show();
		$('#editSatelliteMode').show();
		$('#editSatelliteModeLabel').show();
		$('#editBand').show();
		$('#editBandRx').show();
		$('#editBandTxLabel').show();
		$('#editBandRxLabel').show();
	} else if (type == "contest") {
		$('#editContest').show();
	} else if (type == "qslsent" || type == "qslreceived") {
		$('#editQsl').show();
	} else if (type == "lotwsent" || type == "lotwreceived") {
		$('#editLoTW').show();
	} else if (type == "qrzsent" || type == "qrzreceived") {
		$('#editQrz').show();
	} else if (type == "dclsent" || type == "dclreceived") {
		$('#editDcl').show();
	} else if (type == "eqslsent" || type == "eqslreceived") {
		$('#editEqsl').show();
	} else if (type == "continent") {
		$('#editContinent').show();
	} else if (type == "stationpower") {
		$('#editTextInput').attr('type', 'number').attr('step', 'any').show();
	} else if (type == "sota" || type == "wwff" || type == "operator" || type == "pota" || type == "comment" || type == "qslvia" || type == "contest" || type == "qslmsg" || type == 'stxstring' || type == 'rsts' || type == 'rstr' || type == 'name' || type == 'qth') {
		$('#editTextInput').attr('type', 'text').removeAttr('step').show();
	} else if (type == "region") {
		$('#editRegion').show();
	} else if (type == "clublogsent"  || type == "clublogreceived") {
		$('#editClublog').show();
	} else if (type == "") {
		$('#saveButton').prop("disabled", true);
	} else if (type == "dok") {
		$('#editDokInput').show();
	} else if (type == "gridsquare") {
		$('#editGridsquareInput').show();
	} else if (type == "distance") {
		$('#editDistanceInput').show();
		$('#editDistanceInputLabel').show();
	} else if (type == "qslsentmethod" || type == "qslreceivedmethod") {
		$('#editQslMethod').show();
	} else if (type == "frequency") {
		$('#editFrequency').show();
		$('#editFrequencyRx').show();
		$('#editFrequencyTxLabel').show();
		$('#editFrequencyRxLabel').show();
	} else if (type == "sig") {
		$('#editSig').show();
		$('#clearSig').show();
		$('#clearSigLabel').show();
		$('#editSigLabel').show();
		$('#editSigInfo').show();
		$('#clearSigInfo').show();
		$('#clearSigInfoLabel').show();
		$('#editSigInfoLabel').show();
	}
}
