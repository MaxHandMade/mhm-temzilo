/**
 * Weekly ranges, one row per day: the Working hours screen and the product tab ("Own hours for this service").
 * The screen owns the week and its messages; this component only turns clicks and typing into the next week.
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { fromMinutes, toMinutes } from './validate';

export const DEFAULT_RANGE = { from: '09:00', to: '17:00' };
/** `<input type="time">` cannot show 24:00: it is displayed as 23:59, and an end typed as 00:00 or 23:59 is midnight. */
const MIDNIGHT_INPUTS = [ '00:00', '23:59' ];

/**
 * The range "+ range" adds: an hour after the last one ends, two hours long, never past midnight; null when the day
 * has no room left (the last range ends at 24:00).
 *
 * @param {Array<{from:string,to:string}>} ranges Current ranges.
 * @return {{from:string,to:string}|null} New range.
 */
function nextRange( ranges ) {
	const last = ranges[ ranges.length - 1 ];
	const end = last ? toMinutes( last.to ) : null;
	if ( end === null ) {
		return last ? null : { ...DEFAULT_RANGE };
	}
	if ( end + 15 > 1440 ) {
		return null;
	}
	const from = end + 75 <= 1440 ? end + 60 : end;
	return {
		from: fromMinutes( from ),
		to: fromMinutes( Math.min( from + 120, 1440 ) ),
	};
}

/**
 * @param {Object}   props
 * @param {Array}    props.days          Seven `{ open, ranges }`, Monday first.
 * @param {string[]} props.names         Seven day names.
 * @param {Function} props.onChange      Gets the next seven days and the number of the day that changed.
 * @param {string}   props.idPrefix      Prefix of the element ids.
 * @param {string[]} [props.errors]      Message per day, '' = none; shown at the day and tied to its times.
 * @param {string}   [props.describedBy] Id of a message about the whole week; tied to the day boxes.
 * @param {boolean}  [props.detached]    Keeps the times out of the form around them: a browser refuses to submit a form
 *                                       with a time off the 15-minute step, which midnight (shown as 23:59) always is.
 */
