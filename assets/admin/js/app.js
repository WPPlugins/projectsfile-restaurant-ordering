/**
 * The full-screen restaurant app.
 *
 * Screens load in the frame. The address bar always shows the real URL of
 * the screen in view, so a refresh or a copied link returns to it. Anything
 * that is not a Restaurant screen (another WordPress page, the storefront)
 * is shown in the whole window instead.
 */
( function () {
	'use strict';

	var config = window.projectsfileApp || { viewVar: 'projectsfile_view', i18n: {} };

	// Inside a browser that does not send Sec-Fetch-Dest, a link followed in
	// the frame renders the app again. Become the embedded screen instead.
	if ( window.top !== window.self ) {
		var nested = new URL( window.location.href );
		nested.searchParams.set( config.viewVar, 'embed' );
		window.location.replace( nested.toString() );
		return;
	}

	var body = document.body;
	var frame = document.getElementById( 'pf-frame' );
	var title = document.getElementById( 'pf-title' );
	var announce = document.getElementById( 'pf-announce' );
	var sidebar = document.getElementById( 'pf-sidebar' );
	var toggle = document.querySelector( '.pf-menu-toggle' );
	var scrim = document.querySelector( '.pf-scrim' );
	var themeToggle = document.querySelector( '[data-pf-theme-toggle]' );
	var links = Array.prototype.slice.call( document.querySelectorAll( '[data-pf-nav]' ) );
	var siteTitle = document.title;
	var focusAfterLoad = false;

	if ( ! frame ) {
		return;
	}

	/** URL without the app's own flag. */
	function clean( href ) {
		var url = new URL( href, window.location.href );
		url.searchParams.delete( config.viewVar );
		return url;
	}

	/** Same URL with the flag, for the frame. */
	function embedded( href ) {
		var url = clean( href );
		url.searchParams.set( config.viewVar, 'embed' );
		return url.toString();
	}

	/** The nav link whose path and query all appear in the given URL. */
	function matchLink( url ) {
		var best = null;
		var bestScore = -1;

		links.forEach( function ( link ) {
			var target = new URL( link.href );

			if ( target.pathname !== url.pathname ) {
				return;
			}

			var score = 0;
			var fits = true;

			target.searchParams.forEach( function ( value, key ) {
				if ( url.searchParams.get( key ) === value ) {
					score++;
				} else {
					fits = false;
				}
			} );

			if ( fits && score > bestScore ) {
				best = link;
				bestScore = score;
			}
		} );

		return best;
	}

	function setActive( link ) {
		if ( ! link ) {
			return;
		}

		links.forEach( function ( item ) {
			if ( item === link ) {
				item.setAttribute( 'aria-current', 'page' );
			} else {
				item.removeAttribute( 'aria-current' );
			}
		} );
	}

	function setBusy( busy ) {
		body.classList.toggle( 'pf-is-loading', busy );
		frame.setAttribute( 'aria-busy', busy ? 'true' : 'false' );
	}

	function setMenu( open ) {
		body.classList.toggle( 'pf-menu-open', open );

		if ( toggle ) {
			toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		}

		if ( scrim ) {
			scrim.hidden = ! open;
		}

		if ( open && links.length ) {
			( sidebar.querySelector( '[aria-current="page"]' ) || links[ 0 ] ).focus();
		}
	}

	/** Dress the current screen in the frame in the app's theme. */
	function syncFrameTheme() {
		var doc = null;

		try {
			doc = frame.contentDocument;
		} catch ( error ) {
			return;
		}

		if ( doc && doc.body && doc.body.classList.contains( 'projectsfile-embedded' ) ) {
			var dark = 'dark' === body.getAttribute( 'data-pf-theme' );
			doc.body.classList.toggle( 'pf-theme-dark', dark );
			doc.body.classList.toggle( 'pf-theme-light', ! dark );
		}
	}

	/** Switch the theme now, then remember it for this user. */
	function setTheme( theme ) {
		body.setAttribute( 'data-pf-theme', theme );
		themeToggle.setAttribute( 'aria-pressed', 'dark' === theme ? 'true' : 'false' );
		syncFrameTheme();

		if ( ! config.theme || ! config.ajaxUrl ) {
			return;
		}

		var data = new FormData();
		data.append( 'action', config.theme.action );
		data.append( '_ajax_nonce', config.theme.nonce );
		data.append( 'theme', theme );

		window.fetch( config.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' } ).catch( function () {} );
	}

	function go( href ) {
		setBusy( true );
		setActive( matchLink( clean( href ) ) );
		frame.src = embedded( href );
	}

	links.forEach( function ( link ) {
		link.addEventListener( 'click', function ( event ) {
			// Let new-tab and new-window clicks behave normally.
			if ( event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ) {
				return;
			}

			event.preventDefault();
			focusAfterLoad = true;
			setMenu( false );
			go( link.href );
		} );
	} );

	frame.addEventListener( 'load', function () {
		var doc = null;
		var where = null;

		try {
			doc = frame.contentDocument;
			where = frame.contentWindow.location;
		} catch ( error ) {
			doc = null;
		}

		// Another site, or a WordPress page that is not part of the app:
		// show it in the whole window rather than inside the frame.
		if ( ! doc || ! where || ! doc.body || ! doc.body.classList.contains( 'projectsfile-embedded' ) ) {
			var away = where ? where.href : frame.src;

			if ( away && away !== 'about:blank' ) {
				window.location.href = clean( away ).toString();
			}

			return;
		}

		setBusy( false );
		syncFrameTheme();

		var current = clean( where.href );
		var name = ( doc.title || '' ).split( ' ‹ ' )[ 0 ].trim();

		setActive( matchLink( current ) );

		if ( name ) {
			title.textContent = name;
			document.title = name + ' — ' + siteTitle;
		}

		if ( current.toString() !== window.location.href ) {
			window.history.replaceState( null, '', current.toString() );
		}

		if ( focusAfterLoad ) {
			focusAfterLoad = false;
			announce.textContent = ( config.i18n.loaded || '%s' ).replace( '%s', name );
			frame.focus();
		}

		// Show progress while the screen navigates inside the frame.
		frame.contentWindow.addEventListener( 'beforeunload', function () {
			setBusy( true );
		} );
	} );

	if ( themeToggle ) {
		themeToggle.addEventListener( 'click', function () {
			setTheme( 'dark' === body.getAttribute( 'data-pf-theme' ) ? 'light' : 'dark' );
		} );
	}

	if ( toggle ) {
		toggle.addEventListener( 'click', function () {
			setMenu( ! body.classList.contains( 'pf-menu-open' ) );
		} );
	}

	if ( scrim ) {
		scrim.addEventListener( 'click', function () {
			setMenu( false );
			toggle.focus();
		} );
	}

	document.addEventListener( 'keydown', function ( event ) {
		if ( 'Escape' === event.key && body.classList.contains( 'pf-menu-open' ) ) {
			setMenu( false );
			toggle.focus();
		}
	} );

	setBusy( true );
	setActive( matchLink( clean( window.location.href ) ) );
}() );
