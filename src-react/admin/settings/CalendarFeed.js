/**
 * Settings card "Calendar subscription" (1.5.0; canvas docs/design/canvas/1.5.0, states A–D): the switch, the secret
 * address with Copy, the customer-name option and "Create a new address".
 *
 * The two switches are rule fields and are saved with the page. The address is not part of the rules: it is loaded
 * here, and only while the SAVED switch is on (saving creates it, switching off deletes it).
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _x } from '@wordpress/i18n';

import Button from '../../../vendor/mhm/ui-core/src-react/components/Button';
import ConfirmButton from '../../../vendor/mhm/ui-core/src-react/components/ConfirmButton';
import Notice from '../../../vendor/mhm/ui-core/src-react/components/Notice';
import Widget from '../../../vendor/mhm/ui-core/src-react/components/Widget';

import {
	errorMessage,
	getCalendarFeed,
	renewCalendarFeed,
} from '../shared/api';
import { docsUrl } from '../shared/docs';
import { NewTabLink } from '../shared/NewTabNote';

/**
 * Copies the address. `navigator.clipboard` exists only on https (and localhost); elsewhere the field is selected and
 * copied the old way. When that fails too the field stays selected, ready for Ctrl+C.
 *
 * @param {HTMLInputElement} field Read-only address field.
 * @return {Promise<boolean>} Whether the address really is on the clipboard.
 */
async function copyFrom( field ) {
	const doc = field.ownerDocument;
	const { clipboard } = doc.defaultView.navigator;
	if ( clipboard?.writeText ) {
		try {
			await clipboard.writeText( field.value );
			return true;
		} catch ( e ) {
			// Permission refused: try the old way.
		}
	}
	const before = doc.activeElement;
	field.focus();
	field.select();
	let done = false;
	try {
		done = doc.execCommand( 'copy' ) === true;
	} catch ( e ) {
		done = false;
	}
	if ( done && before && before !== field ) {
		before.focus();
	}
	return done;
}

/**
 * @param {Object}   props
 * @param {boolean}  props.on        The switch as it stands on the page.
 * @param {boolean}  props.names     "Also show the customer's name".
 * @param {boolean}  props.savedOn   The switch as the server stored it.
 * @param {number}   props.version   Grows with every answer from the server; the address is loaded again.
 * @param {Function} props.set       ( key, value ) into the page's form state.
 * @param {Function} props.onRenewed Called after a new address was created.
 * @param {Function} props.onBusy    ( running ) while a new address is being created; the page must not save meanwhile.
 */
