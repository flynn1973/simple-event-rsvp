/**
 * Simple Event RSVP: live refresh for cached pages, and URL clean-up on personal pages.
 *
 * Event pages may be served from a page cache. This replaces the cached form with a
 * fresh one from the REST API (current spot count, open/full state and a valid form
 * token). If the request fails, the cached form stays and still works while its
 * token is valid.
 */
( function () {
	'use strict';

	function refresh( section ) {
		var url = section.getAttribute( 'data-serv-live' );
		var body = section.querySelector( '.serv-rsvp__body' );
		if ( ! url || ! body || ! window.fetch ) {
			return;
		}

		// Don't replace a form the visitor has already started typing in.
		var touched = false;
		body.addEventListener( 'input', function () { touched = true; }, { once: true } );

		section.setAttribute( 'aria-busy', 'true' );
		url += ( url.indexOf( '?' ) === -1 ? '?' : '&' ) + '_=' + Date.now();

		fetch( url, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } } )
			.then( function ( r ) { return r.ok ? r.json() : null; } )
			.then( function ( data ) {
				if ( ! data || typeof data.html !== 'string' ) {
					return;
				}
				if ( touched ) {
					// Keep what the visitor typed; only swap in the fresh token.
					var fresh = document.createElement( 'div' );
					fresh.innerHTML = data.html;
					var newToken = fresh.querySelector( 'input[name="_serv_nonce"]' );
					var oldToken = body.querySelector( 'input[name="_serv_nonce"]' );
					if ( newToken && oldToken ) {
						oldToken.value = newToken.value;
					}
					return;
				}
				body.innerHTML = data.html;
			} )
			.catch( function () {} )
			.then( function () { section.removeAttribute( 'aria-busy' ); } );
	}

	function init() {
		var sections = document.querySelectorAll( '.serv-rsvp[data-serv-live]' );
		for ( var i = 0; i < sections.length; i++ ) {
			refresh( sections[ i ] );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}

	/*
	 * Personal pages (links from attendee emails): take the secret link out of the address
	 * bar once the page has loaded, so it doesn't end up in the browser history, bookmarks,
	 * screenshots or a shared URL. The page keeps working; the forms carry what they need.
	 */
	function cleanUrl() {
		if ( ! document.querySelector( '.serv-rsvp[data-serv-personal]' ) || ! window.history || ! history.replaceState || ! window.URL ) {
			return;
		}
		var url = new URL( window.location.href );
		var changed = false;
		[ 'serv_manage', 'serv_cancel', 'serv_confirm', 'serv_msg' ].forEach( function ( p ) {
			if ( url.searchParams.has( p ) ) {
				url.searchParams.delete( p );
				changed = true;
			}
		} );
		if ( changed ) {
			history.replaceState( history.state, '', url.pathname + url.search + url.hash );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', cleanUrl );
	} else {
		cleanUrl();
	}

	// Pages restored from the back/forward cache: refresh again.
	window.addEventListener( 'pageshow', function ( e ) {
		if ( e.persisted ) {
			init();
		}
	} );
} )();
