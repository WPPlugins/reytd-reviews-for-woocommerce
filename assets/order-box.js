/**
 * The Reytd box on the order screen (src/Admin/OrderBox.php): fills in the order's status from
 * Reytd once the page has loaded, so a slow Reytd never holds the order screen up.
 */
( function () {
	'use strict';

	const box = document.querySelector( '.reytd-order-box[data-reytd-order]' );
	const settings = window.reytdOrderBox;

	if ( ! box || ! settings ) {
		return;
	}

	const failed = function () {
		const line = document.createElement( 'p' );

		line.className = 'reytd-order-box__muted';
		line.textContent = settings.failed;
		box.replaceChildren( line );
	};

	const body = new FormData();

	body.append( 'action', settings.action );
	body.append( 'nonce', settings.nonce );
	body.append( 'order_id', box.dataset.reytdOrder );

	fetch( settings.url, { method: 'POST', credentials: 'same-origin', body } )
		.then( ( response ) => ( response.ok ? response.json() : Promise.reject( response ) ) )
		.then( ( answer ) => {
			if ( ! answer || ! answer.success || 'string' !== typeof answer.data?.html ) {
				return Promise.reject( answer );
			}

			// Drawn and escaped by the plugin itself (src/Admin/views/order-box.php).
			box.innerHTML = answer.data.html;
		} )
		.catch( failed )
		.finally( () => box.setAttribute( 'aria-busy', 'false' ) );
}() );
