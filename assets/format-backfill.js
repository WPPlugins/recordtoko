/*
 * RecordToko admin, Import tab: "Fill the format" (0.7.7). Asks the server for
 * one portion after another (admin-ajax.php, RecordToko_Format_Backfill) and
 * shows how far it is. Stop ends the run after the portion under way; the
 * server keeps its place, so Continue (or a press after a reload) goes on
 * from there. Without this script the button posts the form: one portion
 * per press.
 */
( function () {
	'use strict';
	var cfg  = window.recordtokoFormatFill;
	var form = document.getElementById( 'recordtoko-format-form' );
	if ( ! cfg || ! form || ! window.XMLHttpRequest ) {
		return;
	}
	var button    = form.querySelector( '[type="submit"]' );
	var stop      = document.getElementById( 'recordtoko-format-stop' );
	var box       = document.getElementById( 'recordtoko-format-progress' );
	var bar       = document.getElementById( 'recordtoko-format-bar' );
	var text      = document.getElementById( 'recordtoko-format-text' );
	var countLine = document.getElementById( 'recordtoko-format-count' );
	if ( ! button || ! stop || ! box || ! bar || ! text ) {
		return;
	}
	var running  = false;
	var stopping = false;
	var filled   = 0;
	var failures = 0;

	/** Fills %1$d, %2$d, … (and a lone %d) with the numbers given. */
	function fill( template, numbers ) {
		var out = String( template );
		numbers.forEach( function ( n, i ) {
			out = out.split( '%' + ( i + 1 ) + '$d' ).join( String( n ) );
		} );
		return out.split( '%d' ).join( String( numbers[ 0 ] ) );
	}

	function show( position, total ) {
		var pct = total > 0 ? Math.min( 100, Math.round( ( position / total ) * 100 ) ) : 100;
		form.setAttribute( 'data-position', String( position ) ); // where Continue starts showing from
		form.setAttribute( 'data-total', String( total ) );
		bar.style.width = pct + '%';
		text.textContent = fill( cfg.progressTpl, [ position, total, filled ] );
	}

	/** The run ends before every record is checked: the button goes on from here. */
	function halt( message ) {
		running         = false;
		stopping        = false;
		stop.hidden     = true;
		button.disabled = false;
		button.textContent = cfg.continueLabel;
		if ( message ) {
			text.textContent = message;
		}
	}

	function finish( data ) {
		running     = false;
		stop.hidden = true;
		bar.style.width = '100%';
		text.textContent = data.no_attribute ? cfg.noAttribute : fill( cfg.doneTpl, [ filled ] );
		if ( countLine && data.count_line ) {
			countLine.textContent = data.count_line;
		}
		if ( ! data.count || data.count.fill <= 0 ) {
			form.hidden = true;
		} else {
			button.disabled = false; // records whose save failed: they can be tried again
		}
	}

	function retry() {
		failures++;
		if ( failures >= 3 || stopping ) {
			halt( cfg.failedMsg );
			return;
		}
		window.setTimeout( step, 3000 );
	}

	function step() {
		var xhr = new XMLHttpRequest();
		xhr.open( 'POST', cfg.ajaxUrl, true );
		xhr.setRequestHeader( 'Content-Type', 'application/x-www-form-urlencoded' );
		xhr.onload = function () {
			if ( 403 === xhr.status ) {
				halt( cfg.expiredMsg ); // an expired nonce or session: no point in trying again
				return;
			}
			var res = null;
			try {
				res = JSON.parse( xhr.responseText );
			} catch ( e ) {
				res = null;
			}
			if ( 200 !== xhr.status || ! res || ! res.success || ! res.data ) {
				retry();
				return;
			}
			failures = 0;
			var data = res.data;
			filled += parseInt( data.filled, 10 ) || 0;
			show( parseInt( data.position, 10 ) || 0, parseInt( data.total, 10 ) || 0 );
			if ( data.done ) {
				finish( data );
				return;
			}
			if ( stopping ) {
				halt( cfg.stoppedMsg );
				return;
			}
			step();
		};
		xhr.onerror = retry;
		xhr.send( 'action=' + encodeURIComponent( cfg.action ) + '&nonce=' + encodeURIComponent( cfg.nonce ) );
	}

	form.addEventListener( 'submit', function ( event ) {
		event.preventDefault();
		if ( running ) {
			return;
		}
		running         = true;
		stopping        = false;
		failures        = 0;
		button.disabled = true;
		box.hidden      = false;
		stop.hidden     = false;
		stop.disabled   = false;
		show( parseInt( form.getAttribute( 'data-position' ), 10 ) || 0, parseInt( form.getAttribute( 'data-total' ), 10 ) || 0 );
		step();
	} );

	stop.addEventListener( 'click', function () {
		stopping      = true;
		stop.disabled = true;
		text.textContent = cfg.stoppingMsg;
	} );
}() );
