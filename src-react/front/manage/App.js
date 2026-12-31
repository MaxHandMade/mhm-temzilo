/**
 * "Change time" / "Cancel appointment" for one appointment card (spec §3.2.5).
 * Members act with the session (nonce middleware set in index.js); guests with the `auth` token from the e-mailed link,
 * or ask for a new link with the order key.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import DayStrip from '../../checkout/DayStrip';
import TimeGrid from '../../checkout/TimeGrid';
import { dayParts } from '../../checkout/api';
import {
	cancelBooking,
	fetchSlots,
	requestLink,
	rescheduleBooking,
} from './api';
import { patchCard } from './card';
import Dialog from './Dialog';

const EXPIRED = () =>
	__(
		'This link has expired or is not valid. Request a new one.',
		'mhm-temzilo'
	);
const CONTACT = () =>
	__(
		'Changes are no longer possible online. Please contact the shop.',
		'mhm-temzilo'
	);

/**
 * Text for a failed request: the server's own message, with fixed text for the cases the page reacts to.
 *
 * @param {Object} error apiFetch rejection (REST error body).
 * @return {string} Message.
 */
function errorText( error ) {
	if ( 404 === error?.data?.status ) {
		return EXPIRED();
	}
	if ( 'mhmtemzilo_stale' === error?.code ) {
		return __(
			'This booking changed in the meantime. Please reload the page.',
			'mhm-temzilo'
		);
	}
	if ( error?.message ) {
		return error.message;
	}
	return __( 'Something went wrong. Please try again.', 'mhm-temzilo' );
}