export default function CalendarFeed( {
	on,
	names,
	savedOn,
	version,
	set,
	onRenewed,
	onBusy,
} ) {
	const [ url, setUrl ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ copied, setCopied ] = useState( null );
	const field = useRef( null );
	// Only the newest answer counts: a slow GET must not bring a replaced address back.
	const turn = useRef( 0 );
	// Whether the subscription is still on when a renewal answers (a save may have been running).
	const live = useRef( savedOn );

	const show = ( next ) => {
		setUrl( next );
		setCopied( null );
		setError( '' );
	};

	useEffect( () => {
		const mine = ++turn.current;
		live.current = savedOn;
		if ( ! savedOn ) {
			show( null );
			return undefined;
		}
		getCalendarFeed().then(
			( r ) => mine === turn.current && show( r.url ),
			( e ) => mine === turn.current && setError( errorMessage( e ) )
		);
		return () => {
			turn.current++;
		};
	}, [ savedOn, version ] );

	const renew = () => {
		turn.current++;
		onBusy( true );
		return renewCalendarFeed()
			.then(
				( r ) => {
					if ( live.current ) {
						turn.current++; // A GET that started meanwhile may have read the old address.
						show( r.url );
						onRenewed();
					}
				},
				( e ) => {
					if ( ! live.current ) {
						return undefined;
					}
					const text =
						// The shared text for this code speaks about an appointment.
						e?.code === 'mhmtemzilo_invalid_state' && e.message
							? e.message
							: errorMessage( e );
					setError( text );
					// The answer may be lost although the address was replaced: show the one that works now.
					const mine = ++turn.current;
					return getCalendarFeed().then(
						( r ) => {
							if ( mine !== turn.current ) {
								return;
							}
							show( r.url );
							if ( r.url && r.url !== url ) {
								onRenewed();
							} else {
								setError( text );
							}
						},
						() => {} // The error above stays.
					);
				}
			)
			.finally( () => onBusy( false ) );
	};

	const help = docsUrl( 'configuration/calendar-subscription/' );
	const active = on && savedOn;

	return (
		<Widget
			level={ 2 }
			title={ __( 'Calendar subscription', 'mhm-temzilo' ) }
		>
			<div className="mhmtemzilo-calendar">
				<div className="mhmtemzilo-calendar__option">
					<input
						id="mhmtemzilo-calendar-on"
						type="checkbox"
						checked={ on }
						aria-describedby="mhmtemzilo-calendar-on-help"
						onChange={ ( e ) =>
							set( 'calendarFeedOn', e.target.checked )
						}
					/>
					<div>
						<label htmlFor="mhmtemzilo-calendar-on">
							{ __(
								'Show appointments in my calendar app',
								'mhm-temzilo'
							) }
						</label>
						<span
							id="mhmtemzilo-calendar-on-help"
							className="mhmtemzilo-rule__help"
						>
							{ __(
								'Temzilo creates a secret address. Add it once to Google Calendar, Thunderbird or another calendar app; confirmed appointments appear there and cancelled ones are removed. Off by default.',
								'mhm-temzilo'
							) }
						</span>
					</div>
				</div>

				{ on && ( ! savedOn || url === '' ) && (
					<p className="mhmtemzilo-calendar__box">
						{ __(
							'The address is created when you save the settings.',
							'mhm-temzilo'
						) }
					</p>
				) }

				{ active && error && <Notice tone="danger">{ error }</Notice> }

				{ active && url && (
					<div className="mhmtemzilo-calendar__address">
						<label htmlFor="mhmtemzilo-calendar-url">
							{ __( 'Secret calendar address', 'mhm-temzilo' ) }
						</label>
						<div className="mhmtemzilo-calendar__copy">
							<input
								ref={ field }
								id="mhmtemzilo-calendar-url"
								type="text"
								readOnly
								value={ url }
								aria-describedby="mhmtemzilo-calendar-url-help"
							/>
							<Button
								variant="secondary"
								onClick={ () => {
									setCopied( null ); // Copying again is announced again.
									copyFrom( field.current ).then( setCopied );
								} }
							>
								{ copied
									? __( 'Copied', 'mhm-temzilo' )
									: __( 'Copy', 'mhm-temzilo' ) }
							</Button>
							<span className="screen-reader-text" role="status">
								{ copied ? __( 'Copied', 'mhm-temzilo' ) : '' }
							</span>
						</div>
						{ copied === false && (
							<p role="alert">
								{ __(
									'Could not copy. Select the address and copy it yourself.',
									'mhm-temzilo'
								) }
							</p>
						) }
						<span className="mhmtemzilo-rule__help">
							<span id="mhmtemzilo-calendar-url-help">
								{ __(
									'Anyone who knows this address can see the appointments; do not share it.',
									'mhm-temzilo'
								) }
							</span>{ ' ' }
							{ help && (
								<NewTabLink href={ help }>
									{ __(
										'How to add it to a calendar',
										'mhm-temzilo'
									) }
								</NewTabLink>
							) }
						</span>
					</div>
				) }

				{ active && (
					<div className="mhmtemzilo-calendar__option">
						<input
							id="mhmtemzilo-calendar-names"
							type="checkbox"
							checked={ names }
							aria-describedby="mhmtemzilo-calendar-names-help"
							onChange={ ( e ) =>
								set( 'calendarFeedNames', e.target.checked )
							}
						/>
						<div>
							<label htmlFor="mhmtemzilo-calendar-names">
								{ __(
									"Also show the customer's name",
									'mhm-temzilo'
								) }
							</label>
							<span
								id="mhmtemzilo-calendar-names-help"
								className="mhmtemzilo-rule__help"
							>
								{ __(
									'When this is off, the service, time, location and order number are shown. Phone number and email address are never included.',
									'mhm-temzilo'
								) }
							</span>
						</div>
					</div>
				) }

				{ active && url && (
					<>
						<p className="mhmtemzilo-calendar__box mhmtemzilo-calendar__box--info">
							{ __(
								'Calendar apps refresh the list on their own schedule; this can take a few hours, sometimes longer. New appointments are emailed to you right away.',
								'mhm-temzilo'
							) }
						</p>
						<ConfirmButton
							variant="danger"
							label={ __(
								'Create a new address',
								'mhm-temzilo'
							) }
							confirmText={ __(
								'The old address stops working at once. You have to replace it in every calendar you added it to.',
								'mhm-temzilo'
							) }
							confirmLabel={ __(
								'Create a new address',
								'mhm-temzilo'
							) }
							cancelLabel={ _x(
								'Cancel',
								'keep the calendar address',
								'mhm-temzilo'
							) }
							busyText={ __( 'Creating…', 'mhm-temzilo' ) }
							onConfirm={ renew }
						/>
					</>
				) }
			</div>
		</Widget>
	);
}
