var map;
var plotlayers=[];
var iconsList={'qso':{'color':'#E5A50A','icon':'fas fa-dot-circle'}};

var stationIcon = L.divIcon({className:'cspot_station'});
var qsoIcon = L.divIcon({className:'cspot_qso'}); //default (fas fa-dot-circle red)
var qsoconfirmIcon = L.divIcon({className:'cspot_qsoconfirm'});
var redIconImg = L.icon({ iconUrl: icon_dot_url, iconSize: [10, 10] }); // old //

var osmUrl = $('#leafembed').attr("tileUrl");

function ctrlWheelZoom(id) {
    let timer;
    const hint = Object.assign(document.createElement('div'), { textContent: lang_ctrl_wheel_zoom });
    Object.assign(hint.style, { position: 'absolute', top: '50%', left: '50%', transform: 'translate(-50%,-50%)', zIndex: 1000, padding: '6px 12px', borderRadius: '4px', pointerEvents: 'none', whiteSpace: 'nowrap', background: 'var(--bs-body-bg)', color: 'var(--bs-body-color)', border: '1px solid var(--bs-border-color)' });
    document.getElementById(id)?.addEventListener('wheel', e => {
        if (e.ctrlKey || e.metaKey) return;
        e.stopImmediatePropagation();
        e.currentTarget.append(hint);
        clearTimeout(timer);
        timer = setTimeout(() => hint.remove(), 2000);
    }, { passive: true });
}

// function to initialise map (can called alone, without plot) //
function initmap(ShowGrid='No', MapTag='map', options={}) {
    // set up the map
    map = new L.Map(MapTag);
    // create the tile layer with correct attribution
	var osmAttrib = option_map_tile_server_copyright;
    var osm = new L.TileLayer(osmUrl, {minZoom: 1, maxZoom: 12, attribution: osmAttrib});

	var printer = L.easyPrint({
		tileLayer: osm,
		sizeModes: ['Current'],
		filename: 'myMap',
		exportOnly: true,
		hideControlContainer: true
	}).addTo(map);

	// new syntax, use array by function argument //
	if (typeof options.q_lat!=="undefined") {
		_q_lat = options.q_lat;
	} else {
		if (typeof q_lat!=="undefined") {
			_q_lat = q_lat;
		} else {
			_q_lat = 0;
		}
	}
	if (typeof options.q_lng!=="undefined") {
		_q_lng = options.q_lng;
	} else {
		if (typeof q_lng!=="undefined") {
			_q_lng = q_lng;
		} else {
			_q_lng = 0;
		}
	}
	if (typeof options.q_zoom!=="undefined") {
		_q_zoom = options.q_zoom;
	} else {
		if (typeof q_zoom!=="undefined") {
			_q_zoom = q_zoom;
		} else {
			_q_zoom = 1;
		}
	}
	if (typeof options.url_qso!=="undefined") {
		_url_qso = options.url_qso;
	} else {
		if (typeof qso_loc!=="undefined") {
			_url_qso = qso_loc;
		} else {
			_url_qso = '';
			console.log('[ERROR] url with qso location not defined.');
		}
	}
	options.map_id = '#'+MapTag;

    // start the map in center of world, if nothing is defined
    map.setView(new L.LatLng(_q_lat, _q_lng), _q_zoom);
	map.addLayer(osm);
	//map.on('moveend', onMapMove); // all data load directecty, without interest in recharging during a movement
	var layerControl = new L.Control.Layers(null, { [lang_general_gridsquares]: maidenhead = L.maidenhead(), [lang_general_nightshadow]: nightshadow = L.terminator() }).addTo(map);
	if(ShowGrid == "Yes") { maidenhead.addTo(map); }

	if ((typeof options.initmap_only=="undefined") || (options.initmap_only!=true))  { initplot(_url_qso, options); }
}

// function to initialise plot on map - Don't forget the "map_id" arg on options, if call alone //
function initplot(_url_qso, options={}) {
	//console.log(_url_qso);
	// get map custon infos //
	if (_url_qso != '') {
		var _visitor = (typeof visitor==="undefined")?false:visitor;
		if (_visitor) {
			askForPlots(_url_qso, options);
		} else {
			let json_mapinfo = user_map_custom;

			if (typeof json_mapinfo.qso !== "undefined") {
				iconsList = json_mapinfo;
			}

			if(json_mapinfo.gridsquare_show == "1") {
				maidenhead.addTo(map);
			}

			if(json_mapinfo.nightshadow_show == "1") {
				nightshadow.addTo(map);
			}

			askForPlots(_url_qso, options);
		}
	}
}

function askForPlots(_url_qso, options={}) {
	removeMarkers();
	if (typeof options.dataPost !== "undefined") { _dataPost = options.dataPost; } else { _dataPost = {}; }
    $.ajax({
        url: _url_qso, type: 'POST', dataType: 'json', data: _dataPost,
        error: function() { console.log('[ERROR] ajax askForPlots() function return error.'); },
        success: function(plotjson) {
        	if ((typeof plotjson['markers'] !== "undefined")&&(plotjson['markers'].length>0)) {
				for (i=0;i<plotjson['markers'].length;i++) { createPlots(plotjson['markers'][i], plotjson.station); }
        	}
        	if ((typeof plotjson['station']!=="undefined")&&(plotjson['station'].icon!="0")) {
        		createPlots(plotjson['station']);
        	}
        	$.each(iconsList, function(icon, data){
        		$(options.map_id+' .cspot_'+icon).addClass(data.icon).css("color",data.color);
        	});
        }
    });
}

function createPlots(_plot, _station = null) {
	if (_station != null) {
		if ((_station.lng - _plot.lng) < -180) {
			_plot.lng = parseFloat(_plot.lng) -360;
		} else if ((_station.lng - _plot.lng) > 180) {
			_plot.lng = parseFloat(_plot.lng) +360;
		}
	}
	var plotll = new L.LatLng(_plot.lat,_plot.lng, true);
	if (typeof _plot.icon==="undefined") { _plot.icon = 'qsoIcon'; }
	if ((typeof iconsList.qsoconfirm!=="undefined")&&(typeof iconsList.qsoconfirm.icon!=="undefined")&&(iconsList.qsoconfirm.icon!="0")&&(typeof _plot.confirmed!=="undefined")&&(_plot.confirmed=='Y')) { _plot.icon = 'qsoconfirmIcon'; }
	eval('var plotmark = new L.Marker(plotll, {icon: '+_plot.icon+' })');
	plotmark.data=_plot;
	map.addLayer(plotmark);
	if ((typeof _plot.label!=="undefined")&&(typeof _plot.html!=="undefined")) {
		_plot.label = (_plot.label!="")?("<h3>"+_plot.label+"</h3>"):"";
		if ((_plot.label+_plot.html)!="") { plotmark.bindPopup(_plot.label+_plot.html); }
	}
	plotlayers.push(plotmark);
}

function removeMarkers() {
	for (i=0;i<plotlayers.length;i++) {
		map.removeLayer(plotlayers[i]);
	}
	plotlayers=[];
}
