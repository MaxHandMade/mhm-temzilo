/**
 * Appointments (spec §8, frame 5; frame 6 on mobile via DataTable "stack"): stats, tabs, list with separate status
 * and payment badges, row actions, manual add, CSV import and export.
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import ConfirmButton from '../../../vendor/mhm/ui-core/src-react/components/ConfirmButton';
import DataTable from '../../../vendor/mhm/ui-core/src-react/components/DataTable';
import Notice from '../../../vendor/mhm/ui-core/src-react/components/Notice';
import PageHeader from '../../../vendor/mhm/ui-core/src-react/components/PageHeader';
import Pagination from '../../../vendor/mhm/ui-core/src-react/components/Pagination';
import SortHeader from '../../../vendor/mhm/ui-core/src-react/components/SortHeader';
import StatsGrid from '../../../vendor/mhm/ui-core/src-react/components/StatsGrid';
import StatusBadge from '../../../vendor/mhm/ui-core/src-react/components/StatusBadge';
import Tabs from '../../../vendor/mhm/ui-core/src-react/components/Tabs';
import Button from '../../../vendor/mhm/ui-core/src-react/components/Button';

import {
	ACTIVE,
	dayLabels,
	errorMessage,
	exportUrl,
	listAppointments,
	pageData,
	paymentLabel,
	paymentTone,
	setStatus,
	statusLabel,
	statusTone,
	timeRange,
} from '../shared/api';
import { cellContent, listColumns } from '../../extensions';
import AddDialog from './AddDialog';
import SetupChecklist from './SetupChecklist';

const PER_PAGE = 20;
const TABS = [ 'today', 'upcoming', 'past', 'cancelled' ];
/** Server default per tab (ReservationRepository::listQuery). */
const DEFAULT_ORDER = {
	today: 'asc',
	upcoming: 'asc',
	past: 'desc',
	cancelled: 'desc',
};

function initialTab() {
	const tab =
		typeof window !== 'undefined'
			? new URLSearchParams( window.location.search ).get( 'tab' )
			: null;
	return TABS.includes( tab ) ? tab : 'upcoming';
}

function tabLabel( id ) {
	return {
		today: __( 'Today', 'mhm-temzilo' ),
		upcoming: __( 'Upcoming', 'mhm-temzilo' ),
		past: __( 'Past', 'mhm-temzilo' ),
		cancelled: __( 'Cancelled', 'mhm-temzilo' ),
	}[ id ];
}

