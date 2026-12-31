/**
 * Undo of the last import, on its result and on the first step. The server deletes only appointments nobody has touched
 * and says how many it kept.
 */
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import ConfirmButton from '../../../vendor/mhm/ui-core/src-react/components/ConfirmButton';
import Notice from '../../../vendor/mhm/ui-core/src-react/components/Notice';
import Widget from '../../../vendor/mhm/ui-core/src-react/components/Widget';

import { errorMessage, undoImport } from '../shared/api';
import { patiently } from './rows';

/**
 * @param {Object}   props
 * @param {string}   props.id     Import id.
 * @param {number}   props.count  Appointments it added.
 * @param {string}   props.title  Card title.
 * @param {string}   props.intro  First sentence.
 * @param {Function} props.onBusy Told when deleting starts and ends.
 * @param {Function} props.onDone Told when the import is undone.
 */
export default function Undo( { id, count, title, intro, onBusy, onDone } ) {
	const [ done, setDone ] = useState( null );
	const [ error, setError ] = useState( '' );

	const undo = async () => {
		let deleted = 0;
		let kept = 0;
		let after = 0;
		setError( '' );
		onBusy( true );
		try {
			for ( let more = true; more; ) {
				const from = after;
				const part = await patiently( () => undoImport( id, from ) );
				deleted += part.deleted;
				kept += part.kept;
				after = part.after;
				more = ! part.done;
			}
			setDone( { deleted, kept } );
			onDone?.();
		} catch ( e ) {
			setError( errorMessage( e ) );
		}
		onBusy( false );
	};

	if ( done ) {
		return (
			<Notice tone="success">
				{ sprintf(
					/* translators: %d: number of appointments. */
					_n(
						'The import was undone: %d appointment deleted.',
						'The import was undone: %d appointments deleted.',
						done.deleted,
						'mhm-temzilo'
					),
					done.deleted
				) }
				{ done.kept > 0 &&
					' ' +
						sprintf(
							/* translators: %d: number of appointments. */
							_n(
								'%d was kept because it was changed after the import or has already started.',
								'%d were kept because they were changed after the import or have already started.',
								done.kept,
								'mhm-temzilo'
							),
							done.kept
						) }
			</Notice>
		);
	}
	return (
		<Widget variant="plain" level={ 2 } title={ title }>
			{ error && <Notice tone="danger">{ error }</Notice> }
			<p className="mhmtemzilo-muted">
				{ intro }{ ' ' }
				{ __(
					'Undoing the import deletes the appointments it added and opens their times again. Appointments that were changed since then stay.',
					'mhm-temzilo'
				) }
			</p>
			<div className="mhmui-toolbar">
				<ConfirmButton
					variant="danger"
					label={ __( 'Undo the import', 'mhm-temzilo' ) }
					confirmText={ sprintf(
						/* translators: %d: number of appointments. */
						_n(
							'%d appointment will be deleted. This cannot be reversed.',
							'%d appointments will be deleted. This cannot be reversed.',
							count,
							'mhm-temzilo'
						),
						count
					) }
					confirmLabel={ sprintf(
						/* translators: %d: number of appointments. */
						_n(
							'Delete %d appointment',
							'Delete %d appointments',
							count,
							'mhm-temzilo'
						),
						count
					) }
					cancelLabel={ __( 'Keep', 'mhm-temzilo' ) }
					busyText={ __( 'Deleting…', 'mhm-temzilo' ) }
					onConfirm={ undo }
				/>
			</div>
		</Widget>
	);
}
