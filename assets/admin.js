/**
 * Keeps the Sync card up to date while products or orders are sending, on WordPress's Heartbeat.
 * While the card says it's sending (`data-sending`), each beat asks for it (`reytd_sync`) and
 * SyncCard answers with the Sync and "Not sent" cards drawn again. Only what changed is brought up
 * to date: the buttons are never replaced, so a click or the keyboard on one isn't lost (their
 * nonces are kept fresh), and the spinner keeps turning. Beats come every 5 seconds while the parts
 * move on, and at the site's own pace once nothing has changed for 3 minutes (a retry can wait
 * hours). The page stops asking once nothing is sending, or when the answer is empty
 * (disconnected in another tab). Screen readers hear when a part finishes (`data-said`).
 *
 * @package Reytd\WooCommerce
 */
( function ( $ ) {
	'use strict';

	const QUIET_MS = 3 * 60 * 1000;
	const RUNNING = 'reytd-sync-row--running';
	const sync = () => document.getElementById( 'reytd-sync' );
	const sending = () => !! sync()?.hasAttribute( 'data-sending' );

	if ( ! sending() || ! window.wp?.heartbeat ) {
		return;
	}

	let movedAt = Date.now();
	let asked = false;

	/**
	 * The rows' text and icons brought up to date, never their buttons: whether one changed, and
	 * what the rows that finished say.
	 */
	function drawRows( old, card ) {
		const rows = card.querySelectorAll( '.reytd-sync-row' );
		const finished = [];
		let moved = false;

		old.querySelectorAll( '.reytd-sync-row' ).forEach( ( row, index ) => {
			const now = rows[ index ];

			if ( ! now || row.dataset.said === now.dataset.said ) {
				return;
			}

			if ( row.classList.contains( RUNNING ) && ! now.classList.contains( RUNNING ) ) {
				finished.push( now.dataset.said );
			}

			row.className = now.className;
			row.dataset.said = now.dataset.said;
			row.querySelector( '.reytd-sync-row__icon' ).className = now.querySelector( '.reytd-sync-row__icon' ).className;
			row.querySelector( '.reytd-sync-row__text' ).replaceWith( now.querySelector( '.reytd-sync-row__text' ) );
			moved = true;
		} );

		return { moved, finished };
	}

	/**
	 * A part of the page swapped for its fresh copy when that's different, added after `after` or
	 * removed as the beat has it; left alone while the keyboard is in it.
	 */
	function swap( current, fresh, after = null ) {
		if ( current?.contains( document.activeElement ) ) {
			return;
		}

		if ( ! fresh ) {
			current?.remove();
		} else if ( ! current ) {
			after?.after( fresh );
		} else if ( current.innerHTML !== fresh.innerHTML ) {
			current.replaceWith( fresh );
		}
	}

	/** The buttons stay, with the nonces the beat brings. */
	function keepNonces( old, card ) {
		card.querySelectorAll( 'input[type="hidden"][name$="_nonce"]' ).forEach( ( input ) => {
			const kept = old.querySelector( `input[name="${ input.name }"]` );

			if ( kept ) {
				kept.value = input.value;
			}
		} );
	}

	/** Brings the cards up to date from the beat's; whether a row changed. */
	function draw( html ) {
		const fresh = document.createElement( 'template' );
		fresh.innerHTML = html;
		const card = fresh.content.getElementById( 'reytd-sync' );
		const old = sync();

		if ( ! card || ! old ) {
			return false;
		}

		const { moved, finished } = drawRows( old, card );
		swap( old.querySelector( '.reytd-facts' ), card.querySelector( '.reytd-facts' ) );
		swap( document.getElementById( 'reytd-not-sent' ), fresh.content.getElementById( 'reytd-not-sent' ), old );
		keepNonces( old, card );
		old.toggleAttribute( 'data-sending', card.hasAttribute( 'data-sending' ) );

		if ( finished.length ) {
			window.wp.a11y?.speak( finished.join( ' ' ) );
		}

		return moved;
	}

	/**
	 * Beats every 5 seconds while something is sending and moving, for 3 beats at a time: after
	 * that, Heartbeat goes back to the site's own pace by itself.
	 */
	function pace() {
		if ( sending() && Date.now() - movedAt < QUIET_MS ) {
			window.wp.heartbeat.interval( 'fast', 3 );
		}
	}

	$( document )
		.on( 'heartbeat-send', ( event, data ) => {
			asked = sending();

			if ( asked ) {
				data.reytd_sync = 1;
			}
		} )
		.on( 'heartbeat-tick', ( event, data ) => {
			if ( ! asked ) {
				return;
			}

			if ( ! data.reytd_sync ) {
				// Nothing to draw any more (disconnected, logged out elsewhere): a reload shows why.
				sync()?.removeAttribute( 'data-sending' );
			} else if ( draw( data.reytd_sync ) ) {
				movedAt = Date.now();
			}

			pace();
		} );

	pace();
} )( window.jQuery );