export default function App() {
	const data = pageData();
	const extraColumns = listColumns();
	const [ tab, setTab ] = useState( initialTab );
	const [ page, setPage ] = useState( 1 );
	const [ order, setOrder ] = useState( null );
	const [ list, setList ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ notice, setNotice ] = useState( null );
	const [ adding, setAdding ] = useState( false );
	const [ reloadKey, setReloadKey ] = useState( 0 );

	const reload = useCallback( () => setReloadKey( ( k ) => k + 1 ), [] );

	useEffect( () => {
		let alive = true;
		listAppointments( { tab, page, perPage: PER_PAGE, order } ).then(
			( r ) => {
				if ( alive ) {
					setList( r );
					setLoadError( '' );
				}
			},
			( e ) => {
				if ( alive ) {
					setLoadError( errorMessage( e ) );
				}
			}
		);
		return () => {
			alive = false;
		};
	}, [ tab, page, order, reloadKey ] );

	const tabHref = ( id ) => `${ data.listUrl || '' }&tab=${ id }`;
	const selectTab = ( id ) => {
		setTab( id );
		setPage( 1 );
		setOrder( null );
		setList( null );
		try {
			// Keeps the tab in the address (reload, share); a refused update only loses that convenience.
			window.history.replaceState( null, '', tabHref( id ) );
		} catch ( e ) {}
	};

	// "Booked" column only when some listed time has more than one seat (capacity 1 keeps the table as it was).
	const showSeats = !! list && list.items.some( ( a ) => a.capacity > 1 );
	const seatCols = showSeats ? 1 : 0;
	const direction = order || DEFAULT_ORDER[ tab ];
	const total = list ? list.total : 0;
	const stats = list ? list.stats : null;

	const cancel = ( appt ) =>
		setStatus( appt.id, 'cancelled', true ).then(
			() => {
				setNotice( {
					tone: 'success',
					text: __( 'Appointment cancelled.', 'mhm-temzilo' ),
				} );
				reload();
			},
			( e ) => setNotice( { tone: 'danger', text: errorMessage( e ) } )
		);

	const detailHref = ( appt ) => `${ data.detailUrl || '' }${ appt.id }`;

	return (
		<div className="mhmtemzilo-appointments">
			<PageHeader
				level={ 1 }
				title={ __( 'Appointments', 'mhm-temzilo' ) }
				actions={
					<>
						<Button variant="secondary" href={ data.importUrl }>
							{ __( 'Import CSV', 'mhm-temzilo' ) }
						</Button>
						<Button
							variant="secondary"
							href={ exportUrl(
								data.restRoot,
								data.exportNonce
							) }
						>
							{ __( 'Export CSV', 'mhm-temzilo' ) }
						</Button>
						<Button
							variant="primary"
							onClick={ () => setAdding( true ) }
						>
							{ __( '+ Add appointment', 'mhm-temzilo' ) }
						</Button>
					</>
				}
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
			{ loadError && <Notice tone="danger">{ loadError }</Notice> }

			<SetupChecklist />

			<StatsGrid
				columns={ 4 }
				cards={ [
					{
						label: __( 'Today', 'mhm-temzilo' ),
						value: stats ? String( stats.today ) : '–',
						icon: 'calendar',
					},
					{
						label: __( 'This week', 'mhm-temzilo' ),
						value: stats ? String( stats.week ) : '–',
						icon: 'calendar-alt',
					},
					{
						label: __( 'Awaiting transfer', 'mhm-temzilo' ),
						value: stats ? String( stats.awaiting_payment ) : '–',
						icon: 'clock',
					},
					{
						label: __( 'Pay on site', 'mhm-temzilo' ),
						value: stats ? String( stats.on_site ) : '–',
						icon: 'store',
					},
				] }
			/>

			<Tabs
				label={ __( 'Appointment filter', 'mhm-temzilo' ) }
				variant="underline"
				current={ tab }
				onSelect={ selectTab }
				items={ TABS.map( ( id ) => ( {
					id,
					label: tabLabel( id ),
					href: tabHref( id ),
					badge: id === tab && list ? total : undefined,
					badgeLabel:
						id === tab && list
							? sprintf(
									/* translators: %d: number of appointments. */
									_n(
										'%d appointment',
										'%d appointments',
										total,
										'mhm-temzilo'
									),
									total
								)
							: undefined,
				} ) ) }
			/>

			<DataTable
				caption={ tabLabel( tab ) }
				captionHidden
				layout="stack"
				className="mhmtemzilo-appointments__table"
				footer={
					<Pagination
						variant="footer"
						page={ page }
						totalPages={ Math.max(
							1,
							Math.ceil( total / PER_PAGE )
						) }
						onChange={ setPage }
						summary={ sprintf(
							/* translators: %d: number of appointments. */
							_n(
								'%d appointment',
								'%d appointments',
								total,
								'mhm-temzilo'
							),
							total
						) }
						labels={ {
							previous: __( 'Previous', 'mhm-temzilo' ),
							next: __( 'Next', 'mhm-temzilo' ),
							of: __( 'of', 'mhm-temzilo' ),
							page: __( 'Page', 'mhm-temzilo' ),
							navigation: __(
								'Appointment pages',
								'mhm-temzilo'
							),
						} }
					/>
				}
			>
				<thead>
					<tr>
						<SortHeader
							label={ __( 'Date / time', 'mhm-temzilo' ) }
							sortKey="starts_at"
							sort={ { key: 'starts_at', direction } }
							onSort={ () => {
								setOrder(
									direction === 'asc' ? 'desc' : 'asc'
								);
								setPage( 1 );
							} }
						/>
						<th scope="col">{ __( 'Customer', 'mhm-temzilo' ) }</th>
						<th scope="col">{ __( 'Service', 'mhm-temzilo' ) }</th>
						<th scope="col">
							{ __( 'Appointment', 'mhm-temzilo' ) }
						</th>
						<th scope="col">{ __( 'Payment', 'mhm-temzilo' ) }</th>
						{ showSeats && (
							<th scope="col">
								{ __( 'Booked', 'mhm-temzilo' ) }
							</th>
						) }
						<th scope="col">{ __( 'Order', 'mhm-temzilo' ) }</th>
						{ extraColumns.map( ( c ) => (
							<th scope="col" key={ c.id }>
								{ c.label }
							</th>
						) ) }
						<th scope="col">
							<span className="screen-reader-text">
								{ __( 'Actions', 'mhm-temzilo' ) }
							</span>
						</th>
					</tr>
				</thead>
				<tbody>
					{ ! list && ! loadError && (
						<tr>
							<td colSpan={ 7 + seatCols + extraColumns.length }>
								{ __( 'Loading…', 'mhm-temzilo' ) }
							</td>
						</tr>
					) }
					{ list && list.items.length === 0 && (
						<tr>
							<td colSpan={ 7 + seatCols + extraColumns.length }>
								{ __( 'No appointments here.', 'mhm-temzilo' ) }
							</td>
						</tr>
					) }
					{ list &&
						list.items.map( ( appt ) => (
							<tr key={ appt.id }>
								<td
									data-label={ __(
										'Date / time',
										'mhm-temzilo'
									) }
								>
									<strong>
										{ dayLabels( appt.local_date ).short }
									</strong>
									<br />
									<span className="mhmtemzilo-muted">
										{ timeRange( appt ) }
									</span>
								</td>
								<td
									data-label={ __(
										'Customer',
										'mhm-temzilo'
									) }
								>
									{ appt.customer.name || '—' }
									{ appt.customer.phone && (
										<>
											<br />
											<span className="mhmtemzilo-muted">
												{ appt.customer.phone }
											</span>
										</>
									) }
								</td>
								<td
									data-label={ __(
										'Service',
										'mhm-temzilo'
									) }
								>
									{ appt.product.name }
								</td>
								<td
									data-label={ __(
										'Appointment',
										'mhm-temzilo'
									) }
								>
									<StatusBadge
										tone={ statusTone( appt.status ) }
									>
										{ statusLabel( appt.status ) }
									</StatusBadge>
								</td>
								<td
									data-label={ __(
										'Payment',
										'mhm-temzilo'
									) }
								>
									<StatusBadge
										tone={ paymentTone(
											appt.payment_state
										) }
									>
										{ paymentLabel( appt.payment_state ) }
									</StatusBadge>
								</td>
								{ showSeats && (
									<td
										data-label={ __(
											'Booked',
											'mhm-temzilo'
										) }
									>
										<StatusBadge
											tone={
												appt.booked >= appt.capacity
													? 'warning'
													: 'success'
											}
										>
											{ sprintf(
												/* translators: 1: seats booked at this time, 2: seats the product offers per time. */
												__(
													'%1$d / %2$d',
													'mhm-temzilo'
												),
												appt.booked,
												appt.capacity
											) }
										</StatusBadge>
									</td>
								) }
								<td data-label={ __( 'Order', 'mhm-temzilo' ) }>
									<OrderCell appt={ appt } />
								</td>
								{ extraColumns.map( ( c ) => (
									<td key={ c.id } data-label={ c.label }>
										{ cellContent( c, appt ) }
									</td>
								) ) }
								<td
									data-label={ __(
										'Actions',
										'mhm-temzilo'
									) }
									className="mhmtemzilo-row-actions"
								>
									<a href={ detailHref( appt ) }>
										{ __( 'Open', 'mhm-temzilo' ) }
									</a>
									{ ACTIVE.includes( appt.status ) && (
										<>
											<a
												href={ `${ detailHref(
													appt
												) }#reschedule` }
											>
												{ __(
													'Change time',
													'mhm-temzilo'
												) }
											</a>
											<ConfirmButton
												variant="danger"
												size="compact"
												label={ __(
													'Cancel',
													'mhm-temzilo'
												) }
												confirmText={ __(
													'Cancel this appointment? The time becomes free again; the order is not changed.',
													'mhm-temzilo'
												) }
												confirmLabel={ __(
													'Cancel appointment',
													'mhm-temzilo'
												) }
												cancelLabel={ __(
													'Keep',
													'mhm-temzilo'
												) }
												busyText={ __(
													'Cancelling…',
													'mhm-temzilo'
												) }
												onConfirm={ () =>
													cancel( appt )
												}
											/>
										</>
									) }
								</td>
							</tr>
						) ) }
				</tbody>
			</DataTable>

			<p className="mhmtemzilo-muted">
				{ sprintf(
					/* translators: %s: time zone, e.g. "Europe/Istanbul (UTC+03:00)". */
					__(
						'Times are in %s. An appointment awaiting payment is held until its payment window ends, then released automatically.',
						'mhm-temzilo'
					),
					data.tzLabel || ''
				) }
			</p>

			{ adding && (
				<AddDialog
					products={ data.products || [] }
					today={ data.today }
					onClose={ () => setAdding( false ) }
					onAdded={ () => {
						setAdding( false );
						setNotice( {
							tone: 'success',
							text: __( 'Appointment added.', 'mhm-temzilo' ),
						} );
						reload();
					} }
				/>
			) }
		</div>
	);
}

function OrderCell( { appt } ) {
	if ( ! appt.order ) {
		return (
			<span className="mhmtemzilo-muted">
				{ __( 'Manual', 'mhm-temzilo' ) }
			</span>
		);
	}
	const text = `#${ appt.order.id }`;
	return appt.order.url ? <a href={ appt.order.url }>{ text }</a> : text;
}
