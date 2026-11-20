/**
 * The Reytd blocks in the editor. They're rendered on the server (src/Widgets/Blocks.php), where
 * Reytd's script fills them in; the editor shows a small preview of each widget's shape instead,
 * since the widgets need the live page. Plain JavaScript on WordPress's globals, so there's
 * nothing to build. Styled by blocks/editor.css.
 */
( function ( blocks, element, blockEditor, components, i18n ) {
	const el = element.createElement;
	const __ = i18n.__;

	const notes = {
		'reytd/stars': __( 'The product’s rating from Reytd shows here on the live page.', 'reytd-reviews-for-woocommerce' ),
		'reytd/reviews': __( 'The product’s reviews from Reytd show here on the live page.', 'reytd-reviews-for-woocommerce' ),
		'reytd/carousel': __( 'Review cards from Reytd show here on the live page, on a Reytd plan with carousels.', 'reytd-reviews-for-woocommerce' ),
	};

	function stars() {
		return el(
			'span',
			{ className: 'reytd-preview__stars', 'aria-hidden': true },
			[ 0, 1, 2, 3, 4 ].map( function ( i ) {
				return el(
					'svg',
					{ key: i, viewBox: '0 0 24 24', width: 18, height: 18 },
					el( 'path', { d: 'M12 2.5l2.9 6.1 6.6.8-4.9 4.6 1.3 6.6L12 17.3l-5.9 3.3 1.3-6.6-4.9-4.6 6.6-.8z' } )
				);
			} )
		);
	}

	function lines( count ) {
		const widths = [ '92%', '78%', '64%' ];

		return el(
			'span',
			{ className: 'reytd-preview__lines', 'aria-hidden': true },
			widths.slice( 0, count ).map( function ( width ) {
				return el( 'span', { key: width, style: { width: width } } );
			} )
		);
	}

	function review( key ) {
		return el( 'div', { key: key, className: 'reytd-preview__review' }, stars(), lines( 2 ) );
	}

	const previews = {
		'reytd/stars': function () {
			return el( 'div', { className: 'reytd-preview__row' }, stars(), el( 'span', { className: 'reytd-preview__label' }, __( 'Reytd stars', 'reytd-reviews-for-woocommerce' ) ) );
		},
		'reytd/reviews': function () {
			return el(
				'div',
				null,
				el( 'div', { className: 'reytd-preview__row' }, stars(), el( 'span', { className: 'reytd-preview__label' }, __( 'Reytd reviews', 'reytd-reviews-for-woocommerce' ) ) ),
				review( 'a' ),
				review( 'b' )
			);
		},
		'reytd/carousel': function () {
			return el(
				'div',
				null,
				el( 'div', { className: 'reytd-preview__row' }, el( 'span', { className: 'reytd-preview__label' }, __( 'Reytd carousel', 'reytd-reviews-for-woocommerce' ) ) ),
				el( 'div', { className: 'reytd-preview__cards' }, review( 'a' ), review( 'b' ), review( 'c' ) )
			);
		},
	};

	Object.keys( previews ).forEach( function ( name ) {
		blocks.registerBlockType( name, {
			edit: function ( props ) {
				const productId = props.attributes.productId;

				return el(
					'div',
					blockEditor.useBlockProps( { className: 'reytd-preview' } ),
					previews[ name ](),
					el( 'p', { className: 'reytd-preview__note' }, notes[ name ] ),
					el(
						blockEditor.InspectorControls,
						null,
						el(
							components.PanelBody,
							{ title: __( 'Product', 'reytd-reviews-for-woocommerce' ) },
							el( components.TextControl, {
								label: __( 'Product ID', 'reytd-reviews-for-woocommerce' ),
								help:
									'reytd/carousel' === name
										? __( 'Leave empty for the whole store’s reviews.', 'reytd-reviews-for-woocommerce' )
										: __( 'Leave empty for the product the page shows.', 'reytd-reviews-for-woocommerce' ),
								type: 'number',
								value: productId || '',
								onChange: function ( value ) {
									props.setAttributes( { productId: value ? parseInt( value, 10 ) : undefined } );
								},
							} )
						)
					)
				);
			},
			save: function () {
				return null;
			},
		} );
	} );
} )( window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components, window.wp.i18n );
