/**
 * ProjectsFile Restaurant Ordering resource editor.
 *
 * A schema-driven list and edit form. The server sends field definitions with
 * the data, and this file builds the table, the form, the validation and the
 * save from that one description — so adding a resource in PHP gives a full
 * editing UI with no JavaScript changes.
 *
 * Editing happens in a slide-over panel rather than a separate page. Setup
 * work is comparative — you adjust one delivery zone while looking at the
 * others — and a full page load between every edit loses that context.
 *
 * @package ProjectsFile
 */

( function () {
	'use strict';

	var config = window.projectsfileCrud;

	if ( ! config ) {
		return;
	}

	var root = document.querySelector( '[data-projectsfile-crud]' );

	if ( ! root ) {
		return;
	}

	var resource = root.getAttribute( 'data-resource' );

	var state = {
		schema: null,
		rows: [],
		filtered: [],
		search: '',
		editing: null,
		dirty: false,
		options: {},
		sort: { key: null, dir: 1 },
	};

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
					var error = new Error( ( payload && payload.message ) || config.i18n.error );

					// Field-level errors travel in data.fields so the form can
					// mark the offending input rather than showing one banner.
					error.fields = ( payload && payload.data && payload.data.fields ) || {};

					throw error;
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

	/* ---------------------------------------------------------------------
	 * Loading
	 * ------------------------------------------------------------------ */

	/**
	 * Fetch the schema and rows, then draw.
	 */
	function load() {
		api( 'resources/' + resource )
			.then( function ( payload ) {
				state.schema = payload.data.schema;
				state.rows = payload.data.rows;

				return loadRelations();
			} )
			.then( function () {
				applyFilter();
				render();
			} )
			.catch( function ( error ) {
				root.innerHTML =
					'<div class="projectsfile-card"><div class="projectsfile-card__body">' +
					'<p class="projectsfile-notice projectsfile-notice--danger">' +
					esc( error.message ) +
					'</p></div></div>';
			} );
	}

	/**
	 * Load the choices for every relationship field, once.
	 *
	 * @return {Promise} Resolves when every lookup has settled.
	 */
	function loadRelations() {
		var sources = ( state.schema.fields || [] )
			.filter( function ( field ) {
				return field.type === 'select_id' && field.source;
			} )
			.map( function ( field ) {
				return field.source;
			} );

		// De-duplicate: several fields often point at locations.
		sources = sources.filter( function ( source, index ) {
			return sources.indexOf( source ) === index;
		} );

		return Promise.all(
			sources.map( function ( source ) {
				return api( 'resources/' + source + '/options' )
					.then( function ( payload ) {
						state.options[ source ] = payload.data;
					} )
					.catch( function () {
						state.options[ source ] = [];
					} );
			} )
		);
	}

	/* ---------------------------------------------------------------------
	 * List
	 * ------------------------------------------------------------------ */

	/**
	 * Apply the search box and current sort to the row set.
	 */
	function applyFilter() {
		var term = state.search.trim().toLowerCase();

		state.filtered = ! term
			? state.rows.slice()
			: state.rows.filter( function ( row ) {
					return Object.keys( row ).some( function ( key ) {
						return String( row[ key ] ).toLowerCase().indexOf( term ) !== -1;
					} );
			  } );

		if ( state.sort.key ) {
			state.filtered.sort( function ( a, b ) {
				var left = a[ state.sort.key ];
				var right = b[ state.sort.key ];

				if ( typeof left === 'number' && typeof right === 'number' ) {
					return ( left - right ) * state.sort.dir;
				}

				return String( left ).localeCompare( String( right ) ) * state.sort.dir;
			} );
		}
	}

	/**
	 * Draw the list.
	 */
	function render() {
		var schema = state.schema;
		var labels = schema.labels;

		var head = schema.columns
			.map( function ( key ) {
				var field = fieldFor( key );
				var arrow = state.sort.key === key ? ( state.sort.dir === 1 ? ' ↑' : ' ↓' ) : '';

				return (
					'<th><button type="button" class="projectsfile-crud__sort" data-sort="' +
					esc( key ) +
					'">' +
					esc( field ? field.label : key ) +
					esc( arrow ) +
					'</button></th>'
				);
			} )
			.join( '' );

		var body = state.filtered
			.map( function ( row ) {
				var cells = schema.columns
					.map( function ( key ) {
						return '<td>' + renderCell( row, key ) + '</td>';
					} )
					.join( '' );

				return (
					'<tr data-row="' +
					esc( row.id ) +
					'" tabindex="0">' +
					cells +
					'<td class="projectsfile-table__numeric"><span class="projectsfile-crud__edit">' +
					esc( config.i18n.edit ) +
					'</span></td></tr>'
				);
			} )
			.join( '' );

		root.innerHTML =
			'<div class="projectsfile-card">' +
			'<div class="projectsfile-card__header projectsfile-crud__toolbar">' +
			'<input type="search" class="projectsfile-crud__search" data-search placeholder="' +
			esc( config.i18n.search ) +
			'" value="' +
			esc( state.search ) +
			'">' +
			( schema.canEdit
				? '<button type="button" class="projectsfile-button projectsfile-button--primary" data-new>' +
				  esc( config.i18n.addNew.replace( '%s', labels.singular ) ) +
				  '</button>'
				: '' ) +
			'</div>' +
			'<div class="projectsfile-card__body projectsfile-card__body--flush">' +
			( state.filtered.length
				? '<div class="projectsfile-table-wrap"><table class="projectsfile-table"><thead><tr>' +
				  head +
				  '<th></th></tr></thead><tbody>' +
				  body +
				  '</tbody></table></div>'
				: emptyState() ) +
			'</div>' +
			'<div class="projectsfile-card__header projectsfile-crud__footer">' +
			'<span class="projectsfile-subtle">' +
			esc( config.i18n.count.replace( '%d', state.filtered.length ) ) +
			'</span>' +
			'</div>' +
			'</div>';
	}

	/**
	 * The empty state, distinguishing "none yet" from "none matched".
	 *
	 * @return {string} Markup.
	 */
	function emptyState() {
		var message = state.search
			? config.i18n.noMatches
			: config.i18n.noneYet.replace( '%s', state.schema.labels.plural.toLowerCase() );

		return (
			'<div class="projectsfile-empty"><h3 class="projectsfile-empty__title">' +
			esc( message ) +
			'</h3>' +
			( state.schema.canEdit && ! state.search
				? '<p class="projectsfile-empty__message">' +
				  esc( state.schema.description ) +
				  '</p><button type="button" class="projectsfile-button projectsfile-button--primary" data-new>' +
				  esc( config.i18n.addNew.replace( '%s', state.schema.labels.singular ) ) +
				  '</button>'
				: '' ) +
			'</div>'
		);
	}

	/**
	 * Render one table cell.
	 *
	 * @param {Object} row The row.
	 * @param {string} key Column key.
	 * @return {string} Markup.
	 */
	function renderCell( row, key ) {
		var field = fieldFor( key );

		if ( ! field ) {
			return esc( row[ key ] );
		}

		if ( field.type === 'toggle' ) {
			return (
				'<span class="projectsfile-pill projectsfile-pill--' +
				( row[ key ] ? 'success' : 'neutral' ) +
				'">' +
				esc( row[ key ] ? config.i18n.yes : config.i18n.no ) +
				'</span>'
			);
		}

		if ( field.type === 'select_id' ) {
			return esc( relationLabel( field.source, row[ key ] ) );
		}

		// The server pre-formats money, times and select labels, so currency
		// and clock formatting live in exactly one place.
		var display = row[ '_display_' + key ];

		return esc( display !== undefined && display !== '' ? display : row[ key ] );
	}

	/**
	 * A field definition by key.
	 *
	 * @param {string} key Field key.
	 * @return {Object|null} The field.
	 */
	function fieldFor( key ) {
		return (
			( state.schema.fields || [] ).filter( function ( f ) {
				return f.key === key;
			} )[0] || null
		);
	}

	/**
	 * The label for a related record.
	 *
	 * @param {string} source Source resource key.
	 * @param {number} value  Related ID.
	 * @return {string} Label.
	 */
	function relationLabel( source, value ) {
		if ( ! value ) {
			return '—';
		}

		var options = state.options[ source ] || [];

		var match = options.filter( function ( option ) {
			return String( option.value ) === String( value );
		} )[0];

		return match ? match.label : '#' + value;
	}

	/* ---------------------------------------------------------------------
	 * Editor
	 * ------------------------------------------------------------------ */

	/**
	 * Open the slide-over editor.
	 *
	 * @param {Object|null} row The row to edit, or null to create.
	 */
	function openEditor( row ) {
		state.editing = row;
		state.dirty = false;

		var isNew = ! row;
		var values = {};

		( state.schema.fields || [] ).forEach( function ( field ) {
			values[ field.key ] = isNew ? field.default : row[ field.key ];
		} );

		var panel = document.createElement( 'div' );

		panel.className = 'projectsfile-drawer';
		panel.setAttribute( 'role', 'dialog' );
		panel.setAttribute( 'aria-modal', 'true' );
		panel.setAttribute(
			'aria-label',
			isNew
				? config.i18n.addNew.replace( '%s', state.schema.labels.singular )
				: config.i18n.editing.replace( '%s', state.schema.labels.singular )
		);

		panel.innerHTML =
			'<div class="projectsfile-drawer__backdrop" data-close></div>' +
			'<form class="projectsfile-drawer__panel" novalidate>' +
			'<header class="projectsfile-drawer__head">' +
			'<h2>' +
			esc(
				isNew
					? config.i18n.addNew.replace( '%s', state.schema.labels.singular )
					: config.i18n.editing.replace( '%s', state.schema.labels.singular )
			) +
			'</h2>' +
			'<button type="button" class="projectsfile-drawer__close" data-close aria-label="' +
			esc( config.i18n.close ) +
			'">&times;</button>' +
			'</header>' +
			'<div class="projectsfile-drawer__body">' +
			( state.schema.fields || [] ).map( function ( field ) {
				return renderField( field, values[ field.key ] );
			} ).join( '' ) +
			'</div>' +
			'<footer class="projectsfile-drawer__foot">' +
			( isNew
				? '<span></span>'
				: '<button type="button" class="projectsfile-button projectsfile-button--ghost projectsfile-crud__delete" data-delete>' +
				  esc( config.i18n.remove ) +
				  '</button>' ) +
			'<div class="projectsfile-row">' +
			'<button type="button" class="projectsfile-button projectsfile-button--secondary" data-close>' +
			esc( config.i18n.cancel ) +
			'</button>' +
			'<button type="submit" class="projectsfile-button projectsfile-button--primary" data-save>' +
			esc( config.i18n.save ) +
			'</button>' +
			'</div>' +
			'</footer>' +
			'</form>';

		document.body.appendChild( panel );
		document.body.style.overflow = 'hidden';

		// Focus the first control, so keyboard users are not dropped at the
		// top of the page behind an open panel.
		var first = panel.querySelector( '.projectsfile-drawer__body input, .projectsfile-drawer__body select, .projectsfile-drawer__body textarea' );

		if ( first ) {
			first.focus();
		}

		panel.addEventListener( 'input', function () {
			state.dirty = true;
		} );

		panel.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			save( panel );
		} );
	}

	/**
	 * Render one form control.
	 *
	 * @param {Object} field The field.
	 * @param {*}      value Current value.
	 * @return {string} Markup.
	 */
	function renderField( field, value ) {
		var id = 'df-field-' + field.key;
		var control = '';

		switch ( field.type ) {
			case 'toggle':
				control =
					'<label class="projectsfile-toggle"><input type="checkbox" id="' +
					esc( id ) +
					'" data-field="' +
					esc( field.key ) +
					'"' +
					( value ? ' checked' : '' ) +
					'><span class="projectsfile-toggle__track"></span></label>';
				break;

			case 'select':
				control =
					'<select id="' +
					esc( id ) +
					'" data-field="' +
					esc( field.key ) +
					'">' +
					Object.keys( field.choices || {} )
						.map( function ( key ) {
							return (
								'<option value="' +
								esc( key ) +
								'"' +
								( String( value ) === String( key ) ? ' selected' : '' ) +
								'>' +
								esc( field.choices[ key ] ) +
								'</option>'
							);
						} )
						.join( '' ) +
					'</select>';
				break;

			case 'select_id':
				var options = state.options[ field.source ] || [];

				control =
					'<select id="' +
					esc( id ) +
					'" data-field="' +
					esc( field.key ) +
					'"><option value="0">' +
					esc( config.i18n.none ) +
					'</option>' +
					options
						.map( function ( option ) {
							return (
								'<option value="' +
								esc( option.value ) +
								'"' +
								( String( value ) === String( option.value ) ? ' selected' : '' ) +
								'>' +
								esc( option.label ) +
								'</option>'
							);
						} )
						.join( '' ) +
					'</select>';
				break;

			case 'weekdays':
			case 'multiselect':
				var choices = field.choices || config.weekdays;
				var selected = ( value || [] ).map( String );

				control =
					'<div class="projectsfile-choices projectsfile-choices--inline" data-field="' +
					esc( field.key ) +
					'" data-multi>' +
					Object.keys( choices )
						.map( function ( key ) {
							return (
								'<label class="projectsfile-chip"><input type="checkbox" value="' +
								esc( key ) +
								'"' +
								( selected.indexOf( String( key ) ) !== -1 ? ' checked' : '' ) +
								'><span>' +
								esc( choices[ key ] ) +
								'</span></label>'
							);
						} )
						.join( '' ) +
					'</div>';
				break;

			case 'textarea':
				control =
					'<textarea id="' +
					esc( id ) +
					'" rows="4" data-field="' +
					esc( field.key ) +
					'"' +
					( field.mono ? ' class="projectsfile-mono"' : '' ) +
					'>' +
					esc( value ) +
					'</textarea>';
				break;

			case 'time':
				control =
					'<input type="text" inputmode="numeric" pattern="[0-9]{1,2}:[0-9]{2}" placeholder="18:00" id="' +
					esc( id ) +
					'" data-field="' +
					esc( field.key ) +
					'" value="' +
					esc( value ) +
					'">';
				break;

			case 'money':
				control =
					'<input type="number" step="0.01" min="0" id="' +
					esc( id ) +
					'" data-field="' +
					esc( field.key ) +
					'" value="' +
					esc( value ) +
					'">';
				break;

			case 'number':
			case 'decimal':
				control =
					'<input type="number"' +
					( field.step ? ' step="' + esc( field.step ) + '"' : '' ) +
					( field.min !== undefined ? ' min="' + esc( field.min ) + '"' : '' ) +
					( field.max !== undefined ? ' max="' + esc( field.max ) + '"' : '' ) +
					' id="' +
					esc( id ) +
					'" data-field="' +
					esc( field.key ) +
					'" value="' +
					esc( value ) +
					'">';
				break;

			default:
				control =
					'<input type="' +
					( field.type === 'email' ? 'email' : field.type === 'url' ? 'url' : 'text' ) +
					'" id="' +
					esc( id ) +
					'" data-field="' +
					esc( field.key ) +
					'" value="' +
					esc( value ) +
					'"' +
					( field.required ? ' required' : '' ) +
					'>';
		}

		return (
			'<div class="projectsfile-field" data-field-row="' +
			esc( field.key ) +
			'">' +
			'<div class="projectsfile-field__label"><label for="' +
			esc( id ) +
			'">' +
			esc( field.label ) +
			( field.required ? ' <span class="projectsfile-required">*</span>' : '' ) +
			'</label>' +
			( field.help ? '<p class="projectsfile-field__description">' + esc( field.help ) + '</p>' : '' ) +
			'</div>' +
			'<div class="projectsfile-field__control">' +
			control +
			( field.suffix ? ' <span class="projectsfile-subtle">' + esc( field.suffix ) + '</span>' : '' ) +
			'<p class="projectsfile-field__error" hidden></p>' +
			'</div></div>'
		);
	}

	/**
	 * Collect the form values.
	 *
	 * @param {Element} panel The drawer.
	 * @return {Object} Field values.
	 */
	function collect( panel ) {
		var values = {};

		Array.prototype.forEach.call( panel.querySelectorAll( '[data-field]' ), function ( node ) {
			var key = node.getAttribute( 'data-field' );

			if ( node.hasAttribute( 'data-multi' ) ) {
				values[ key ] = Array.prototype.map.call(
					node.querySelectorAll( 'input:checked' ),
					function ( input ) {
						return input.value;
					}
				);

				return;
			}

			values[ key ] = node.type === 'checkbox' ? node.checked : node.value;
		} );

		return values;
	}

	/**
	 * Save the drawer.
	 *
	 * @param {Element} panel The drawer.
	 */
	function save( panel ) {
		var button = panel.querySelector( '[data-save]' );
		var values = collect( panel );
		var isNew = ! state.editing;

		clearErrors( panel );

		button.disabled = true;
		button.textContent = config.i18n.saving;

		var path = 'resources/' + resource + ( isNew ? '' : '/' + state.editing.id );

		api( path, values )
			.then( function ( payload ) {
				var saved = payload.data;

				if ( isNew ) {
					state.rows.push( saved );
				} else {
					state.rows = state.rows.map( function ( row ) {
						return row.id === saved.id ? saved : row;
					} );
				}

				state.dirty = false;

				closeEditor();
				applyFilter();
				render();

				toast( config.i18n.saved );
			} )
			.catch( function ( error ) {
				showErrors( panel, error );

				button.disabled = false;
				button.textContent = config.i18n.save;
			} );
	}

	/**
	 * Delete the record being edited.
	 *
	 * @param {Element} panel The drawer.
	 */
	function remove( panel ) {
		if ( ! state.editing ) {
			return;
		}

		if ( ! window.confirm( config.i18n.confirmDelete ) ) {
			return;
		}

		var id = state.editing.id;

		api( 'resources/' + resource + '/' + id, null, 'DELETE' )
			.then( function () {
				state.rows = state.rows.filter( function ( row ) {
					return row.id !== id;
				} );

				state.dirty = false;

				closeEditor();
				applyFilter();
				render();

				toast( config.i18n.deleted );
			} )
			.catch( function ( error ) {
				toast( error.message, 'danger' );
			} );
	}

	/**
	 * Clear any previous validation errors.
	 *
	 * @param {Element} panel The drawer.
	 */
	function clearErrors( panel ) {
		Array.prototype.forEach.call( panel.querySelectorAll( '.projectsfile-field__error' ), function ( node ) {
			node.hidden = true;
			node.textContent = '';
		} );

		Array.prototype.forEach.call( panel.querySelectorAll( '.has-error' ), function ( node ) {
			node.classList.remove( 'has-error' );
		} );
	}

	/**
	 * Attach server validation errors to their fields.
	 *
	 * @param {Element} panel The drawer.
	 * @param {Error}   error The failure.
	 */
	function showErrors( panel, error ) {
		var fields = error.fields || {};
		var keys = Object.keys( fields );

		if ( ! keys.length ) {
			toast( error.message, 'danger' );

			return;
		}

		keys.forEach( function ( key ) {
			var row = panel.querySelector( '[data-field-row="' + key + '"]' );

			if ( ! row ) {
				return;
			}

			row.classList.add( 'has-error' );

			var message = row.querySelector( '.projectsfile-field__error' );

			if ( message ) {
				message.textContent = fields[ key ];
				message.hidden = false;
			}
		} );

		// Scroll to the first problem: on a long form the error may be
		// several screens away from the button that was just pressed.
		var firstError = panel.querySelector( '.has-error' );

		if ( firstError ) {
			firstError.scrollIntoView( { behavior: 'smooth', block: 'center' } );
		}
	}

	/**
	 * Close the drawer, warning about unsaved work.
	 *
	 * @param {boolean} [force] Skip the warning.
	 */
	function closeEditor( force ) {
		var panel = document.querySelector( '.projectsfile-drawer' );

		if ( ! panel ) {
			return;
		}

		if ( ! force && state.dirty && ! window.confirm( config.i18n.discard ) ) {
			return;
		}

		panel.remove();

		document.body.style.overflow = '';
		state.editing = null;
		state.dirty = false;
	}

	/* ---------------------------------------------------------------------
	 * Events
	 * ------------------------------------------------------------------ */

	document.addEventListener( 'click', function ( event ) {
		if ( event.target.closest( '[data-new]' ) ) {
			openEditor( null );

			return;
		}

		if ( event.target.closest( '[data-close]' ) ) {
			closeEditor();

			return;
		}

		if ( event.target.closest( '[data-delete]' ) ) {
			remove( event.target.closest( '.projectsfile-drawer' ) );

			return;
		}

		var sort = event.target.closest( '[data-sort]' );

		if ( sort ) {
			var key = sort.getAttribute( 'data-sort' );

			state.sort.dir = state.sort.key === key ? -state.sort.dir : 1;
			state.sort.key = key;

			applyFilter();
			render();

			return;
		}

		var row = event.target.closest( '[data-row]' );

		if ( row && state.schema && state.schema.canEdit ) {
			var id = parseInt( row.getAttribute( 'data-row' ), 10 );

			openEditor(
				state.rows.filter( function ( candidate ) {
					return candidate.id === id;
				} )[0]
			);
		}
	} );

	document.addEventListener( 'keydown', function ( event ) {
		if ( event.key === 'Escape' ) {
			closeEditor();

			return;
		}

		// Enter on a focused table row opens it, for keyboard navigation.
		if ( event.key === 'Enter' && event.target.matches && event.target.matches( '[data-row]' ) ) {
			event.target.click();
		}
	} );

	root.addEventListener( 'input', function ( event ) {
		if ( ! event.target.matches( '[data-search]' ) ) {
			return;
		}

		state.search = event.target.value;

		applyFilter();

		// Re-render loses focus, so it is restored with the caret at the end.
		var caret = event.target.selectionStart;

		render();

		var box = root.querySelector( '[data-search]' );

		if ( box ) {
			box.focus();
			box.setSelectionRange( caret, caret );
		}
	} );

	// Guard against navigating away mid-edit.
	window.addEventListener( 'beforeunload', function ( event ) {
		if ( state.dirty ) {
			event.preventDefault();
			event.returnValue = '';
		}
	} );

	load();
} )();
