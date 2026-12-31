/**
 * Day strip: one button per day of the horizon. Wide screens page through it with the arrows (7 visible);
 * narrow screens scroll it horizontally (frame 2).
 */
import { useEffect, useRef } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { dayParts } from './api';

const isRtl = ( el ) => 'rtl' === window.getComputedStyle( el ).direction;

function scroll( ref, direction ) {
	const el = ref.current;
	if ( el && typeof el.scrollBy === 'function' ) {
		// Later days are to the left in a right-to-left page.
		const left = direction * el.clientWidth * ( isRtl( el ) ? -1 : 1 );
		el.scrollBy( { left, behavior: 'smooth' } );
	}
}

/*
 * Moves the list sideways, never the page, until the pressed day sits at its start. A day already fully visible stays.
 */
function reveal( list ) {
	const day = list?.querySelector( '[aria-pressed="true"]' );
	if ( ! day || typeof list.scrollBy !== 'function' ) {
		return;
	}
	const view = list.getBoundingClientRect();
	const box = day.getBoundingClientRect();
	// A pixel of slack: fractional layout puts the first and last day a hair outside.
	if ( box.left >= view.left - 1 && box.right <= view.right + 1 ) {
		return;
	}
	list.scrollBy( {
		left: isRtl( list ) ? box.right - view.right : box.left - view.left,
		behavior: 'instant',
	} );
}

function fullLabel( date ) {
	return sprintf(
		/* translators: %s: date, e.g. "Tuesday, 17 November". */
		__( '%s, fully booked', 'mhm-temzilo' ),
		date
	);
}

function closedLabel( date ) {
	return sprintf(
		/* translators: %s: date, e.g. "Tuesday, 17 November". */
		__( '%s, closed', 'mhm-temzilo' ),
		date
	);
}

function chosenBadge( count ) {
	return sprintf(
		/* translators: %d: number of times chosen on this day. */
		_n( '%d chosen', '%d chosen', count, 'mhm-temzilo' ),
		count
	);
}

function freeBadge( count ) {
	return sprintf(
		/* translators: %d: number of free times on this day. */
		_n( '%d free', '%d free', count, 'mhm-temzilo' ),
		count
	);
}

export default function DayStrip( {
	days,
	activeDay,
	onPick,
	picksByDay = {},
	multi = false,
	uncounted = false,
} ) {
	const ref = useRef( null );
	// The dates, not the array: the manage screen builds a new one on every render.
	const dates = days.map( ( d ) => d.date ).join();
	useEffect( () => reveal( ref.current ), [ activeDay, dates ] );

	return (
		<div className="mhmtemzilo-picker__days">
			<button
				type="button"
				className="mhmtemzilo-picker__nav"
				aria-label={ __( 'Previous days', 'mhm-temzilo' ) }
				onClick={ () => scroll( ref, -1 ) }
			>
				<svg
					width="18"
					height="18"
					viewBox="0 0 24 24"
					fill="none"
					stroke="currentColor"
					strokeWidth="2"
					aria-hidden="true"
					focusable="false"
				>
					<path d="M15 18l-6-6 6-6" />
				</svg>
			</button>
			<div
				ref={ ref }
				className="mhmtemzilo-picker__day-list"
				role="group"
				aria-label={ __( 'Choose a day', 'mhm-temzilo' ) }
			>
				{ days.map( ( d ) => {
					const parts = dayParts( d.date );
					// `uncounted` (manage screen: per-day counts are not known up front): an open day is available, no count shown.
					const available = d.open && ( uncounted || d.free > 0 );
					const picked = picksByDay[ d.date ] || 0;
					if ( ! available ) {
						const label = d.open
							? fullLabel( parts.long )
							: closedLabel( parts.long );
						return (
							<button
								key={ d.date }
								type="button"
								className="mhmtemzilo-picker__day is-closed"
								disabled
								aria-label={ label }
							>
								<span className="mhmtemzilo-picker__dow">
									{ parts.dow }
								</span>
								<span className="mhmtemzilo-picker__num">
									{ parts.num }
								</span>
								<span className="mhmtemzilo-picker__badge">
									{ d.open
										? __( 'full', 'mhm-temzilo' )
										: __( 'closed', 'mhm-temzilo' ) }
								</span>
							</button>
						);
					}
					let badge = uncounted ? null : freeBadge( d.free );
					if ( multi && picked > 0 ) {
						badge = chosenBadge( picked );
					}
					const active = activeDay === d.date;
					return (
						<button
							key={ d.date }
							type="button"
							className={ `mhmtemzilo-picker__day${
								active ? ' is-active' : ''
							}${ picked ? ' has-picks' : '' }` }
							aria-pressed={ active ? 'true' : 'false' }
							aria-label={
								badge
									? `${ parts.long }, ${ badge }`
									: parts.long
							}
							onClick={ () => onPick( d.date ) }
						>
							<span
								className="mhmtemzilo-picker__dow"
								aria-hidden="true"
							>
								{ parts.dow }
							</span>
							<span
								className="mhmtemzilo-picker__num"
								aria-hidden="true"
							>
								{ parts.num }
							</span>
							<span
								className="mhmtemzilo-picker__badge"
								aria-hidden="true"
							>
								{ badge }
							</span>
						</button>
					);
				} ) }
			</div>
			<button
				type="button"
				className="mhmtemzilo-picker__nav"
				aria-label={ __( 'Next days', 'mhm-temzilo' ) }
				onClick={ () => scroll( ref, 1 ) }
			>
				<svg
					width="18"
					height="18"
					viewBox="0 0 24 24"
					fill="none"
					stroke="currentColor"
					strokeWidth="2"
					aria-hidden="true"
					focusable="false"
				>
					<path d="M9 18l6-6-6-6" />
				</svg>
			</button>
		</div>
	);
}
