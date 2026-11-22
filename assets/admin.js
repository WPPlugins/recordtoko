/* RecordToko admin: poll import progress and render bar + log tail. */
( function () {
	'use strict';
	if ( typeof recordtokoProgress === 'undefined' ) {
		return;
	}
	var cfg   = recordtokoProgress;
	var bar   = document.getElementById( 'recordtoko-progress-bar-inner' );
	var text  = document.getElementById( 'recordtoko-progress-text' );
	var logEl = document.getElementById( 'recordtoko-log-tail' );
	if ( ! bar ) {
		return; // Geen lopende import op deze pagina.
	}
	// De balk-markup wordt ná de POST-verwerking gerenderd en draagt daarom de
	// actuele totalen; de ge-localize-de waarden zijn alleen terugvalwaarde.
	var wrap  = bar.parentElement;
	var total = parseInt( ( wrap && wrap.dataset.total ) || cfg.total, 10 ) || 0;
	var since = parseInt( ( wrap && wrap.dataset.since ) || cfg.since, 10 ) || 0;
	if ( ! total ) {
		return;
	}
	var failures = 0;

	function renderText( done, totalRows ) {
		return cfg.textTpl.split( '%1$d' ).join( done ).split( '%2$d' ).join( totalRows );
	}

	function stopWithMessage() {
		if ( text ) {
			text.textContent = cfg.stoppedMsg;
		}
	}

	function retryOrStop() {
		failures++;
		if ( failures >= 20 ) {
			stopWithMessage();
			return;
		}
		setTimeout( poll, 3000 );
	}

	function poll() {
		var xhr = new XMLHttpRequest();
		xhr.open( 'POST', cfg.ajaxUrl, true );
		xhr.setRequestHeader( 'Content-Type', 'application/x-www-form-urlencoded' );
		xhr.onload = function () {
			if ( 403 === xhr.status ) {
				stopWithMessage(); // Verlopen sessie/nonce: stoppen, niet eeuwig herhalen.
				return;
			}
			var res;
			try {
				res = JSON.parse( xhr.responseText );
			} catch ( e ) {
				retryOrStop();
				return;
			}
			if ( xhr.status !== 200 || ! res.success ) {
				retryOrStop();
				return;
			}
			failures = 0;
			var data = res.data;
			var done = total > 0 ? Math.min( total, data.count_since ) : total;
			var pct  = total > 0 ? Math.min( 100, Math.round( ( done / total ) * 100 ) ) : 100;
			bar.style.width = pct + '%';
			if ( text ) {
				text.textContent = renderText( done, total );
			}
			if ( logEl ) {
				logEl.innerHTML = '';
				( data.log || [] ).forEach( function ( entry ) {
					var li = document.createElement( 'li' );
					li.textContent = entry.time + ' — ' + entry.sku + ' — ' + entry.action + ': ' + entry.detail;
					logEl.appendChild( li );
				} );
			}
			if ( data.total > 0 ) {
				setTimeout( poll, 3000 );
			} else {
				bar.style.width = '100%';
				var heading = document.getElementById( 'recordtoko-progress-heading' );
				var reset   = document.querySelector( '.recordtoko-reset-form' );
				if ( heading && cfg.doneHeading ) {
					heading.textContent = cfg.doneHeading;
				}
				if ( reset ) {
					reset.style.display = 'none';
				}
				if ( text && cfg.doneTpl ) {
					text.textContent = cfg.doneTpl.split( '%d' ).join( Math.max( done, total ) );
				}
			}
		};
		xhr.onerror = function () {
			retryOrStop();
		};
		xhr.send( 'action=recordtoko_import_progress&nonce=' + encodeURIComponent( cfg.nonce ) + '&since=' + encodeURIComponent( since ) );
	}

	poll();
} )();
