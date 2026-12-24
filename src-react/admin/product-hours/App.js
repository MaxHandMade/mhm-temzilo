/**
 * Product tab: "Working hours". General hours, or a week of this service's own.
 *
 * The choice is written to the hidden field `_mhmappt_hours_json`: '' = general hours, else all seven days. The field
 * exists only while this editor does (the server keeps the stored hours when it is missing), and the times are sent as
 * typed, so the server refuses what the screen marks as wrong.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import {
	dayNames,
	hoursSummary,
	rangesText,
	weekFromApi,
	weekToApi,
} from '../shared/hours';
import { NewTabLink } from '../shared/NewTabNote';
import { dayErrors } from '../shared/validate';
import WeekEditor, { DEFAULT_RANGE } from '../shared/WeekEditor';

const ID = 'mhmtemzilo-hours';

/**
 * Data attribute → seven days, or null when it does not hold a week.
 *
 * @param {string} raw Attribute.
 * @return {Array<Array<{from:string,to:string}>>|null} Seven days.
 */
function parseWeek( raw ) {
	try {
		const week = JSON.parse( raw );
		return Array.isArray( week ) &&
			week.length === 7 &&
			week.every( Array.isArray )
			? week
			: null;
	} catch ( e ) {
		return null;
	}
}

/**
 * What own hours start from: a copy of the general hours, or Monday to Friday 09:00–17:00 when there are none.
 *
 * @param {Array} general General week.
 * @return {Array<{open:boolean,ranges:Array}>} Editor days.
 */
const startWeek = ( general ) =>
	weekFromApi(
		general.some( ( d ) => d.length > 0 )
			? general
			: general.map( ( d, i ) => ( i < 5 ? [ DEFAULT_RANGE ] : [] ) )
	);

function generalSummary( general ) {
	const first = rangesText( general[ 0 ] );
	if ( first && general.every( ( d ) => rangesText( d ) === first ) ) {
		return sprintf(
			/* translators: %s: hours, e.g. "09:00–12:00, 13:00–18:00". */
			__( 'Now: every day %s.', 'mhm-temzilo' ),
			first
		);
	}
	return sprintf(
		/* translators: %s: the general working hours, e.g. "Mon–Fri 09:00–17:00 · Sat–Sun closed". */
		__( 'Now: %s.', 'mhm-temzilo' ),
		hoursSummary( general, dayNames( 'short' ) )
	);
}

export default function App( {
	hours = '',
	general: rawGeneral = '',
	scheduleUrl,
} ) {
	const [ stored ] = useState( () => parseWeek( hours ) );
	const [ general ] = useState(
		() => parseWeek( rawGeneral ) || Array( 7 ).fill( [] )
	);
	// null = stored hours that could not be read (ProductTab prints "unreadable"): general is shown, but nothing is sent until the shop owner chooses.
	const [ own, setOwn ] = useState( () =>
		hours && ! stored ? null : !! stored
	);
	// Stays when switching to general hours, so switching back loses nothing.
	const [ week, setWeek ] = useState( () =>
		stored ? weekFromApi( stored ) : null
	);
	const box = useRef( null );
	const focusedDay = useRef( null );
	const names = dayNames( 'long' );

	const changeWeek = ( days, day ) => {
		focusedDay.current = box.current.contains(
			box.current.ownerDocument.activeElement
		)
			? day
			: null;
		setWeek( days );
	};

	// Removing a range removes the focused button: the keyboard goes on at that day, not at the top of the page.
	useEffect( () => {
		const page = box.current.ownerDocument;
		if ( focusedDay.current !== null && page.activeElement === page.body ) {
			page.getElementById(
				`${ ID }-day-${ focusedDay.current }`
			)?.focus();
		}
		focusedDay.current = null;
	}, [ week ] );

	const pickOwn = () => {
		setOwn( true );
		setWeek( ( prev ) => prev || startWeek( general ) );
	};

	const unreadable = own === null;

	const choice = ( key, label, checked, onChange, describedBy ) => (
		<label className="mhmtemzilo-hours__choice" htmlFor={ ID + key }>
			<input
				id={ ID + key }
				type="radio"
				name="mhmtemzilo_hours_choice"
				checked={ checked }
				aria-describedby={ describedBy }
				onChange={ onChange }
			/>
			{ label }
		</label>
	);

	const noDay = !! own && week.every( ( d ) => ! d.open );

	return (
		<fieldset ref={ box } className="mhmtemzilo-hours">
			{ ! unreadable && (
				<input
					type="hidden"
					name="_mhmappt_hours_json"
					value={ own ? JSON.stringify( weekToApi( week ) ) : '' }
				/>
			) }
			<legend>{ __( 'Working hours', 'mhm-temzilo' ) }</legend>
			{ choice(
				'-general',
				__( 'General working hours', 'mhm-temzilo' ),
				! own,
				() => setOwn( false ),
				unreadable ? `${ ID }-unreadable` : undefined
			) }
			{ choice(
				'-own',
				__( 'Own hours for this service', 'mhm-temzilo' ),
				!! own,
				pickOwn
			) }
			{ unreadable && (
				<p
					id={ `${ ID }-unreadable` }
					className="mhmtemzilo-hours__unreadable"
				>
					{ __(
						'The stored hours of this service could not be read, so the general working hours apply. Choose own hours to set them again.',
						'mhm-temzilo'
					) }
				</p>
			) }
			{ own ? (
				<div className="mhmtemzilo-hours__own">
					<p className="mhmtemzilo-muted">
						{ __(
							'This service can only be booked at the times below. Closed days apply here too; extra hours do not.',
							'mhm-temzilo'
						) }
					</p>
					<WeekEditor
						days={ week }
						names={ names }
						onChange={ changeWeek }
						idPrefix={ `${ ID }-day` }
						errors={ dayErrors( week, names ) }
						describedBy={ noDay ? `${ ID }-none` : undefined }
						detached
					/>
					{ noDay && (
						<p
							id={ `${ ID }-none` }
							className="mhmtemzilo-hours__none"
							role="alert"
						>
							{ __(
								'At least one day must be open.',
								'mhm-temzilo'
							) }
						</p>
					) }
				</div>
			) : (
				<p className="mhmtemzilo-muted">
					{ generalSummary( general ) }{ ' ' }
					{ /* A new tab: this one holds product changes that are not saved yet. */ }
					<NewTabLink href={ scheduleUrl }>
						{ __( 'Open working hours', 'mhm-temzilo' ) }
					</NewTabLink>
				</p>
			) }
		</fieldset>
	);
}
