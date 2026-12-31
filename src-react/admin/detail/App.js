/**
 * Appointment detail (spec §8, frame 7): details, change count + time to start (warning under 24 h), history
 * (`mhmappt_events`), completed / no-show / cancel through ConfirmButton, "Change time" on the shared SlotPicker with
 * the two boxes, and "Extend hold" for bank-transfer holds.
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import ConfirmButton from '../../../vendor/mhm/ui-core/src-react/components/ConfirmButton';
import DetailLayout from '../../../vendor/mhm/ui-core/src-react/components/DetailLayout';
import DetailList from '../../../vendor/mhm/ui-core/src-react/components/DetailList';
import Notice from '../../../vendor/mhm/ui-core/src-react/components/Notice';
import PageHeader from '../../../vendor/mhm/ui-core/src-react/components/PageHeader';
import Widget from '../../../vendor/mhm/ui-core/src-react/components/Widget';

import {
	ACTIVE,
	WARN_MINUTES,
	dayLabels,
	errorMessage,
	extendHold,
	getAppointment,
	pageData,
	paymentLabel,
	paymentTone,
	reschedule,
	setStatus,
	statusLabel,
	statusTone,
	timeRange,
	timeToStart,
} from '../shared/api';
import { detailPanels } from '../../extensions';
import SlotPicker from '../shared/SlotPicker';

/**
 * Formats a UTC instant in the site time zone ("9 Nov 21:40"); falls back to UTC when the zone is not IANA.
 *
 * @param {string} iso      Instant.
 * @param {string} timeZone Site time zone.
 * @return {string} Text.
 */
function dateTime( iso, timeZone ) {
	const date = new Date( iso );
	if ( Number.isNaN( date.getTime() ) ) {
		return String( iso || '' );
	}
	const options = {
		day: 'numeric',
		month: 'short',
		hour: '2-digit',
		minute: '2-digit',
		hourCycle: 'h23',
	};
	const lang =
		( typeof document !== 'undefined' && document.documentElement.lang ) ||
		undefined;
	try {
		return new Intl.DateTimeFormat( lang, { ...options, timeZone } ).format(
			date
		);
	} catch ( e ) {
		return `${ new Intl.DateTimeFormat( lang, {
			...options,
			timeZone: 'UTC',
		} ).format( date ) } UTC`;
	}
}

function eventText( event, timeZone ) {
	const d = event.data || {};
	switch ( event.type ) {
		case 'status': {
			const to = statusLabel( d.to );
			const text = d.from
				? `${ statusLabel( d.from ) } → ${ to }`
				: sprintf(
						/* translators: %s: status, e.g. "Held". */
						__( 'Created: %s', 'mhm-temzilo' ),
						to
					);
			if ( d.reason === 'customer' ) {
				return sprintf(
					/* translators: %s: status change, e.g. "Confirmed → Cancelled". */
					__( '%s (by the customer)', 'mhm-temzilo' ),
					text
				);
			}
			return d.reason === 'admin'
				? sprintf(
						/* translators: %s: status change, e.g. "Confirmed → Cancelled". */
						__( '%s (by an admin)', 'mhm-temzilo' ),
						text
					)
				: text;
		}
		case 'rescheduled': {
			const from = dateTime( d.from, timeZone );
			const to = dateTime( d.to, timeZone );
			const changed = d.counted
				? sprintf(
						/* translators: 1: old time, 2: new time. */
						__( 'Time changed: %1$s → %2$s', 'mhm-temzilo' ),
						from,
						to
					)
				: sprintf(
						/* translators: 1: old time, 2: new time. */
						__(
							'Time changed: %1$s → %2$s (not counted)',
							'mhm-temzilo'
						),
						from,
						to
					);
			return d.by === 'customer'
				? sprintf(
						/* translators: %s: time change, e.g. "Time changed: 10:00 → 11:00". */
						__( '%s (by the customer)', 'mhm-temzilo' ),
						changed
					)
				: changed;
		}
		case 'hold_extended':
			return sprintf(
				/* translators: 1: hours, 2: new end of the payment window. */
				__(
					'Payment window extended by %1$d h, until %2$s',
					'mhm-temzilo'
				),
				Number( d.hours || 0 ),
				dateTime( d.until, timeZone )
			);
		case 'mailed_confirmed':
			return d.quiet
				? __(
						'Added by a CSV import, no confirmation email sent',
						'mhm-temzilo'
					)
				: __(
						'Confirmation handled (shop email; customer email if enabled)',
						'mhm-temzilo'
					);
		case 'mailed_cancelled':
			return __(
				'Cancellation handled (customer email if enabled)',
				'mhm-temzilo'
			);
		case 'reminder_sent':
			return __( 'Reminder sent', 'mhm-temzilo' );
		case 'admin_cancelled_paid':
			return __(
				'The order was paid after an admin cancelled this appointment (conflict)',
				'mhm-temzilo'
			);
		case 'anonymised':
			return __(
				'Personal details removed (retention period ended or erasure request)',
				'mhm-temzilo'
			);
		default:
			return event.type;
	}
}

