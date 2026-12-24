/**
 * Working hours (spec §8, frame 8): weekly ranges per day, exceptions (closed and extra open), booking rules.
 *
 * Saving checks the week and the rules first (overlap, 15-minute step), then sends PUT /schedule with all 7 days and
 * PUT /rules with the booking-rule fields only. A change that leaves booked appointments outside the open hours is
 * not blocked (§8): the server reports `affected` and the screen says the appointments are kept.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import Button from '../../../vendor/mhm/ui-core/src-react/components/Button';
import Notice from '../../../vendor/mhm/ui-core/src-react/components/Notice';
import PageHeader from '../../../vendor/mhm/ui-core/src-react/components/PageHeader';
import StatusBadge from '../../../vendor/mhm/ui-core/src-react/components/StatusBadge';
import Widget from '../../../vendor/mhm/ui-core/src-react/components/Widget';

import {
	addDays,
	addException,
	dayLabels,
	deleteException,
	errorMessage,
	getRules,
	getSchedule,
	listExceptions,
	pageData,
	saveRules,
	saveSchedule,
} from '../shared/api';
import { daysSummary, weekFromApi, weekToApi } from '../shared/hours';
import { rulesError, toMinutes, weekError } from '../shared/validate';
import WeekEditor from '../shared/WeekEditor';

/** A known Monday: day names come from Intl in the page language (0 = Monday, as the API). */
const MONDAY = '2026-11-16';
const DURATIONS = [ 15, 30, 45, 60, 75, 90, 120 ];
const RULE_KEYS = [
	'durationDefault',
	'leadHours',
	'horizonDays',
	'bufferMin',
	'bankHoldHours',
	'cardHoldMin',
	'reminderOn',
	'reminderHours',
];

function dayNames() {
	const lang =
		( typeof document !== 'undefined' && document.documentElement.lang ) ||
		undefined;
	return [ 0, 1, 2, 3, 4, 5, 6 ].map( ( i ) => {
		const [ y, m, d ] = addDays( MONDAY, i ).split( '-' ).map( Number );
		const date = new Date( Date.UTC( y, m - 1, d, 12 ) );
		try {
			return new Intl.DateTimeFormat( lang, {
				weekday: 'long',
				timeZone: 'UTC',
			} ).format( date );
		} catch ( e ) {
			return new Intl.DateTimeFormat( undefined, {
				weekday: 'long',
				timeZone: 'UTC',
			} ).format( date );
		}
	} );
}

/**
 * The warning shown after any change that leaves booked appointments outside the open hours.
 *
 * @param {number} count   Affected appointments.
 * @param {string} listUrl Appointments list.
 * @return {Object} Notice.
 */
function keptNotice( count, listUrl ) {
	return {
		tone: 'warning',
		text: (
			<>
				{ sprintf(
					/* translators: %d: number of appointments. */
					_n(
						'%d booked appointment (confirmed or awaiting payment) is now outside the new schedule. The appointment is kept; contact the customer if it should move.',
						'%d booked appointments (confirmed or awaiting payment) are now outside the new schedule. The appointments are kept; contact the customers if they should move.',
						count,
						'mhm-temzilo'
					),
					count
				) }{ ' ' }
				<a href={ `${ listUrl || '' }&tab=upcoming` }>
					{ __( 'Review upcoming appointments', 'mhm-temzilo' ) }
				</a>
			</>
		),
	};
}

function exceptionWhen( item ) {
	const day = dayLabels( item.date ).long;
	if ( ! item.from_time || ! item.to_time ) {
		return sprintf(
			/* translators: %s: date. */
			__( '%s · all day', 'mhm-temzilo' ),
			day
		);
	}
	return sprintf(
		/* translators: 1: date, 2: start time, 3: end time. */
		__( '%1$s · %2$s–%3$s', 'mhm-temzilo' ),
		day,
		item.from_time,
		item.to_time
	);
}

