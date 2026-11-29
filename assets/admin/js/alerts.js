/**
 * New-order alerts.
 *
 * Loads on every wp-admin screen for staff who can see orders, because the
 * person on the counter is rarely sitting on the ProjectsFile Restaurant Ordering dashboard when a
 * ticket lands. Costs one small request every twenty seconds, and none
 * while the tab is hidden or as a screen opens.
 *
 * @package ProjectsFile
 */

( function () {
	'use strict';

	var config = window.projectsfileAlerts;

	if ( ! config ) {
		return;
	}

	// The page already knows the count, so opening a screen costs no request:
	// on a shared host each poll is a whole WordPress load, and one fired on
	// every screen change doubled the cost of moving around wp-admin.
	var known = typeof config.pending === 'number' ? config.pending : null;
	var failures = 0;
	var timer = null;

	/**
	 * Count orders that need attention.
	 *
	 * @param {Object} counts Status counts.
	 * @return {number} Total pending.
	 */
	function pending( counts ) {
		return ( counts.pending || 0 ) + ( counts.confirmed || 0 );
	}

	/**
	 * Sound the new-order alert.
	 *
	 * The same recipe the kitchen screen plays, so a restaurant hears one
	 * sound for a new order wherever it happens to be looking. Two different
	 * chimes for the same event is how staff learn to ignore one of them.
	 */
	function chime() {
		var alert = config.alert || {};

		if ( ! window.AudioContext ) {
			return;
		}

		var recipe = alert.steps || [ [ 784, 0.18 ], [ 1046, 0.3 ] ];
		var times = alert.repeat || 1;
		var volume = typeof alert.volume === 'number' ? alert.volume : 0.6;

		if ( ! recipe.length || volume <= 0 ) {
			return;
		}

		try {
			var ctx = new window.AudioContext();
			var at = ctx.currentTime;

			for ( var pass = 0; pass < times; pass++ ) {
				for ( var i = 0; i < recipe.length; i++ ) {
					var hz = recipe[ i ][0];
					var length = recipe[ i ][1];

					// A zero frequency is a rest in the pattern.
					if ( hz > 0 ) {
						var osc = ctx.createOscillator();
						var gain = ctx.createGain();

						osc.connect( gain );
						gain.connect( ctx.destination );

						osc.type = 'sine';
						osc.frequency.value = hz;

						gain.gain.setValueAtTime( 0.0001, at );
						gain.gain.exponentialRampToValueAtTime( Math.max( 0.0002, volume ), at + 0.02 );
						gain.gain.exponentialRampToValueAtTime( 0.0001, at + length );

						osc.start( at );
						osc.stop( at + length + 0.05 );
					}

					at += length;
				}

				at += 0.18;
			}

			window.setTimeout( function () {
				ctx.close();
			}, ( at - ctx.currentTime + 0.3 ) * 1000 );
		} catch ( e ) {
			// Autoplay blocked until the user interacts; the banner still shows.
		}
	}

	/**
	 * Show a dismissible banner linking to the orders screen.
	 *
	 * @param {number} count How many new orders.
	 */
	function banner( count ) {
		var existing = document.getElementById( 'projectsfile-order-alert' );

		if ( existing ) {
			existing.remove();
		}

		var wrap = document.createElement( 'div' );

		wrap.id = 'projectsfile-order-alert';
		wrap.className = 'notice notice-info is-dismissible';
		wrap.setAttribute( 'role', 'status' );

		var message = document.createElement( 'p' );

		message.textContent = config.i18n.newOrders.replace( '%d', String( count ) ) + ' ';

		var link = document.createElement( 'a' );

		link.href = config.ordersUrl;
		link.textContent = config.i18n.view;

		message.appendChild( link );
		wrap.appendChild( message );

		var anchor =
			document.querySelector( '.wp-header-end' ) ||
			document.querySelector( '#wpbody-content' );

		if ( anchor && anchor.parentNode ) {
			anchor.parentNode.insertBefore( wrap, anchor.nextSibling );
		}

		// Also put the count in the tab title, for a background window.
		document.title = '(' + count + ') ' + document.title.replace( /^\(\d+\)\s*/, '' );
	}

	/**
	 * Poll the counts endpoint.
	 */
	function poll() {
		timer = null;

		// A tab nobody is looking at waits; it catches up when shown again.
		if ( document.hidden ) {
			return;
		}

		// A unique address, so a host's proxy cache cannot replay an old count.
		// The root already holds a "?" on sites without pretty permalinks.
		var url = config.root + 'orders/counts';

		url += ( url.indexOf( '?' ) === -1 ? '?' : '&' ) + '_sv=' + Date.now();

		fetch( url, {
			headers: { 'X-WP-Nonce': config.nonce },
			credentials: 'same-origin',
		} )
			.then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error( 'HTTP ' + response.status );
				}

				return response.json();
			} )
			.then( function ( payload ) {
				failures = 0;

				var count = pending( payload.data || {} );

				// The first poll establishes a baseline rather than alerting
				// about every order already in the queue.
				if ( known !== null && count > known ) {
					chime();
					banner( count );
				}

				known = count;
			} )
			.catch( function () {
				failures += 1;
			} )
			.finally( function () {
				var delay = failures > 0
					? Math.min( 300000, config.interval * Math.pow( 2, failures ) )
					: config.interval;

				schedule( delay );
			} );
	}

	/**
	 * Queue the next poll, unless one is already queued.
	 *
	 * @param {number} delay Milliseconds.
	 */
	function schedule( delay ) {
		if ( null === timer ) {
			timer = window.setTimeout( poll, delay );
		}
	}

	document.addEventListener( 'visibilitychange', function () {
		if ( ! document.hidden ) {
			schedule( 1000 );
		}
	} );

	schedule( known === null ? 1000 : config.interval );
} )();
