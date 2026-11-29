/**
 * Menu item screens.
 *
 * Two jobs, both about getting a menu entered quickly. On the edit screen it
 * attaches reusable option groups to a dish. On the list screen it adds a
 * dish outright, without the round trip through a full post editor — because
 * entering forty dishes one page load at a time is how a menu never gets
 * finished.
 *
 * @package ProjectsFile
 */

( function () {
	'use strict';

	var config = window.projectsfileItem;

	if ( ! config ) {
		return;
	}

	var i18n = config.i18n || {};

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
	 * Fill the first placeholder in a translated string.
	 *
	 * @param {string} template String containing `%s` or `%d`.
	 * @param {*}      value    Replacement.
	 * @return {string} The filled string.
	 */
	function fill( template, value ) {
		return String( template || '' ).replace( /%[sd]/, String( value ) );
	}

	/**
	 * Call the REST API.
	 *
	 * @param {string} path   Path below the namespace.
	 * @param {Object} [body] JSON body.
	 * @return {Promise<Object>} Parsed payload.
	 */
	function api( path, body ) {
		var options = {
			method: body ? 'POST' : 'GET',
			headers: { 'X-WP-Nonce': config.nonce },
			credentials: 'same-origin',
		};

		if ( body ) {
			options.headers['Content-Type'] = 'application/json';
			options.body = JSON.stringify( body );
		}

		return fetch( config.root + path, options ).then( function ( response ) {
			return response.json().then( function ( payload ) {
				if ( ! response.ok ) {
					throw new Error( ( payload && payload.message ) || i18n.error );
				}

				return payload;
			} );
		} );
	}

	/**
	 * Show a transient confirmation or error.
	 *
	 * @param {string} message Message text.
	 * @param {string} [tone]  `success` or `danger`.
	 */
	function toast( message, tone ) {
		var existing = document.querySelector( '.projectsfile-toast' );

		if ( existing ) {
			existing.remove();
		}

		var node = document.createElement( 'div' );

		node.className = 'projectsfile-toast projectsfile-toast--' + ( tone || 'success' );
		node.setAttribute( 'role', 'status' );
		node.textContent = message;

		document.body.appendChild( node );

		window.setTimeout( function () {
			node.classList.add( 'is-leaving' );
			window.setTimeout( function () {
				node.remove();
			}, 300 );
		}, 3200 );
	}

	/**
	 * Placeholder rows, shaped like the list that is about to replace them.
	 *
	 * @param {number} count How many rows.
	 * @return {string} Markup.
	 */
	function skeletonRows( count ) {
		var rows = '';

		for ( var i = 0; i < count; i++ ) {
			rows +=
				'<li class="projectsfile-picker__row">' +
				'<span class="projectsfile-picker__text" style="flex:1">' +
				'<span class="projectsfile-skeleton projectsfile-skeleton--strong projectsfile-skeleton--w55"></span>' +
				'<span class="projectsfile-skeleton projectsfile-skeleton--text projectsfile-skeleton--w40"></span>' +
				'</span>' +
				'<span class="projectsfile-skeleton projectsfile-skeleton--pill"></span>' +
				'</li>';
		}

		return '<ul class="projectsfile-picker" aria-hidden="true">' + rows + '</ul>';
	}

	/* ---------------------------------------------------------------------
	 * The drawer
	 *
	 * The same panel the Manage screens use, so there is one way a ProjectsFile Restaurant Ordering
	 * form appears over a page rather than two.
	 * ------------------------------------------------------------------ */

	var openDrawer = null;

	/**
	 * Open a drawer.
	 *
	 * @param {string}   title    Heading.
	 * @param {string}   body     Body markup.
	 * @param {string}   footer   Footer markup.
	 * @param {Function} [onOpen] Called with the panel once it is in the DOM.
	 */
	function drawer( title, body, footer, onOpen ) {
		closeDrawer();

		var node = document.createElement( 'div' );

		node.className = 'projectsfile-drawer';
		node.innerHTML =
			'<div class="projectsfile-drawer__backdrop" data-close></div>' +
			'<div class="projectsfile-drawer__panel" role="dialog" aria-modal="true" aria-label="' + esc( title ) + '">' +
			'<header class="projectsfile-drawer__head">' +
			'<h2>' + esc( title ) + '</h2>' +
			'<button type="button" class="projectsfile-drawer__close" data-close aria-label="' + esc( i18n.close ) + '">&times;</button>' +
			'</header>' +
			'<div class="projectsfile-drawer__body">' + body + '</div>' +
			'<footer class="projectsfile-drawer__foot">' + footer + '</footer>' +
			'</div>';

		document.body.appendChild( node );
		document.body.style.overflow = 'hidden';

		openDrawer = node;

		node.addEventListener( 'click', function ( event ) {
			if ( event.target.closest( '[data-close]' ) ) {
				closeDrawer();
			}
		} );

		if ( onOpen ) {
			onOpen( node );
		}

		var first = node.querySelector( 'input, select, textarea, button' );

		if ( first ) {
			first.focus();
		}
	}

	/**
	 * Close whichever drawer is open.
	 */
	function closeDrawer() {
		if ( ! openDrawer ) {
			return;
		}

		openDrawer.remove();
		openDrawer = null;
		document.body.style.overflow = '';
	}

	document.addEventListener( 'keydown', function ( event ) {
		if ( 'Escape' === event.key && openDrawer ) {
			closeDrawer();
		}
	} );

	/* ---------------------------------------------------------------------
	 * Option groups, on the edit screen
	 * ------------------------------------------------------------------ */

	var optionsBox = document.querySelector( '[data-projectsfile-options]' );

	if ( optionsBox ) {
		wireOptions( optionsBox );
	}

	/**
	 * Attach and detach option groups.
	 *
	 * @param {HTMLElement} box The options meta box.
	 */
	function wireOptions( box ) {
		var list = box.querySelector( '[data-options-list]' );
		var groups = null;

		box.addEventListener( 'click', function ( event ) {
			var remove = event.target.closest( '[data-options-remove]' );

			if ( remove ) {
				remove.closest( '[data-option-row]' ).remove();
				reflectBlank();

				return;
			}

			if ( event.target.closest( '[data-options-add]' ) ) {
				event.preventDefault();
				pick();
			}
		} );

		/**
		 * Show the empty line when the last group is detached.
		 */
		function reflectBlank() {
			var rows = list.querySelectorAll( '[data-option-row]' );
			var blank = list.querySelector( '.projectsfile-options__blank' );

			if ( rows.length && blank ) {
				blank.remove();

				return;
			}

			if ( ! rows.length && ! blank ) {
				var node = document.createElement( 'p' );

				node.className = 'projectsfile-options__blank';
				node.textContent = i18n.blank;
				list.appendChild( node );
			}
		}

		/**
		 * The group ids already on this dish.
		 *
		 * @return {Array<string>} Ids as strings.
		 */
		function attached() {
			return Array.prototype.map.call(
				list.querySelectorAll( '[data-option-row]' ),
				function ( row ) {
					return row.getAttribute( 'data-option-row' );
				}
			);
		}

		/**
		 * Open the picker.
		 */
		function pick() {
			drawer(
				i18n.attach,
				'<p class="projectsfile-drawer__intro">' + esc( i18n.attachHelp ) + '</p>' +
					'<div data-picker>' + skeletonRows( 3 ) + '</div>',
				'<button type="button" class="projectsfile-button projectsfile-button--secondary" data-close>' +
					esc( i18n.close ) +
					'</button>',
				function ( panel ) {
					var target = panel.querySelector( '[data-picker]' );

					var render = function () {
						target.innerHTML = pickerMarkup( groups, attached() );
					};

					if ( groups ) {
						render();
					} else {
						api( 'resources/modifier-groups' )
							.then( function ( payload ) {
								groups = ( payload.data && payload.data.rows ) || [];
								render();
							} )
							.catch( function ( error ) {
								target.innerHTML = '<p class="projectsfile-drawer__intro">' + esc( error.message ) + '</p>';
							} );
					}

					target.addEventListener( 'click', function ( event ) {
						var add = event.target.closest( '[data-pick]' );

						if ( ! add ) {
							return;
						}

						var id = add.getAttribute( 'data-pick' );
						var group = null;

						groups.forEach( function ( candidate ) {
							if ( String( candidate.id ) === id ) {
								group = candidate;
							}
						} );

						if ( group ) {
							attach( group );
							render();
						}
					} );
				}
			);
		}

		/**
		 * Markup for the list of attachable groups.
		 *
		 * @param {Array}         rows Group rows.
		 * @param {Array<string>} on   Ids already attached.
		 * @return {string} Markup.
		 */
		function pickerMarkup( rows, on ) {
			var available = ( rows || [] ).filter( function ( row ) {
				return on.indexOf( String( row.id ) ) === -1;
			} );

			if ( ! rows || ! rows.length ) {
				return (
					'<div class="projectsfile-empty">' +
					'<h3 class="projectsfile-empty__title">' + esc( i18n.noGroups ) + '</h3>' +
					'<p class="projectsfile-empty__message">' + esc( i18n.noGroupsHelp ) + '</p>' +
					'<a class="projectsfile-button projectsfile-button--primary" href="' + esc( config.groupsUrl ) + '">' +
					esc( i18n.createGroup ) +
					'</a>' +
					'</div>'
				);
			}

			if ( ! available.length ) {
				return '<p class="projectsfile-drawer__intro">' + esc( i18n.allAttached ) + '</p>';
			}

			return (
				'<ul class="projectsfile-picker">' +
				available
					.map( function ( row ) {
						return (
							'<li class="projectsfile-picker__row">' +
							'<span class="projectsfile-picker__text">' +
							'<strong>' + esc( row.name ) + '</strong>' +
							'<span>' + esc( summary( row ) ) + '</span>' +
							'</span>' +
							'<button type="button" class="projectsfile-button projectsfile-button--secondary" data-pick="' +
							esc( row.id ) +
							'">' +
							esc( i18n.add ) +
							'</button>' +
							'</li>'
						);
					} )
					.join( '' ) +
				'</ul>'
			);
		}

		/**
		 * Add a row for a group.
		 *
		 * @param {Object} group The group.
		 */
		function attach( group ) {
			var row = document.createElement( 'div' );

			row.className = 'projectsfile-options__row';
			row.setAttribute( 'data-option-row', group.id );
			row.innerHTML =
				'<input type="hidden" name="projectsfile_item[option_groups][]" value="' + esc( group.id ) + '">' +
				'<span class="projectsfile-options__name">' + esc( group.name ) + '</span>' +
				'<span class="projectsfile-options__meta">' + esc( summary( group ) ) + '</span>' +
				'<button type="button" class="projectsfile-options__remove" data-options-remove aria-label="' +
				esc( fill( i18n.remove, group.name ) ) +
				'">&times;</button>';

			list.appendChild( row );
			reflectBlank();
		}

		/**
		 * A one-line description of how a group behaves.
		 *
		 * @param {Object} group The group.
		 * @return {string} Summary text.
		 */
		function summary( group ) {
			var parts = [ 'multiple' === group.type ? i18n.chooseSeveral : i18n.chooseOne ];

			if ( Number( group.is_required ) ) {
				parts.push( i18n.required );
			}

			return parts.join( ' · ' );
		}
	}

	/* ---------------------------------------------------------------------
	 * Adding a dish
	 *
	 * One form with everything a dish needs, rather than a name and a price
	 * followed by a second trip through the post editor. A kitchen writing up
	 * forty dishes will not come back later to fill in the calories, so the
	 * moment to ask is while they are typing.
	 * ------------------------------------------------------------------ */

	var heading = document.querySelector( '.wp-heading-inline' );

	// The list screen, not the editor: both carry a heading, only one carries
	// a list table.
	if ( heading && document.querySelector( '.wp-list-table' ) ) {
		wireListScreen( heading );
	}

	/**
	 * Replace "Add Item" with a button that opens the dish form.
	 *
	 * WordPress's own button goes to an empty post editor, which is the long
	 * way round and the reason adding a dish felt like filing paperwork. It
	 * stays available underneath, worded as what it is.
	 *
	 * @param {HTMLElement} title The page heading.
	 */
	function wireListScreen( title ) {
		var parent = title.parentNode;
		var original = parent.querySelector( '.page-title-action' );

		var add = document.createElement( 'button' );

		add.type = 'button';
		add.className = 'page-title-action projectsfile-title-action';
		add.textContent = i18n.addDish;
		add.addEventListener( 'click', function ( event ) {
			event.preventDefault();
			dishForm();
		} );

		var category = document.createElement( 'button' );

		category.type = 'button';
		category.className = 'page-title-action';
		category.textContent = i18n.addCategory;
		category.addEventListener( 'click', function ( event ) {
			event.preventDefault();
			categoryForm();
		} );

		if ( original ) {
			original.textContent = i18n.longWay;
			parent.insertBefore( add, original );
			parent.insertBefore( category, original );
		} else {
			parent.insertBefore( category, title.nextSibling );
			parent.insertBefore( add, title.nextSibling );
		}
	}

	/**
	 * The category and tag lists, fetched once per page and reused.
	 *
	 * `loaded` is its own flag, set only when every list has arrived. The
	 * lists used to be their own flag, and an empty array is truthy, so one
	 * failed request left the category menu empty until the page was
	 * reloaded — and adding a category before the lists had loaded cached a
	 * list of one, which stopped the dietary and allergen lists ever being
	 * fetched at all.
	 */
	var lookups = {
		categories: [],
		dietary: [],
		allergens: [],
		failed: {},
		loaded: false,
		pending: null,
		error: '',
	};

	/**
	 * Fetch the lists that have not arrived yet.
	 *
	 * Each list is requested on its own and settles on its own, so a failure
	 * in one cannot empty another. Categories come from the admin endpoint,
	 * which includes categories with no dishes yet: the storefront's list
	 * hides those, and a category created a moment ago has none.
	 *
	 * @return {Promise<boolean>} Whether every list is now loaded.
	 */
	function loadLookups() {
		if ( lookups.loaded ) {
			return Promise.resolve( true );
		}

		if ( lookups.pending ) {
			return lookups.pending;
		}

		var fetchGroup = function ( group ) {
			return api( 'menu/terms/' + group ).then(
				function ( payload ) {
					lookups[ group ] = payload.data || [];
					delete lookups.failed[ group ];

					return true;
				},
				function ( error ) {
					lookups.failed[ group ] = true;
					lookups.error = ( error && error.message ) || i18n.error;

					return false;
				}
			);
		};

		lookups.pending = Promise.all( [
			fetchGroup( 'categories' ),
			fetchGroup( 'dietary' ),
			fetchGroup( 'allergens' ),
		] ).then( function ( results ) {
			lookups.pending = null;
			lookups.loaded = results.every( Boolean );

			return lookups.loaded;
		} );

		return lookups.pending;
	}

	/**
	 * Add a category to the list, once, keeping the list in name order.
	 *
	 * Whether the server made it just now or it already existed, it has to be
	 * selectable: choosing an id that is not in the list leaves the menu on
	 * "No category" without a word.
	 *
	 * @param {Object} category The category, with `id` and `name`.
	 */
	function rememberCategory( category ) {
		var known = lookups.categories.some( function ( existing ) {
			return String( existing.id ) === String( category.id );
		} );

		if ( known ) {
			return;
		}

		lookups.categories = lookups.categories
			.concat( [ { id: category.id, name: category.name } ] )
			.sort( function ( a, b ) {
				return String( a.name ).localeCompare( String( b.name ) );
			} );
	}

	/**
	 * Markup for a group of selectable chips.
	 *
	 * @param {string} hook  Data attribute for the group.
	 * @param {Array}  terms Terms to offer.
	 * @param {string} empty Message when there are none.
	 * @return {string} Markup.
	 */
	function chips( hook, terms, empty ) {
		if ( ! terms || ! terms.length ) {
			return '<p class="projectsfile-dish__none">' + esc( empty ) + '</p>';
		}

		return (
			'<div class="projectsfile-chips">' +
			terms
				.map( function ( term ) {
					return (
						'<label class="projectsfile-chip">' +
						'<input type="checkbox" value="' + esc( term.id ) + '" data-dish-' + hook + '>' +
						'<span>' + esc( term.name ) + '</span>' +
						'</label>'
					);
				} )
				.join( '' ) +
			'</div>'
		);
	}

	/**
	 * The dish form.
	 */
	function dishForm() {
		var symbol = ( config.currency && config.currency.symbol ) || '';
		var added = 0;

		var body =
			'<div class="projectsfile-dish">' +

			// ---- Photo and the two things a dish cannot go without ----
			'<div class="projectsfile-dish__top">' +
			'<div class="projectsfile-dish__photo">' +
			'<button type="button" class="projectsfile-dish__drop" data-dish-photo>' +
			'<span class="projectsfile-dish__drop-icon" aria-hidden="true">' +
			'<svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">' +
			'<rect x="3" y="4" width="18" height="16" rx="2"></rect>' +
			'<circle cx="8.5" cy="9.5" r="1.5"></circle>' +
			'<path d="m21 15-5-5L5 20"></path>' +
			'</svg></span>' +
			'<span class="projectsfile-dish__drop-text">' + esc( i18n.addPhoto ) + '</span>' +
			'</button>' +
			'<button type="button" class="projectsfile-dish__photo-clear" data-dish-photo-clear hidden>' +
			esc( i18n.removePhoto ) +
			'</button>' +
			'<input type="hidden" data-dish-image value="0">' +
			'</div>' +

			'<div class="projectsfile-dish__headline">' +
			'<div class="projectsfile-fields__field">' +
			'<label for="projectsfile-dish-name">' + esc( i18n.name ) + ' <span class="projectsfile-dish__req">' + esc( i18n.required ) + '</span></label>' +
			'<input type="text" id="projectsfile-dish-name" data-dish-name autocomplete="off" placeholder="' + esc( i18n.namePlaceholder ) + '">' +
			'</div>' +

			'<div class="projectsfile-fields__grid">' +
			'<div class="projectsfile-fields__field">' +
			'<label for="projectsfile-dish-price">' + esc( i18n.price ) + '</label>' +
			'<span class="projectsfile-fields__money">' +
			'<span class="projectsfile-fields__symbol">' + esc( symbol ) + '</span>' +
			'<input type="number" step="0.01" min="0" id="projectsfile-dish-price" data-dish-price placeholder="0">' +
			'</span>' +
			'<p class="projectsfile-fields__help">' + esc( i18n.priceHelp ) + '</p>' +
			'</div>' +
			'<div class="projectsfile-fields__field">' +
			'<label for="projectsfile-dish-sale">' + esc( i18n.salePrice ) + '</label>' +
			'<span class="projectsfile-fields__money">' +
			'<span class="projectsfile-fields__symbol">' + esc( symbol ) + '</span>' +
			'<input type="number" step="0.01" min="0" id="projectsfile-dish-sale" data-dish-sale placeholder="0">' +
			'</span>' +
			'</div>' +
			'</div>' +

			'<div class="projectsfile-fields__field">' +
			'<label for="projectsfile-dish-category">' + esc( i18n.category ) + '</label>' +
			'<div class="projectsfile-dish__row">' +
			'<select id="projectsfile-dish-category" data-dish-category>' +
			'<option value="0">' + esc( i18n.noCategory ) + '</option>' +
			'</select>' +
			'<button type="button" class="projectsfile-button projectsfile-button--secondary" data-dish-new-category>' +
			esc( i18n.newCategory ) +
			'</button>' +
			'</div>' +
			'<p class="projectsfile-fields__help">' + esc( i18n.categoryHelp ) + '</p>' +
			'</div>' +
			'</div>' +
			'</div>' +

			// ---- What it is ----
			section( i18n.aboutTitle, i18n.aboutHelp,
				'<div class="projectsfile-fields__field">' +
				'<label for="projectsfile-dish-description">' + esc( i18n.description ) + '</label>' +
				'<textarea id="projectsfile-dish-description" data-dish-description rows="2" placeholder="' + esc( i18n.descriptionPlaceholder ) + '"></textarea>' +
				'</div>' +
				'<div class="projectsfile-fields__field">' +
				'<label for="projectsfile-dish-ingredients">' + esc( i18n.ingredients ) + '</label>' +
				'<textarea id="projectsfile-dish-ingredients" data-dish-ingredients rows="2" placeholder="' + esc( i18n.ingredientsPlaceholder ) + '"></textarea>' +
				'</div>' +
				'<div class="projectsfile-fields__grid">' +
				numberField( 'calories', i18n.calories, i18n.caloriesHelp, 0, 10000 ) +
				numberField( 'prep', i18n.prepTime, i18n.prepHelp, 0, 240 ) +
				'<div class="projectsfile-fields__field">' +
				'<label for="projectsfile-dish-serves">' + esc( i18n.serves ) + '</label>' +
				'<input type="text" id="projectsfile-dish-serves" data-dish-serves placeholder="' + esc( i18n.servesPlaceholder ) + '">' +
				'</div>' +
				'</div>'
			) +

			// ---- Sides ----
			section( i18n.sidesTitle, i18n.sidesHelp,
				'<div class="projectsfile-sides" data-dish-sides></div>' +
				'<button type="button" class="projectsfile-button projectsfile-button--secondary" data-dish-add-side>' +
				esc( i18n.addSide ) +
				'</button>'
			) +

			// ---- Dietary and allergens ----
			section( i18n.tagsTitle, i18n.tagsHelp,
				'<div class="projectsfile-fields__field">' +
				'<span class="projectsfile-fields__label">' + esc( i18n.dietary ) + '</span>' +
				'<div data-dish-dietary-list></div>' +
				'</div>' +
				'<div class="projectsfile-fields__field">' +
				'<span class="projectsfile-fields__label">' + esc( i18n.allergens ) + '</span>' +
				'<div data-dish-allergens-list></div>' +
				'<p class="projectsfile-fields__help">' + esc( i18n.allergensHelp ) + '</p>' +
				'</div>'
			) +

			'<ul class="projectsfile-picker projectsfile-picker--log" data-dish-log hidden></ul>' +
			'</div>';

		var footer =
			'<p class="projectsfile-dish__count" data-dish-count></p>' +
			'<button type="button" class="projectsfile-button projectsfile-button--primary" data-dish-save="again">' +
			esc( i18n.saveAndNew ) +
			'</button>' +
			'<button type="button" class="projectsfile-button projectsfile-button--secondary" data-dish-save="close">' +
			esc( i18n.saveAndClose ) +
			'</button>';

		drawer( i18n.addDish, body, footer, function ( panel ) {
			var els = {
				name: panel.querySelector( '[data-dish-name]' ),
				price: panel.querySelector( '[data-dish-price]' ),
				sale: panel.querySelector( '[data-dish-sale]' ),
				category: panel.querySelector( '[data-dish-category]' ),
				description: panel.querySelector( '[data-dish-description]' ),
				ingredients: panel.querySelector( '[data-dish-ingredients]' ),
				calories: panel.querySelector( '[data-dish-calories]' ),
				prep: panel.querySelector( '[data-dish-prep]' ),
				serves: panel.querySelector( '[data-dish-serves]' ),
				image: panel.querySelector( '[data-dish-image]' ),
				sides: panel.querySelector( '[data-dish-sides]' ),
				log: panel.querySelector( '[data-dish-log]' ),
				count: panel.querySelector( '[data-dish-count]' ),
				drop: panel.querySelector( '[data-dish-photo]' ),
				clear: panel.querySelector( '[data-dish-photo-clear]' ),
			};

			var buttons = panel.querySelectorAll( '[data-dish-save]' );

			addSideRow( els.sides );

			fillCategories( els.category, 'loading' );

			loadLookups().then( function ( loaded ) {
				fillCategories( els.category, lookups.failed.categories ? 'failed' : 'ready' );

				panel.querySelector( '[data-dish-dietary-list]' ).innerHTML =
					chips( 'dietary', lookups.dietary, lookups.failed.dietary ? i18n.loadFailed : i18n.noTerms );
				panel.querySelector( '[data-dish-allergens-list]' ).innerHTML =
					chips( 'allergens', lookups.allergens, lookups.failed.allergens ? i18n.loadFailed : i18n.noTerms );

				// Say why, rather than leaving an empty list to be puzzled over.
				if ( ! loaded ) {
					toast( lookups.error || i18n.error, 'danger' );
				}
			} );

			panel.addEventListener( 'click', function ( event ) {
				if ( event.target.closest( '[data-dish-photo]' ) ) {
					pickPhoto( els );

					return;
				}

				if ( event.target.closest( '[data-dish-photo-clear]' ) ) {
					clearPhoto( els );

					return;
				}

				if ( event.target.closest( '[data-dish-new-category]' ) ) {
					promptCategory( els.category );

					return;
				}

				if ( event.target.closest( '[data-dish-add-side]' ) ) {
					addSideRow( els.sides );

					return;
				}

				var removeSide = event.target.closest( '[data-side-remove]' );

				if ( removeSide ) {
					removeSide.closest( '.projectsfile-sides__row' ).remove();

					if ( ! els.sides.children.length ) {
						addSideRow( els.sides );
					}

					return;
				}

				var save = event.target.closest( '[data-dish-save]' );

				if ( save ) {
					submit( save.getAttribute( 'data-dish-save' ) );
				}
			} );

			els.name.addEventListener( 'keydown', function ( event ) {
				if ( 'Enter' === event.key ) {
					event.preventDefault();
					els.price.focus();
				}
			} );

			/**
			 * Send the dish.
			 *
			 * @param {string} mode `again` to keep the form open.
			 */
			function submit( mode ) {
				if ( ! els.name.value.trim() ) {
					toast( i18n.nameRequired, 'danger' );
					els.name.focus();

					return;
				}

				busy( buttons, true );

				api( 'menu/items', {
					name: els.name.value.trim(),
					description: els.description.value,
					ingredients: els.ingredients.value,
					price: els.price.value,
					sale_price: els.sale.value,
					category: parseInt( els.category.value, 10 ) || 0,
					image_id: parseInt( els.image.value, 10 ) || 0,
					calories: parseInt( els.calories.value, 10 ) || 0,
					prep_minutes: parseInt( els.prep.value, 10 ) || 0,
					serves: els.serves.value,
					dietary: checked( panel, 'dietary' ),
					allergens: checked( panel, 'allergens' ),
					sides: collectSides( els.sides ),
				} )
					.then( function ( payload ) {
						var item = payload.data || {};

						added += 1;
						toast( fill( i18n.added, item.name ) );

						if ( 'close' === mode ) {
							window.location.href = config.listUrl;

							return;
						}

						logDish( els, item );
						reset( els );
						els.count.textContent = fill( i18n.addedCount, added );
						els.name.focus();
					} )
					.catch( function ( error ) {
						toast( error.message || i18n.error, 'danger' );
					} )
					.then( function () {
						busy( buttons, false );
					} );
			}
		} );
	}

	/**
	 * A collapsible section of the form.
	 *
	 * Everything past the name and price is optional, so it starts folded
	 * away: the form has to look like something a person can finish.
	 *
	 * @param {string} title Section heading.
	 * @param {string} help  One line under the heading.
	 * @param {string} inner Section body.
	 * @return {string} Markup.
	 */
	function section( title, help, inner ) {
		return (
			'<details class="projectsfile-dish__section">' +
			'<summary>' +
			'<span class="projectsfile-dish__section-title">' + esc( title ) + '</span>' +
			'<span class="projectsfile-dish__section-help">' + esc( help ) + '</span>' +
			'</summary>' +
			'<div class="projectsfile-dish__section-body">' + inner + '</div>' +
			'</details>'
		);
	}

	/**
	 * A small number field.
	 *
	 * @param {string} hook  Data attribute suffix.
	 * @param {string} label Label.
	 * @param {string} help  Help text.
	 * @param {number} min   Minimum.
	 * @param {number} max   Maximum.
	 * @return {string} Markup.
	 */
	function numberField( hook, label, help, min, max ) {
		return (
			'<div class="projectsfile-fields__field">' +
			'<label for="projectsfile-dish-' + hook + '">' + esc( label ) + '</label>' +
			'<input type="number" step="1" min="' + min + '" max="' + max + '"' +
			' id="projectsfile-dish-' + hook + '" data-dish-' + hook + ' placeholder="0">' +
			'<p class="projectsfile-fields__help">' + esc( help ) + '</p>' +
			'</div>'
		);
	}

	/**
	 * Put the categories into the select.
	 *
	 * @param {HTMLElement} select The category select.
	 * @param {string}      state  `loading`, `ready` or `failed`.
	 */
	function fillCategories( select, state ) {
		var keep = select.value;

		if ( 'loading' === state ) {
			select.disabled = true;
			select.innerHTML = '<option value="0">' + esc( i18n.loadingCategories ) + '</option>';

			return;
		}

		select.disabled = false;
		select.innerHTML = '<option value="0">' + esc( i18n.noCategory ) + '</option>';

		lookups.categories.forEach( function ( category ) {
			var option = document.createElement( 'option' );

			option.value = category.id;
			option.textContent = category.name;
			select.appendChild( option );
		} );

		if ( 'failed' === state ) {
			var note = document.createElement( 'option' );

			note.value = '0';
			note.disabled = true;
			note.textContent = i18n.loadFailed;
			select.appendChild( note );
		}

		// Keep the choice across a redraw, but only if it is still there:
		// setting a value no option has blanks the select entirely.
		if ( keep && select.querySelector( 'option[value="' + keep + '"]:not([disabled])' ) ) {
			select.value = keep;
		}
	}

	/**
	 * Create a category without leaving the dish.
	 *
	 * @param {HTMLElement} select The category select, to add it to.
	 */
	function promptCategory( select ) {
		var name = window.prompt( i18n.newCategoryPrompt );

		if ( null === name || ! name.trim() ) {
			return;
		}

		api( 'menu/categories', { name: name.trim() } )
			.then( function ( payload ) {
				var category = payload.data || {};

				rememberCategory( category );
				fillCategories( select, lookups.failed.categories ? 'failed' : 'ready' );
				select.value = String( category.id );
				toast( fill( category.existing ? i18n.categoryExists : i18n.categoryAdded, category.name ) );
			} )
			.catch( function ( error ) {
				toast( error.message || i18n.error, 'danger' );
			} );
	}

	/**
	 * Open the media library and take the chosen image.
	 *
	 * @param {Object} els The form's elements.
	 */
	function pickPhoto( els ) {
		if ( ! window.wp || ! window.wp.media ) {
			toast( i18n.noMedia, 'danger' );

			return;
		}

		var frame = window.wp.media( {
			title: i18n.choosePhoto,
			library: { type: 'image' },
			button: { text: i18n.usePhoto },
			multiple: false,
		} );

		frame.on( 'select', function () {
			var image = frame.state().get( 'selection' ).first().toJSON();
			var url = image.sizes && image.sizes.thumbnail ? image.sizes.thumbnail.url : image.url;

			els.image.value = image.id;
			els.drop.classList.add( 'has-photo' );
			els.drop.innerHTML = '<img src="' + esc( url ) + '" alt="">';
			els.clear.hidden = false;
		} );

		frame.open();
	}

	/**
	 * Take the photo back off.
	 *
	 * @param {Object} els The form's elements.
	 */
	function clearPhoto( els ) {
		els.image.value = '0';
		els.clear.hidden = true;
		els.drop.classList.remove( 'has-photo' );
		els.drop.innerHTML =
			'<span class="projectsfile-dish__drop-icon" aria-hidden="true">' +
			'<svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">' +
			'<rect x="3" y="4" width="18" height="16" rx="2"></rect>' +
			'<circle cx="8.5" cy="9.5" r="1.5"></circle>' +
			'<path d="m21 15-5-5L5 20"></path>' +
			'</svg></span>' +
			'<span class="projectsfile-dish__drop-text">' + esc( i18n.addPhoto ) + '</span>';
	}

	/**
	 * Add one empty side row.
	 *
	 * @param {HTMLElement} list The sides container.
	 */
	function addSideRow( list ) {
		var symbol = ( config.currency && config.currency.symbol ) || '';
		var row = document.createElement( 'div' );

		row.className = 'projectsfile-sides__row';
		row.innerHTML =
			'<input type="text" data-side-name placeholder="' + esc( i18n.sideName ) + '">' +
			'<span class="projectsfile-fields__money projectsfile-sides__price">' +
			'<span class="projectsfile-fields__symbol">' + esc( symbol ) + '</span>' +
			'<input type="number" step="0.01" min="0" data-side-price placeholder="0">' +
			'</span>' +
			'<button type="button" class="projectsfile-options__remove" data-side-remove aria-label="' +
			esc( i18n.removeSide ) +
			'">&times;</button>';

		list.appendChild( row );
	}

	/**
	 * Read the side rows that have a name.
	 *
	 * @param {HTMLElement} list The sides container.
	 * @return {Array} Rows of name and price.
	 */
	function collectSides( list ) {
		return Array.prototype.map
			.call( list.querySelectorAll( '.projectsfile-sides__row' ), function ( row ) {
				return {
					name: row.querySelector( '[data-side-name]' ).value.trim(),
					price: row.querySelector( '[data-side-price]' ).value,
				};
			} )
			.filter( function ( side ) {
				return '' !== side.name;
			} );
	}

	/**
	 * The ticked values in one chip group.
	 *
	 * @param {HTMLElement} panel The drawer.
	 * @param {string}      hook  Group name.
	 * @return {Array<number>} Term ids.
	 */
	function checked( panel, hook ) {
		return Array.prototype.map.call(
			panel.querySelectorAll( '[data-dish-' + hook + ']:checked' ),
			function ( input ) {
				return parseInt( input.value, 10 );
			}
		);
	}

	/**
	 * Note a saved dish in the running list.
	 *
	 * @param {Object} els  The form's elements.
	 * @param {Object} item The saved dish.
	 */
	function logDish( els, item ) {
		els.log.hidden = false;
		els.log.insertAdjacentHTML(
			'afterbegin',
			'<li class="projectsfile-picker__row">' +
				'<span class="projectsfile-picker__text">' +
				'<strong>' + esc( item.name ) + '</strong>' +
				'<span>' + esc( item.price ? item.price.formatted : '' ) + '</span>' +
				'</span>' +
				'<a class="projectsfile-button projectsfile-button--secondary" href="' + esc( item.editUrl ) + '">' +
				esc( i18n.edit ) +
				'</a>' +
				'</li>'
		);
	}

	/**
	 * Empty the form for the next dish, keeping the category.
	 *
	 * The next dish is usually in the same category and rarely at the same
	 * price, so the category stays and everything else goes.
	 *
	 * @param {Object} els The form's elements.
	 */
	function reset( els ) {
		[ 'name', 'price', 'sale', 'description', 'ingredients', 'calories', 'prep', 'serves' ].forEach(
			function ( key ) {
				els[ key ].value = '';
			}
		);

		clearPhoto( els );
		els.sides.innerHTML = '';
		addSideRow( els.sides );

		Array.prototype.forEach.call(
			els.sides.closest( '.projectsfile-dish' ).querySelectorAll( '.projectsfile-chip input:checked' ),
			function ( input ) {
				input.checked = false;
			}
		);
	}

	/**
	 * Disable the save buttons while a request is in flight.
	 *
	 * @param {NodeList} buttons The buttons.
	 * @param {boolean}  on      Whether a save is running.
	 */
	function busy( buttons, on ) {
		Array.prototype.forEach.call( buttons, function ( button ) {
			button.disabled = on;

			if ( on ) {
				if ( ! button.getAttribute( 'data-label' ) ) {
					button.setAttribute( 'data-label', button.textContent );
				}

				button.textContent = i18n.saving;

				return;
			}

			button.textContent = button.getAttribute( 'data-label' ) || button.textContent;
		} );
	}

	/**
	 * A form for a category on its own.
	 */
	function categoryForm() {
		drawer(
			i18n.addCategory,
			'<div class="projectsfile-fields">' +
				'<p class="projectsfile-drawer__intro">' + esc( i18n.categoryFormHelp ) + '</p>' +
				'<div class="projectsfile-fields__field">' +
				'<label for="projectsfile-category-name">' + esc( i18n.categoryName ) + '</label>' +
				'<input type="text" id="projectsfile-category-name" data-category-name autocomplete="off" placeholder="' +
				esc( i18n.categoryPlaceholder ) +
				'">' +
				'</div>' +
				'<ul class="projectsfile-picker projectsfile-picker--log" data-category-log hidden></ul>' +
				'</div>',
			'<button type="button" class="projectsfile-button projectsfile-button--primary" data-category-save>' +
				esc( i18n.addCategory ) +
				'</button>',
			function ( panel ) {
				var input = panel.querySelector( '[data-category-name]' );
				var log = panel.querySelector( '[data-category-log]' );
				var button = panel.querySelector( '[data-category-save]' );

				var save = function () {
					if ( ! input.value.trim() ) {
						toast( i18n.categoryRequired, 'danger' );

						return;
					}

					button.disabled = true;

					api( 'menu/categories', { name: input.value.trim() } )
						.then( function ( payload ) {
							var category = payload.data || {};

							rememberCategory( category );

							log.hidden = false;
							log.insertAdjacentHTML(
								'afterbegin',
								'<li class="projectsfile-picker__row"><span class="projectsfile-picker__text"><strong>' +
									esc( category.name ) +
									'</strong><span>' +
									esc( category.existing ? i18n.categoryExisted : i18n.categoryNew ) +
									'</span></span></li>'
							);

							input.value = '';
							input.focus();
						} )
						.catch( function ( error ) {
							toast( error.message || i18n.error, 'danger' );
						} )
						.then( function () {
							button.disabled = false;
						} );
				};

				button.addEventListener( 'click', save );

				input.addEventListener( 'keydown', function ( event ) {
					if ( 'Enter' === event.key ) {
						event.preventDefault();
						save();
					}
				} );
			}
		);
	}
}() );
