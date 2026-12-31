/**
 * Step 2: what would happen to every row. Rows that cannot be added are shown first.
 */
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import Button from '../../../vendor/mhm/ui-core/src-react/components/Button';
import DataTable from '../../../vendor/mhm/ui-core/src-react/components/DataTable';
import Notice from '../../../vendor/mhm/ui-core/src-react/components/Notice';
import StatusBadge from '../../../vendor/mhm/ui-core/src-react/components/StatusBadge';
import Tabs from '../../../vendor/mhm/ui-core/src-react/components/Tabs';
import Widget from '../../../vendor/mhm/ui-core/src-react/components/Widget';

import { serviceOf } from './rows';
import { reasonText, whenText } from './texts';

const PAGE = 50;
const TONES = { bad: 'danger', ok: 'success', skip: 'neutral' };

function tabLabel( id ) {
	return {
		bad: __( 'Cannot be added', 'mhm-temzilo' ),
		ok: __( 'To be added', 'mhm-temzilo' ),
		skip: __( 'To be skipped', 'mhm-temzilo' ),
	}[ id ];
}

export default function StepCheck( {
	items,
	services,
	clash,
	error,
	replaces,
	notify,
	onNotify,
	onBack,
	onAdd,
} ) {
	const of = ( result ) => items.filter( ( i ) => i.result === result );
	const lists = { bad: of( 'bad' ), ok: of( 'ok' ), skip: of( 'skip' ) };
	const [ tab, setTab ] = useState(
		() => [ 'bad', 'ok' ].find( ( t ) => lists[ t ].length ) || 'skip'
	);
	const [ shown, setShown ] = useState( PAGE );
	const adding = lists.ok.length;
	const withMail = lists.ok.filter( ( i ) => i.email ).length;
	const shorter = lists.ok.filter(
		( i ) => i.file_minutes && i.file_minutes < i.minutes
	).length;
	const names = new Map( services.map( ( s ) => [ s.value, s.name ] ) );
	const rows = lists[ tab ];
	const heads = [
		__( 'Row', 'mhm-temzilo' ),
		__( 'Date / time', 'mhm-temzilo' ),
		__( 'Customer', 'mhm-temzilo' ),
		__( 'Service', 'mhm-temzilo' ),
		__( 'Result', 'mhm-temzilo' ),
	];

	const badge = ( item ) => {
		if ( item.result !== 'ok' ) {
			return [ TONES[ item.result ], reasonText( item ) ];
		}
		return clash.has( item.line )
			? [
					'warning',
					sprintf(
						/* translators: %d: row number. */
						__( 'May be taken by row %d', 'mhm-temzilo' ),
						clash.get( item.line )
					),
				]
			: [ 'success', __( 'Will be added', 'mhm-temzilo' ) ];
	};

	return (
		<>
			{ error && <Notice tone="danger">{ error }</Notice> }
			<p className="mhmtemzilo-import__summary">
				<strong>
					{ sprintf(
						/* translators: 1: rows that will be added, 2: all rows. */
						__( '%1$d of %2$d rows will be added.', 'mhm-temzilo' ),
						adding,
						items.length
					) }
				</strong>{ ' ' }
				{ sprintf(
					/* translators: 1: rows that cannot be added, 2: rows that are skipped. */
					__(
						'Cannot be added: %1$d. Skipped: %2$d.',
						'mhm-temzilo'
					),
					lists.bad.length,
					lists.skip.length
				) }
			</p>
			<Tabs
				label={ __( 'Row filter', 'mhm-temzilo' ) }
				variant="underline"
				current={ tab }
				onSelect={ ( id ) => {
					setTab( id );
					setShown( PAGE );
				} }
				items={ [ 'bad', 'ok', 'skip' ].map( ( id ) => ( {
					id,
					label: tabLabel( id ),
					href: `#${ id }`,
					badge: lists[ id ].length,
					badgeTone: TONES[ id ],
				} ) ) }
				showZero
			/>
			<DataTable
				caption={ tabLabel( tab ) }
				captionHidden
				layout="stack"
				className="mhmtemzilo-import__rows"
			>
				<thead>
					<tr>
						{ heads.map( ( h ) => (
							<th scope="col" key={ h }>
								{ h }
							</th>
						) ) }
					</tr>
				</thead>
				<tbody>
					{ rows.length === 0 && (
						<tr>
							<td colSpan={ 5 }>
								{ __( 'No rows here.', 'mhm-temzilo' ) }
							</td>
						</tr>
					) }
					{ rows.slice( 0, shown ).map( ( item ) => {
						const [ tone, text ] = badge( item );
						return (
							<tr key={ item.line }>
								<td data-label={ heads[ 0 ] }>{ item.line }</td>
								<td data-label={ heads[ 1 ] }>
									{ whenText( item ) || '—' }
								</td>
								<td data-label={ heads[ 2 ] }>
									{ item.name || '—' }
								</td>
								<td data-label={ heads[ 3 ] }>
									{ ( item.send &&
										names.get( serviceOf( item.send ) ) ) ||
										item.service ||
										'—' }
								</td>
								<td data-label={ heads[ 4 ] }>
									<StatusBadge tone={ tone }>
										{ text }
									</StatusBadge>
								</td>
							</tr>
						);
					} ) }
				</tbody>
			</DataTable>
			{ rows.length > shown && (
				<div className="mhmui-toolbar">
					<Button onClick={ () => setShown( shown + PAGE ) }>
						{ sprintf(
							/* translators: %d: rows not shown yet. */
							__( 'Show more (%d left)', 'mhm-temzilo' ),
							rows.length - shown
						) }
					</Button>
				</div>
			) }
			{ shorter > 0 && (
				<p>
					{ sprintf(
						/* translators: %d: number of appointments. */
						_n(
							'%d appointment is shorter in the file than the service. It is added with the length of the service.',
							'%d appointments are shorter in the file than the service. They are added with the length of the service.',
							shorter,
							'mhm-temzilo'
						),
						shorter
					) }
				</p>
			) }
			{ adding > 0 && (
				<Widget
					variant="plain"
					level={ 2 }
					title={ __( 'Emails', 'mhm-temzilo' ) }
				>
					<p>
						{ __(
							'No confirmation emails are sent during the import, neither to the customers nor to you.',
							'mhm-temzilo'
						) }
					</p>
					<p className="mhmtemzilo-check">
						<input
							id="mhmtemzilo-import-notify"
							type="checkbox"
							checked={ notify }
							onChange={ ( e ) => onNotify( e.target.checked ) }
						/>
						<label htmlFor="mhmtemzilo-import-notify">
							{ sprintf(
								/* translators: 1: appointments with an email address, 2: all appointments to be added. */
								__(
									'Email customers the reminder before the appointment and any later change (%1$d of %2$d have an email address)',
									'mhm-temzilo'
								),
								withMail,
								adding
							) }
						</label>
					</p>
				</Widget>
			) }
			{ adding > 0 && replaces && (
				<p>
					{ __(
						'Once you add these appointments, your last import can no longer be undone.',
						'mhm-temzilo'
					) }
				</p>
			) }
			<div className="mhmui-toolbar">
				{ adding > 0 && (
					<Button variant="primary" onClick={ onAdd }>
						{ sprintf(
							/* translators: %d: number of appointments. */
							_n(
								'Add %d appointment',
								'Add %d appointments',
								adding,
								'mhm-temzilo'
							),
							adding
						) }
					</Button>
				) }
				<Button onClick={ onBack }>
					{ __( 'Back', 'mhm-temzilo' ) }
				</Button>
			</div>
		</>
	);
}
