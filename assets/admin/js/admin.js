/**
 * ProjectsFile Restaurant Ordering admin behaviour.
 *
 * Small, dependency-free progressive enhancement. Every screen it touches
 * works without it — a settings form still saves if this file fails to load,
 * because the server does the real work.
 *
 * @package ProjectsFile
 */

( function () {
	'use strict';

	var config = window.projectsfileAdmin || {};

	/**
	 * Show only the configuration fields for the selected license driver.
	 *
	 * Six providers' worth of fields on screen at once is unreadable, and
	 * `required` on a hidden field silently blocks form submission with no
	 * visible reason — so hidden fields have their requirement lifted too.
	 */
	function bindLicenseDriver() {
		var select = document.getElementById( 'projectsfile-license-driver' );

		if ( ! select ) {
			return;
		}

		var groups = document.querySelectorAll( '.projectsfile-driver-fields' );

		function sync() {
			Array.prototype.forEach.call( groups, function ( group ) {
				var matches = group.getAttribute( 'data-driver' ) === select.value;

				group.hidden = ! matches;

				Array.prototype.forEach.call(
					group.querySelectorAll( 'input' ),
					function ( input ) {
						if ( matches ) {
							if ( input.getAttribute( 'data-was-required' ) === '1' ) {
								input.required = true;
							}
						} else {
							if ( input.required ) {
								input.setAttribute( 'data-was-required', '1' );
							}

							input.required = false;
						}
					}
				);
			} );
		}

		// Remember which fields started out required.
		Array.prototype.forEach.call( groups, function ( group ) {
			Array.prototype.forEach.call(
				group.querySelectorAll( 'input[required]' ),
				function ( input ) {
					input.setAttribute( 'data-was-required', '1' );
				}
			);
		} );

		select.addEventListener( 'change', sync );

		sync();
	}

	/**
	 * Copy-to-clipboard for QR links and tokens.
	 */
	function bindCopy() {
		document.addEventListener( 'click', function ( event ) {
			var trigger = event.target.closest( '[data-projectsfile-copy]' );

			if ( ! trigger ) {
				return;
			}

			event.preventDefault();

			var value = trigger.getAttribute( 'data-projectsfile-copy' );

			if ( ! navigator.clipboard ) {
				return;
			}

			navigator.clipboard.writeText( value ).then( function () {
				var original = trigger.textContent;

				trigger.textContent = ( config.i18n && config.i18n.copied ) || 'Copied';

				window.setTimeout( function () {
					trigger.textContent = original;
				}, 1600 );
			} );
		} );
	}

	/**
	 * Ask before anything destructive.
	 */
	function bindConfirm() {
		document.addEventListener( 'click', function ( event ) {
			var trigger = event.target.closest( '[data-projectsfile-confirm]' );

			if ( ! trigger ) {
				return;
			}

			var message =
				trigger.getAttribute( 'data-projectsfile-confirm' ) ||
				( config.i18n && config.i18n.confirmDelete ) ||
				'Are you sure?';

			if ( ! window.confirm( message ) ) {
				event.preventDefault();
				event.stopPropagation();
			}
		} );
	}

	/**
	 * Give a submitted form a busy state so nobody double-clicks a payment
	 * or a status change.
	 */
	function bindSubmitState() {
		document.addEventListener( 'submit', function ( event ) {
			var form = event.target;

			if ( ! form.matches || ! form.matches( '.projectsfile-page form' ) ) {
				return;
			}

			var buttons = form.querySelectorAll( 'button[type="submit"]' );

			window.setTimeout( function () {
				Array.prototype.forEach.call( buttons, function ( button ) {
					button.setAttribute( 'aria-disabled', 'true' );

					if ( config.i18n && config.i18n.saving ) {
						button.dataset.originalText = button.textContent;
						button.textContent = config.i18n.saving;
					}
				} );
			}, 0 );
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}

	/**
	 * Wire everything.
	 */
	function init() {
		bindLicenseDriver();
		bindCopy();
		bindConfirm();
		bindSubmitState();
	}
} )();
