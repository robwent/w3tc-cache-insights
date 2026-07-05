/**
 * W3TC Cache Insights — Dashboard widget.
 *
 * Fills in cache sizes from the throttled /snapshot route (non-forced, so it
 * reuses the cached measurement) after the widget has already painted.
 */
( function () {
	'use strict';

	var apiFetch = window.wp && window.wp.apiFetch;
	var ns = ( window.W3TCCIWidget && window.W3TCCIWidget.namespace ) || 'w3tc-cache-insights/v1';
	var __ = ( window.wp && window.wp.i18n && window.wp.i18n.__ )
		? window.wp.i18n.__
		: function ( s ) { return s; };

	var widget = document.getElementById( 'w3tcci_dashboard' );
	if ( ! apiFetch || ! widget ) {
		return;
	}

	function setSize( module, text ) {
		var row = widget.querySelector( '[data-w3tcci-module="' + module + '"] .w3tcci-widget-size' );
		if ( row ) {
			row.textContent = text;
		}
	}

	apiFetch( { path: ns + '/snapshot' } ).then( function ( snapshot ) {
		Object.keys( snapshot.modules ).forEach( function ( key ) {
			var m = snapshot.modules[ key ];
			if ( ! m.enabled ) {
				return;
			}
			if ( m.type === 'disk' ) {
				var size = m.bytes_human || '0 B';
				if ( m.timeout_occurred ) {
					size = '≈ ' + size;
				}
				var items = ( m.items || 0 ).toLocaleString();
				setSize( key, size + ' · ' + items );
			} else if ( m.type === 'memory' ) {
				var b = snapshot.backends && snapshot.backends[ m.engine ];
				setSize( key, b && b.size_human ? b.size_human : __( 'in memory', 'w3tc-cache-insights' ) );
			}
		} );

		var meta = widget.querySelector( '.w3tcci-widget-meta' );
		if ( meta ) {
			var when = new Date( snapshot.generated_at * 1000 ).toLocaleTimeString();
			meta.textContent = ( snapshot.cached
				? __( 'as of', 'w3tc-cache-insights' )
				: __( 'measured', 'w3tc-cache-insights' ) ) + ' ' + when + '  ';
		}
	} ).catch( function () {
		widget.querySelectorAll( '.w3tcci-widget-size .w3tcci-widget-dash' ).forEach( function ( n ) {
			n.textContent = '—';
		} );
	} );
} )();
