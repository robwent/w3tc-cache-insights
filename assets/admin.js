/**
 * W3TC Cache Insights — admin dashboard.
 *
 * Fetches read-only cache state from the plugin's REST routes and renders it.
 * Uses wp.apiFetch so the REST nonce is handled for us.
 */
( function () {
	'use strict';

	var apiFetch = window.wp && window.wp.apiFetch;
	var ns = ( window.W3TCCI && window.W3TCCI.namespace ) || 'w3tc-cache-insights/v1';
	var app = document.getElementById( 'w3tcci-app' );
	var __ = ( window.wp && window.wp.i18n && window.wp.i18n.__ )
		? window.wp.i18n.__
		: function ( s ) { return s; };

	if ( ! apiFetch || ! app ) {
		return;
	}

	function el( tag, attrs, children ) {
		var node = document.createElement( tag );
		attrs = attrs || {};
		Object.keys( attrs ).forEach( function ( k ) {
			if ( k === 'class' ) {
				node.className = attrs[ k ];
			} else if ( k === 'text' ) {
				node.textContent = attrs[ k ];
			} else {
				node.setAttribute( k, attrs[ k ] );
			}
		} );
		( children || [] ).forEach( function ( c ) {
			if ( c ) {
				node.appendChild( typeof c === 'string' ? document.createTextNode( c ) : c );
			}
		} );
		return node;
	}

	function card( title, body ) {
		return el( 'div', { class: 'w3tcci-card' }, [
			el( 'h2', { text: title } ),
			body,
		] );
	}

	function num( n ) {
		if ( n === null || n === undefined || n === '' ) {
			return '—';
		}
		return Number( n ).toLocaleString();
	}

	function humanizeDuration( sec ) {
		sec = Number( sec ) || 0;
		if ( sec <= 0 ) {
			return __( 'never', 'w3tc-cache-insights' );
		}
		var d = Math.floor( sec / 86400 );
		if ( d >= 1 ) { return d + __( 'd', 'w3tc-cache-insights' ); }
		var h = Math.floor( sec / 3600 );
		if ( h >= 1 ) { return h + __( 'h', 'w3tc-cache-insights' ); }
		var m = Math.floor( sec / 60 );
		if ( m >= 1 ) { return m + __( 'm', 'w3tc-cache-insights' ); }
		return sec + __( 's', 'w3tc-cache-insights' );
	}

	function badge( on ) {
		return el( 'span', {
			class: 'w3tcci-badge ' + ( on ? 'is-on' : 'is-off' ),
			text: on ? __( 'On', 'w3tc-cache-insights' ) : __( 'Off', 'w3tc-cache-insights' ),
		} );
	}

	function renderModules( snapshot ) {
		var table = el( 'table', { class: 'widefat striped' } );
		var thead = el( 'thead', {}, [
			el( 'tr', {}, [
				el( 'th', { text: __( 'Module', 'w3tc-cache-insights' ) } ),
				el( 'th', { text: __( 'Status', 'w3tc-cache-insights' ) } ),
				el( 'th', { text: __( 'Engine', 'w3tc-cache-insights' ) } ),
				el( 'th', { text: __( 'Size', 'w3tc-cache-insights' ) } ),
				el( 'th', { text: __( 'Entries', 'w3tc-cache-insights' ) } ),
			] ),
		] );
		var tbody = el( 'tbody' );

		Object.keys( snapshot.modules ).forEach( function ( key ) {
			var m = snapshot.modules[ key ];
			var size = '—';
			var entries = '—';

			if ( m.type === 'disk' && m.enabled ) {
				size = m.bytes_human || '—';
				if ( m.timeout_occurred ) {
					size = '≈ ' + size;
				}
				entries = num( m.items );
			} else if ( m.type === 'memory' && m.enabled ) {
				size = el( 'em', { text: __( 'see backend below', 'w3tc-cache-insights' ) } );
			}

			tbody.appendChild( el( 'tr', {}, [
				el( 'td', {}, [ el( 'strong', { text: m.label } ) ] ),
				el( 'td', {}, [ badge( m.enabled ) ] ),
				el( 'td', { text: m.engine_label || '—' } ),
				el( 'td', {}, [ typeof size === 'string' ? document.createTextNode( size ) : size ] ),
				el( 'td', { text: entries } ),
			] ) );
		} );

		table.appendChild( thead );
		table.appendChild( tbody );
		return table;
	}

	function renderBackends( backends ) {
		var keys = Object.keys( backends || {} );
		if ( ! keys.length ) {
			return el( 'p', { class: 'description', text: __( 'No in-memory backend (Redis / Memcached / APCu) is configured — all caches are on disk.', 'w3tc-cache-insights' ) } );
		}

		var wrap = el( 'div', { class: 'w3tcci-backends' } );
		keys.forEach( function ( k ) {
			var b = backends[ k ];
			var rows = [
				[ __( 'Memory used', 'w3tc-cache-insights' ), b.size_human || '—' ],
				[ __( 'Hit rate', 'w3tc-cache-insights' ), b.hit_rate !== null ? b.hit_rate + '%' : '—' ],
				[ __( 'Gets', 'w3tc-cache-insights' ), num( b.get_calls ) ],
				[ __( 'Hits', 'w3tc-cache-insights' ), num( b.get_hits ) ],
			];
			var dl = el( 'dl', { class: 'w3tcci-stats' } );
			rows.forEach( function ( r ) {
				dl.appendChild( el( 'dt', { text: r[ 0 ] } ) );
				dl.appendChild( el( 'dd', { text: String( r[ 1 ] ) } ) );
			} );
			wrap.appendChild( el( 'div', { class: 'w3tcci-backend' }, [
				el( 'h3', { text: b.label || k } ),
				dl,
			] ) );
		} );
		return wrap;
	}

	var HOOK_LABELS = {
		w3tc_flush_all: __( 'Flush all', 'w3tc-cache-insights' ),
		w3tc_flush_post: __( 'Flush post', 'w3tc-cache-insights' ),
		w3tc_flush_posts: __( 'Flush all posts', 'w3tc-cache-insights' ),
		w3tc_flush_url: __( 'Flush URL', 'w3tc-cache-insights' ),
		w3tc_flush_group: __( 'Flush group', 'w3tc-cache-insights' ),
		w3tc_flush_dbcache: __( 'DB cache', 'w3tc-cache-insights' ),
		w3tc_flush_objectcache: __( 'Object cache', 'w3tc-cache-insights' ),
		w3tc_flush_minify: __( 'Minify', 'w3tc-cache-insights' ),
	};

	// Daily totals per flush type. The feed below is capped, so on busy sites
	// it only covers the last few minutes — this is where volume shows up.
	function renderActivityCounts( counts ) {
		var days = Object.keys( counts || {} );
		if ( ! days.length ) {
			return null;
		}
		days.sort().reverse();

		var table = el( 'table', { class: 'widefat striped' } );
		table.appendChild( el( 'thead', {}, [ el( 'tr', {}, [
			el( 'th', { text: __( 'Day', 'w3tc-cache-insights' ) } ),
			el( 'th', { text: __( 'Flushes', 'w3tc-cache-insights' ) } ),
		] ) ] ) );
		var tbody = el( 'tbody' );
		days.forEach( function ( day ) {
			var parts = Object.keys( counts[ day ] ).map( function ( hook ) {
				return ( HOOK_LABELS[ hook ] || hook ) + ' × ' + counts[ day ][ hook ].toLocaleString();
			} );
			tbody.appendChild( el( 'tr', {}, [
				el( 'td', { text: day } ),
				el( 'td', { text: parts.join( ', ' ) } ),
			] ) );
		} );
		table.appendChild( tbody );
		return table;
	}

	function renderActivity( activity ) {
		var entries = activity.entries;
		var wrap = el( 'div' );
		var countsTable = renderActivityCounts( activity.counts );
		if ( countsTable ) {
			wrap.appendChild( countsTable );
		}
		if ( ! entries || ! entries.length ) {
			wrap.appendChild( el( 'p', { class: 'description', text: __( 'No flushes recorded yet.', 'w3tc-cache-insights' ) } ) );
			return wrap;
		}
		var list = el( 'ul', { class: 'w3tcci-feed' } );
		entries.forEach( function ( e ) {
			var when = new Date( e.time * 1000 ).toLocaleString();
			var text = e.event + ( e.detail ? ' — ' + e.detail : '' );
			list.appendChild( el( 'li', {}, [
				el( 'span', { class: 'w3tcci-feed-when', text: when } ),
				el( 'span', { class: 'w3tcci-feed-what', text: text } ),
			] ) );
		} );
		wrap.appendChild( list );
		return wrap;
	}

	// W3TC config flag that enables purge logging for each module. The
	// checkbox for these is Pro-gated in W3TC's UI, but the free engine
	// honours the flag when set via WP-CLI.
	var PURGE_LOG_FLAGS = {
		pagecache: 'pgcache.debug_purge',
		dbcache: 'dbcache.debug_purge',
		objectcache: 'objectcache.debug_purge',
	};

	function renderPurgeLog( modules, isPro ) {
		var wrap = el( 'div' );
		Object.keys( modules ).forEach( function ( key ) {
			var mod = modules[ key ];
			var body;
			if ( ! mod.enabled ) {
				if ( isPro ) {
					body = el( 'p', { class: 'description', text: __( 'Purge logging is off for this module (enable it in Performance → General Settings → Debug).', 'w3tc-cache-insights' ) } );
				} else {
					var flag = PURGE_LOG_FLAGS[ key ] || key + '.debug_purge';
					body = el( 'p', { class: 'description' }, [
						document.createTextNode( __( 'Purge logging is off for this module. The checkbox in W3TC’s Debug settings is Pro-only, but the free engine still logs — enable it via WP-CLI:', 'w3tc-cache-insights' ) + ' ' ),
						el( 'code', { text: 'wp w3-total-cache option set ' + flag + ' true --type=boolean' } ),
					] );
				}
			} else if ( ! mod.entries.length ) {
				body = el( 'p', { class: 'description', text: __( 'No entries.', 'w3tc-cache-insights' ) } );
			} else {
				body = el( 'div', { class: 'w3tcci-purge-list' } );
				mod.entries.forEach( function ( entry ) {
					var urls = entry.urls || [];
					var frames = entry.backtrace || [];
					var label = ( entry.operation || entry.message || '' ) +
						( entry.username ? ' · ' + entry.username : '' ) +
						( entry.uri ? ' · ' + entry.uri : ( urls.length ? ' · ' + urls[ 0 ] : '' ) );
					var summaryBits = [
						el( 'span', { class: 'w3tcci-feed-when', text: entry.date } ),
						el( 'span', { class: 'w3tcci-feed-what', text: label } ),
					];
					if ( ! urls.length && ! frames.length ) {
						body.appendChild( el( 'div', { class: 'w3tcci-purge-entry is-plain' }, summaryBits ) );
						return;
					}
					var details = el( 'details', { class: 'w3tcci-purge-entry' } );
					details.appendChild( el( 'summary', {}, summaryBits ) );
					var inner = el( 'div', { class: 'w3tcci-purge-detail' } );
					if ( urls.length ) {
						inner.appendChild( el( 'div', { class: 'w3tcci-purge-urls', text: urls.join( '\n' ) } ) );
					}
					if ( frames.length ) {
						inner.appendChild( el( 'pre', { class: 'w3tcci-purge-bt', text: frames.join( '\n' ) } ) );
					}
					details.appendChild( inner );
					body.appendChild( details );
				} );
			}
			wrap.appendChild( el( 'div', { class: 'w3tcci-purge-mod' }, [
				el( 'h3', { text: key } ),
				body,
			] ) );
		} );
		return wrap;
	}

	function pill( label, count, cls ) {
		if ( ! count ) {
			return null;
		}
		return el( 'span', { class: 'w3tcci-pill ' + ( cls || '' ), text: count + ' ' + label } );
	}

	function flagBadges( flags ) {
		return ( flags || [] ).map( function ( f ) {
			return el( 'span', { class: 'w3tcci-flag', text: f.replace( 'variant:', '' ) } );
		} );
	}

	// Renders one level of the tree into `container`; `nav(path)` reloads.
	function renderTree( data, container, nav ) {
		container.innerHTML = '';

		if ( ! data.supported ) {
			container.appendChild( el( 'p', { class: 'description', text: data.reason || __( 'Not available.', 'w3tc-cache-insights' ) } ) );
			return;
		}

		// Breadcrumb.
		var crumbs = el( 'div', { class: 'w3tcci-crumbs' } );
		( data.breadcrumb || [] ).forEach( function ( c, i ) {
			if ( i > 0 ) {
				crumbs.appendChild( document.createTextNode( ' / ' ) );
			}
			var last = i === data.breadcrumb.length - 1;
			if ( last ) {
				crumbs.appendChild( el( 'strong', { text: c.name } ) );
			} else {
				var a = el( 'a', { href: '#', text: c.name } );
				a.addEventListener( 'click', function ( ev ) { ev.preventDefault(); nav( c.path ); } );
				crumbs.appendChild( a );
			}
		} );
		container.appendChild( crumbs );

		// Level summary.
		if ( data.summary ) {
			var s = data.summary;
			var parts = [
				s.pages.toLocaleString() + ' ' + __( 'pages', 'w3tc-cache-insights' ),
				s.live.toLocaleString() + ' ' + __( 'live', 'w3tc-cache-insights' ),
			];
			if ( s.expired ) {
				parts.push( s.expired.toLocaleString() + ' ' + __( 'expired', 'w3tc-cache-insights' ) );
			}
			if ( s.orphaned ) {
				parts.push( s.orphaned.toLocaleString() + ' ' + __( 'orphaned', 'w3tc-cache-insights' ) );
			}
			parts.push( s.bytes_human );
			if ( s.stale_bytes > 0 ) {
				parts.push( s.stale_bytes_human + ' ' + __( 'in _old copies', 'w3tc-cache-insights' ) );
			}
			if ( data.lifetime ) {
				parts.push( __( 'expires after', 'w3tc-cache-insights' ) + ' ' + humanizeDuration( data.lifetime ) );
			}
			container.appendChild( el( 'p', { class: 'w3tcci-tree-summary', text: parts.join( '  ·  ' ) } ) );

			// Offer cleanup when there are _old files to remove here.
			if ( s.stale_bytes > 0 ) {
				var where = data.path ? ( ' / ' + data.path ) : '';
				var btn = el( 'button', { class: 'button', type: 'button' }, [
					document.createTextNode( __( 'Clean up _old files', 'w3tc-cache-insights' ) + ' (' + s.stale_bytes_human + ')' ),
				] );
				btn.addEventListener( 'click', function () {
					var msg = __( 'Delete all _old regeneration copies under', 'w3tc-cache-insights' ) +
						( where || ' / ' ) + '?\n\n' +
						__( 'Live cached pages are not touched. W3TC regenerates as needed.', 'w3tc-cache-insights' );
					if ( ! window.confirm( msg ) ) {
						return;
					}
					btn.disabled = true;
					btn.textContent = __( 'Cleaning…', 'w3tc-cache-insights' );
					apiFetch( { path: ns + '/clean-old', method: 'POST', data: { path: data.path || '' } } ).then( function ( r ) {
						if ( ! r.ok ) {
							window.alert( r.reason || __( 'Cleanup failed.', 'w3tc-cache-insights' ) );
							btn.disabled = false;
							return;
						}
						var done = r.deleted.toLocaleString() + ' ' + __( 'files removed', 'w3tc-cache-insights' ) +
							' · ' + r.bytes_freed_human + ' ' + __( 'freed', 'w3tc-cache-insights' );
						if ( r.truncated ) {
							done += ' · ' + __( '(hit time limit — run again to finish)', 'w3tc-cache-insights' );
						}
						window.alert( done );
						nav( data.path || '' );
					} ).catch( function () {
						window.alert( __( 'Cleanup request failed.', 'w3tc-cache-insights' ) );
						btn.disabled = false;
					} );
				} );
				container.appendChild( el( 'p', { class: 'w3tcci-tree-actions' }, [ btn ] ) );
			}
		}

		// Folders.
		if ( data.folders.length ) {
			var table = el( 'table', { class: 'widefat striped w3tcci-tree' } );
			table.appendChild( el( 'thead', {}, [ el( 'tr', {}, [
				el( 'th', { text: __( 'Folder', 'w3tc-cache-insights' ) } ),
				el( 'th', { text: __( 'Pages', 'w3tc-cache-insights' ) } ),
				el( 'th', { text: __( 'Size', 'w3tc-cache-insights' ) } ),
				el( 'th', { text: __( 'State', 'w3tc-cache-insights' ) } ),
			] ) ] ) );
			var tbody = el( 'tbody' );
			data.folders.forEach( function ( f ) {
				var nameLink = el( 'a', { href: '#', class: 'w3tcci-folder', text: f.name } );
				nameLink.addEventListener( 'click', function ( ev ) { ev.preventDefault(); nav( f.path ); } );

				var live = Math.max( 0, f.pages - f.expired );
				var state = el( 'td' );
				[
					pill( __( 'live', 'w3tc-cache-insights' ), live, 'is-live' ),
					pill( __( 'expired', 'w3tc-cache-insights' ), f.expired, 'is-expired' ),
					pill( __( 'orphaned', 'w3tc-cache-insights' ), f.orphaned, 'is-orphaned' ),
				].forEach( function ( p ) { if ( p ) { state.appendChild( p ); } } );
				if ( f.stale_bytes > 0 ) {
					state.appendChild( el( 'span', {
						class: 'w3tcci-pill is-stale',
						title: __( 'Disk used by _old regeneration copies (live backups + orphans)', 'w3tc-cache-insights' ),
						text: f.stale_bytes_human + ' ' + __( '_old', 'w3tc-cache-insights' ),
					} ) );
				}

				tbody.appendChild( el( 'tr', {}, [
					el( 'td', {}, [ el( 'span', { class: 'dashicons dashicons-portfolio' } ), nameLink ] ),
					el( 'td', { text: ( f.truncated ? '≥ ' : '' ) + f.pages.toLocaleString() } ),
					el( 'td', { text: ( f.truncated ? '≥ ' : '' ) + f.bytes_human } ),
					state,
				] ) );
			} );
			table.appendChild( tbody );
			container.appendChild( table );

			if ( data.folders_shown < data.folders_total ) {
				container.appendChild( el( 'p', { class: 'description', text:
					__( 'Showing largest', 'w3tc-cache-insights' ) + ' ' + data.folders_shown + ' ' +
					__( 'of', 'w3tc-cache-insights' ) + ' ' + data.folders_total + ' ' + __( 'folders.', 'w3tc-cache-insights' ) } ) );
			}
		}

		// Pages cached at this exact level.
		if ( data.pages.length ) {
			var ptable = el( 'table', { class: 'widefat striped' } );
			ptable.appendChild( el( 'thead', {}, [ el( 'tr', {}, [
				el( 'th', { text: __( 'Page at this level', 'w3tc-cache-insights' ) } ),
				el( 'th', { text: __( 'Size', 'w3tc-cache-insights' ) } ),
				el( 'th', { text: __( 'Cached', 'w3tc-cache-insights' ) } ),
			] ) ] ) );
			var ptbody = el( 'tbody' );
			data.pages.forEach( function ( u ) {
				var urlCell = el( 'td', {}, [ el( 'a', { href: u.url, target: '_blank', rel: 'noreferrer', text: u.url } ) ] );
				if ( u.expired ) {
					urlCell.appendChild( document.createTextNode( ' ' ) );
					urlCell.appendChild( el( 'span', { class: 'w3tcci-pill is-expired', text: __( 'expired', 'w3tc-cache-insights' ) } ) );
				}
				flagBadges( u.flags ).forEach( function ( b ) {
					urlCell.appendChild( document.createTextNode( ' ' ) );
					urlCell.appendChild( b );
				} );
				ptbody.appendChild( el( 'tr', {}, [
					urlCell,
					el( 'td', { text: u.bytes_human + ' · ' + u.variants + ' ' + __( 'files', 'w3tc-cache-insights' ) } ),
					el( 'td', { text: u.cached_at ? new Date( u.cached_at * 1000 ).toLocaleString() : '—' } ),
				] ) );
			} );
			ptable.appendChild( ptbody );
			container.appendChild( ptable );
		}

		if ( ! data.folders.length && ! data.pages.length ) {
			container.appendChild( el( 'p', { class: 'description', text: __( 'Nothing cached here.', 'w3tc-cache-insights' ) } ) );
		}

		if ( data.budget_exhausted ) {
			container.appendChild( el( 'p', { class: 'description', text: __( 'Some counts are partial — the scan hit its file budget.', 'w3tc-cache-insights' ) } ) );
		}
	}

	function renderCacheDir( data ) {
		if ( ! data.dirs || ! data.dirs.length ) {
			return el( 'p', { class: 'description', text: __( 'The cache folder is empty or was not found.', 'w3tc-cache-insights' ) } );
		}

		var wrap = el( 'div' );
		wrap.appendChild( el( 'p', { class: 'description', text:
			data.base + ' — ' + __( 'total', 'w3tc-cache-insights' ) + ' ' +
			( data.timeout ? '≈ ' : '' ) + data.total_human } ) );

		var table = el( 'table', { class: 'widefat striped' } );
		table.appendChild( el( 'thead', {}, [ el( 'tr', {}, [
			el( 'th', { text: __( 'Folder', 'w3tc-cache-insights' ) } ),
			el( 'th', { text: __( 'Purpose', 'w3tc-cache-insights' ) } ),
			el( 'th', { text: __( 'Size', 'w3tc-cache-insights' ) } ),
			el( 'th', { text: __( 'Files', 'w3tc-cache-insights' ) } ),
		] ) ] ) );
		var tbody = el( 'tbody' );
		data.dirs.forEach( function ( d ) {
			tbody.appendChild( el( 'tr', {}, [
				el( 'td', {}, [ el( 'code', { text: d.name } ) ] ),
				el( 'td', { text: d.label || '—' } ),
				el( 'td', { text: ( d.timeout ? '≈ ' : '' ) + d.bytes_human } ),
				el( 'td', { text: d.items.toLocaleString() } ),
			] ) );
		} );
		table.appendChild( tbody );
		wrap.appendChild( table );
		return wrap;
	}

	/* ---------------------------------------------------------------- *
	 * Cache priming panel
	 * ---------------------------------------------------------------- */

	function primeRow( labelText, control, hint ) {
		var right = el( 'div', { class: 'w3tcci-prime-control' }, [ control ] );
		if ( hint ) {
			right.appendChild( el( 'p', { class: 'description', text: hint } ) );
		}
		return el( 'div', { class: 'w3tcci-prime-row' }, [
			el( 'label', { class: 'w3tcci-prime-label', text: labelText, for: control.id || '' } ),
			right,
		] );
	}

	function input( id, type, value, attrs ) {
		var merged = { id: id, type: type };
		Object.keys( attrs || {} ).forEach( function ( k ) {
			merged[ k ] = attrs[ k ];
		} );
		var node = el( 'input', merged );
		if ( type === 'checkbox' ) {
			node.checked = !! value;
		} else {
			node.value = value === null || value === undefined ? '' : String( value );
		}
		return node;
	}

	function select( id, value, options ) {
		var node = el( 'select', { id: id } );
		Object.keys( options ).forEach( function ( v ) {
			var o = el( 'option', { value: v, text: options[ v ] } );
			if ( v === value ) {
				o.selected = true;
			}
			node.appendChild( o );
		} );
		return node;
	}

	function renderPrimeSummary( data ) {
		var wrap = el( 'div' );
		var parts = [
			num( data.counts.in_sitemap ) + ' ' + __( 'URLs in inventory', 'w3tc-cache-insights' ),
		];

		if ( data.scan ) {
			var failing = data.scan.failing || 0;
			var total = data.scan.warm + data.scan.cold + failing;
			var pct = total > 0 ? Math.round( ( data.scan.warm / total ) * 100 ) : 0;
			// Never claim 100% while anything is unprimed — 9572/9617
			// rounds to 100 but 45 pages are still cold.
			if ( pct === 100 && data.scan.warm < total ) {
				pct = 99;
			}
			parts.push( pct + '% ' + __( 'primed', 'w3tc-cache-insights' ) );
			if ( data.scan.oldest_age ) {
				parts.push( __( 'oldest cache', 'w3tc-cache-insights' ) + ' ' + humanizeDuration( data.scan.oldest_age ) );
			}
		}
		parts.push( __( 'sitemap synced', 'w3tc-cache-insights' ) + ' ' +
			( data.synced_at ? humanizeDuration( Math.floor( Date.now() / 1000 ) - data.synced_at ) + ' ' + __( 'ago', 'w3tc-cache-insights' ) : __( 'never', 'w3tc-cache-insights' ) ) );

		var summary = el( 'p', { class: 'w3tcci-tree-summary' }, [ document.createTextNode( parts.join( '  ·  ' ) + '  ' ) ] );
		if ( data.scan ) {
			var failingPill = pill( __( 'failing', 'w3tc-cache-insights' ), data.scan.failing || 0, 'is-stale' );
			if ( failingPill ) {
				failingPill.title = __( 'Cold, but the last prime attempt failed (404/redirect, or the page is excluded from caching) — retried after the backoff window.', 'w3tc-cache-insights' );
			}
			[
				pill( __( 'warm', 'w3tc-cache-insights' ), data.scan.warm, 'is-live' ),
				pill( __( 'cold', 'w3tc-cache-insights' ), data.scan.cold, 'is-orphaned' ),
				failingPill,
				pill( __( 'due refresh', 'w3tc-cache-insights' ), data.scan.due_refresh, 'is-expired' ),
			].forEach( function ( p ) {
				if ( p ) {
					summary.appendChild( p );
				}
			} );
		}
		wrap.appendChild( summary );

		if ( data.counts.errored ) {
			wrap.appendChild( el( 'p', { class: 'description', text:
				num( data.counts.errored ) + ' ' + __( 'URLs errored on their last prime (see wp cache-insights status).', 'w3tc-cache-insights' ) } ) );
		}

		return wrap;
	}

	function renderPrimeRuns( runs ) {
		if ( ! runs || ! runs.length ) {
			return el( 'p', { class: 'description', text: __( 'No runs recorded yet.', 'w3tc-cache-insights' ) } );
		}
		var table = el( 'table', { class: 'widefat striped' } );
		table.appendChild( el( 'thead', {}, [ el( 'tr', {}, [
			el( 'th', { text: __( 'Run', 'w3tc-cache-insights' ) } ),
			el( 'th', { text: __( 'Primed', 'w3tc-cache-insights' ) } ),
			el( 'th', { text: __( 'Refreshed', 'w3tc-cache-insights' ) } ),
			el( 'th', { text: __( 'Errors', 'w3tc-cache-insights' ) } ),
			el( 'th', { text: __( 'Outcome', 'w3tc-cache-insights' ) } ),
		] ) ] ) );
		var tbody = el( 'tbody' );
		runs.slice( 0, 8 ).forEach( function ( r ) {
			tbody.appendChild( el( 'tr', {}, [
				el( 'td', { text: new Date( r.started_at * 1000 ).toLocaleString() } ),
				el( 'td', { text: num( r.primed ) } ),
				el( 'td', { text: num( r.refreshed ) } ),
				el( 'td', { text: num( r.errors ) } ),
				el( 'td', { text: r.aborted || __( 'completed', 'w3tc-cache-insights' ) } ),
			] ) );
		} );
		table.appendChild( tbody );
		return table;
	}

	function renderPriming( data, container, reload ) {
		container.innerHTML = '';

		if ( ! data.supported ) {
			container.appendChild( el( 'p', { class: 'description', text: data.reason || __( 'Not available.', 'w3tc-cache-insights' ) } ) );
			return;
		}

		var s = data.settings;

		container.appendChild( renderPrimeSummary( data ) );

		// Why-it's-failing table, collapsed by default.
		if ( data.failing_urls && data.failing_urls.length ) {
			var det = el( 'details', { class: 'w3tcci-prime-failing' } );
			det.appendChild( el( 'summary', { text:
				__( 'Failing URLs', 'w3tc-cache-insights' ) + ' (' + data.failing_urls.length +
				( data.failing_urls.length >= 100 ? '+' : '' ) + ')' } ) );

			var ftable = el( 'table', { class: 'widefat striped' } );
			ftable.appendChild( el( 'thead', {}, [ el( 'tr', {}, [
				el( 'th', { text: __( 'URL', 'w3tc-cache-insights' ) } ),
				el( 'th', { text: __( 'Status', 'w3tc-cache-insights' ) } ),
				el( 'th', { text: __( 'Why', 'w3tc-cache-insights' ) } ),
				el( 'th', { text: __( 'Last attempt', 'w3tc-cache-insights' ) } ),
			] ) ] ) );
			var ftbody = el( 'tbody' );
			data.failing_urls.forEach( function ( r ) {
				var why = r.last_error || '';
				if ( ! why ) {
					if ( r.last_status === 404 || r.last_status === 410 ) {
						why = __( 'Not found — removed content still listed in the sitemap.', 'w3tc-cache-insights' );
					} else if ( r.last_status >= 300 && r.last_status < 400 ) {
						why = __( 'Redirects — stale sitemap URL.', 'w3tc-cache-insights' );
					} else if ( r.last_status >= 500 ) {
						why = __( 'Server error while rendering.', 'w3tc-cache-insights' );
					} else {
						why = __( 'HTTP', 'w3tc-cache-insights' ) + ' ' + r.last_status;
					}
				}
				ftbody.appendChild( el( 'tr', {}, [
					el( 'td', {}, [ el( 'a', { href: r.url, target: '_blank', rel: 'noreferrer', text: r.url } ) ] ),
					el( 'td', { text: r.last_status === null ? '—' : String( r.last_status ) } ),
					el( 'td', { text: why } ),
					el( 'td', { text: r.attempted_at ? new Date( r.attempted_at * 1000 ).toLocaleString() : '—' } ),
				] ) );
			} );
			ftable.appendChild( ftbody );
			det.appendChild( ftable );
			container.appendChild( det );
		}

		// Settings form.
		var enabled = input( 'w3tcci-p-enabled', 'checkbox', s.enabled );
		var scheduler = select( 'w3tcci-p-scheduler', s.scheduler, {
			system: __( 'System cron (WP-CLI) — preferred', 'w3tc-cache-insights' ),
			wpcron: __( 'WP-Cron fallback (no CLI/cron access)', 'w3tc-cache-insights' ),
		} );
		var mode = select( 'w3tcci-p-mode', s.request_mode, {
			public: __( 'Public — request the site URL (most sites)', 'w3tc-cache-insights' ),
			loopback: __( 'Loopback — connect to the origin itself (Cloudflare APO / edge-cached HTML)', 'w3tc-cache-insights' ),
		} );
		var originIp = input( 'w3tcci-p-origin', 'text', s.origin_ip, { class: 'regular-text' } );
		var originPort = input( 'w3tcci-p-origin-port', 'number', s.origin_port, { min: '0', max: '65535', class: 'small-text' } );
		var verifyTls = input( 'w3tcci-p-tls', 'checkbox', s.verify_tls );
		var maxLoad = input( 'w3tcci-p-load', 'number', s.max_load, { step: '0.1', class: 'small-text' } );
		var batch = input( 'w3tcci-p-batch', 'number', s.batch_size, { min: '1', class: 'small-text' } );
		var delay = input( 'w3tcci-p-delay', 'number', s.delay_ms, { min: '0', step: '50', class: 'small-text' } );
		var threshold = input( 'w3tcci-p-threshold', 'number', s.refresh_threshold_pct, { min: '1', max: '100', class: 'small-text' } );
		var retryHours = input( 'w3tcci-p-retry', 'number', s.retry_failed_hours, { min: '0', class: 'small-text' } );
		var sitemap = input( 'w3tcci-p-sitemap', 'text', s.sitemap_url, { class: 'regular-text', placeholder: data.sitemap_url } );
		var testUrl = input( 'w3tcci-p-testurl', 'text', s.self_test_url, { class: 'regular-text', placeholder: __( 'Home URL', 'w3tc-cache-insights' ) } );
		var ua = input( 'w3tcci-p-ua', 'text', s.user_agent, { class: 'large-text' } );

		var form = el( 'div', { class: 'w3tcci-prime-form' }, [
			primeRow( __( 'Priming enabled', 'w3tc-cache-insights' ), enabled,
				__( 'Off = this plugin only observes. On = the primer converges the page cache to warm on every scheduled run.', 'w3tc-cache-insights' ) ),
			primeRow( __( 'Scheduler', 'w3tc-cache-insights' ), scheduler,
				__( 'System cron: add “* * * * * cd /path/to/site && wp cache-insights prime” on the server. WP-Cron: small batches with a 20s budget, runs on site traffic.', 'w3tc-cache-insights' ) ),
			primeRow( __( 'Request mode', 'w3tc-cache-insights' ), mode,
				__( 'Use loopback when an edge (e.g. Cloudflare APO) caches HTML — a public request can be answered at the edge and never reach the origin.', 'w3tc-cache-insights' ) ),
			primeRow( __( 'Origin IP (loopback)', 'w3tc-cache-insights' ), originIp,
				s.detected_ip && s.detected_ip !== s.origin_ip
					? __( 'Detected server IP:', 'w3tc-cache-insights' ) + ' ' + s.detected_ip + ' — ' + __( 'try it if 127.0.0.1 fails the test.', 'w3tc-cache-insights' )
					: __( '127.0.0.1 works on most single-server sites.', 'w3tc-cache-insights' ) ),
			primeRow( __( 'Origin port (loopback)', 'w3tc-cache-insights' ), originPort,
				__( '0 = the URL\'s own port. Set it when a caching proxy sits on 443 in front of the web server, e.g. cPanel + Engintron: 8443 (Apache). On cPanel use the server\'s public IP, not 127.0.0.1 — Apache vhosts bind to it.', 'w3tc-cache-insights' ) ),
			primeRow( __( 'Verify TLS', 'w3tc-cache-insights' ), verifyTls,
				__( 'Leave off for loopback (origin certs are rarely publicly trusted) and self-signed local sites.', 'w3tc-cache-insights' ) ),
			primeRow( __( 'Max server load', 'w3tc-cache-insights' ), maxLoad,
				__( '1-minute load average ceiling. 0 = auto (0.75 × CPU cores', 'w3tc-cache-insights' ) + ( data.max_load ? ' = ' + data.max_load : '' ) + '). ' + __( 'Negative disables the check.', 'w3tc-cache-insights' ) ),
			primeRow( __( 'Batch size', 'w3tc-cache-insights' ), batch,
				__( 'Max requests per run.', 'w3tc-cache-insights' ) ),
			primeRow( __( 'Delay between requests (ms)', 'w3tc-cache-insights' ), delay ),
			primeRow( __( 'Refresh threshold (%)', 'w3tc-cache-insights' ), threshold,
				__( 'Re-render a page when its cache age passes this share of the page cache lifetime', 'w3tc-cache-insights' ) +
				( data.lifetime ? ' (' + humanizeDuration( data.lifetime ) + ')' : '' ) + '.' ),
			primeRow( __( 'Failed-URL retry (hours)', 'w3tc-cache-insights' ), retryHours,
				__( 'Cold URLs whose last attempt failed (404/redirect/uncacheable) are retried on this slow clock instead of every run. 0 = always retry.', 'w3tc-cache-insights' ) ),
			primeRow( __( 'Sitemap URL', 'w3tc-cache-insights' ), sitemap,
				__( 'Leave empty to auto-detect.', 'w3tc-cache-insights' ) ),
			primeRow( __( 'Self-test URL', 'w3tc-cache-insights' ), testUrl ),
			primeRow( __( 'User-Agent', 'w3tc-cache-insights' ), ua,
				__( 'Identifies the primer in access logs; exclude it from analytics and whitelist it in bot blockers.', 'w3tc-cache-insights' ) ),
		] );
		container.appendChild( form );

		// Actions: save + test.
		var saveBtn = el( 'button', { class: 'button button-primary', type: 'button', text: __( 'Save settings', 'w3tc-cache-insights' ) } );
		var testBtn = el( 'button', { class: 'button', type: 'button', text: __( 'Run self-test', 'w3tc-cache-insights' ) } );
		var actionNote = el( 'span', { class: 'w3tcci-prime-note' } );
		var testOut = el( 'div' );

		saveBtn.addEventListener( 'click', function () {
			saveBtn.disabled = true;
			actionNote.textContent = __( 'Saving…', 'w3tc-cache-insights' );
			apiFetch( {
				path: ns + '/prime/settings',
				method: 'POST',
				data: {
					enabled: enabled.checked,
					scheduler: scheduler.value,
					request_mode: mode.value,
					origin_ip: originIp.value.trim(),
					origin_port: parseInt( originPort.value, 10 ) || 0,
					verify_tls: verifyTls.checked,
					max_load: parseFloat( maxLoad.value ) || 0,
					batch_size: parseInt( batch.value, 10 ) || 100,
					delay_ms: parseInt( delay.value, 10 ) || 0,
					refresh_threshold_pct: parseInt( threshold.value, 10 ) || 95,
					retry_failed_hours: parseInt( retryHours.value, 10 ) || 0,
					sitemap_url: sitemap.value.trim(),
					self_test_url: testUrl.value.trim(),
					user_agent: ua.value.trim(),
				},
			} ).then( function () {
				reload();
			} ).catch( function ( e ) {
				saveBtn.disabled = false;
				actionNote.textContent = ( e && e.message ) || __( 'Save failed.', 'w3tc-cache-insights' );
			} );
		} );

		testBtn.addEventListener( 'click', function () {
			testBtn.disabled = true;
			testOut.innerHTML = '';
			actionNote.textContent = __( 'Testing — the test page is re-rendered, this can take a few seconds…', 'w3tc-cache-insights' );
			apiFetch( {
				path: ns + '/prime/test',
				method: 'POST',
				data: { url: testUrl.value.trim() },
			} ).then( function ( t ) {
				testBtn.disabled = false;
				actionNote.textContent = '';
				var lines = [
					__( 'URL:', 'w3tc-cache-insights' ) + ' ' + t.url,
					__( 'Status:', 'w3tc-cache-insights' ) + ' ' + ( t.status === null ? '—' : t.status ) + ' · ' + t.timing_ms + 'ms',
					__( 'Cache file:', 'w3tc-cache-insights' ) + ' ' + ( t.file || '—' ),
					__( 'File exists:', 'w3tc-cache-insights' ) + ' ' + ( t.file_exists ? __( 'yes', 'w3tc-cache-insights' ) : __( 'no', 'w3tc-cache-insights' ) ),
				];
				if ( ! t.ok && t.error ) {
					lines.push( t.error );
				}
				testOut.appendChild( el( 'div', { class: 'w3tcci-prime-test ' + ( t.ok ? 'is-ok' : 'is-fail' ) }, [
					el( 'strong', { text: t.ok
						? __( 'Pass — transport, vhost routing and URL→cache-path mapping all check out.', 'w3tc-cache-insights' )
						: __( 'Fail', 'w3tc-cache-insights' ) } ),
					el( 'pre', { text: lines.join( '\n' ) } ),
				] ) );
			} ).catch( function ( e ) {
				testBtn.disabled = false;
				actionNote.textContent = ( e && e.message ) || __( 'Test request failed.', 'w3tc-cache-insights' );
			} );
		} );

		container.appendChild( el( 'p', { class: 'w3tcci-prime-actions' }, [ saveBtn, document.createTextNode( ' ' ), testBtn, document.createTextNode( ' ' ), actionNote ] ) );
		container.appendChild( testOut );

		container.appendChild( el( 'h3', { text: __( 'Recent runs', 'w3tc-cache-insights' ) } ) );
		container.appendChild( renderPrimeRuns( data.runs ) );
	}

	function error( msg ) {
		app.innerHTML = '';
		app.appendChild( el( 'div', { class: 'notice notice-error' }, [ el( 'p', { text: msg } ) ] ) );
	}

	function load( force ) {
		app.innerHTML = '';
		app.appendChild( el( 'p', { class: 'w3tcci-loading', text: __( 'Loading…', 'w3tc-cache-insights' ) } ) );

		Promise.all( [
			apiFetch( { path: ns + '/snapshot' + ( force ? '?force=true' : '' ) } ),
			apiFetch( { path: ns + '/activity' } ),
			apiFetch( { path: ns + '/purge-log' } ),
		] ).then( function ( res ) {
			var snapshot = res[ 0 ];
			var activity = res[ 1 ];
			var purge = res[ 2 ];

			app.innerHTML = '';

			var meta = el( 'p', { class: 'w3tcci-meta description' }, [
				document.createTextNode(
					( snapshot.cached ? __( 'Cached snapshot', 'w3tc-cache-insights' ) : __( 'Fresh snapshot', 'w3tc-cache-insights' ) ) +
					' · ' + new Date( snapshot.generated_at * 1000 ).toLocaleString() +
					' · W3TC ' + snapshot.w3tc_version
				),
			] );
			app.appendChild( meta );

			app.appendChild( card( __( 'Cache modules', 'w3tc-cache-insights' ), renderModules( snapshot ) ) );

			// Directly below the modules table, which points at it with
			// "see backend below" for memory engines.
			app.appendChild( card( __( 'Memory backends', 'w3tc-cache-insights' ), renderBackends( snapshot.backends ) ) );

			// Cache priming — status (with a live warm/cold stat scan),
			// settings and self-test. Lazy so it never blocks the paint.
			var primeBody = el( 'div', {}, [ el( 'p', { class: 'w3tcci-loading', text: __( 'Loading…', 'w3tc-cache-insights' ) } ) ] );
			app.appendChild( card( __( 'Cache priming', 'w3tc-cache-insights' ), primeBody ) );
			function loadPrime() {
				apiFetch( { path: ns + '/prime/status?scan=true' } ).then( function ( prime ) {
					renderPriming( prime, primeBody, loadPrime );
				} ).catch( function () {
					primeBody.innerHTML = '';
					primeBody.appendChild( el( 'p', { class: 'description', text: __( 'Could not load priming status.', 'w3tc-cache-insights' ) } ) );
				} );
			}
			loadPrime();

			app.appendChild( card( __( 'Recent flushes', 'w3tc-cache-insights' ), renderActivity( activity ) ) );

			// Cache directory overview — everything under wp-content/cache,
			// including housekeeping dirs. Lazy so it never blocks the paint.
			var dirBody = el( 'p', { class: 'w3tcci-loading', text: __( 'Loading…', 'w3tc-cache-insights' ) } );
			var dirCard = card( __( 'Cache directory', 'w3tc-cache-insights' ), dirBody );
			app.appendChild( dirCard );
			apiFetch( { path: ns + '/cache-dir' } ).then( function ( dir ) {
				dirCard.replaceChild( renderCacheDir( dir ), dirBody );
			} ).catch( function () {
				dirBody.textContent = __( 'Could not read the cache directory.', 'w3tc-cache-insights' );
			} );

			// Page-cache explorer — a lazy directory browser. Each navigation
			// reads just one level, so it scales to large caches.
			var treeBody = el( 'div', {}, [ el( 'p', { class: 'w3tcci-loading', text: __( 'Loading…', 'w3tc-cache-insights' ) } ) ] );
			app.appendChild( card( __( 'Page cache explorer', 'w3tc-cache-insights' ), treeBody ) );

			// Purge log last — entries are collapsed but there can be many.
			app.appendChild( card( __( 'Purge log', 'w3tc-cache-insights' ), renderPurgeLog( purge.modules, purge.is_pro ) ) );

			function navTree( path ) {
				treeBody.innerHTML = '';
				treeBody.appendChild( el( 'p', { class: 'w3tcci-loading', text: __( 'Loading…', 'w3tc-cache-insights' ) } ) );
				apiFetch( { path: ns + '/tree?path=' + encodeURIComponent( path || '' ) } ).then( function ( tree ) {
					renderTree( tree, treeBody, navTree );
				} ).catch( function () {
					treeBody.innerHTML = '';
					treeBody.appendChild( el( 'p', { class: 'description', text: __( 'Could not read the cache tree.', 'w3tc-cache-insights' ) } ) );
				} );
			}
			navTree( '' );
		} ).catch( function ( e ) {
			error( ( e && e.message ) || __( 'Failed to load cache data.', 'w3tc-cache-insights' ) );
		} );
	}

	document.addEventListener( 'click', function ( ev ) {
		if ( ev.target && ev.target.id === 'w3tcci-refresh' ) {
			ev.preventDefault();
			load( true );
		}
	} );

	load( false );
} )();
