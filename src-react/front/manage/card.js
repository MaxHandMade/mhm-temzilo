/**
 * Brings the server-drawn appointment card (above the manage block) up to date after a change, so the page
 * does not show the old time. Cards are matched by position (the manage block carries the card's index).
 */

function setText( root, selector, text ) {
	const el = root.querySelector( selector );
	if ( el ) {
		el.textContent = text;
	}
}

/**
 * @param {number} index   Position of the booking among the cards of the page.
 * @param {Object} booking `booking` from the REST response (card data).
 */
export function patchCard( index, booking ) {
	const card = document.querySelectorAll( '.mhmtemzilo-appointment__card' )[
		index
	];
	if ( ! card || ! booking ) {
		return;
	}
	setText(
		card,
		'.mhmtemzilo-appointment__when',
		`${ booking.date }, ${ booking.time }`
	);
	setText( card, '.mhmtemzilo-appointment__date-month', booking.month );
	setText( card, '.mhmtemzilo-appointment__date-day', booking.day );
	setText( card, '.mhmtemzilo-appointment__date-weekday', booking.weekday );
	if ( 'confirmed' !== booking.status ) {
		card.classList.add( 'mhmtemzilo-appointment__card--muted' );
		card.querySelectorAll( '.mhmtemzilo-appointment__actions' ).forEach(
			( el ) => el.remove()
		);
		const notes = card.querySelectorAll( '.mhmtemzilo-appointment__note' );
		notes.forEach( ( el, i ) => {
			if ( 0 === i ) {
				el.className = 'mhmtemzilo-appointment__status';
				el.textContent = booking.note;
			} else {
				el.remove();
			}
		} );
	}
}
