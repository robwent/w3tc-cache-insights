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

	function renderPurgeLog( modules ) {
		var wrap = el( 'div' );
		Object.keys( modules ).forEach( function ( key ) {
			var mod = modules[ key ];
			var body;
			if ( ! mod.enabled ) {
				body = el( 'p', { class: 'description', text: __( 'Purge logging is off for this module (enable it in W3TC → Debug).', 'w3tc-cache-insights' ) } );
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
			app.appendChild( card( __( 'Memory backends', 'w3tc-cache-insights' ), renderBackends( snapshot.backends ) ) );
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
			app.appendChild( card( __( 'Purge log', 'w3tc-cache-insights' ), renderPurgeLog( purge.modules ) ) );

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
