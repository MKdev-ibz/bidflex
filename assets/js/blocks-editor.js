/**
 * Bidflex blocks in the editor (no build step): settings panel + server-side preview.
 *
 * @package Bidflex
 */
( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var PanelBody = wp.components.PanelBody;
	var TextControl = wp.components.TextControl;
	var SelectControl = wp.components.SelectControl;
	var ServerSideRender = wp.serverSideRender;

	function placeholder( text ) {
		return function () {
			return el( 'p', { className: 'bidfx-editor-empty' }, text );
		};
	}

	wp.blocks.registerBlockType( 'bidflex/auctions', {
		edit: function ( props ) {
			var a = props.attributes;
			return el(
				'div',
				useBlockProps(),
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: __( 'Auctions', 'bidflex' ) },
						el( TextControl, {
							label: __( 'Post ID', 'bidflex' ),
							help: __( 'Leave empty to show the auctions of the current post.', 'bidflex' ),
							type: 'number',
							value: a.postId || '',
							onChange: function ( v ) {
								props.setAttributes( { postId: parseInt( v, 10 ) || 0 } );
							},
						} ),
						el( SelectControl, {
							label: __( 'Show', 'bidflex' ),
							value: a.show,
							options: [
								{ value: 'current', label: __( 'Scheduled and active auctions', 'bidflex' ) },
								{ value: 'all', label: __( 'All auctions, including finished ones', 'bidflex' ) },
							],
							onChange: function ( v ) {
								props.setAttributes( { show: v } );
							},
						} )
					)
				),
				el( ServerSideRender, {
					block: 'bidflex/auctions',
					attributes: a,
					urlQueryArgs: props.context && props.context.postId ? { post_id: props.context.postId } : {},
					EmptyResponsePlaceholder: placeholder( __( 'Auctions of this post will appear here.', 'bidflex' ) ),
				} )
			);
		},
		save: function () {
			return null;
		},
	} );

	wp.blocks.registerBlockType( 'bidflex/my-auctions', {
		edit: function () {
			return el(
				'div',
				useBlockProps(),
				el( ServerSideRender, {
					block: 'bidflex/my-auctions',
					EmptyResponsePlaceholder: placeholder( __( 'The auctions of the logged-in user will appear here.', 'bidflex' ) ),
				} )
			);
		},
		save: function () {
			return null;
		},
	} );

	wp.blocks.registerBlockType( 'bidflex/auction', {
		edit: function ( props ) {
			var a = props.attributes;
			return el(
				'div',
				useBlockProps(),
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: __( 'Auction', 'bidflex' ) },
						el( TextControl, {
							label: __( 'Auction ID', 'bidflex' ),
							help: __( 'You can see the ID in Bidflex → All auctions.', 'bidflex' ),
							type: 'number',
							value: a.auctionId || '',
							onChange: function ( v ) {
								props.setAttributes( { auctionId: parseInt( v, 10 ) || 0 } );
							},
						} )
					)
				),
				a.auctionId
					? el( ServerSideRender, {
						block: 'bidflex/auction',
						attributes: a,
						EmptyResponsePlaceholder: placeholder( __( 'This auction is not published or does not exist.', 'bidflex' ) ),
					} )
					: placeholder( __( 'Enter the auction ID in the block settings.', 'bidflex' ) )()
			);
		},
		save: function () {
			return null;
		},
	} );
}( window.wp ) );
