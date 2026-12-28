// DX Calendar page: client-side filtering, search and counters

// Navigate to the Search page with the callsign POSTed, so the search
// input is pre-filled and the search auto-runs (see interface_assets/footer.php)
function dxcalSearchLogbook(call) {
	var form = document.createElement('form');
	form.method = 'post';
	form.action = base_url + 'index.php/search';
	var input = document.createElement('input');
	input.name = 'callsign';
	input.value = call;
	form.appendChild(input);
	document.body.appendChild(form);
	form.submit();
}

$(function () {
	var activeFilter = 'all';
	var searchTerm = '';

	function rowMatches(row) {
		var ok = true;
		if (activeFilter === 'onair') {
			ok = row.data('onair') == 1;
		} else if (activeFilter === 'needdxcc') {
			ok = row.data('needdxcc') == 1;
		} else if (activeFilter === 'unconf') {
			ok = row.data('unconf') == 1;
		} else if (activeFilter === 'neediota') {
			ok = row.data('neediota') == 1;
		}
		if (ok && searchTerm !== '') {
			ok = (row.data('search') || '').indexOf(searchTerm) !== -1;
		}
		return ok;
	}

	function applyFilters() {
		var shown = 0;
		$('.dxcal-month').each(function () {
			var month = $(this);
			var visible = 0;
			month.find('.dxcal-row').each(function () {
				var row = $(this);
				if (rowMatches(row)) {
					row.removeClass('d-none');
					visible++;
				} else {
					row.addClass('d-none');
				}
			});
			month.toggleClass('d-none', visible === 0);
			month.find('.dxcal-month-count').text(visible);
			shown += visible;
		});
		var counter = $('#dxcal-shown');
		counter.text(String(counter.data('template')).replace('%d', shown));
		$('#dxcal-no-match').toggleClass('d-none', shown !== 0);
	}

	$('.dxcal-filter').on('click', function () {
		$('.dxcal-filter').removeClass('active');
		$(this).addClass('active');
		activeFilter = $(this).data('filter');
		applyFilters();
	});

	$('#dxcal-search').on('input', function () {
		searchTerm = $(this).val().trim().toLowerCase();
		$('#dxcal-search-clear').toggleClass('visible', $(this).val() !== '');
		applyFilters();
	});

	// Clear (X) button: empty the input and re-run the filter
	$('#dxcal-search-clear').on('click', function () {
		$('#dxcal-search').val('').trigger('input').focus();
	});

	// Escape key while focused on the search input clears it as well
	$('#dxcal-search').on('keydown', function (e) {
		if (e.key === 'Escape' && $(this).val() !== '') {
			e.preventDefault();
			$(this).val('').trigger('input');
		}
	});
});