export default function App( {
	booking: initialBooking,
	sequence: initialSequence,
	auth: initialAuth = '',
	actions: initialActions,
	mode: initialMode,
	orderKey = '',
	expired: initialExpired = false,
} ) {
	// After a move the server sends the new time and deadlines; the rest of the booking does not change.
	const [ times, setTimes ] = useState( {} );
	const booking = { ...initialBooking, ...times };
	const [ mode, setMode ] = useState( initialMode );
	const [ auth, setAuth ] = useState( initialAuth );
	const [ sequence, setSequence ] = useState( initialSequence );
	const [ actions, setActions ] = useState( initialActions );
	const [ expired, setExpired ] = useState( initialExpired );
	const [ phase, setPhase ] = useState( 'idle' ); // idle | move | cancel | done
	const [ busy, setBusy ] = useState( false );
	const [ live, setLive ] = useState( '' );
	const [ failure, setFailure ] = useState( '' );

	// Picker.
	const [ day, setDay ] = useState( '' );
	const [ slots, setSlots ] = useState( null ); // null = loading
	const [ picked, setPicked ] = useState( null );
	const [ slotsError, setSlotsError ] = useState( false );
	const [ reload, setReload ] = useState( 0 );
	const moveBtn = useRef( null );
	const cancelBtn = useRef( null );
	// Which opener gets focus back when the picker / dialog closes (the opener may have re-rendered meanwhile).
	const focusBack = useRef( null );
	const liveRef = useRef( null );

	const closed = booking.closed || [];
	const days = ( booking.days || [] ).map( ( date ) => ( {
		date,
		open: ! closed.includes( date ),
	} ) );

	useEffect( () => {
		if ( 'move' !== phase || ! day ) {
			return undefined;
		}
		let alive = true;
		setSlots( null );
		setSlotsError( false );
		fetchSlots( booking.id, day, auth )
			.then( ( body ) => {
				if ( alive ) {
					setSlots( Array.isArray( body?.slots ) ? body.slots : [] );
				}
			} )
			.catch( ( error ) => {
				if ( ! alive ) {
					return;
				}
				setSlots( [] );
				setSlotsError( true );
				handleFailure( error );
			} );
		return () => {
			alive = false;
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ phase, day, reload ] );

	function handleFailure( error ) {
		setFailure( errorText( error ) );
		setLive( errorText( error ) );
		const status = error?.data?.status;
		if ( 404 === status ) {
			// The link (or session) is no longer valid: guests can ask for a new one.
			setPhase( 'idle' );
			if ( orderKey ) {
				setExpired( true );
				setAuth( '' );
				setMode( 'link' );
			}
			return;
		}
		if ( 'mhmtemzilo_not_allowed' === error?.code ) {
			setPhase( 'idle' );
			setActions( [] );
			return;
		}
		if ( 'mhmtemzilo_stale' === error?.code ) {
			setPhase( 'idle' );
		}
	}

	function done( response ) {
		const next = response?.booking || {};
		const message = response?.message || '';
		const text =
			'cancelled' === next.status
				? message
				: `${ message } ${ next.date }, ${ next.time }`.trim();
		patchCard( booking.index, next );
		if ( next.when ) {
			const { when, current, deadline, cancelDeadline } = next;
			setTimes( { when, current, deadline, cancelDeadline } );
		}
		setFailure( '' );
		setLive( text );
		setPicked( null );
		setPhase( 'done' );
		if ( Number.isInteger( next.sequence ) ) {
			setSequence( next.sequence );
		}
		// A guest's link dies with the first change; a member keeps whatever the policy still allows.
		const left = auth
			? []
			: [ 'cancel', 'reschedule' ].filter(
					( a ) => next.manage?.[ a ]?.allowed
				);
		setActions( 'confirmed' === next.status ? left : [] );
	}

	function onCancel() {
		setBusy( true );
		cancelBooking( booking.id, { sequence, auth } )
			.then( done )
			.catch( handleFailure )
			.finally( () => setBusy( false ) );
	}

	function onMove() {
		if ( ! picked ) {
			return;
		}
		setBusy( true );
		rescheduleBooking( booking.id, {
			start: picked.start,
			sequence,
			auth,
		} )
			.then( done )
			.catch( ( error ) => {
				handleFailure( error );
				const code = error?.code;
				if (
					[
						'mhmtemzilo_slot_taken',
						'mhmtemzilo_same_order_start',
						'mhmtemzilo_not_bookable',
						'mhmtemzilo_bad_format',
					].includes( code )
				) {
					setPicked( null );
					setReload( ( n ) => n + 1 ); // refresh the grid; the picker stays open
				}
			} )
			.finally( () => setBusy( false ) );
	}

	function onLink() {
		setBusy( true );
		requestLink( booking.id, orderKey )
			.then( ( response ) => {
				setFailure( '' );
				setLive( response?.message || '' );
				setExpired( false );
			} )
			.catch( handleFailure )
			.finally( () => setBusy( false ) );
	}

	function openCancel() {
		setFailure( '' );
		focusBack.current = cancelBtn;
		setPhase( 'cancel' );
	}

	function openMove() {
		focusBack.current = moveBtn;
		setFailure( '' );
		setLive( '' );
		setPicked( null );
		// The server names the first day with candidate times (lead time, opening hours); the strip still starts today.
		setDay( ( prev ) => prev || booking.firstDay || days[ 0 ]?.date || '' );
		setPhase( 'move' );
	}

	useEffect( () => {
		if ( 'move' !== phase && 'cancel' !== phase && focusBack.current ) {
			const opener = focusBack.current.current;
			focusBack.current = null;
			// The opener is gone after a cancel (no actions left): the result line takes focus, not <body>.
			( opener?.isConnected ? opener : liveRef.current )?.focus();
		}
	}, [ phase ] );

	const titleId = `mhmtemzilo-cancel-title-${ booking.id }`;
	const canCancel = actions.includes( 'cancel' );
	const canMove = actions.includes( 'reschedule' );
	const showSentence =
		'done' !== phase && ( 'link' === mode || actions.length );
	let sentence;
	if ( canCancel && ! canMove && 'link' !== mode ) {
		sentence = sprintf(
			/* translators: %s: date and time, e.g. "December 14, 2026, 10:00". */
			__( 'You can cancel this appointment until %s.', 'mhm-temzilo' ),
			booking.deadline
		);
	} else if ( canMove && ! canCancel && 'link' !== mode ) {
		sentence = sprintf(
			/* translators: %s: date and time, e.g. "December 14, 2026, 10:00". */
			__(
				'You can change the time of this appointment until %s.',
				'mhm-temzilo'
			),
			booking.deadline
		);
	} else {
		sentence = sprintf(
			/* translators: %s: date and time, e.g. "December 14, 2026, 10:00". */
			__(
				'You can change or cancel this appointment until %s.',
				'mhm-temzilo'
			),
			booking.deadline
		);
	}
	const pickedLabel = picked
		? `${ dayParts( day ).short }, ${ picked.label }`
		: '';

	return (
		<>
			{ booking.multi ? (
				<p className="mhmtemzilo-manage__for">{ booking.when }</p>
			) : null }
			{ expired && 'link' === mode ? (
				<p className="mhmtemzilo-manage__notice">{ EXPIRED() }</p>
			) : null }
			{ showSentence ? <p>{ sentence }</p> : null }

			{ 'link' === mode && 'done' !== phase ? (
				<>
					<p>
						{ __(
							'To change or cancel, we will email a secure link to the address on this order.',
							'mhm-temzilo'
						) }
					</p>
					<div className="mhmtemzilo-appointment__actions">
						<button
							type="button"
							className="mhmtemzilo-appointment__btn"
							disabled={ busy }
							onClick={ onLink }
						>
							{ expired
								? __( 'Send me a new link', 'mhm-temzilo' )
								: __( 'Send me a link', 'mhm-temzilo' ) }
						</button>
					</div>
				</>
			) : null }

			{ 'manage' === mode && 'move' !== phase && actions.length ? (
				<div className="mhmtemzilo-appointment__actions">
					{ canMove ? (
						<button
							ref={ moveBtn }
							type="button"
							className="mhmtemzilo-appointment__btn mhmtemzilo-manage__primary"
							onClick={ openMove }
						>
							{ __( 'Change time', 'mhm-temzilo' ) }
						</button>
					) : null }
					{ canCancel ? (
						<button
							ref={ cancelBtn }
							type="button"
							className="mhmtemzilo-appointment__btn"
							onClick={ openCancel }
						>
							{ __( 'Cancel appointment', 'mhm-temzilo' ) }
						</button>
					) : null }
				</div>
			) : null }

			{ 'move' === phase ? (
				<div className="mhmtemzilo-picker mhmtemzilo-manage__picker">
					<h3 className="mhmtemzilo-picker__title">
						{ __( 'Pick a new time', 'mhm-temzilo' ) }
					</h3>
					<DayStrip
						uncounted
						days={ days }
						activeDay={ day }
						onPick={ ( d ) => {
							setPicked( null );
							setDay( d );
						} }
					/>
					{ null === slots ? (
						<p className="mhmtemzilo-picker__muted">
							{ __( 'Loading free times…', 'mhm-temzilo' ) }
						</p>
					) : (
						<TimeGrid
							slots={ slots }
							selected={
								new Set( picked ? [ picked.start ] : [] )
							}
							onToggle={ ( s ) => setPicked( s ) }
						/>
					) }
					{ slotsError ? null : (
						<p className="mhmtemzilo-picker__note">
							{ sprintf(
								/* translators: %s: the appointment's current date and time. */
								__(
									'Your current time (%s) is not listed.',
									'mhm-temzilo'
								),
								booking.current
							) }
						</p>
					) }
					<div className="mhmtemzilo-appointment__actions">
						<button
							type="button"
							className="mhmtemzilo-appointment__btn mhmtemzilo-manage__primary"
							disabled={ ! picked || busy }
							onClick={ onMove }
						>
							{ picked
								? sprintf(
										/* translators: %s: the chosen date and time, e.g. "Thu 18 Dec, 11:00". */
										__( 'Move to %s', 'mhm-temzilo' ),
										pickedLabel
									)
								: __( 'Move to…', 'mhm-temzilo' ) }
						</button>
						<button
							type="button"
							className="mhmtemzilo-appointment__btn"
							onClick={ () => {
								setPicked( null );
								setPhase( 'idle' );
							} }
						>
							{ __( 'Keep current time', 'mhm-temzilo' ) }
						</button>
					</div>
				</div>
			) : null }

			{ 'cancel' === phase ? (
				<Dialog
					titleId={ titleId }
					onClose={ () => setPhase( 'idle' ) }
				>
					<h3
						id={ titleId }
						className="mhmtemzilo-manage__dialog-title"
					>
						{ __( 'Cancel this appointment?', 'mhm-temzilo' ) }
					</h3>
					<p>
						{ booking.when }
						{ booking.service ? ` · ${ booking.service }` : '' }
					</p>
					{ booking.cancelDeadline ? (
						<p>
							{ sprintf(
								/* translators: %s: date and time. */
								__(
									'You can cancel online until %s.',
									'mhm-temzilo'
								),
								booking.cancelDeadline
							) }
						</p>
					) : null }
					{ booking.policy ? (
						<p className="mhmtemzilo-manage__policy">
							{ booking.policy }
						</p>
					) : null }
					{ false === booking.refundNote ? null : (
						<p>
							{ __(
								'Cancelling does not refund your payment automatically. Please contact the shop about any refund.',
								'mhm-temzilo'
							) }
						</p>
					) }
					<div className="mhmtemzilo-appointment__actions">
						<button
							type="button"
							className="mhmtemzilo-appointment__btn"
							onClick={ () => setPhase( 'idle' ) }
						>
							{ __( 'Keep appointment', 'mhm-temzilo' ) }
						</button>
						<button
							type="button"
							className="mhmtemzilo-appointment__btn mhmtemzilo-manage__danger"
							disabled={ busy }
							onClick={ onCancel }
						>
							{ __( 'Yes, cancel', 'mhm-temzilo' ) }
						</button>
					</div>
				</Dialog>
			) : null }

			{ ! actions.length && 'link' !== mode && 'done' !== phase ? (
				<>
					<p>{ CONTACT() }</p>
					{ booking.contactUrl ? (
						<p>
							<a
								className="mhmtemzilo-appointment__btn"
								href={ booking.contactUrl }
							>
								{ __( 'Contact the shop', 'mhm-temzilo' ) }
							</a>
						</p>
					) : null }
				</>
			) : null }

			<div
				ref={ liveRef }
				className={ `mhmtemzilo-manage__live${ failure ? ' is-error' : '' }` }
				aria-live="polite"
				role="status"
				tabIndex={ -1 }
			>
				{ live }
			</div>
		</>
	);
}
