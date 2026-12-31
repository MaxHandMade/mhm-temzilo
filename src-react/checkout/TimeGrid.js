/**
 * Free times of the active day. Taken times are not listed (the API returns free slots only).
 */
import { __, _n, sprintf } from '@wordpress/i18n';

import { slotMeta } from '../extensions';

/**
 * "N seats left" for a time of a product with more than one seat per time; null otherwise (capacity 1 looks as before).
 *
 * @param {{seatsLeft?: number, capacity?: number}} slot The time.
 * @return {string|null} Text or null.
 */
function seatsText( slot ) {
	if ( ! ( slot.capacity > 1 ) || ! Number.isInteger( slot.seatsLeft ) ) {
		return null;
	}
	return sprintf(
		/* translators: %d: number of free seats at this time. */
		_n( '%d seat left', '%d seats left', slot.seatsLeft, 'mhm-temzilo' ),
		slot.seatsLeft
	);
}

export default function TimeGrid( {
	slots,
	selected,
	onToggle,
	capReached = false,
	multi = false,
	disabled = false,
} ) {
	if ( ! slots.length ) {
		return (
			<p className="mhmtemzilo-picker__muted">
				{ __( 'No free times on this day.', 'mhm-temzilo' ) }
			</p>
		);
	}
	return (
		<div
			className="mhmtemzilo-picker__times"
			role="group"
			aria-label={ __( 'Choose a time', 'mhm-temzilo' ) }
		>
			{ slots.map( ( s ) => {
				const on = selected.has( s.start );
				const meta =
					[ seatsText( s ), slotMeta( s ) ]
						.filter( Boolean )
						.join( ' · ' ) || null;
				return (
					<button
						key={ s.start }
						type="button"
						className={ `mhmtemzilo-picker__time${
							on ? ' is-selected' : ''
						}` }
						aria-pressed={ on ? 'true' : 'false' }
						disabled={ disabled || ( ! on && capReached ) }
						onClick={ () => onToggle( s ) }
					>
						{ on && multi ? (
							<span aria-hidden="true">✓ </span>
						) : null }
						{ s.label }
						{ meta ? (
							<span className="mhmtemzilo-picker__time-meta">
								{ meta }
							</span>
						) : null }
					</button>
				);
			} ) }
		</div>
	);
}
