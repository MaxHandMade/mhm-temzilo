/**
 * Step 5 (artboard Step5): ready. Summary rows come from a GET /setup made after the "completed" POST; each row has
 * "Change" to the related step.
 */
import { __, sprintf } from '@wordpress/i18n';

import { dayNames, hoursSummary } from '../../shared/hours';
import NewTabNote from '../../shared/NewTabNote';
import { formatMoney, parseMoney } from '../money';
import { CheckIcon, ExternalIcon } from '../ui/icons';
import { kindTitle } from './Service';

export { hoursSummary };

function Row( { label, value, extra, onChange, valueClass } ) {
	return (
		<div className="mhmtemzilo-done__row">
			<div>
				<div className="mhmtemzilo-done__label">{ label }</div>
				<div
					className={ `mhmtemzilo-done__value ${ valueClass || '' }` }
				>
					{ value }
				</div>
				{ extra && (
					<div className="mhmtemzilo-done__extra">{ extra }</div>
				) }
			</div>
			{ onChange && (
				<button
					type="button"
					className="mhmtemzilo-done__change"
					onClick={ onChange }
				>
					{ __( 'Change', 'mhm-temzilo' ) }
					<span className="screen-reader-text"> { label }</span>
				</button>
			) }
		</div>
	);
}

export default function Done( { wiz, status, goTo, listUrl } ) {
	const products = status.products || [];
	const wanted = wiz.mode === 'existing' ? wiz.existingId : wiz.createdId;
	const product =
		products.find( ( p ) => p.id === wanted ) ||
		products.find( ( p ) => p.status === 'publish' ) ||
		products[ 0 ] ||
		null;
	const checkout = status.checks?.checkout?.state === 'ok';
	const days = status.schedule?.days || [];
	// Nothing is bookable without an open day: the screen must not say "ready" (e.g. hours closed later, or skipped).
	// The service's own hours open it too, but only once it is published: the checklist counts no draft either.
	// The row stands next to the service, so the general week is not shown for one that has hours of its own.
	const ownHours = product?.status === 'publish' && !! product.own_hours;
	const open = ownHours || days.some( ( d ) => d.length > 0 );
	// Saved value first (a reload on this step has no wizard edits); the type is shown only when chosen this visit.
	// An existing bookable product keeps its own length, which may differ from the store default.
	const own =
		wiz.mode === 'existing' && product?.id === wanted
			? Number( product.durationMin )
			: 0;
	const minutes =
		own || Number( status.rules?.durationDefault ) || wiz.durationMin;
	const serviceValue = wiz.kindSet
		? sprintf(
				/* translators: 1: service type, 2: minutes. */
				__( '%1$s · %2$d min', 'mhm-temzilo' ),
				kindTitle( wiz.kind ),
				minutes
			)
		: sprintf(
				/* translators: %d: minutes. */
				__( '%d min', 'mhm-temzilo' ),
				minutes
			);
	const currency = status.currency || wiz.currency;
	const amount = product
		? parseMoney( product.price, {
				...currency,
				decimalSep: '.',
				thousandSep: '',
			} )
		: null;

	let productValue = __( 'No bookable product yet', 'mhm-temzilo' );
	let productExtra = null;
	if ( product ) {
		const perHour = product.pricing === 'per_slot';
		const money = amount === null ? '' : formatMoney( amount, currency );
		if ( ! money ) {
			productValue = product.name;
		} else if ( perHour ) {
			productValue = sprintf(
				/* translators: 1: product name, 2: price. */
				__( '%1$s · %2$s / hour', 'mhm-temzilo' ),
				product.name,
				money
			);
		} else {
			productValue = sprintf(
				/* translators: 1: product name, 2: price. */
				__( '%1$s · %2$s', 'mhm-temzilo' ),
				product.name,
				money
			);
		}
		productExtra =
			product.maxSlots > 1
				? sprintf(
						/* translators: %d: maximum hours per order. */
						__( 'Up to %d hours per order', 'mhm-temzilo' ),
						product.maxSlots
					)
				: __( '1 hour per order', 'mhm-temzilo' );
	}

	return (
		<div className="mhmtemzilo-done">
			<div className="mhmtemzilo-done__intro">
				<span className="mhmtemzilo-done__badge" aria-hidden="true">
					<CheckIcon size={ 30 } width={ 2.4 } />
				</span>
				<h1>
					{ open
						? __( 'You’re ready to take bookings.', 'mhm-temzilo' )
						: __(
								'Almost there: open at least one day in Working hours.',
								'mhm-temzilo'
							) }
				</h1>
				<p>
					{ __(
						'Book a test appointment yourself before your first customer: see the hour close and the emails arrive.',
						'mhm-temzilo'
					) }
				</p>
				<div className="mhmtemzilo-done__actions">
					{ product?.status === 'publish' && product.permalink && (
						<a
							className="mhmtemzilo-done__primary"
							href={ product.permalink }
							target="_blank"
							rel="noopener noreferrer"
						>
							{ __( 'Try a booking', 'mhm-temzilo' ) }
							<ExternalIcon />
							<NewTabNote />
						</a>
					) }
					{ product &&
						product.status !== 'publish' &&
						product.editUrl && (
							<a
								className="mhmtemzilo-done__primary"
								href={ product.editUrl }
								target="_blank"
								rel="noopener noreferrer"
							>
								{ __( 'Edit the product', 'mhm-temzilo' ) }
								<ExternalIcon />
								<NewTabNote />
							</a>
						) }
					<a className="mhmtemzilo-done__secondary" href={ listUrl }>
						{ __( 'Go to appointments', 'mhm-temzilo' ) }
					</a>
				</div>
			</div>
			<section
				className="mhmtemzilo-done__summary"
				aria-label={ __( 'Setup summary', 'mhm-temzilo' ) }
			>
				<Row
					label={ __( 'Service', 'mhm-temzilo' ) }
					value={ serviceValue }
					onChange={ () => goTo( 1 ) }
				/>
				<Row
					label={ __( 'Working hours', 'mhm-temzilo' ) }
					value={
						ownHours
							? __( 'Set per service', 'mhm-temzilo' )
							: hoursSummary( days, dayNames( 'short' ) ) ||
								__( 'Not set', 'mhm-temzilo' )
					}
					valueClass={ open ? '' : 'is-warn' }
					onChange={ () => goTo( 2 ) }
				/>
				<Row
					label={ __( 'Product', 'mhm-temzilo' ) }
					value={ productValue }
					extra={ productExtra }
					onChange={ () => goTo( 3 ) }
				/>
				<Row
					label={ __( 'Checkout page', 'mhm-temzilo' ) }
					value={
						checkout
							? __( 'Checkout block · ready', 'mhm-temzilo' )
							: __( 'Needs attention', 'mhm-temzilo' )
					}
					valueClass={ checkout ? 'is-ok' : 'is-warn' }
					onChange={ checkout ? undefined : () => goTo( 4 ) }
				/>
			</section>
		</div>
	);
}