export default function WeekEditor( {
	days,
	names,
	onChange,
	idPrefix,
	errors = [],
	describedBy,
	detached = false,
} ) {
	// The end field that holds a typed 00:00. It shows 23:59 only once it is left: 00:00 is also what a browser reports
	// after the first key of "09:00", and a 23:59 put there would keep its minutes.
	const [ typedMidnight, setTypedMidnight ] = useState( null );

	const updateDay = ( i, change ) =>
		onChange(
			days.map( ( d, k ) => ( k === i ? change( d ) : d ) ),
			i
		);

	const toggleDay = ( i ) =>
		updateDay( i, ( d ) => {
			if ( d.open ) {
				// Kept in the screen, so switching back on restores them; a closed day is sent empty.
				return { ...d, open: false };
			}
			return {
				open: true,
				ranges: d.ranges.length ? d.ranges : [ { ...DEFAULT_RANGE } ],
			};
		} );

	const addRange = ( i ) =>
		updateDay( i, ( d ) => {
			const next = nextRange( d.ranges );
			return next ? { open: true, ranges: [ ...d.ranges, next ] } : d;
		} );

	const removeRange = ( i, k ) =>
		updateDay( i, ( d ) => {
			const ranges = d.ranges.filter( ( x, j ) => j !== k );
			return { open: ranges.length > 0, ranges };
		} );

	const setRange = ( i, k, key, raw ) => {
		// An end of 00:00 (or the 23:59 a time input shows for it) means midnight, stored as 24:00.
		const value =
			key === 'to' && MIDNIGHT_INPUTS.includes( raw ) ? '24:00' : raw;
		setTypedMidnight(
			key === 'to' && raw === '00:00' ? `${ i }-${ k }` : null
		);
		updateDay( i, ( d ) => ( {
			...d,
			ranges: d.ranges.map( ( x, j ) =>
				j === k ? { ...x, [ key ]: value } : x
			),
		} ) );
	};

	const shownEnd = ( i, k, to ) => {
		if ( to !== '24:00' ) {
			return to;
		}
		return typedMidnight === `${ i }-${ k }` ? '00:00' : '23:59';
	};

	return (
		<div className="mhmtemzilo-week">
			{ days.map( ( d, i ) => {
				const id = `${ idPrefix }-${ i }`;
				const error = errors[ i ] || '';
				const time = {
					type: 'time',
					step: '900',
					form: detached ? '' : undefined,
					'aria-invalid': error ? 'true' : undefined,
					'aria-describedby': error ? `${ id }-error` : undefined,
				};
				return (
					<div
						key={ i }
						className={ `mhmtemzilo-day${
							d.open ? '' : ' is-closed'
						}${ error ? ' has-error' : '' }` }
						role="group"
						aria-label={ names[ i ] }
					>
						<label
							className="mhmtemzilo-day__toggle"
							htmlFor={ id }
						>
							<input
								id={ id }
								type="checkbox"
								checked={ d.open }
								aria-describedby={ describedBy }
								onChange={ () => toggleDay( i ) }
							/>
							<span className="mhmtemzilo-day__name">
								{ names[ i ] }
							</span>
						</label>
						{ d.open ? (
							<div className="mhmtemzilo-day__ranges">
								{ d.ranges.map( ( x, k ) => (
									<span
										key={ k }
										className="mhmtemzilo-range"
									>
										<input
											{ ...time }
											value={ x.from }
											aria-label={ sprintf(
												/* translators: 1: day name, 2: range number. */
												__(
													'%1$s range %2$d start',
													'mhm-temzilo'
												),
												names[ i ],
												k + 1
											) }
											onChange={ ( e ) =>
												setRange(
													i,
													k,
													'from',
													e.target.value
												)
											}
										/>
										<span aria-hidden="true">–</span>
										<input
											{ ...time }
											value={ shownEnd( i, k, x.to ) }
											title={
												x.to === '24:00'
													? __(
															'Midnight (end of day)',
															'mhm-temzilo'
														)
													: undefined
											}
											aria-label={ sprintf(
												/* translators: 1: day name, 2: range number. */
												__(
													'%1$s range %2$d end',
													'mhm-temzilo'
												),
												names[ i ],
												k + 1
											) }
											onChange={ ( e ) =>
												setRange(
													i,
													k,
													'to',
													e.target.value
												)
											}
											onBlur={ () =>
												setTypedMidnight( null )
											}
										/>
										<button
											type="button"
											className="mhmtemzilo-range__remove"
											aria-label={ sprintf(
												/* translators: 1: day name, 2: range number. */
												__(
													'Remove %1$s range %2$d',
													'mhm-temzilo'
												),
												names[ i ],
												k + 1
											) }
											onClick={ () =>
												removeRange( i, k )
											}
										>
											×
										</button>
									</span>
								) ) }
								<button
									type="button"
									className="button-link mhmtemzilo-day__add"
									aria-label={ sprintf(
										/* translators: %s: day name. */
										__(
											'Add a range to %s',
											'mhm-temzilo'
										),
										names[ i ]
									) }
									disabled={ ! nextRange( d.ranges ) }
									onClick={ () => addRange( i ) }
								>
									{ __( '+ range', 'mhm-temzilo' ) }
								</button>
							</div>
						) : (
							<span className="mhmtemzilo-day__closed mhmtemzilo-muted">
								{ __( 'Closed', 'mhm-temzilo' ) }
							</span>
						) }
						{ error && (
							<p
								id={ `${ id }-error` }
								className="mhmtemzilo-day__error"
								role="alert"
							>
								{ error }
							</p>
						) }
					</div>
				);
			} ) }
		</div>
	);
}
