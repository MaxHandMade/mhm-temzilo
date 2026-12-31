/**
 * Step 3: how many were added, the rows that were not as a file, undo.
 */
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import Button from '../../../vendor/mhm/ui-core/src-react/components/Button';
import Notice from '../../../vendor/mhm/ui-core/src-react/components/Notice';
import Widget from '../../../vendor/mhm/ui-core/src-react/components/Widget';

import { write } from './csv';
import { reasonText } from './texts';
import Undo from './Undo';

/**
 * The rows that were not added: their cells as in the file, and why.
 *
 * @param {Object}        file  File { header, own }.
 * @param {Array<Object>} items Rows.
 * @return {string} CSV text.
 */
export const leftOver = ( file, items ) =>
	write(
		[
			[ ...file.header, __( 'Reason', 'mhm-temzilo' ) ],
			...items.map( ( i ) => [
				...file.header.map( ( h, n ) => i.cells[ n ] ?? '' ),
				...i.cells.slice( file.header.length ),
				reasonText( i ),
			] ),
		],
		file.own
	);

function download( text ) {
	const url = window.URL.createObjectURL(
		new window.Blob( [ text ], { type: 'text/csv;charset=utf-8' } )
	);
	const link = document.createElement( 'a' );
	link.href = url;
	link.download = 'appointments-not-added.csv';
	document.body.appendChild( link );
	link.click();
	link.remove();
	window.setTimeout( () => window.URL.revokeObjectURL( url ), 1000 );
}

export default function StepResult( {
	file,
	items,
	importId,
	error,
	listUrl,
	onResume,
	onBusy,
} ) {
	const [ undone, setUndone ] = useState( false );
	const added = items.filter( ( i ) => i.id ).length;
	const rest = items.filter( ( i ) => ! i.id );
	const waiting = rest.filter( ( i ) => ! i.result ).length;
	const addedText = sprintf(
		/* translators: %d: number of appointments. */
		_n(
			'%d appointment was added to the calendar.',
			'%d appointments were added to the calendar.',
			added,
			'mhm-temzilo'
		),
		added
	);
	return (
		<>
			{ ! undone && waiting > 0 && (
				<>
					<Notice tone="danger">
						{ addedText }{ ' ' }
						{ sprintf(
							/* translators: %d: number of rows. */
							_n(
								'The import stopped with %d row left.',
								'The import stopped with %d rows left.',
								waiting,
								'mhm-temzilo'
							),
							waiting
						) }{ ' ' }
						{ error }
					</Notice>
					{ onResume && (
						<div className="mhmui-toolbar">
							<Button variant="primary" onClick={ onResume }>
								{ __( 'Continue', 'mhm-temzilo' ) }
							</Button>
						</div>
					) }
				</>
			) }
			{ ! undone && ! waiting && (
				<Notice tone={ added ? 'success' : 'info' }>
					{ addedText }
				</Notice>
			) }
			{ rest.length > 0 && (
				<Widget
					variant="plain"
					level={ 2 }
					title={ sprintf(
						/* translators: %d: number of rows. */
						_n(
							'%d row was not added',
							'%d rows were not added',
							rest.length,
							'mhm-temzilo'
						),
						rest.length
					) }
				>
					<p className="mhmtemzilo-muted">
						{ __(
							'Download the list to see the reasons. Correct the rows you need and import that file: appointments already in the calendar are not added twice.',
							'mhm-temzilo'
						) }
					</p>
					<Button
						onClick={ () => download( leftOver( file, rest ) ) }
					>
						{ __(
							'Download the rows not added (CSV)',
							'mhm-temzilo'
						) }
					</Button>
				</Widget>
			) }
			{ added > 0 && (
				<Undo
					id={ importId }
					count={ added }
					title={ __( 'Was this the wrong file?', 'mhm-temzilo' ) }
					intro=""
					onBusy={ onBusy }
					onDone={ () => setUndone( true ) }
				/>
			) }
			<div className="mhmui-toolbar">
				<Button
					variant={ waiting && ! undone ? 'secondary' : 'primary' }
					href={ listUrl }
				>
					{ __( 'Go to appointments', 'mhm-temzilo' ) }
				</Button>
			</div>
		</>
	);
}
