/**
 * ProjectsFile Restaurant Ordering block editor registrations.
 *
 * Written against the global `wp.*` objects rather than as ES modules, so the
 * plugin needs no build step. A restaurant owner should be able to install a
 * ZIP and have working blocks, not run npm first.
 *
 * Every block is server-rendered via ServerSideRender, so what the editor
 * shows is exactly what the visitor gets — including theme template
 * overrides, which a JS-rendered preview would silently ignore.
 *
 * @package ProjectsFile
 */

( function ( blocks, element, blockEditor, components, i18n, serverSideRender ) {
	'use strict';

	if ( ! blocks || ! element ) {
		return;
	}

	var el = element.createElement;
	var __ = i18n.__;
	var InspectorControls = blockEditor.InspectorControls;
	var PanelBody = components.PanelBody;
	var TextControl = components.TextControl;
	var RangeControl = components.RangeControl;
	var SelectControl = components.SelectControl;
	var ServerSideRender = serverSideRender;

	/**
	 * Register a block whose preview comes from the server.
	 *
	 * @param {string}   name     Block name below the namespace.
	 * @param {Function} controls Returns the inspector panel, or null.
	 */
	function registerServerBlock( name, controls ) {
		blocks.registerBlockType( 'projectsfile/' + name, {
			edit: function ( props ) {
				var children = [
					el( ServerSideRender, {
						key: 'preview',
						block: 'projectsfile/' + name,
						attributes: props.attributes,
					} ),
				];

				var panel = controls ? controls( props ) : null;

				if ( panel ) {
					children.unshift(
						el( InspectorControls, { key: 'inspector' }, panel )
					);
				}

				return el( 'div', props.blockProps || {}, children );
			},

			// Server-rendered: nothing is stored in post content but the
			// attributes, so a template change updates every existing page.
			save: function () {
				return null;
			},
		} );
	}

	registerServerBlock( 'menu', function ( props ) {
		return el(
			PanelBody,
			{ title: __( 'Menu settings', 'projectsfile-restaurant-ordering' ), initialOpen: true },
			el( TextControl, {
				label: __( 'Category slug', 'projectsfile-restaurant-ordering' ),
				help: __( 'Leave blank to show the whole menu. Separate several with commas.', 'projectsfile-restaurant-ordering' ),
				value: props.attributes.category,
				onChange: function ( value ) {
					props.setAttributes( { category: value } );
				},
			} ),
			el( RangeControl, {
				label: __( 'Columns', 'projectsfile-restaurant-ordering' ),
				value: props.attributes.columns,
				min: 1,
				max: 4,
				onChange: function ( value ) {
					props.setAttributes( { columns: value } );
				},
			} ),
			el( SelectControl, {
				label: __( 'Layout', 'projectsfile-restaurant-ordering' ),
				value: props.attributes.layout,
				options: [
					{ label: __( 'Grid', 'projectsfile-restaurant-ordering' ), value: 'grid' },
					{ label: __( 'List', 'projectsfile-restaurant-ordering' ), value: 'list' },
					{ label: __( 'Category tabs', 'projectsfile-restaurant-ordering' ), value: 'tabs' },
					{ label: __( 'Accordion', 'projectsfile-restaurant-ordering' ), value: 'accordion' },
				],
				onChange: function ( value ) {
					props.setAttributes( { layout: value } );
				},
			} )
		);
	} );

	registerServerBlock( 'hours', function ( props ) {
		return el(
			PanelBody,
			{ title: __( 'Hours settings', 'projectsfile-restaurant-ordering' ), initialOpen: true },
			el( SelectControl, {
				label: __( 'Service', 'projectsfile-restaurant-ordering' ),
				value: props.attributes.service,
				options: [
					{ label: __( 'All services', 'projectsfile-restaurant-ordering' ), value: 'all' },
					{ label: __( 'Delivery', 'projectsfile-restaurant-ordering' ), value: 'delivery' },
					{ label: __( 'Collection', 'projectsfile-restaurant-ordering' ), value: 'pickup' },
					{ label: __( 'Dine in', 'projectsfile-restaurant-ordering' ), value: 'dine_in' },
				],
				onChange: function ( value ) {
					props.setAttributes( { service: value } );
				},
			} )
		);
	} );

	registerServerBlock( 'cart', null );
	registerServerBlock( 'checkout', null );
	registerServerBlock( 'reservations', null );
	registerServerBlock( 'tracking', null );
} )(
	window.wp.blocks,
	window.wp.element,
	window.wp.blockEditor,
	window.wp.components,
	window.wp.i18n,
	window.wp.serverSideRender
);
