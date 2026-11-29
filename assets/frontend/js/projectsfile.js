/**
 * ProjectsFile Restaurant Ordering ordering front end.
 *
 * Renders the menu, the item options sheet, the basket drawer, the checkout,
 * table bookings and the branch finder against the REST API. Written without
 * a framework on purpose: this runs on a phone, over a restaurant's guest
 * wi-fi, for someone who is hungry. Shipping 40KB of runtime before the first
 * dish appears is the wrong trade.
 *
 * The server is the authority on price and availability throughout. This
 * file sends intentions — "add item 42 with options 7 and 9" — and renders
 * whatever the server says the basket now costs. The one price worked out
 * here is the running total on the options sheet's button, and only when the
 * item's pricing rules are simple enough to add up exactly.
 *
 * @package ProjectsFile
 */

( function () {
	'use strict';

	var data = window.projectsfileData;

	if ( ! data ) {
		return;
	}

	var i18n = data.i18n || {};

	var state = {
		cart: data.cart || null,
		menu: null,
		activeItem: null,
		lastFocus: null,
	};

	/* ---------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	/**
	 * Escape text for injection into markup.
	 *
	 * @param {*} value Raw value.
	 * @return {string} Escaped string.
	 */
	function esc( value ) {
		return String( value === undefined || value === null ? '' : value )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' )
			.replace( /'/g, '&#039;' );
	}

	/**
	 * A translated string with `%s` / `%d` replaced in order.
	 *
	 * @param {string} key i18n key.
	 * @return {string} Text.
	 */
	function t( key ) {
		var text = i18n[ key ] || '';
		var args = Array.prototype.slice.call( arguments, 1 );
		var next = 0;

		// Handles both `%s` and the numbered `%1$s` translators may reorder.
		return text.replace( /%(?:(\d+)\$)?[sd]/g, function ( match, position ) {
			var index = position ? parseInt( position, 10 ) - 1 : next++;

			return index < args.length ? String( args[ index ] ) : '';
		} );
	}

	/**
	 * Build a REST URL below the namespace.
	 *
	 * Sites on plain permalinks have a root like `index.php?rest_route=/x/`,
	 * where a second `?` would end up inside the route and fail every call
	 * that carries a query string.
	 *
	 * @param {string} path Path, optionally with a query string.
	 * @return {string} URL.
	 */
	function endpoint( path ) {
		var root = data.root || '';

		if ( root.indexOf( '?' ) !== -1 ) {
			path = path.replace( '?', '&' );
		}

		return root + path;
	}

	/**
	 * Call the REST API.
	 *
	 * @param {string} path     Path below the namespace.
	 * @param {Object} [body]   JSON body.
	 * @param {string} [method] HTTP method.
	 * @return {Promise<Object>} Parsed payload.
	 */
	function api( path, body, method ) {
		var options = {
			method: method || ( body ? 'POST' : 'GET' ),
			headers: { 'X-WP-Nonce': data.nonce },
			credentials: 'same-origin',
		};

		var url = endpoint( path );

		if ( body ) {
			options.headers[ 'Content-Type' ] = 'application/json';
			options.body = JSON.stringify( body );
		}

		if ( 'GET' === options.method ) {
			// Some hosts cache GET responses in a proxy regardless of headers,
			// which hands one visitor's basket to everyone. A unique URL cannot
			// be served from that cache.
			options.cache = 'no-store';
			url += ( url.indexOf( '?' ) === -1 ? '?' : '&' ) + '_sv=' + Date.now();
		}

		return fetch( url, options ).then( function ( response ) {
			return response
				.json()
				.catch( function () {
					return null;
				} )
				.then( function ( payload ) {
					if ( ! response.ok || ! payload ) {
						var failure = new Error( ( payload && payload.message ) || t( 'genericError' ) );

						failure.code = ( payload && payload.code ) || '';

						throw failure;
					}

					return payload;
				} );
		} );
	}

	/**
	 * A money value as the server formatted it.
	 *
	 * @param {Object} money Serialised Money object.
	 * @return {string} Formatted string.
	 */
	function price( money ) {
		return money && money.formatted ? money.formatted : '';
	}

	/**
	 * Format minor units in the store currency.
	 *
	 * Used only for the options sheet's running total; everything else shows
	 * the server's own formatting.
	 *
	 * @param {number} minor Amount in minor units.
	 * @return {string} Formatted amount.
	 */
	function formatMinor( minor ) {
		var currency = data.currency || {};
		var decimals = typeof currency.decimals === 'number' ? currency.decimals : 2;
		var major = minor / Math.pow( 10, decimals );

		try {
			return new Intl.NumberFormat( document.documentElement.lang || undefined, {
				style: 'currency',
				currency: currency.code || 'USD',
				minimumFractionDigits: decimals,
				maximumFractionDigits: decimals,
			} ).format( major );
		} catch ( e ) {
			return ( currency.symbol || '' ) + major.toFixed( decimals );
		}
	}

	/**
	 * "1 item" / "3 items".
	 *
	 * @param {number} count Count.
	 * @return {string} Label.
	 */
	function itemsLabel( count ) {
		return t( count === 1 ? 'itemSingular' : 'itemPlural', count );
	}

	/**
	 * Inline SVG icons, decorative only.
	 */
	var icons = {
		plus: '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path d="M12 5v14M5 12h14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>',
		minus: '<svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><path d="M5 12h14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>',
		close: '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6L6 18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>',
		bag: '<svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" focusable="false"><path d="M6 8h12l-1 12H7L6 8z M9 8V6a3 3 0 0 1 6 0v2" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>',
		dish: '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M3 15h18M5 15a7 7 0 0 1 14 0M12 6v2M8 19h8" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>',
		trash: '<svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><path d="M5 7h14M10 7V5h4v2M7 7l1 12h8l1-12" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
	};

	/**
	 * Keep keyboard focus inside a dialog while it is open.
	 *
	 * @param {Element}       root  Dialog element.
	 * @param {KeyboardEvent} event Keydown event.
	 */
	function trapFocus( root, event ) {
		if ( event.key !== 'Tab' ) {
			return;
		}

		var focusable = Array.prototype.filter.call(
			root.querySelectorAll(
				'a[href], button:not([disabled]), input:not([disabled]), select, textarea, [tabindex]:not([tabindex="-1"])'
			),
			function ( el ) {
				return el.offsetParent !== null;
			}
		);

		if ( ! focusable.length ) {
			return;
		}

		var first = focusable[ 0 ];
		var last = focusable[ focusable.length - 1 ];

		if ( event.shiftKey && document.activeElement === first ) {
			event.preventDefault();
			last.focus();
		} else if ( ! event.shiftKey && document.activeElement === last ) {
			event.preventDefault();
			first.focus();
		}
	}

	/* ---------------------------------------------------------------------
	 * Menu
	 * ------------------------------------------------------------------ */

	/**
	 * Load and render every menu container on the page.
	 */
	function initMenus() {
		var containers = document.querySelectorAll( '[data-projectsfile-menu]' );

		Array.prototype.forEach.call( containers, function ( container ) {
			var query = container.getAttribute( 'data-query' ) || '';

			api( 'menu' + ( query ? '?' + query : '' ) )
				.then( function ( payload ) {
					state.menu = payload.data;
					renderMenu( container, payload.data );
				} )
				.catch( function () {
					container.innerHTML =
						'<div class="projectsfile-notice projectsfile-notice--error" role="alert">' +
						'<p>' + esc( t( 'menuError' ) ) + '</p>' +
						'<button type="button" class="projectsfile-button" data-projectsfile-retry>' +
						esc( t( 'tryAgain' ) ) +
						'</button></div>';
				} );
		} );
	}

	/**
	 * Draw the menu sections.
	 *
	 * @param {Element} container Target element.
	 * @param {Object}  menu      Menu payload.
	 */
	function renderMenu( container, menu ) {
		if ( ! menu || ! menu.sections || ! menu.sections.length ) {
			container.innerHTML =
				'<div class="projectsfile-empty">' +
				'<p class="projectsfile-empty__title">' + esc( t( 'emptyMenu' ) ) + '</p>' +
				'<p>' + esc( t( 'emptyMenuHint' ) ) + '</p>' +
				'</div>';

			return;
		}

		var layout = data.settings && data.settings.layout === 'list' ? ' projectsfile-items--list' : '';

		var nav = menu.sections.length > 1
			? '<nav class="projectsfile-menu__nav" aria-label="' + esc( t( 'categories' ) ) + '">' +
			  '<div class="projectsfile-menu__navtrack">' +
			  menu.sections
				.map( function ( section, index ) {
					return (
						'<a class="projectsfile-menu__navlink' + ( index === 0 ? ' is-active' : '' ) +
						'" href="#projectsfile-cat-' + esc( section.category.slug ) + '">' +
						esc( section.category.name ) +
						'</a>'
					);
				} )
				.join( '' ) +
			  '</div></nav>'
			: '';

		var sections = menu.sections
			.map( function ( section ) {
				var slug = esc( section.category.slug );

				return (
					'<section class="projectsfile-section" id="projectsfile-cat-' + slug +
					'" aria-labelledby="projectsfile-cat-' + slug + '-title">' +
					'<header class="projectsfile-section__head">' +
					'<h2 class="projectsfile-section__title" id="projectsfile-cat-' + slug + '-title">' +
					esc( section.category.name ) +
					'</h2>' +
					( section.category.description
						? '<p class="projectsfile-section__description">' + esc( section.category.description ) + '</p>'
						: '' ) +
					'</header>' +
					'<div class="projectsfile-items' + layout + '">' +
					section.items.map( renderCard ).join( '' ) +
					'</div>' +
					'</section>'
				);
			} )
			.join( '' );

		container.innerHTML = nav + sections;
		watchSections( container );

		// Arrived from the Offers page to choose a dish's options.
		var wanted = /^#projectsfile-item-(\d+)$/.exec( window.location.hash );

		if ( wanted ) {
			var button = container.querySelector( '[data-add="' + wanted[ 1 ] + '"]' );

			if ( button ) {
				button.scrollIntoView( { block: 'center' } );
				openItem( parseInt( wanted[ 1 ], 10 ), button );
			}
		}
	}

	/**
	 * Highlight the category the customer is reading in the sticky bar.
	 *
	 * @param {Element} container Menu container.
	 */
	function watchSections( container ) {
		var links = container.querySelectorAll( '.projectsfile-menu__navlink' );

		if ( ! links.length || ! ( 'IntersectionObserver' in window ) ) {
			return;
		}

		var byId = {};

		Array.prototype.forEach.call( links, function ( link ) {
			byId[ link.getAttribute( 'href' ).slice( 1 ) ] = link;
		} );

		var observer = new IntersectionObserver(
			function ( entries ) {
				entries.forEach( function ( entry ) {
					var active = entry.isIntersecting ? byId[ entry.target.id ] : null;

					if ( ! active ) {
						return;
					}

					Array.prototype.forEach.call( links, function ( link ) {
						link.classList.toggle( 'is-active', link === active );
					} );

					// Keep the active chip in view on a narrow bar.
					var track = active.parentNode;

					if ( track && track.scrollWidth > track.clientWidth && track.scrollTo ) {
						track.scrollTo( {
							left: active.offsetLeft - track.clientWidth / 2 + active.clientWidth / 2,
							behavior: 'smooth',
						} );
					}
				} );
			},
			{ rootMargin: '-30% 0px -60% 0px' }
		);

		Array.prototype.forEach.call( container.querySelectorAll( '.projectsfile-section' ), function ( section ) {
			observer.observe( section );
		} );
	}

	/**
	 * One menu card.
	 *
	 * @param {Object} item The item.
	 * @return {string} Markup.
	 */
	function renderCard( item ) {
		var unavailable = ! item.isAvailable;
		var showImage = !! ( data.settings && data.settings.showImages && item.image );

		var media = showImage
			? '<div class="projectsfile-item__media"><img src="' +
			  esc( item.image ) +
			  '" alt="" loading="lazy" decoding="async">' +
			  ( item.isOnSale && ! unavailable ? '<span class="projectsfile-badge projectsfile-badge--sale">' + esc( t( 'sale' ) ) + '</span>' : '' ) +
			  '</div>'
			: data.settings && data.settings.showImages
			? '<div class="projectsfile-item__media projectsfile-item__media--placeholder" aria-hidden="true">' + icons.dish + '</div>'
			: '';

		var tags = ( item.dietary || [] )
			.map( function ( tag ) {
				return '<span class="projectsfile-tag">' + esc( tag ) + '</span>';
			} )
			.join( '' );

		var pricing = item.isOnSale
			? '<span class="projectsfile-item__now">' + esc( price( item.price ) ) + '</span>' +
			  '<span class="projectsfile-item__was"><span class="projectsfile-sr-only">' + esc( t( 'wasPrice' ) ) + ' </span>' +
			  esc( price( item.regularPrice ) ) + '</span>'
			: '<span class="projectsfile-item__now">' + esc( price( item.price ) ) + '</span>';

		var action = unavailable
			? '<span class="projectsfile-item__soldout">' + esc( t( 'soldOut' ) ) + '</span>'
			: '<button type="button" class="projectsfile-add" data-add="' + esc( item.id ) + '" aria-label="' +
			  esc( t( 'addNamed', item.name ) ) + '">' + icons.plus +
			  '<span class="projectsfile-add__label" aria-hidden="true">' + esc( t( 'add' ) ) + '</span></button>';

		return (
			'<article class="projectsfile-item' +
			( unavailable ? ' projectsfile-item--unavailable' : '' ) +
			( showImage ? '' : ' projectsfile-item--no-media' ) +
			'" data-item="' + esc( item.id ) + '">' +
			media +
			'<div class="projectsfile-item__body">' +
			'<h3 class="projectsfile-item__name">' +
			( item.url
				? '<a class="projectsfile-item__link" href="' + esc( item.url ) + '">' + esc( item.name ) + '</a>'
				: esc( item.name ) ) +
			'</h3>' +
			( item.description
				? '<p class="projectsfile-item__description">' + esc( item.description ) + '</p>'
				: '' ) +
			( tags ? '<div class="projectsfile-item__tags">' + tags + '</div>' : '' ) +
			'<div class="projectsfile-item__footer">' +
			'<span class="projectsfile-item__price">' + pricing + '</span>' +
			action +
			'</div>' +
			'</div>' +
			'</article>'
		);
	}

	/* ---------------------------------------------------------------------
	 * Options sheet
	 * ------------------------------------------------------------------ */

	/**
	 * Open the options sheet, or add straight to the basket when an item has
	 * no choices to make.
	 *
	 * @param {number}  itemId The item.
	 * @param {Element} button The button that was pressed.
	 */
	function openItem( itemId, button ) {
		if ( button ) {
			button.disabled = true;
			button.classList.add( 'is-busy' );
		}

		var done = function () {
			if ( button ) {
				button.disabled = false;
				button.classList.remove( 'is-busy' );
			}
		};

		api( 'menu/items/' + itemId )
			.then( function ( payload ) {
				var item = payload.data;

				if ( ! item.modifierGroups || ! item.modifierGroups.length ) {
					return addToCart( itemId, 1, [], '' ).then( function ( ok ) {
						if ( ok && button ) {
							button.classList.add( 'is-added' );
							window.setTimeout( function () {
								button.classList.remove( 'is-added' );
							}, 1200 );
						}
					} );
				}

				state.activeItem = item;
				state.lastFocus = button || document.activeElement;
				renderSheet( item );

				return null;
			} )
			.catch( showError )
			.then( done, done );
	}

	/**
	 * Whether the sheet can show an exact running total.
	 *
	 * Free choices and non-additive pricing are worked out on the server;
	 * rather than guess, the button then shows no total.
	 *
	 * @param {Object} item The item.
	 * @return {boolean} Whether a total can be shown.
	 */
	function canEstimate( item ) {
		return item.modifierGroups.every( function ( group ) {
			return ! group.free && ( ! group.pricing_mode || group.pricing_mode === 'sum' );
		} );
	}

	/**
	 * Draw the options sheet.
	 *
	 * @param {Object} item The item.
	 */
	function renderSheet( item ) {
		var groups = item.modifierGroups
			.map( function ( group ) {
				var single = group.max === 1 || group.type === 'single';
				var control = single ? 'radio' : 'checkbox';

				var options = group.options
					.map( function ( option ) {
						var extra = option.price && option.price.minor
							? '<span class="projectsfile-option__price">+' + esc( price( option.price ) ) + '</span>'
							: '';

						return (
							'<label class="projectsfile-option' +
							( option.available ? '' : ' projectsfile-option--disabled' ) +
							'">' +
							'<input type="' + control + '" name="group-' + esc( group.id ) +
							'" value="' + esc( option.id ) + '"' +
							' data-price="' + esc( option.price ? option.price.minor : 0 ) + '"' +
							( option.is_default && option.available ? ' checked' : '' ) +
							( option.available ? '' : ' disabled' ) +
							'>' +
							'<span class="projectsfile-option__mark projectsfile-option__mark--' + control + '" aria-hidden="true"></span>' +
							'<span class="projectsfile-option__name">' + esc( option.name ) +
							( option.description ? '<small>' + esc( option.description ) + '</small>' : '' ) +
							( option.available ? '' : '<small>' + esc( t( 'soldOut' ) ) + '</small>' ) +
							'</span>' +
							extra +
							'</label>'
						);
					} )
					.join( '' );

				var rule;

				if ( group.required ) {
					rule = group.max > 1 ? t( 'requiredUpTo', group.max ) : t( 'required' );
				} else {
					rule = group.max > 1 ? t( 'optionalUpTo', group.max ) : t( 'optional' );
				}

				return (
					'<fieldset class="projectsfile-group" data-group="' + esc( group.id ) +
					'" data-max="' + esc( group.max ) +
					'" data-min="' + esc( group.min || 0 ) +
					'" data-required="' + ( group.required ? '1' : '0' ) + '">' +
					'<legend class="projectsfile-group__title">' +
					'<span>' + esc( group.name ) + '</span>' +
					'<span class="projectsfile-group__rule' + ( group.required ? ' is-required' : '' ) + '">' + esc( rule ) + '</span>' +
					'</legend>' +
					( group.description ? '<p class="projectsfile-group__description">' + esc( group.description ) + '</p>' : '' ) +
					'<p class="projectsfile-group__error" role="alert" hidden></p>' +
					'<div class="projectsfile-group__options">' + options + '</div>' +
					'</fieldset>'
				);
			} )
			.join( '' );

		var sheet = document.createElement( 'div' );
		var titleId = 'projectsfile-sheet-title-' + item.id;

		sheet.className = 'projectsfile-sheet';
		sheet.setAttribute( 'role', 'dialog' );
		sheet.setAttribute( 'aria-modal', 'true' );
		sheet.setAttribute( 'aria-labelledby', titleId );

		var image = data.settings && data.settings.showImages && item.image
			? '<div class="projectsfile-sheet__media"><img src="' + esc( item.image ) + '" alt=""></div>'
			: '';

		sheet.innerHTML =
			'<div class="projectsfile-sheet__backdrop" data-close></div>' +
			'<div class="projectsfile-sheet__panel' + ( image ? '' : ' projectsfile-sheet__panel--no-media' ) + '">' +
			'<button type="button" class="projectsfile-sheet__close" data-close aria-label="' + esc( t( 'close' ) ) + '" data-tip="' + esc( t( 'close' ) ) + '">' + icons.close + '</button>' +
			'<div class="projectsfile-sheet__body">' +
			image +
			'<header class="projectsfile-sheet__head">' +
			'<h2 id="' + titleId + '">' + esc( item.name ) + '</h2>' +
			'<p class="projectsfile-sheet__price">' + esc( price( item.price ) ) + '</p>' +
			( item.description ? '<p class="projectsfile-sheet__description">' + esc( item.description ) + '</p>' : '' ) +
			'</header>' +
			groups +
			'<label class="projectsfile-sheet__notes">' +
			'<span>' + esc( t( 'notes' ) ) + ' <small>' + esc( t( 'optional' ) ) + '</small></span>' +
			'<textarea rows="2" data-notes maxlength="200" placeholder="' + esc( t( 'notesPlaceholder' ) ) + '"></textarea>' +
			'</label>' +
			'</div>' +
			'<footer class="projectsfile-sheet__foot">' +
			'<div class="projectsfile-qty" role="group" aria-label="' + esc( t( 'quantity' ) ) + '">' +
			'<button type="button" data-qty="-1" aria-label="' + esc( t( 'fewer' ) ) + '">' + icons.minus + '</button>' +
			'<output data-qty-value aria-live="polite">1</output>' +
			'<button type="button" data-qty="1" aria-label="' + esc( t( 'more' ) ) + '">' + icons.plus + '</button>' +
			'</div>' +
			'<button type="button" class="projectsfile-button projectsfile-button--primary projectsfile-sheet__add" data-confirm>' +
			'<span>' + esc( t( 'addToCart' ) ) + '</span>' +
			'<span class="projectsfile-sheet__total" data-sheet-total></span>' +
			'</button>' +
			'</footer>' +
			'</div>';

		document.body.appendChild( sheet );
		document.documentElement.classList.add( 'projectsfile-locked' );

		updateSheetTotal( sheet );

		sheet.addEventListener( 'change', function ( event ) {
			var input = event.target;
			var group = input.closest( '[data-group]' );

			if ( group ) {
				group.classList.remove( 'projectsfile-group--error' );
				group.querySelector( '.projectsfile-group__error' ).hidden = true;
			}

			// Enforce the group maximum as the customer chooses, so they are
			// told at once rather than after a failed submit.
			if ( input.type === 'checkbox' && group ) {
				var max = parseInt( group.getAttribute( 'data-max' ), 10 ) || 0;

				if ( max > 0 && group.querySelectorAll( 'input:checked' ).length > max ) {
					input.checked = false;
					showGroupError( group, t( 'chooseUpTo', max ) );
				}
			}

			updateSheetTotal( sheet );
		} );

		sheet.addEventListener( 'keydown', function ( event ) {
			trapFocus( sheet, event );
		} );

		window.requestAnimationFrame( function () {
			sheet.classList.add( 'is-open' );

			var close = sheet.querySelector( '.projectsfile-sheet__close' );

			if ( close ) {
				close.focus( { preventScroll: true } );
			}
		} );
	}

	/**
	 * Show a group's validation message.
	 *
	 * @param {Element} group   The fieldset.
	 * @param {string}  message Text.
	 */
	function showGroupError( group, message ) {
		var note = group.querySelector( '.projectsfile-group__error' );

		group.classList.add( 'projectsfile-group--error' );
		note.textContent = message;
		note.hidden = false;
	}

	/**
	 * Refresh the running total on the sheet's add button.
	 *
	 * @param {Element} sheet The sheet.
	 */
	function updateSheetTotal( sheet ) {
		var item = state.activeItem;
		var target = sheet.querySelector( '[data-sheet-total]' );

		if ( ! item || ! target ) {
			return;
		}

		if ( ! canEstimate( item ) ) {
			target.textContent = '';

			return;
		}

		var each = item.price ? item.price.minor : 0;

		Array.prototype.forEach.call( sheet.querySelectorAll( '[data-group] input:checked' ), function ( input ) {
			each += parseInt( input.getAttribute( 'data-price' ), 10 ) || 0;
		} );

		var quantity = parseInt( sheet.querySelector( '[data-qty-value]' ).textContent, 10 ) || 1;

		target.textContent = formatMinor( each * quantity );
	}

	/**
	 * Collect the sheet's selections and add to the basket.
	 *
	 * @param {Element} sheet The sheet element.
	 */
	function confirmSheet( sheet ) {
		var item = state.activeItem;

		if ( ! item || ! sheet ) {
			return;
		}

		var modifiers = [];
		var firstInvalid = null;

		Array.prototype.forEach.call( sheet.querySelectorAll( 'fieldset[data-group]' ), function ( group ) {
			var chosen = Array.prototype.map.call( group.querySelectorAll( 'input:checked' ), function ( input ) {
				return parseInt( input.value, 10 );
			} );

			var min = parseInt( group.getAttribute( 'data-min' ), 10 ) || 0;

			if ( group.getAttribute( 'data-required' ) === '1' && min < 1 ) {
				min = 1;
			}

			if ( chosen.length < min ) {
				showGroupError( group, min > 1 ? t( 'chooseAtLeast', min ) : t( 'chooseOne' ) );
				firstInvalid = firstInvalid || group;
			}

			if ( chosen.length ) {
				modifiers.push( {
					group_id: parseInt( group.getAttribute( 'data-group' ), 10 ),
					option_ids: chosen,
				} );
			}
		} );

		if ( firstInvalid ) {
			firstInvalid.scrollIntoView( { behavior: 'smooth', block: 'center' } );

			var input = firstInvalid.querySelector( 'input:not([disabled])' );

			if ( input ) {
				input.focus( { preventScroll: true } );
			}

			return;
		}

		var quantity = parseInt( sheet.querySelector( '[data-qty-value]' ).textContent, 10 ) || 1;
		var notes = sheet.querySelector( '[data-notes]' ).value;
		var button = sheet.querySelector( '[data-confirm]' );

		button.disabled = true;
		button.classList.add( 'is-busy' );

		addToCart( item.id, quantity, modifiers, notes ).then( function ( ok ) {
			button.disabled = false;
			button.classList.remove( 'is-busy' );

			if ( ok ) {
				closeSheet();
			}
		} );
	}

	/**
	 * Close the options sheet.
	 */
	function closeSheet() {
		var sheet = document.querySelector( '.projectsfile-sheet' );

		if ( ! sheet ) {
			return;
		}

		sheet.remove();
		state.activeItem = null;

		if ( ! document.body.classList.contains( 'projectsfile-cart-open' ) ) {
			document.documentElement.classList.remove( 'projectsfile-locked' );
		}

		if ( state.lastFocus && document.body.contains( state.lastFocus ) ) {
			state.lastFocus.focus( { preventScroll: true } );
		}

		state.lastFocus = null;
	}

	/* ---------------------------------------------------------------------
	 * Basket
	 * ------------------------------------------------------------------ */

	/**
	 * Add an item to the basket.
	 *
	 * @param {number} itemId    The item.
	 * @param {number} quantity  How many.
	 * @param {Array}  modifiers Chosen options.
	 * @param {string} notes     Line note.
	 * @return {Promise<boolean>} Resolves true once the basket is updated.
	 */
	function addToCart( itemId, quantity, modifiers, notes ) {
		return api( 'cart/items', {
			item_id: itemId,
			quantity: quantity,
			modifiers: modifiers,
			notes: notes,
		} )
			.then( function ( payload ) {
				state.cart = payload.data;
				renderCart();
				flashCart();
				announce( t( 'addedToOrder' ) );

				return true;
			} )
			.catch( function ( error ) {
				showError( error );

				return false;
			} );
	}

	/**
	 * Redraw every basket region on the page.
	 */
	function renderCart() {
		var cart = state.cart;

		if ( ! cart ) {
			return;
		}

		renderSavings( cart );

		var count = cart.count || 0;

		document.body.classList.toggle( 'projectsfile-has-items', count > 0 );

		Array.prototype.forEach.call( document.querySelectorAll( '[data-projectsfile-cart-count]' ), function ( el ) {
			el.textContent = String( count );
			el.hidden = ! count;
		} );

		Array.prototype.forEach.call( document.querySelectorAll( '[data-projectsfile-cart-items]' ), function ( el ) {
			el.textContent = itemsLabel( count );
		} );

		Array.prototype.forEach.call( document.querySelectorAll( '[data-projectsfile-cart-total]' ), function ( el ) {
			el.textContent = price( cart.totals && cart.totals.total );
		} );

		Array.prototype.forEach.call( document.querySelectorAll( '[data-projectsfile-cart-checkout]' ), function ( el ) {
			el.hidden = !! cart.isEmpty;
		} );

		Array.prototype.forEach.call( document.querySelectorAll( '[data-projectsfile-cart]' ), function ( region ) {
			if ( cart.isEmpty ) {
				region.innerHTML =
					'<div class="projectsfile-cart__empty">' +
					'<span class="projectsfile-cart__empty-icon">' + icons.bag + '</span>' +
					'<p><strong>' + esc( t( 'emptyCart' ) ) + '</strong></p>' +
					'<p>' + esc( t( 'emptyCartHint' ) ) + '</p>' +
					( region.closest( '.projectsfile-cart--drawer' )
						? '<button type="button" class="projectsfile-button" data-projectsfile-cart-close>' + esc( t( 'browseMenu' ) ) + '</button>'
						: data.menuUrl ? '<a class="projectsfile-button" href="' + esc( data.menuUrl ) + '">' + esc( t( 'browseMenu' ) ) + '</a>' : '' ) +
					'</div>';

				return;
			}

			var lines = cart.items
				.map( function ( line ) {
					var removing = line.quantity <= 1;

					return (
						'<li class="projectsfile-cart__line' + ( line.available === false ? ' is-unavailable' : '' ) + '">' +
						( line.image ? '<img class="projectsfile-cart__thumb" src="' + esc( line.image ) + '" alt="" loading="lazy">' : '' ) +
						'<div class="projectsfile-cart__info">' +
						'<span class="projectsfile-cart__name">' + esc( line.name ) + '</span>' +
						( line.modifiers && line.modifiers.length
							? '<span class="projectsfile-cart__mods">' + esc( summarise( line.modifiers ) ) + '</span>'
							: '' ) +
						( line.notes ? '<span class="projectsfile-cart__notes">' + esc( line.notes ) + '</span>' : '' ) +
						( line.available === false ? '<span class="projectsfile-cart__notes projectsfile-text-error">' + esc( t( 'soldOut' ) ) + '</span>' : '' ) +
						'<div class="projectsfile-qty projectsfile-qty--sm" role="group" aria-label="' + esc( t( 'quantityFor', line.name ) ) + '">' +
						'<button type="button" data-line="' + esc( line.signature ) + '" data-delta="-1" aria-label="' +
						esc( removing ? t( 'removeNamed', line.name ) : t( 'fewer' ) ) + '">' +
						( removing ? icons.trash : icons.minus ) + '</button>' +
						'<output>' + esc( line.quantity ) + '</output>' +
						'<button type="button" data-line="' + esc( line.signature ) + '" data-delta="1" aria-label="' + esc( t( 'more' ) ) + '">' + icons.plus + '</button>' +
						'</div>' +
						'</div>' +
						'<span class="projectsfile-cart__price">' + esc( price( line.subtotal ) ) + '</span>' +
						'</li>'
					);
				} )
				.join( '' );

			var totals = cart.totals || {};

			var rows = [
				[ t( 'subtotal' ), totals.subtotal, false ],
				[ t( 'discount' ) + ( cart.discountLabels && cart.discountLabels.length ? ' · ' + cart.discountLabels.join( ', ' ) : '' ), totals.discount, true ],
				[ t( 'delivery' ), totals.delivery, false ],
				[ t( 'serviceFee' ), totals.service_fee, false ],
				[ t( 'tax' ), totals.tax, false ],
			]
				.filter( function ( row ) {
					return row[ 1 ] && row[ 1 ].minor;
				} )
				.map( function ( row ) {
					return (
						'<div class="projectsfile-cart__row' + ( row[ 2 ] ? ' projectsfile-cart__row--discount' : '' ) + '"><span>' +
						esc( row[ 0 ] ) +
						'</span><span>' + ( row[ 2 ] ? '&minus;' : '' ) +
						esc( price( row[ 1 ] ) ) +
						'</span></div>'
					);
				} )
				.join( '' );

			var tableLine = cart.tableId
				? '<p class="projectsfile-cart__table">' + esc( t( 'tableLabel', cart.tableName || String( cart.tableId ) ) ) + '</p>'
				: '';

			region.innerHTML =
				tableLine +
				'<ul class="projectsfile-cart__lines">' + lines + '</ul>' +
				'<div class="projectsfile-cart__totals">' +
				rows +
				'<div class="projectsfile-cart__row projectsfile-cart__row--total"><span>' +
				esc( t( 'total' ) ) +
				'</span><span>' + esc( price( totals.total ) ) + '</span></div>' +
				'</div>' +
				( cart.meetsMinimum
					? ''
					: '<p class="projectsfile-notice projectsfile-notice--warning">' + esc( cart.minimumError ) + '</p>' );
		} );
	}

	/**
	 * Applied promo codes and the points in use.
	 *
	 * @param {Object} cart Basket.
	 */
	function renderSavings( cart ) {
		Array.prototype.forEach.call( document.querySelectorAll( '[data-projectsfile-promo-codes]' ), function ( list ) {
			list.innerHTML = ( cart.coupons || [] )
				.map( function ( code ) {
					return (
						'<li class="projectsfile-code"><span>' + esc( code ) + '</span>' +
						'<button type="button" data-projectsfile-promo-remove="' + esc( code ) + '" aria-label="' + esc( t( 'removeCode', code ) ) + '">' +
						icons.close + '</button></li>'
					);
				} )
				.join( '' );
		} );

		var status = document.querySelector( '[data-projectsfile-points-status]' );

		if ( status ) {
			var used = cart.pointsUsed || 0;
			var rate = data.loyalty && data.loyalty.balance ? data.loyalty.worth.minor / data.loyalty.balance : 0;

			status.textContent = used
				? t( 'pointsApplied', used.toLocaleString(), formatMinor( Math.round( used * rate ) ) )
				: '';
		}
	}

	/**
	 * Promo code and points controls on the checkout.
	 *
	 * @param {HTMLElement} form Checkout form.
	 */
	function initSavings( form ) {
		var input = form.querySelector( '[data-projectsfile-promo-input]' );
		var error = form.querySelector( '[data-projectsfile-promo-error]' );

		function promoError( message ) {
			if ( ! error ) {
				return;
			}

			error.textContent = message || '';
			error.hidden = ! message;

			if ( input ) {
				input.setAttribute( 'aria-invalid', message ? 'true' : 'false' );
			}
		}

		function update( request ) {
			return request.then( function ( payload ) {
				state.cart = payload.data;
				renderCart();

				return payload;
			} );
		}

		function applyCode() {
			var code = input ? input.value.trim() : '';

			if ( ! code ) {
				promoError( t( 'enterCode' ) );
				input.focus();

				return;
			}

			update( api( 'cart/coupon', { code: code } ) )
				.then( function () {
					promoError( '' );
					input.value = '';
					announce( t( 'codeApplied' ) );
				} )
				.catch( function ( err ) {
					promoError( err.message );
				} );
		}

		if ( input ) {
			// Enter in the code box applies the code; it must not place the order.
			input.addEventListener( 'keydown', function ( event ) {
				if ( event.key === 'Enter' ) {
					event.preventDefault();
					applyCode();
				}
			} );
			input.addEventListener( 'input', function () {
				promoError( '' );
			} );
		}

		var points = form.querySelector( '[data-projectsfile-points]' );
		var pointsInput = form.querySelector( '[data-projectsfile-points-input]' );

		function usePoints( value ) {
			var balance = parseInt( points.getAttribute( 'data-balance' ), 10 ) || 0;
			var minimum = parseInt( points.getAttribute( 'data-minimum' ), 10 ) || 0;
			var n = Math.max( 0, Math.min( balance, parseInt( value, 10 ) || 0 ) );

			if ( n > 0 && n < minimum ) {
				var status = form.querySelector( '[data-projectsfile-points-status]' );
				status.textContent = t( 'pointsMinimum', minimum.toLocaleString() );

				return;
			}

			update( api( 'cart/points', { points: n } ) )
				.then( function ( payload ) {
					pointsInput.value = payload.data.pointsUsed || '';
				} )
				.catch( showError );
		}

		form.addEventListener( 'click', function ( event ) {
			var target = event.target.closest( 'button' );

			if ( ! target || ! form.contains( target ) ) {
				return;
			}

			if ( target.hasAttribute( 'data-projectsfile-promo-apply' ) ) {
				applyCode();
			} else if ( target.hasAttribute( 'data-projectsfile-promo-remove' ) ) {
				update( api( 'cart/coupon', { code: target.getAttribute( 'data-projectsfile-promo-remove' ) }, 'DELETE' ) ).catch( showError );
			} else if ( target.hasAttribute( 'data-projectsfile-points-apply' ) ) {
				usePoints( pointsInput.value );
			} else if ( target.hasAttribute( 'data-projectsfile-points-max' ) ) {
				usePoints( points.getAttribute( 'data-balance' ) );
			} else if ( target.hasAttribute( 'data-projectsfile-points-clear' ) ) {
				usePoints( 0 );
			}
		} );

		if ( pointsInput ) {
			pointsInput.addEventListener( 'keydown', function ( event ) {
				if ( event.key === 'Enter' ) {
					event.preventDefault();
					usePoints( pointsInput.value );
				}
			} );
		}
	}

	/**
	 * A readable summary of chosen options.
	 *
	 * @param {Array} modifiers Resolved modifiers.
	 * @return {string} Summary.
	 */
	function summarise( modifiers ) {
		var parts = [];

		modifiers.forEach( function ( group ) {
			( group.options || [] ).forEach( function ( option ) {
				parts.push( option.name );
			} );
		} );

		return parts.join( ' · ' );
	}

	/**
	 * Briefly highlight the basket so an add is visible on a long menu.
	 */
	function flashCart() {
		Array.prototype.forEach.call( document.querySelectorAll( '[data-projectsfile-cart-toggle]' ), function ( trigger ) {
			trigger.classList.remove( 'is-bumped' );
			// Force a reflow so the animation restarts on quick repeat adds.
			void trigger.offsetWidth;
			trigger.classList.add( 'is-bumped' );
		} );
	}

	/**
	 * Open or close the basket drawer.
	 *
	 * @param {boolean} open Whether to open it.
	 */
	function setCartOpen( open ) {
		var drawer = document.querySelector( '.projectsfile-cart--drawer' );

		if ( ! drawer ) {
			return;
		}

		document.body.classList.toggle( 'projectsfile-cart-open', open );
		document.documentElement.classList.toggle( 'projectsfile-locked', open || !! document.querySelector( '.projectsfile-sheet' ) );

		if ( open ) {
			drawer.removeAttribute( 'inert' );
		} else {
			drawer.setAttribute( 'inert', '' );
		}

		Array.prototype.forEach.call( document.querySelectorAll( '[data-projectsfile-cart-toggle]' ), function ( toggle ) {
			toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		} );

		if ( open ) {
			state.lastFocus = document.activeElement;

			var close = drawer.querySelector( '[data-projectsfile-cart-close]' );

			if ( close ) {
				close.focus( { preventScroll: true } );
			}
		} else if ( state.lastFocus && document.body.contains( state.lastFocus ) ) {
			state.lastFocus.focus( { preventScroll: true } );
			state.lastFocus = null;
		}
	}

	/**
	 * Read a short message to screen readers.
	 *
	 * @param {string} message Text.
	 */
	function announce( message ) {
		var region = document.getElementById( 'projectsfile-live' );

		if ( ! region ) {
			region = document.createElement( 'div' );
			region.id = 'projectsfile-live';
			region.className = 'projectsfile-sr-only';
			region.setAttribute( 'aria-live', 'polite' );
			document.body.appendChild( region );
		}

		region.textContent = '';

		window.setTimeout( function () {
			region.textContent = message;
		}, 50 );
	}

	/**
	 * Show an error to the customer.
	 *
	 * @param {Error} error The failure.
	 */
	function showError( error ) {
		showToast( ( error && error.message ) || t( 'genericError' ) );
	}

	/**
	 * Show a short message, optionally with one action.
	 *
	 * @param {string}   message Text.
	 * @param {string}   [label] Action label.
	 * @param {Function} [run]   Action.
	 */
	function showToast( message, label, run ) {
		Array.prototype.forEach.call( document.querySelectorAll( '.projectsfile-toast' ), function ( old ) {
			old.remove();
		} );

		var toast = document.createElement( 'div' );

		toast.className = 'projectsfile-toast';
		toast.setAttribute( 'role', label ? 'status' : 'alert' );

		var text = document.createElement( 'span' );

		text.textContent = message;
		toast.appendChild( text );

		if ( label && run ) {
			var action = document.createElement( 'button' );

			action.type = 'button';
			action.className = 'projectsfile-toast__action';
			action.textContent = label;
			action.addEventListener( 'click', function () {
				toast.remove();
				run();
			} );
			toast.appendChild( action );
		}

		document.body.appendChild( toast );

		window.setTimeout( function () {
			toast.classList.add( 'is-leaving' );
			window.setTimeout( function () {
				toast.remove();
			}, 300 );
		}, label ? 7000 : 5000 );
	}

	/* ---------------------------------------------------------------------
	 * Inline form validation
	 *
	 * Errors appear when a customer leaves a field, not while they type,
	 * and clear as soon as they start fixing it.
	 * ------------------------------------------------------------------ */

	/**
	 * The visible label of a field, for its error message.
	 *
	 * @param {Element} field Input.
	 * @return {string} Label text.
	 */
	function labelFor( field ) {
		var label = field.id ? document.querySelector( 'label[for="' + field.id + '"]' ) : null;
		var text = label ? label.childNodes[ 0 ].textContent : '';

		return text.trim().toLowerCase();
	}

	/**
	 * Show or clear a field's error.
	 *
	 * @param {Element} field   Input.
	 * @param {string}  message Error, or '' to clear.
	 */
	function setFieldError( field, message ) {
		var wrap = field.closest( '.projectsfile-field' ) || field.closest( '.projectsfile-step' ) || field.parentNode;
		var note = wrap.querySelector( '.projectsfile-field__error' );

		if ( ! message ) {
			field.removeAttribute( 'aria-invalid' );

			if ( note ) {
				note.remove();
			}

			return;
		}

		if ( ! note ) {
			note = document.createElement( 'p' );
			note.className = 'projectsfile-field__error';
			note.id = ( field.id || field.name.replace( /\W+/g, '-' ) ) + '-error';
			wrap.appendChild( note );
		}

		note.textContent = message;
		field.setAttribute( 'aria-invalid', 'true' );

		if ( field.type !== 'radio' ) {
			field.setAttribute( 'aria-describedby', note.id );
		}
	}

	/**
	 * Check one field, or one radio group.
	 *
	 * @param {Element} field Input.
	 * @return {boolean} Whether it is valid.
	 */
	function checkField( field ) {
		if ( field.disabled || field.type === 'hidden' || field.closest( '[hidden]' ) ) {
			setFieldError( field, '' );

			return true;
		}

		if ( field.type === 'radio' ) {
			var form = field.form;
			var group = form ? form.querySelectorAll( 'input[type="radio"][name="' + field.name + '"]' ) : [ field ];
			var required = Array.prototype.some.call( group, function ( r ) {
				return r.required;
			} );
			var picked = Array.prototype.some.call( group, function ( r ) {
				return r.checked;
			} );

			setFieldError( group[ 0 ], required && ! picked ? t( 'chooseOne' ) : '' );

			return ! required || picked;
		}

		var validity = field.validity;

		if ( validity.valid ) {
			setFieldError( field, '' );

			return true;
		}

		if ( validity.typeMismatch && field.type === 'email' ) {
			setFieldError( field, t( 'invalidEmail' ) );
		} else {
			setFieldError( field, t( 'enterField', labelFor( field ) || t( 'thisField' ) ) );
		}

		return false;
	}

	/**
	 * Validate on blur, clear on edit.
	 *
	 * @param {HTMLFormElement} form The form.
	 */
	function wireValidation( form ) {
		form.setAttribute( 'novalidate', '' );

		form.addEventListener(
			'blur',
			function ( event ) {
				var field = event.target;

				if ( field.matches && field.matches( 'input, select, textarea' ) && field.type !== 'radio' && field.value !== '' ) {
					checkField( field );
				} else if ( field.matches && field.matches( '[required]' ) && field.type !== 'radio' && field.dataset.touched ) {
					checkField( field );
				}
			},
			true
		);

		form.addEventListener( 'input', function ( event ) {
			event.target.dataset.touched = '1';

			if ( event.target.getAttribute( 'aria-invalid' ) ) {
				setFieldError( event.target, '' );
			}
		} );

		form.addEventListener( 'change', function ( event ) {
			if ( event.target.type === 'radio' || event.target.tagName === 'SELECT' ) {
				setFieldError( event.target.type === 'radio'
					? form.querySelector( 'input[type="radio"][name="' + event.target.name + '"]' )
					: event.target, '' );
			}
		} );
	}

	/**
	 * Check every field; focus the first problem.
	 *
	 * @param {HTMLFormElement} form The form.
	 * @return {boolean} Whether the form is valid.
	 */
	function validateForm( form ) {
		var first = null;

		Array.prototype.forEach.call( form.querySelectorAll( 'input, select, textarea' ), function ( field ) {
			if ( ! checkField( field ) && ! first ) {
				first = field;
			}
		} );

		if ( first ) {
			first.focus();
			first.scrollIntoView( { behavior: 'smooth', block: 'center' } );
		}

		return ! first;
	}

	/* ---------------------------------------------------------------------
	 * Checkout
	 * ------------------------------------------------------------------ */

	/**
	 * Wire the checkout form: service switching, slot loading and submission.
	 */
	function initCheckout() {
		var form = document.querySelector( '[data-projectsfile-checkout]' );

		if ( ! form ) {
			return;
		}

		var addressBlock = form.querySelector( '[data-projectsfile-address]' );
		var slotBlock = form.querySelector( '[data-projectsfile-slots]' );

		wireValidation( form );
		initSavings( form );
		var slotRequest = 0;

		/**
		 * Show the address block only for delivery, and re-load times —
		 * collection and delivery have different lead times.
		 *
		 * @param {string} service Service type.
		 */
		function onServiceChange( service ) {
			syncAddress( service );

			api( 'cart/service', { service_type: service } )
				.then( function ( payload ) {
					state.cart = payload.data;
					renderCart();
				} )
				.catch( showError );

			loadSlots( service );
		}

		/**
		 * Address fields follow the chosen service.
		 *
		 * A hidden required field blocks submission with no visible reason,
		 * so requirements follow visibility.
		 *
		 * @param {string} service Service type.
		 */
		function syncAddress( service ) {
			if ( ! addressBlock ) {
				return;
			}

			var delivering = service === 'delivery';

			addressBlock.hidden = ! delivering;

			Array.prototype.forEach.call( addressBlock.querySelectorAll( '[data-required-for-delivery]' ), function ( input ) {
				input.required = delivering;
			} );
		}

		/**
		 * Fetch and render the available times for a service.
		 *
		 * @param {string} service Service type.
		 */
		function loadSlots( service ) {
			if ( ! slotBlock ) {
				return;
			}

			var request = ++slotRequest;

			slotBlock.innerHTML = '<p class="projectsfile-loading">' + esc( t( 'loadingTimes' ) ) + '</p>';
			syncSubmit();

			api( 'schedule/slots?service_type=' + encodeURIComponent( service ) )
				.then( function ( payload ) {
					// A slower answer for the previous service must not
					// overwrite the times for the one now chosen.
					if ( request === slotRequest ) {
						renderSlots( payload.data, service );
					}
				} )
				.catch( function () {
					if ( request === slotRequest ) {
						slotBlock.innerHTML =
							'<p class="projectsfile-notice projectsfile-notice--error">' + esc( t( 'genericError' ) ) + '</p>';
						syncSubmit();
					}
				} );
		}

		/**
		 * Draw the ASAP / later choice and the date and time pickers.
		 *
		 * @param {Object} payload Schedule payload.
		 * @param {string} service Service type.
		 */
		function renderSlots( payload, service ) {
			var parts = [];
			var asap = !! ( payload.isOpen && payload.asap );
			var hasDates = !! ( payload.dates && payload.dates.length );

			if ( ! asap && ! hasDates ) {
				slotBlock.innerHTML = '<p class="projectsfile-notice projectsfile-notice--warning">' + esc( t( 'closed' ) ) + '</p>';
				syncSubmit();

				return;
			}

			if ( ! asap ) {
				// Only one way to order right now: say why instead of
				// offering a choice of one.
				parts.push(
					'<input type="hidden" name="when" value="later">' +
					'<p class="projectsfile-notice">' + esc( t( 'laterOnly' ) ) + '</p>'
				);
			} else {
				parts.push( '<div class="projectsfile-choices">' );
			}

			if ( asap ) {
				parts.push(
					'<label class="projectsfile-choice">' +
						'<input type="radio" name="when" value="asap" checked>' +
						'<span class="projectsfile-choice__title">' + esc( t( 'asap' ) ) + '</span>' +
					'</label>'
				);
			}

			if ( asap && hasDates ) {
				parts.push(
					'<label class="projectsfile-choice">' +
						'<input type="radio" name="when" value="later">' +
						'<span class="projectsfile-choice__title">' + esc( t( 'scheduleLater' ) ) + '</span>' +
					'</label>'
				);
			}

			if ( asap ) {
				parts.push( '</div>' );
			}

			if ( hasDates ) {
				parts.push(
					'<div class="projectsfile-schedule" data-projectsfile-schedule>' +
					'<div class="projectsfile-field">' +
					'<label for="projectsfile-when-date">' + esc( t( 'date' ) ) + '</label>' +
					'<select id="projectsfile-when-date" data-projectsfile-date>' +
					payload.dates
						.map( function ( d ) {
							return (
								'<option value="' + esc( d.date ) + '"' +
								( d.date === payload.date ? ' selected' : '' ) + '>' +
								esc( d.label ) + '</option>'
							);
						} )
						.join( '' ) +
					'</select></div>' +
					'<div class="projectsfile-field">' +
					'<label for="projectsfile-when-time">' + esc( t( 'time' ) ) + '</label>' +
					'<select id="projectsfile-when-time" name="scheduled_for" data-projectsfile-time>' +
					renderTimeOptions( payload.slots ) +
					'</select></div>' +
					'</div>'
				);
			}

			slotBlock.innerHTML = parts.join( '' );

			var dateSelect = slotBlock.querySelector( '[data-projectsfile-date]' );

			if ( dateSelect ) {
				dateSelect.addEventListener( 'change', function () {
					var timeSelect = slotBlock.querySelector( '[data-projectsfile-time]' );

					if ( timeSelect ) {
						timeSelect.disabled = true;
					}

					api(
						'schedule/slots?service_type=' + encodeURIComponent( service ) +
						'&date=' + encodeURIComponent( dateSelect.value )
					)
						.then( function ( p ) {
							if ( timeSelect ) {
								timeSelect.innerHTML = renderTimeOptions( p.data.slots );
								timeSelect.disabled = false;
							}

							syncSubmit();
						} )
						.catch( function ( error ) {
							if ( timeSelect ) {
								timeSelect.disabled = false;
							}

							showError( error );
						} );
				} );
			}

			syncScheduleVisibility();
		}

		/**
		 * Options markup for a list of slots.
		 *
		 * @param {Array} slots Available slots.
		 * @return {string} Markup.
		 */
		function renderTimeOptions( slots ) {
			if ( ! slots || ! slots.length ) {
				return '<option value="">' + esc( t( 'noTimes' ) ) + '</option>';
			}

			return slots
				.map( function ( slot ) {
					return '<option value="' + esc( slot.value ) + '">' + esc( slot.label ) + '</option>';
				} )
				.join( '' );
		}

		/**
		 * Show the date and time pickers only when scheduling for later.
		 */
		function whenValue() {
			var chosen = form.querySelector( 'input[name="when"]:checked, input[type="hidden"][name="when"]' );

			return chosen ? chosen.value : '';
		}

		function syncScheduleVisibility() {
			var block = form.querySelector( '[data-projectsfile-schedule]' );
			var showing = whenValue() === 'later';

			if ( block ) {
				block.hidden = ! showing;

				var time = block.querySelector( '[data-projectsfile-time]' );

				if ( time ) {
					time.required = showing;
				}
			}

			syncSubmit();
		}

		/**
		 * The order button is only offered when the order can be placed.
		 */
		function syncSubmit() {
			var button = form.querySelector( 'button[type="submit"]' );

			if ( ! button || button.classList.contains( 'is-busy' ) ) {
				return;
			}

			// The button stays clickable; a click explains what is missing.
			button.disabled = false;
		}

		form.projectsfileCheckTiming = function () {
			var when = whenValue();
			var time = form.querySelector( '[data-projectsfile-time]' );

			if ( ! when ) {
				showError( new Error( t( 'closed' ) ) );

				return false;
			}

			if ( when === 'later' && ( ! time || ! time.value ) ) {
				if ( time ) {
					setFieldError( time, t( 'chooseTime' ) );
					time.focus();
				}

				return false;
			}

			return true;
		};

		form.addEventListener( 'change', function ( event ) {
			if ( event.target.matches( '[data-projectsfile-service]' ) ) {
				onServiceChange( event.target.value );
			}

			if ( event.target.name === 'when' ) {
				syncScheduleVisibility();
			}
		} );

		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			submitCheckout( form );
		} );

		// Load times for whatever service the basket already holds.
		var checked = form.querySelector( '[data-projectsfile-service]:checked' );
		var initial = checked
			? checked.value
			: form.getAttribute( 'data-service' ) || ( state.cart && state.cart.serviceType ) || 'delivery';

		syncAddress( initial );
		loadSlots( initial );
	}

	/**
	 * Send the checkout.
	 *
	 * @param {HTMLFormElement} form The checkout form.
	 */
	function submitCheckout( form ) {
		var button = form.querySelector( 'button[type="submit"]' );

		if ( button && button.disabled ) {
			return;
		}

		if ( ! validateForm( form ) ) {
			return;
		}

		if ( form.projectsfileCheckTiming && ! form.projectsfileCheckTiming() ) {
			return;
		}

		var label = button ? button.querySelector( '[data-label]' ) : null;

		if ( button ) {
			button.disabled = true;
			button.classList.add( 'is-busy' );

			if ( label ) {
				label.dataset.original = label.textContent;
				label.textContent = t( 'placing' );
			}
		}

		var fields = new FormData( form );
		var when = fields.get( 'when' );

		var payload = {
			customer_name: fields.get( 'customer_name' ) || '',
			customer_email: fields.get( 'customer_email' ) || '',
			customer_phone: fields.get( 'customer_phone' ) || '',
			customer_note: fields.get( 'customer_note' ) || '',
			payment_method: fields.get( 'payment_method' ) || '',
			wants_cutlery: !! fields.get( 'wants_cutlery' ),
			// An empty string means ASAP to the server.
			scheduled_for: when === 'later' ? fields.get( 'scheduled_for' ) || '' : '',
			address: {
				line1: fields.get( 'address[line1]' ) || '',
				line2: fields.get( 'address[line2]' ) || '',
				city: fields.get( 'address[city]' ) || '',
				postcode: fields.get( 'address[postcode]' ) || '',
				instructions: fields.get( 'address[instructions]' ) || '',
			},
		};

		api( 'checkout', payload )
			.then( function ( response ) {
				var result = response.data || {};

				/*
				 * A gateway that needs a second step — 3-D Secure, a hosted
				 * page — returns a redirect. Everything else lands on the
				 * tracking page.
				 */
				if ( result.redirect ) {
					window.location.href = result.redirect;

					return;
				}

				window.location.reload();
			} )
			.catch( function ( error ) {
				showError( error );

				if ( button ) {
					button.disabled = false;
					button.classList.remove( 'is-busy' );

					if ( label && label.dataset.original ) {
						label.textContent = label.dataset.original;
					}
				}
			} );
	}

	/* ---------------------------------------------------------------------
	 * Table bookings
	 * ------------------------------------------------------------------ */

	/**
	 * Wire the booking form: times follow the date and party size.
	 */
	function initReservations() {
		Array.prototype.forEach.call( document.querySelectorAll( '[data-projectsfile-reservation]' ), function ( form ) {
			var dateInput = form.querySelector( '[data-projectsfile-date]' );
			var partyInput = form.querySelector( '[data-projectsfile-party]' );
			var slotBlock = form.querySelector( '[data-projectsfile-reservation-slots]' );
			var result = form.parentNode.querySelector( '[data-projectsfile-reservation-result]' );
			var request = 0;

			if ( ! dateInput || ! partyInput || ! slotBlock ) {
				return;
			}

			wireValidation( form );

			function loadTimes() {
				if ( ! dateInput.value ) {
					slotBlock.innerHTML = '<p class="projectsfile-muted">' + esc( t( 'chooseDate' ) ) + '</p>';

					return;
				}

				var mine = ++request;

				slotBlock.innerHTML = '<p class="projectsfile-loading">' + esc( t( 'loadingTimes' ) ) + '</p>';

				api(
					'reservations/availability?date=' + encodeURIComponent( dateInput.value ) +
					'&party_size=' + encodeURIComponent( partyInput.value ) +
					'&location_id=' + encodeURIComponent( ( form.querySelector( '[name="location_id"]' ) || {} ).value || 0 )
				)
					.then( function ( payload ) {
						if ( mine !== request ) {
							return;
						}

						var slots = ( payload.data && payload.data.slots ) || [];

						if ( ! slots.length ) {
							slotBlock.innerHTML = '<p class="projectsfile-notice projectsfile-notice--warning">' + esc( ( payload.data && payload.data.message ) || t( 'noTables' ) ) + '</p>';

							return;
						}

						slotBlock.innerHTML =
							'<p class="projectsfile-label" id="projectsfile-res-times">' + esc( t( 'time' ) ) + '</p>' +
							'<div class="projectsfile-slots" role="radiogroup" aria-labelledby="projectsfile-res-times">' +
							slots
								.map( function ( slot, index ) {
									return (
										'<label class="projectsfile-slot">' +
										'<input type="radio" name="starts_at" value="' + esc( slot.value ) + '"' +
										( index === 0 ? ' required' : '' ) + '>' +
										'<span>' + esc( slot.label ) + '</span>' +
										'</label>'
									);
								} )
								.join( '' ) +
							'</div>';
					} )
					.catch( function () {
						if ( mine === request ) {
							slotBlock.innerHTML = '<p class="projectsfile-notice projectsfile-notice--error">' + esc( t( 'genericError' ) ) + '</p>';
						}
					} );
			}

			dateInput.addEventListener( 'change', loadTimes );
			partyInput.addEventListener( 'change', loadTimes );

			form.addEventListener( 'submit', function ( event ) {
				event.preventDefault();

				if ( ! validateForm( form ) ) {
					return;
				}

				var fields = new FormData( form );
				var button = form.querySelector( 'button[type="submit"]' );

				button.disabled = true;
				button.classList.add( 'is-busy' );

				api( 'reservations', {
					name: fields.get( 'name' ) || '',
					email: fields.get( 'email' ) || '',
					phone: fields.get( 'phone' ) || '',
					party_size: parseInt( fields.get( 'party_size' ), 10 ) || 2,
					location_id: parseInt( fields.get( 'location_id' ), 10 ) || 0,
					starts_at: fields.get( 'starts_at' ) || '',
					occasion: fields.get( 'occasion' ) || '',
					notes: fields.get( 'notes' ) || '',
				} )
					.then( function ( payload ) {
						var booking = payload.data || {};
						var chosen = form.querySelector( 'input[name="starts_at"]:checked' );
						var when = chosen ? chosen.parentNode.textContent : '';
						var dateText = dateInput.value;

						try {
							dateText = new Date( dateInput.value + 'T12:00:00' ).toLocaleDateString(
								document.documentElement.lang || undefined,
								{ weekday: 'long', day: 'numeric', month: 'long' }
							);
						} catch ( e ) {}

						form.hidden = true;

						if ( result ) {
							result.hidden = false;
							result.innerHTML =
								'<div class="projectsfile-success" role="status">' +
								'<h2>' + esc( t( 'bookingConfirmed' ) ) + '</h2>' +
								'<p>' + esc( t( 'bookingSummary', fields.get( 'party_size' ), dateText, when ) ) + '</p>' +
								( booking.reference ? '<p class="projectsfile-success__ref">' + esc( t( 'reference' ) ) + ' <strong>' + esc( booking.reference ) + '</strong></p>' : '' ) +
								'<p class="projectsfile-muted">' + esc( t( 'bookingEmail' ) ) + '</p>' +
								'</div>';
							result.focus();
						}
					} )
					.catch( function ( error ) {
						showError( error );
						button.disabled = false;
						button.classList.remove( 'is-busy' );

						// A 409 means the time went while they typed; show
						// the times again.
						loadTimes();
					} );
			} );
		} );
	}

	/* ---------------------------------------------------------------------
	 * Branch finder
	 * ------------------------------------------------------------------ */

	/**
	 * Wire the branch finder: match a postcode, then bind the basket.
	 */
	function initLocations() {
		var root = document.querySelector( '[data-projectsfile-locations]' );

		if ( ! root ) {
			return;
		}

		var form = root.querySelector( '[data-projectsfile-location-form]' );
		var results = root.querySelector( '[data-projectsfile-location-results]' );

		if ( form && results ) {
			form.addEventListener( 'submit', function ( event ) {
				event.preventDefault();

				var postcode = form.querySelector( 'input[name="postcode"]' ).value.trim();
				var button = form.querySelector( 'button[type="submit"]' );

				if ( ! postcode ) {
					return;
				}

				button.disabled = true;
				button.classList.add( 'is-busy' );

				api( 'locations/find?postcode=' + encodeURIComponent( postcode ) )
					.then( function ( payload ) {
						var found = payload.data || {};
						var matches = found.matches || [];

						if ( ! matches.length ) {
							results.innerHTML = '<p class="projectsfile-notice projectsfile-notice--warning">' + esc( found.message || t( 'noDelivery' ) ) + '</p>';

							return;
						}

						results.innerHTML =
							'<h2 class="projectsfile-heading">' + esc( t( 'deliversHere' ) ) + '</h2>' +
							'<ul class="projectsfile-list">' +
							matches
								.map( function ( location ) {
									var zone = location.zone || {};
									var meta = [];

									if ( zone.fee && zone.fee.minor ) {
										meta.push( t( 'deliveryFee', price( zone.fee ) ) );
									} else if ( zone.fee ) {
										meta.push( t( 'freeDelivery' ) );
									}

									if ( zone.eta_minutes ) {
										meta.push( t( 'etaMinutes', zone.eta_minutes ) );
									}

									if ( zone.min_order && zone.min_order.minor ) {
										meta.push( t( 'minimumOrder', price( zone.min_order ) ) );
									}

									return (
										'<li class="projectsfile-list__row">' +
										'<span><strong>' + esc( location.name ) + '</strong>' +
										'<span class="projectsfile-muted">' + esc( location.address ) + '</span>' +
										( meta.length ? '<span class="projectsfile-muted">' + esc( meta.join( ' · ' ) ) + '</span>' : '' ) +
										'</span>' +
										'<button type="button" class="projectsfile-button projectsfile-button--primary" data-projectsfile-choose-location="' + esc( location.id ) + '">' +
										esc( t( 'orderFromHere' ) ) + '</button>' +
										'</li>'
									);
								} )
								.join( '' ) +
							'</ul>';
					} )
					.catch( showError )
					.then( function () {
						button.disabled = false;
						button.classList.remove( 'is-busy' );
					} );
			} );
		}

		root.addEventListener( 'click', function ( event ) {
			var choose = event.target.closest( '[data-projectsfile-choose-location]' );

			if ( ! choose ) {
				return;
			}

			choose.disabled = true;

			api( 'locations/select', { location_id: parseInt( choose.getAttribute( 'data-projectsfile-choose-location' ), 10 ) } )
				.then( function () {
					window.location.href = data.menuUrl || window.location.href;
				} )
				.catch( function ( error ) {
					choose.disabled = false;
					showError( error );
				} );
		} );
	}

	/* ---------------------------------------------------------------------
	 * Events
	 * ------------------------------------------------------------------ */

	document.addEventListener( 'click', function ( event ) {
		var offer = event.target.closest( '[data-projectsfile-offer-add]' );

		if ( offer ) {
			var dish = parseInt( offer.getAttribute( 'data-projectsfile-offer-add' ), 10 );

			offer.disabled = true;

			api( 'cart/items', { item_id: dish, quantity: 1 } )
				.then( function ( payload ) {
					state.cart = payload.data;
					renderCart();
					flashCart();
					announce( t( 'addedToOrder' ) );

					var label = offer.textContent;
					offer.textContent = '✓ ' + t( 'added' );
					offer.classList.add( 'is-added' );
					window.setTimeout( function () {
						offer.textContent = label;
						offer.classList.remove( 'is-added' );
					}, 1500 );
				} )
				.catch( function ( error ) {
					// A dish with options to choose is added from the menu.
					if ( 'projectsfile_option_required' === error.code && data.menuUrl ) {
						window.location.href = data.menuUrl + '#projectsfile-item-' + dish;

						return;
					}

					showError( error );
				} )
				.then( function () {
					offer.disabled = false;
				} );

			return;
		}

		var add = event.target.closest( '[data-add]' );

		if ( add ) {
			event.preventDefault();

			if ( ! add.disabled ) {
				openItem( parseInt( add.getAttribute( 'data-add' ), 10 ), add );
			}

			return;
		}

		if ( event.target.closest( '[data-projectsfile-retry]' ) ) {
			initMenus();

			return;
		}

		if ( event.target.closest( '[data-close]' ) ) {
			closeSheet();

			return;
		}

		var confirm = event.target.closest( '[data-confirm]' );

		if ( confirm ) {
			confirmSheet( confirm.closest( '.projectsfile-sheet' ) );

			return;
		}

		var step = event.target.closest( '[data-qty]' );

		if ( step ) {
			var output = step.parentNode.querySelector( '[data-qty-value]' );
			var item = state.activeItem;
			var cap = item && item.maxPerOrder > 0 ? item.maxPerOrder : 50;
			var next = ( parseInt( output.textContent, 10 ) || 1 ) + parseInt( step.getAttribute( 'data-qty' ), 10 );

			output.textContent = String( Math.max( 1, Math.min( cap, next ) ) );

			var sheet = step.closest( '.projectsfile-sheet' );

			if ( sheet ) {
				updateSheetTotal( sheet );
			}

			return;
		}

		var line = event.target.closest( '[data-line]' );

		if ( line ) {
			if ( line.disabled ) {
				return;
			}

			var signature = line.getAttribute( 'data-line' );
			var delta = parseInt( line.getAttribute( 'data-delta' ), 10 );
			var current = parseFloat( line.parentNode.querySelector( 'output' ).textContent );
			var removed = current + delta <= 0 && state.cart
				? ( state.cart.items || [] ).filter( function ( l ) {
					return l.signature === signature;
				} )[ 0 ]
				: null;

			Array.prototype.forEach.call( line.parentNode.querySelectorAll( 'button' ), function ( b ) {
				b.disabled = true;
			} );

			api( 'cart/items/' + signature, { quantity: Math.max( 0, current + delta ) } )
				.then( function ( payload ) {
					state.cart = payload.data;
					renderCart();

					// Removing is one tap, so putting it back is one tap too.
					if ( removed ) {
						showToast( t( 'removedNamed', removed.name ), t( 'undo' ), function () {
							addToCart(
								removed.item_id,
								removed.quantity || 1,
								( removed.modifiers || [] ).map( function ( group ) {
									return {
										group_id: group.group_id,
										option_ids: ( group.options || [] ).map( function ( o ) {
											return o.id;
										} ),
									};
								} ),
								removed.notes || ''
							);
						} );
					}
				} )
				.catch( function ( error ) {
					showError( error );
					renderCart();
				} );

			return;
		}

		if ( event.target.closest( '[data-projectsfile-cart-close]' ) ) {
			setCartOpen( false );

			return;
		}

		var toggle = event.target.closest( '[data-projectsfile-cart-toggle]' );

		if ( toggle ) {
			event.preventDefault();
			setCartOpen( ! document.body.classList.contains( 'projectsfile-cart-open' ) );
		}
	} );

	document.addEventListener( 'keydown', function ( event ) {
		if ( event.key === 'Escape' ) {
			if ( document.querySelector( '.projectsfile-sheet' ) ) {
				closeSheet();
			} else if ( document.body.classList.contains( 'projectsfile-cart-open' ) ) {
				setCartOpen( false );
			}

			return;
		}

		if ( document.body.classList.contains( 'projectsfile-cart-open' ) && ! document.querySelector( '.projectsfile-sheet' ) ) {
			var drawer = document.querySelector( '.projectsfile-cart--drawer' );

			if ( drawer ) {
				trapFocus( drawer, event );
			}
		}
	} );

	/**
	 * Re-read the basket from the server.
	 *
	 * The basket printed into the page is only as fresh as the page, and a
	 * page cache can serve a menu or dish page long after the basket in it
	 * changed. The server's copy is the one that counts.
	 */
	function refreshCart() {
		if ( ! document.querySelector( '[data-projectsfile-cart], [data-projectsfile-cart-count]' ) ) {
			return;
		}

		api( 'cart' )
			.then( function ( payload ) {
				state.cart = payload.data;
				renderCart();
			} )
			.catch( function () {} );
	}

	function init() {
		var drawer = document.querySelector( '.projectsfile-cart--drawer' );

		if ( drawer ) {
			drawer.setAttribute( 'inert', '' );
		}

		initMenus();
		initCheckout();
		initReservations();
		initLocations();
		renderCart();
		refreshCart();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