const actorText = ( actor ) =>
	actor === 'system'
		? __( 'system', 'mhm-temzilo' )
		: sprintf(
				/* translators: %s: user id. */
				__( 'user #%s', 'mhm-temzilo' ),
				actor
			);

export default function App( { id } ) {
	const data = pageData();
	const tz = data.timezone || 'UTC';
	const [ appt, setAppt ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ notice, setNotice ] = useState( null );
	const [ slot, setSlot ] = useState( null );
	const [ notify, setNotify ] = useState( true );
	const [ countChange, setCountChange ] = useState( true );
	const [ moving, setMoving ] = useState( false );
	const [ refreshKey, setRefreshKey ] = useState( 0 );
	const [ hours, setHours ] = useState( 24 );
	const [ extending, setExtending ] = useState( false );
	const [ statusNotify, setStatusNotify ] = useState( true );

	const load = useCallback(
		() =>
			getAppointment( id ).then(
				( r ) => {
					setAppt( r );
					setLoadError( '' );
				},
				( e ) => setLoadError( errorMessage( e ) )
			),
		[ id ]
	);

	useEffect( () => {
		if ( id ) {
			load();
		} else {
			setLoadError( __( 'No appointment selected.', 'mhm-temzilo' ) );
		}
	}, [ id, load ] );

	const back = {
		label: __( 'Appointments', 'mhm-temzilo' ),
		href: data.listUrl || '',
	};

	if ( ! appt ) {
		return (
			<div className="mhmtemzilo-detail">
				<PageHeader
					level={ 1 }
					title={ __( 'Appointment', 'mhm-temzilo' ) }
					back={ back }
				/>
				{ loadError ? (
					<Notice tone="danger">{ loadError }</Notice>
				) : (
					<p>{ __( 'Loading…', 'mhm-temzilo' ) }</p>
				) }
			</div>
		);
	}

	const day = dayLabels( appt.local_date );
	// A conflict (paid, slot not taken) can get a new time or be cancelled too (final review F3).
	const active = ACTIVE.includes( appt.status ) || appt.status === 'conflict';
	const underDay =
		appt.minutes_to_start > 0 && appt.minutes_to_start < WARN_MINUTES;

	const changeStatus = ( status, message ) =>
		setStatus( appt.id, status, statusNotify ).then(
			( r ) => {
				setAppt( r );
				setNotice( { tone: 'success', text: message } );
			},
			( e ) => {
				setNotice( { tone: 'danger', text: errorMessage( e ) } );
				if ( e && e.code === 'mhmtemzilo_invalid_state' ) {
					load();
				}
			}
		);

	const submitMove = () => {
		if ( ! slot || moving ) {
			return;
		}
		setMoving( true );
		reschedule( appt.id, {
			start: slot.start,
			countChange,
			notify,
			sequence: appt.sequence,
		} ).then(
			( r ) => {
				setMoving( false );
				setAppt( r );
				setSlot( null );
				setRefreshKey( ( k ) => k + 1 );
				setNotice( {
					tone: 'success',
					text: sprintf(
						/* translators: 1: day, 2: time range. */
						__( 'Time changed to %1$s, %2$s.', 'mhm-temzilo' ),
						dayLabels( r.local_date ).long,
						timeRange( r )
					),
				} );
			},
			( e ) => {
				setMoving( false );
				const code = e && e.code;
				setNotice( {
					tone: code === 'mhmtemzilo_busy' ? 'warning' : 'danger',
					text: errorMessage( e ),
				} );
				if ( code === 'mhmtemzilo_slot_taken' ) {
					setSlot( null );
					setRefreshKey( ( k ) => k + 1 );
				} else if (
					code === 'mhmtemzilo_stale' ||
					code === 'mhmtemzilo_invalid_state'
				) {
					setSlot( null );
					load().then( () => setRefreshKey( ( k ) => k + 1 ) );
				}
			}
		);
	};

	const submitExtend = () => {
		if ( extending ) {
			return;
		}
		setExtending( true );
		extendHold( appt.id, hours ).then(
			( r ) => {
				setExtending( false );
				setNotice( {
					tone: 'success',
					text: sprintf(
						/* translators: %s: new end of the payment window. */
						__(
							'Payment window extended until %s.',
							'mhm-temzilo'
						),
						dateTime( r.hold_expires_at, tz )
					),
				} );
				load();
			},
			( e ) => {
				setExtending( false );
				setNotice( { tone: 'danger', text: errorMessage( e ) } );
			}
		);
	};

	// v1 shows usage only; no limit is shown or enforced (spec §6).
	const changes = sprintf(
		/* translators: %d: number of time changes counted for this appointment. */
		_n(
			'%d change used',
			'%d changes used',
			appt.reschedule_count,
			'mhm-temzilo'
		),
		appt.reschedule_count
	);
	const left = underDay
		? sprintf(
				/* translators: %s: time left, e.g. "5 h 20 min". */
				__( '%s (under 24 hours)', 'mhm-temzilo' ),
				timeToStart( appt.minutes_to_start )
			)
		: timeToStart( appt.minutes_to_start );

	const contact = [ appt.customer.email, appt.customer.phone ]
		.filter( Boolean )
		.join( ' · ' );
	const orderValue = appt.order ? (
		<>
			{ appt.order.url ? (
				<a href={ appt.order.url }>#{ appt.order.id }</a>
			) : (
				`#${ appt.order.id }`
			) }
			{ ` · ${ paymentLabel( appt.payment_state ) }` }
		</>
	) : (
		sprintf(
			/* translators: %s: payment state, e.g. "Manual". */
			__( 'No order · %s', 'mhm-temzilo' ),
			paymentLabel( appt.payment_state )
		)
	);

	const canComplete = [ 'confirmed', 'no_show' ].includes( appt.status );
	const canNoShow = [ 'confirmed', 'completed' ].includes( appt.status );
	// The server refuses completed / no-show before the start (409); the buttons say so up front.
	const notStarted = appt.minutes_to_start >= 0;
	const canExtend =
		appt.status === 'held' && appt.payment_state === 'awaiting_transfer';

	const notifyBox = (
		<p className="mhmtemzilo-check">
			<input
				id="mhmtemzilo-status-notify"
				type="checkbox"
				checked={ statusNotify }
				onChange={ ( e ) => setStatusNotify( e.target.checked ) }
			/>
			<label htmlFor="mhmtemzilo-status-notify">
				{ __( 'Email the customer', 'mhm-temzilo' ) }
			</label>
		</p>
	);

	return (
		<div className="mhmtemzilo-detail">
			<PageHeader
				level={ 1 }
				back={ back }
				title={ sprintf(
					/* translators: 1: day, e.g. "Thursday, 12 November", 2: time range. */
					__( 'Appointment: %1$s, %2$s', 'mhm-temzilo' ),
					day.long,
					timeRange( appt )
				) }
				badge={ {
					text: statusLabel( appt.status ),
					tone: statusTone( appt.status ),
				} }
				badges={ [
					{
						text: paymentLabel( appt.payment_state ),
						tone: paymentTone( appt.payment_state ),
					},
				] }
			/>

			{ notice && (
				<Notice
					tone={ notice.tone }
					onDismiss={ () => setNotice( null ) }
					dismissLabel={ __( 'Dismiss this notice.', 'mhm-temzilo' ) }
				>
					{ notice.text }
				</Notice>
			) }

			{ appt.refund_hint && appt.refund_hint.text && (
				<Notice tone="info">
					{ appt.refund_hint.text }
					{ appt.order && appt.order.url && (
						<>
							{ ' ' }
							<a href={ appt.order.url }>
								{ __( 'Open the order', 'mhm-temzilo' ) }
							</a>
						</>
					) }
				</Notice>
			) }

			<DetailLayout
				asideLabel={ __( 'Change time', 'mhm-temzilo' ) }
				aside={
					active || canExtend ? (
						<>
							{ active && (
								<div id="reschedule">
									<Widget
										title={ __(
											'Change time',
											'mhm-temzilo'
										) }
										subtitle={ __(
											'The new time is locked first, then the old one is released; nobody can take it in between.',
											'mhm-temzilo'
										) }
									>
										<SlotPicker
											exclude={ appt.id }
											product={ appt.product.id }
											today={ data.today }
											current={
												// A conflict holds no time: its own time can be picked when it is free.
												appt.status === 'conflict'
													? ''
													: appt.starts_at
											}
											value={ slot }
											onChange={ setSlot }
											refreshKey={ refreshKey }
										/>
										<p className="mhmtemzilo-check">
											<input
												id="mhmtemzilo-move-notify"
												type="checkbox"
												checked={ notify }
												onChange={ ( e ) =>
													setNotify(
														e.target.checked
													)
												}
											/>
											<label htmlFor="mhmtemzilo-move-notify">
												{ __(
													'Email the new time to the customer',
													'mhm-temzilo'
												) }
											</label>
										</p>
										<p className="mhmtemzilo-check">
											<input
												id="mhmtemzilo-move-count"
												type="checkbox"
												checked={ countChange }
												onChange={ ( e ) =>
													setCountChange(
														e.target.checked
													)
												}
											/>
											<label htmlFor="mhmtemzilo-move-count">
												{ __(
													'Count this as a change (the customer asked)',
													'mhm-temzilo'
												) }
											</label>
										</p>
										<div className="mhmtemzilo-detail__move">
											<p>
												{ slot ? (
													<>
														{ __(
															'New:',
															'mhm-temzilo'
														) }{ ' ' }
														<strong>
															{ `${
																dayLabels(
																	slot.day
																).long
															}, ${
																slot.label
															}` }
														</strong>
													</>
												) : (
													__(
														'Pick a new day and time.',
														'mhm-temzilo'
													)
												) }
											</p>
											<button
												type="button"
												className="button button-primary"
												aria-disabled={
													! slot || moving
														? 'true'
														: undefined
												}
												onClick={ submitMove }
											>
												{ moving
													? __(
															'Changing…',
															'mhm-temzilo'
														)
													: __(
															'Change time',
															'mhm-temzilo'
														) }
											</button>
										</div>
									</Widget>
								</div>
							) }

							{ canExtend && (
								<Widget
									title={ __(
										'Bank transfer hold',
										'mhm-temzilo'
									) }
								>
									<p>
										{ appt.hold_expires_at
											? sprintf(
													/* translators: %s: end of the payment window. */
													__(
														'The time is held until %s while the transfer is awaited.',
														'mhm-temzilo'
													),
													dateTime(
														appt.hold_expires_at,
														tz
													)
												)
											: __(
													'The time is held while the transfer is awaited.',
													'mhm-temzilo'
												) }
									</p>
									<div className="mhmtemzilo-detail__extend">
										<label htmlFor="mhmtemzilo-extend-hours">
											{ __(
												'Extend by (hours)',
												'mhm-temzilo'
											) }
										</label>
										<input
											id="mhmtemzilo-extend-hours"
											type="number"
											min={ 1 }
											max={ 168 }
											value={ hours }
											onChange={ ( e ) =>
												setHours(
													Math.min(
														168,
														Math.max(
															1,
															Number(
																e.target.value
															) || 1
														)
													)
												)
											}
										/>
										<button
											type="button"
											className="button"
											aria-disabled={
												extending ? 'true' : undefined
											}
											onClick={ submitExtend }
										>
											{ __(
												'Extend hold',
												'mhm-temzilo'
											) }
										</button>
									</div>
								</Widget>
							) }
						</>
					) : null
				}
			>
				<Widget title={ __( 'Details', 'mhm-temzilo' ) }>
					<DetailList
						layout="inline"
						emptyText="—"
						items={ [
							{
								label: __( 'Customer', 'mhm-temzilo' ),
								value: appt.customer.name,
							},
							{
								label: __( 'Email / phone', 'mhm-temzilo' ),
								value: contact,
							},
							{
								label: __( 'Service', 'mhm-temzilo' ),
								value: appt.product.name,
							},
							{
								label: __( 'Location', 'mhm-temzilo' ),
								value: appt.location,
							},
							{
								label: __( 'Order', 'mhm-temzilo' ),
								value: orderValue,
							},
							{
								label: __( 'Changes', 'mhm-temzilo' ),
								value: changes,
							},
							{
								label: __( 'Time to start', 'mhm-temzilo' ),
								value: left,
								tone: underDay ? 'warning' : undefined,
							},
						] }
					/>

					{ Array.isArray( appt.answers ) &&
						appt.answers.length > 0 && (
							<>
								<h3
									className="mhmtemzilo-detail__subhead"
									id="mhmtemzilo-answers"
								>
									{ __( 'Customer answers', 'mhm-temzilo' ) }
								</h3>
								<dl
									className="mhmtemzilo-answers"
									aria-labelledby="mhmtemzilo-answers"
								>
									{ appt.answers.map( ( a, i ) => (
										<div key={ `${ a.label }-${ i }` }>
											<dt>{ a.label }</dt>
											<dd>{ a.value }</dd>
										</div>
									) ) }
								</dl>
							</>
						) }

					<h3
						className="mhmtemzilo-detail__subhead"
						id="mhmtemzilo-history"
					>
						{ __( 'History', 'mhm-temzilo' ) }
					</h3>
					{ appt.events.length ? (
						<ol
							className="mhmtemzilo-history"
							aria-labelledby="mhmtemzilo-history"
						>
							{ appt.events.map( ( ev, i ) => (
								<li key={ `${ ev.created_at }-${ i }` }>
									{ dateTime( ev.created_at, tz ) } —{ ' ' }
									{ eventText( ev, tz ) }{ ' ' }
									<span className="mhmtemzilo-muted">
										({ actorText( ev.actor ) })
									</span>
								</li>
							) ) }
						</ol>
					) : (
						<p className="mhmtemzilo-muted">
							{ __( 'No history yet.', 'mhm-temzilo' ) }
						</p>
					) }

					{ detailPanels( appt ).map( ( panel ) => (
						<div
							className="mhmtemzilo-detail__panel"
							key={ panel.id }
						>
							<h3 className="mhmtemzilo-detail__subhead">
								{ panel.title }
							</h3>
							{ 'string' === typeof panel.content ? (
								<p>{ panel.content }</p>
							) : (
								panel.content
							) }
						</div>
					) ) }

					{ ( canComplete || canNoShow || active ) && (
						<div className="mhmtemzilo-detail__actions">
							{ ( canComplete || canNoShow ) && notStarted && (
								<p
									id="mhmtemzilo-status-early"
									className="mhmtemzilo-muted"
								>
									{ __(
										'You can mark this appointment completed or no-show once it has started.',
										'mhm-temzilo'
									) }
								</p>
							) }
							{ canComplete && (
								<ConfirmButton
									variant="primary"
									disabled={ notStarted }
									describedBy={
										notStarted
											? 'mhmtemzilo-status-early'
											: undefined
									}
									label={ __(
										'Mark completed',
										'mhm-temzilo'
									) }
									confirmText={ __(
										'Mark this appointment as completed?',
										'mhm-temzilo'
									) }
									confirmLabel={ __(
										'Yes, mark completed',
										'mhm-temzilo'
									) }
									cancelLabel={ __( 'Back', 'mhm-temzilo' ) }
									busyText={ __( 'Saving…', 'mhm-temzilo' ) }
									onConfirm={ () =>
										changeStatus(
											'completed',
											__(
												'Status updated.',
												'mhm-temzilo'
											)
										)
									}
								/>
							) }
							{ canNoShow && (
								<ConfirmButton
									variant="secondary"
									disabled={ notStarted }
									describedBy={
										notStarted
											? 'mhmtemzilo-status-early'
											: undefined
									}
									label={ __(
										'Mark no-show',
										'mhm-temzilo'
									) }
									confirmText={ __(
										'Mark that the customer did not come?',
										'mhm-temzilo'
									) }
									confirmLabel={ __(
										'Yes, mark no-show',
										'mhm-temzilo'
									) }
									cancelLabel={ __( 'Back', 'mhm-temzilo' ) }
									busyText={ __( 'Saving…', 'mhm-temzilo' ) }
									onConfirm={ () =>
										changeStatus(
											'no_show',
											__(
												'Status updated.',
												'mhm-temzilo'
											)
										)
									}
								/>
							) }
							{ active && (
								<ConfirmButton
									variant="danger"
									label={ __(
										'Cancel appointment…',
										'mhm-temzilo'
									) }
									confirmText={
										// A conflict holds no time (another booking has it), so nothing becomes free.
										appt.status === 'conflict'
											? __(
													'Cancel this appointment? It holds no time, so no time becomes free; the order is not changed.',
													'mhm-temzilo'
												)
											: __(
													'Cancel this appointment? The time becomes free again; the order is not changed.',
													'mhm-temzilo'
												)
									}
									confirmLabel={ __(
										'Cancel appointment',
										'mhm-temzilo'
									) }
									cancelLabel={ __( 'Keep', 'mhm-temzilo' ) }
									busyText={ __(
										'Cancelling…',
										'mhm-temzilo'
									) }
									onConfirm={ () =>
										changeStatus(
											'cancelled',
											__(
												'Appointment cancelled.',
												'mhm-temzilo'
											)
										)
									}
								>
									{ notifyBox }
								</ConfirmButton>
							) }
						</div>
					) }
				</Widget>
			</DetailLayout>
		</div>
	);
}