const EMPTY_FORM = {
	type: 'closed',
	date: '',
	allDay: false,
	from: '',
	to: '',
	note: '',
};

export default function App() {
	const data = pageData();
	const names = dayNames();
	const [ days, setDays ] = useState( null );
	const [ services, setServices ] = useState( [] );
	const [ rules, setRules ] = useState( null );
	const [ exceptions, setExceptions ] = useState( [] );
	const [ loadError, setLoadError ] = useState( '' );
	const [ notices, setNotices ] = useState( [] );
	const [ saving, setSaving ] = useState( false );
	const [ form, setForm ] = useState( null );
	const [ formError, setFormError ] = useState( '' );

	useEffect( () => {
		let alive = true;
		Promise.all( [ getSchedule(), getRules(), listExceptions() ] ).then(
			( [ schedule, loaded, exc ] ) => {
				if ( ! alive ) {
					return;
				}
				setDays( weekFromApi( schedule.days || [] ) );
				setServices( schedule.services || [] );
				const picked = {};
				RULE_KEYS.forEach( ( k ) => ( picked[ k ] = loaded[ k ] ) );
				setRules( picked );
				setExceptions( exc.items || [] );
			},
			( e ) => alive && setLoadError( errorMessage( e ) )
		);
		return () => {
			alive = false;
		};
	}, [] );

	const setRule = ( key, value ) =>
		setRules( ( prev ) => ( { ...prev, [ key ]: value } ) );

	const save = () => {
		const problem = weekError( days, names ) || rulesError( rules );
		if ( problem ) {
			setNotices( [ { tone: 'danger', text: problem } ] );
			return;
		}
		setSaving( true );
		const fields = {};
		RULE_KEYS.forEach( ( k ) => {
			fields[ k ] =
				k === 'reminderOn' ? !! rules[ k ] : Number( rules[ k ] );
		} );
		let affected = 0;
		let scheduleSaved = false;
		saveSchedule( weekToApi( days ) )
			.then( ( r ) => {
				scheduleSaved = true;
				setServices( r.services || [] );
				affected = Number(
					r.affected ?? ( r.outside_hours || [] ).length
				);
				return saveRules( fields );
			} )
			.then(
				() => {
					const next = [
						{
							tone: 'success',
							text: __( 'Changes saved.', 'mhm-temzilo' ),
						},
					];
					if ( affected > 0 ) {
						next.push( keptNotice( affected, data.listUrl ) );
					}
					setNotices( next );
				},
				( e ) => {
					if ( ! scheduleSaved ) {
						setNotices( [
							{ tone: 'danger', text: errorMessage( e ) },
						] );
						return;
					}
					// The hours are already saved: say so, and keep the warning about appointments outside them.
					const next = [
						{
							tone: 'danger',
							text: sprintf(
								/* translators: %s: error message. */
								__(
									'Working hours saved, but the booking rules were not: %s',
									'mhm-temzilo'
								),
								errorMessage( e )
							),
						},
					];
					if ( affected > 0 ) {
						next.push( keptNotice( affected, data.listUrl ) );
					}
					setNotices( next );
				}
			)
			.finally( () => setSaving( false ) );
	};

	const afterException = ( text, outside ) => {
		const next = [ { tone: 'success', text } ];
		if ( outside.length > 0 ) {
			next.push( keptNotice( outside.length, data.listUrl ) );
		}
		setNotices( next );
	};

	const submitException = () => {
		if ( ! form.date ) {
			setFormError( __( 'Pick a date.', 'mhm-temzilo' ) );
			return;
		}
		const timed = form.type === 'open' || ! form.allDay;
		if ( timed ) {
			const from = toMinutes( form.from );
			const to = toMinutes( form.to );
			if ( from === null || to === null || from >= to ) {
				setFormError(
					form.type === 'open'
						? __(
								'Enter the extra opening hours: a start and a later end, on a 15-minute step.',
								'mhm-temzilo'
							)
						: __(
								'Enter a start and a later end on a 15-minute step, or tick "All day".',
								'mhm-temzilo'
							)
				);
				return;
			}
		}
		setFormError( '' );
		addException( {
			date: form.date,
			type: form.type,
			from: timed ? form.from : '',
			to: timed ? form.to : '',
			note: form.note,
		} ).then(
			( row ) => {
				const { outside_hours: outside = [], ...item } = row;
				setExceptions( ( prev ) =>
					[ ...prev, item ].sort(
						( a, b ) =>
							a.date.localeCompare( b.date ) ||
							String( a.from_time || '' ).localeCompare(
								String( b.from_time || '' )
							)
					)
				);
				setForm( null );
				afterException(
					__( 'Exception added.', 'mhm-temzilo' ),
					outside
				);
			},
			( e ) => setFormError( errorMessage( e ) )
		);
	};

	const removeException = ( item ) =>
		deleteException( item.id ).then(
			( r ) => {
				setExceptions( ( prev ) =>
					prev.filter( ( x ) => x.id !== item.id )
				);
				afterException(
					__( 'Exception deleted.', 'mhm-temzilo' ),
					r.outside_hours || []
				);
			},
			( e ) =>
				setNotices( [ { tone: 'danger', text: errorMessage( e ) } ] )
		);

	if ( loadError ) {
		return (
			<div className="mhmtemzilo-schedule">
				<PageHeader
					level={ 1 }
					title={ __( 'Working hours', 'mhm-temzilo' ) }
				/>
				<Notice tone="danger">{ loadError }</Notice>
			</div>
		);
	}
	if ( ! days || ! rules ) {
		return (
			<div className="mhmtemzilo-schedule">
				<PageHeader
					level={ 1 }
					title={ __( 'Working hours', 'mhm-temzilo' ) }
				/>
				<p className="mhmtemzilo-muted">
					{ __( 'Loading…', 'mhm-temzilo' ) }
				</p>
			</div>
		);
	}

	const numberField = ( key, label, unit, help, extra = {} ) => (
		<div className="mhmtemzilo-rule">
			<label
				className="mhmtemzilo-rule__label"
				htmlFor={ `mhmtemzilo-${ key }` }
			>
				{ label }
			</label>
			<div className="mhmtemzilo-rule__control">
				<input
					id={ `mhmtemzilo-${ key }` }
					type="number"
					inputMode="numeric"
					min="0"
					value={ rules[ key ] }
					onChange={ ( e ) => setRule( key, e.target.value ) }
					{ ...extra }
				/>
				<span className="mhmtemzilo-muted">{ unit }</span>
			</div>
			{ help && <p className="mhmtemzilo-rule__help">{ help }</p> }
		</div>
	);

	const durations = DURATIONS.includes( Number( rules.durationDefault ) )
		? DURATIONS
		: [ ...DURATIONS, Number( rules.durationDefault ) ].sort(
				( a, b ) => a - b
			);

	return (
		<div className="mhmtemzilo-schedule">
			<PageHeader
				level={ 1 }
				title={ __( 'Working hours', 'mhm-temzilo' ) }
			/>

			{ notices.map( ( n, i ) => (
				<Notice
					key={ i }
					tone={ n.tone }
					onDismiss={ () =>
						setNotices( ( prev ) =>
							prev.filter( ( x, j ) => j !== i )
						)
					}
					dismissLabel={ __( 'Dismiss this notice.', 'mhm-temzilo' ) }
				>
					{ n.text }
				</Notice>
			) ) }

			<div className="mhmtemzilo-schedule__grid">
				<div className="mhmtemzilo-schedule__main">
					<Widget
						level={ 2 }
						title={ __( 'Weekly schedule', 'mhm-temzilo' ) }
					>
						<p className="mhmtemzilo-widget-intro">
							{ __(
								'One or more ranges per day. A gap between ranges is a break.',
								'mhm-temzilo'
							) }
						</p>
						<WeekEditor
							days={ days }
							names={ names }
							onChange={ setDays }
							idPrefix="mhmtemzilo-day"
						/>
					</Widget>
					{ services.length > 0 && (
						<Widget
							level={ 2 }
							title={ __(
								'Services with their own hours',
								'mhm-temzilo'
							) }
						>
							<p className="mhmtemzilo-widget-intro">
								{ __(
									"The weekly schedule above does not affect these services. Change their hours on the product's Temzilo tab.",
									'mhm-temzilo'
								) }
							</p>
							<ul className="mhmtemzilo-services">
								{ services.map( ( s ) => (
									<li key={ s.id }>
										{ s.edit_url ? (
											<a href={ s.edit_url }>
												{ s.name }
											</a>
										) : (
											<span>{ s.name }</span>
										) }
										<span className="mhmtemzilo-services__days">
											{ daysSummary( s.days, names ) ||
												__( 'Closed', 'mhm-temzilo' ) }
										</span>
									</li>
								) ) }
							</ul>
						</Widget>
					) }
				</div>

				<div className="mhmtemzilo-schedule__aside">
					<Widget
						level={ 2 }
						title={ __(
							'Closed days and extra hours',
							'mhm-temzilo'
						) }
					>
						<p className="mhmtemzilo-widget-intro">
							{ __(
								'Close a holiday, a day off or a few hours, or open extra hours on one date.',
								'mhm-temzilo'
							) }{ ' ' }
							{ __(
								'Closed days apply to every service; extra hours do not apply to services with their own hours.',
								'mhm-temzilo'
							) }
						</p>
						{ exceptions.length > 0 ? (
							<ul
								className="mhmtemzilo-exceptions"
								aria-label={ __( 'Exceptions', 'mhm-temzilo' ) }
							>
								{ exceptions.map( ( item ) => (
									<li
										key={ item.id }
										className="mhmtemzilo-exception"
									>
										<span className="mhmtemzilo-exception__when">
											{ exceptionWhen( item ) }
											{ item.note && (
												<span className="mhmtemzilo-muted">
													{ ` (${ item.note })` }
												</span>
											) }
										</span>
										<StatusBadge
											tone={
												item.type === 'open'
													? 'success'
													: 'neutral'
											}
										>
											{ item.type === 'open'
												? __(
														'Extra open',
														'mhm-temzilo'
													)
												: __(
														'Closed',
														'mhm-temzilo'
													) }
										</StatusBadge>
										<button
											type="button"
											className="button-link button-link-delete mhmtemzilo-exception__delete"
											aria-label={ sprintf(
												/* translators: %s: exception date and time. */
												__(
													'Delete %s',
													'mhm-temzilo'
												),
												exceptionWhen( item )
											) }
											onClick={ () =>
												removeException( item )
											}
										>
											{ __( 'Delete', 'mhm-temzilo' ) }
										</button>
									</li>
								) ) }
							</ul>
						) : (
							<ul
								className="mhmtemzilo-exceptions"
								aria-label={ __( 'Exceptions', 'mhm-temzilo' ) }
							>
								<li className="mhmtemzilo-muted mhmtemzilo-exception">
									{ __(
										'No closed days or extra hours yet.',
										'mhm-temzilo'
									) }
								</li>
							</ul>
						) }

						{ form ? (
							<div className="mhmtemzilo-exception-form">
								<div className="mhmtemzilo-exception-form__fields">
									<p className="mhmtemzilo-field">
										<label htmlFor="mhmtemzilo-exc-type">
											{ __( 'Type', 'mhm-temzilo' ) }
										</label>
										<select
											id="mhmtemzilo-exc-type"
											value={ form.type }
											onChange={ ( e ) =>
												setForm( {
													...form,
													type: e.target.value,
												} )
											}
										>
											<option value="closed">
												{ __(
													'Closed',
													'mhm-temzilo'
												) }
											</option>
											<option value="open">
												{ __(
													'Extra open hours',
													'mhm-temzilo'
												) }
											</option>
										</select>
									</p>
									<p className="mhmtemzilo-field">
										<label htmlFor="mhmtemzilo-exc-date">
											{ __( 'Date', 'mhm-temzilo' ) }
										</label>
										<input
											id="mhmtemzilo-exc-date"
											type="date"
											min={ data.today }
											value={ form.date }
											onChange={ ( e ) =>
												setForm( {
													...form,
													date: e.target.value,
												} )
											}
										/>
									</p>
									{ ( form.type === 'open' ||
										! form.allDay ) && (
										<>
											<p className="mhmtemzilo-field">
												<label htmlFor="mhmtemzilo-exc-from">
													{ __(
														'From',
														'mhm-temzilo'
													) }
												</label>
												<input
													id="mhmtemzilo-exc-from"
													type="time"
													step="900"
													value={ form.from }
													onChange={ ( e ) =>
														setForm( {
															...form,
															from: e.target
																.value,
														} )
													}
												/>
											</p>
											<p className="mhmtemzilo-field">
												<label htmlFor="mhmtemzilo-exc-to">
													{ __(
														'To',
														'mhm-temzilo'
													) }
												</label>
												<input
													id="mhmtemzilo-exc-to"
													type="time"
													step="900"
													value={ form.to }
													onChange={ ( e ) =>
														setForm( {
															...form,
															to: e.target.value,
														} )
													}
												/>
											</p>
										</>
									) }
									<p className="mhmtemzilo-field">
										<label htmlFor="mhmtemzilo-exc-note">
											{ __(
												'Note (optional)',
												'mhm-temzilo'
											) }
										</label>
										<input
											id="mhmtemzilo-exc-note"
											type="text"
											maxLength="255"
											value={ form.note }
											onChange={ ( e ) =>
												setForm( {
													...form,
													note: e.target.value,
												} )
											}
										/>
									</p>
								</div>
								{ form.type === 'closed' && (
									<p className="mhmtemzilo-check">
										<input
											id="mhmtemzilo-exc-allday"
											type="checkbox"
											checked={ form.allDay }
											onChange={ ( e ) =>
												setForm( {
													...form,
													allDay: e.target.checked,
												} )
											}
										/>
										<label htmlFor="mhmtemzilo-exc-allday">
											{ __( 'All day', 'mhm-temzilo' ) }
										</label>
									</p>
								) }
								{ formError && (
									<Notice tone="danger">{ formError }</Notice>
								) }
								<div className="mhmtemzilo-exception-form__actions">
									<Button
										variant="primary"
										onClick={ submitException }
									>
										{ __( 'Add', 'mhm-temzilo' ) }
									</Button>
									<Button
										variant="plain"
										onClick={ () => {
											setForm( null );
											setFormError( '' );
										} }
									>
										{ __( 'Cancel', 'mhm-temzilo' ) }
									</Button>
								</div>
							</div>
						) : (
							<p className="mhmtemzilo-exceptions__add">
								<Button
									variant="secondary"
									onClick={ () =>
										setForm( { ...EMPTY_FORM } )
									}
								>
									{ __(
										'+ Add closed or extra open time',
										'mhm-temzilo'
									) }
								</Button>
							</p>
						) }
					</Widget>
					<Widget
						level={ 2 }
						title={ __( 'Booking rules', 'mhm-temzilo' ) }
					>
						<div className="mhmtemzilo-rule">
							<label
								className="mhmtemzilo-rule__label"
								htmlFor="mhmtemzilo-durationDefault"
							>
								{ __( 'Appointment length', 'mhm-temzilo' ) }
							</label>
							<div className="mhmtemzilo-rule__control">
								<select
									id="mhmtemzilo-durationDefault"
									value={ String( rules.durationDefault ) }
									onChange={ ( e ) =>
										setRule(
											'durationDefault',
											e.target.value
										)
									}
								>
									{ durations.map( ( m ) => (
										<option key={ m } value={ String( m ) }>
											{ sprintf(
												/* translators: %d: minutes. */
												__(
													'%d minutes',
													'mhm-temzilo'
												),
												m
											) }
										</option>
									) ) }
								</select>
							</div>
							<p className="mhmtemzilo-rule__help">
								{ __(
									'A product can set its own length on its Temzilo tab.',
									'mhm-temzilo'
								) }{ ' ' }
								{ __(
									"Number of hours per order and pricing are set on each product's Temzilo tab.",
									'mhm-temzilo'
								) }
							</p>
						</div>
						{ numberField(
							'leadHours',
							__( 'Earliest booking', 'mhm-temzilo' ),
							__( 'hours ahead', 'mhm-temzilo' )
						) }
						{ numberField(
							'horizonDays',
							__( 'Latest booking', 'mhm-temzilo' ),
							__( 'days ahead', 'mhm-temzilo' ),
							null,
							{ min: '1', max: '62' }
						) }
						{ numberField(
							'bufferMin',
							__( 'Break between appointments', 'mhm-temzilo' ),
							__( 'minutes', 'mhm-temzilo' ),
							null,
							{ step: '15' }
						) }
						{ numberField(
							'bankHoldHours',
							__(
								'Payment time for bank transfers',
								'mhm-temzilo'
							),
							__( 'hours', 'mhm-temzilo' ),
							__(
								'When it runs out, the order is cancelled and the time opens again.',
								'mhm-temzilo'
							),
							{ min: '1' }
						) }
						{ numberField(
							'cardHoldMin',
							__( 'Hold time for card payments', 'mhm-temzilo' ),
							__( 'minutes', 'mhm-temzilo' ),
							__(
								"If the payment does not arrive in this time, the time opens again (keep it longer than the payment provider's own time limit). The order itself is not cancelled.",
								'mhm-temzilo'
							),
							{ min: '15' }
						) }
						<div className="mhmtemzilo-rule mhmtemzilo-rule--reminder">
							<p className="mhmtemzilo-check">
								<input
									id="mhmtemzilo-reminderOn"
									type="checkbox"
									checked={ !! rules.reminderOn }
									onChange={ ( e ) =>
										setRule(
											'reminderOn',
											e.target.checked
										)
									}
								/>
								<label htmlFor="mhmtemzilo-reminderOn">
									{ __(
										'Send a reminder email before the appointment',
										'mhm-temzilo'
									) }
								</label>
							</p>
							<div className="mhmtemzilo-rule__control">
								<input
									id="mhmtemzilo-reminderHours"
									type="number"
									inputMode="numeric"
									min="1"
									aria-label={ __(
										'Reminder: hours before the appointment',
										'mhm-temzilo'
									) }
									value={ rules.reminderHours }
									disabled={ ! rules.reminderOn }
									onChange={ ( e ) =>
										setRule(
											'reminderHours',
											e.target.value
										)
									}
								/>
								<span className="mhmtemzilo-muted">
									{ __( 'hours before', 'mhm-temzilo' ) }
								</span>
							</div>
						</div>
					</Widget>
				</div>
			</div>

			<div className="mhmtemzilo-schedule__footer">
				<Button
					variant="primary"
					onClick={ save }
					disabled={ saving }
					aria-busy={ saving ? 'true' : undefined }
				>
					{ __( 'Save changes', 'mhm-temzilo' ) }
				</Button>
				<p className="mhmtemzilo-muted">
					{ sprintf(
						/* translators: %s: site time zone label. */
						__(
							'Time zone: %s (Settings → General). Temzilo releases expired holds itself.',
							'mhm-temzilo'
						),
						data.tzLabel || data.timezone || ''
					) }
				</p>
			</div>
		</div>
	);
}
