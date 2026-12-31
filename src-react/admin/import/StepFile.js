/**
 * Step 1: the file, what its columns are, how its dates are written, which service each name is. Nothing is sent.
 */
import { useRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import Button from '../../../vendor/mhm/ui-core/src-react/components/Button';
import DataTable from '../../../vendor/mhm/ui-core/src-react/components/DataTable';
import Notice from '../../../vendor/mhm/ui-core/src-react/components/Notice';
import Widget from '../../../vendor/mhm/ui-core/src-react/components/Widget';

import { fullDate } from '../shared/api';
import { FIELDS } from './columns';
import { toDay } from './dates';
import { fieldLabel, rowCount } from './texts';

/** Fields that say the same thing twice: choosing one takes the others from their columns. */
const RIVALS = {
	datetime: [ 'date', 'start' ],
	date: [ 'datetime' ],
	start: [ 'datetime' ],
	name: [ 'first_name', 'last_name' ],
	first_name: [ 'name' ],
	last_name: [ 'name' ],
};

/**
 * @param {Array<string>} fields Field per column.
 * @param {number}        column Column.
 * @param {string}        field  Its new field.
 * @return {Array<string>} Fields, each used once.
 */
export function assign( fields, column, field ) {
	const off = field ? [ field, ...( RIVALS[ field ] || [] ) ] : [];
	return fields.map( ( f, i ) => {
		if ( i === column ) {
			return field;
		}
		return off.includes( f ) ? '' : f;
	} );
}

function DateCard( { suggestion, sample, order, onOrder } ) {
	const written = ( o ) => {
		const day = toDay( sample, o );
		return day
			? fullDate( day )
			: __( 'this day does not exist', 'mhm-temzilo' );
	};
	if ( suggestion === 'mixed' ) {
		return (
			<Notice tone="danger">
				{ __(
					'The dates in this file are written in two ways: some have the day first, some the month. Correct the file and choose it again.',
					'mhm-temzilo'
				) }
			</Notice>
		);
	}
	if ( suggestion === '' ) {
		return (
			<Widget
				variant="plain"
				level={ 2 }
				title={ __( 'Dates', 'mhm-temzilo' ) }
			>
				<fieldset className="mhmtemzilo-import__days">
					<legend>
						{ sprintf(
							/* translators: %s: a date from the file, e.g. 05/01/2027. */
							__( 'Which day is “%s”?', 'mhm-temzilo' ),
							sample
						) }
					</legend>
					{ [ 'dmy', 'mdy' ].map( ( o ) => (
						<label key={ o } htmlFor={ `mhmtemzilo-order-${ o }` }>
							<input
								id={ `mhmtemzilo-order-${ o }` }
								type="radio"
								name="mhmtemzilo-order"
								checked={ order === o }
								onChange={ () => onOrder( o ) }
							/>
							{ written( o ) }
						</label>
					) ) }
				</fieldset>
			</Widget>
		);
	}
	return (
		<Widget
			variant="plain"
			level={ 2 }
			title={ __( 'Dates', 'mhm-temzilo' ) }
		>
			<div className="mhmtemzilo-import__order">
				<label htmlFor="mhmtemzilo-order">
					{ __( 'Order in the file', 'mhm-temzilo' ) }
				</label>
				<select
					id="mhmtemzilo-order"
					value={ order }
					onChange={ ( e ) => onOrder( e.target.value ) }
				>
					<option value="dmy">
						{ __( 'Day, month, year', 'mhm-temzilo' ) }
					</option>
					<option value="mdy">
						{ __( 'Month, day, year', 'mhm-temzilo' ) }
					</option>
				</select>
				<span aria-live="polite">
					{ `“${ sample }” = ` }
					<strong>{ written( order ) }</strong>
				</span>
			</div>
		</Widget>
	);
}

// Names from the file and what becomes of them (services, status words).
function ChoiceTable( { caption, head, rows, label, options, value, onPick } ) {
	return (
		<DataTable caption={ caption } layout="stack">
			<thead>
				<tr>
					{ head.map( ( h ) => (
						<th scope="col" key={ h }>
							{ h }
						</th>
					) ) }
				</tr>
			</thead>
			<tbody>
				{ rows.map( ( r ) => {
					const name = r.value || __( '(empty)', 'mhm-temzilo' );
					return (
						<tr key={ r.key }>
							<th scope="row" className="mhmui-table__primary">
								{ name }
							</th>
							<td data-label={ head[ 1 ] }>
								{ rowCount( r.count ) }
							</td>
							<td data-label={ head[ 2 ] }>
								<select
									aria-label={ sprintf( label, name ) }
									value={ value( r.key ) }
									onChange={ ( e ) =>
										onPick( r.key, e.target.value )
									}
								>
									{ options.map( ( o ) => (
										<option
											key={ o.value }
											value={ o.value }
										>
											{ o.label }
										</option>
									) ) }
								</select>
							</td>
						</tr>
					);
				} ) }
			</tbody>
		</DataTable>
	);
}

export default function StepFile( {
	file,
	reading,
	error,
	problem,
	services,
	suggestion,
	serviceNames,
	statusNames,
	undo,
	onFile,
	onChange,
	onNext,
} ) {
	const input = useRef( null );
	const first = file ? file.rows.find( ( r ) => r.whole ) : null;
	const columnHead = [
		__( 'Column in the file', 'mhm-temzilo' ),
		__( 'Value in the first row', 'mhm-temzilo' ),
		__( 'In Temzilo', 'mhm-temzilo' ),
	];
	const inFile = __( 'In the file', 'mhm-temzilo' );
	return (
		<>
			{ undo }
			{ error && <Notice tone="danger">{ error }</Notice> }
			<Widget
				variant="plain"
				level={ 2 }
				title={ __( 'File', 'mhm-temzilo' ) }
			>
				<div className="mhmtemzilo-import__file">
					{ file && (
						<span>
							<strong>{ file.name }</strong>
							{ ` · ${ rowCount( file.rows.length ) }` }
						</span>
					) }
					<Button
						variant={ file ? 'secondary' : 'primary' }
						disabled={ reading }
						onClick={ () => input.current.click() }
					>
						{ file
							? __( 'Choose another file', 'mhm-temzilo' )
							: __( 'Choose a CSV file', 'mhm-temzilo' ) }
					</Button>
					<input
						ref={ input }
						type="file"
						accept=".csv,.txt,.tsv,text/csv,text/plain"
						hidden
						onChange={ ( e ) => {
							const [ chosen ] = e.target.files;
							if ( chosen ) {
								onFile( chosen );
							}
							e.target.value = '';
						} }
					/>
				</div>
				<p className="mhmtemzilo-muted">
					{ __(
						'The file is read on your computer and is not stored on the server. If you have an Excel file, save it as CSV first.',
						'mhm-temzilo'
					) }
				</p>
				{ ! file && (
					<p className="mhmtemzilo-muted">
						{ __(
							'The first row must hold the column names. Date, start time, service and customer name are needed; phone, email, end time and status are optional.',
							'mhm-temzilo'
						) }
					</p>
				) }
			</Widget>
			{ file && (
				<>
					<DataTable
						caption={ __( 'Columns', 'mhm-temzilo' ) }
						layout="stack"
					>
						<thead>
							<tr>
								{ columnHead.map( ( h ) => (
									<th scope="col" key={ h }>
										{ h }
									</th>
								) ) }
							</tr>
						</thead>
						<tbody>
							{ file.header.map( ( h, i ) => {
								const name =
									h ||
									sprintf(
										/* translators: %d: column number. */
										__( 'Column %d', 'mhm-temzilo' ),
										i + 1
									);
								return (
									<tr key={ i }>
										<th
											scope="row"
											className="mhmui-table__primary"
										>
											{ name }
										</th>
										<td data-label={ columnHead[ 1 ] }>
											{ ( first && first.cells[ i ] ) ||
												'—' }
										</td>
										<td data-label={ columnHead[ 2 ] }>
											<select
												aria-label={ sprintf(
													/* translators: %s: column name in the file. */
													__(
														'What the column “%s” holds',
														'mhm-temzilo'
													),
													name
												) }
												value={ file.fields[ i ] }
												onChange={ ( e ) =>
													onChange( {
														fields: assign(
															file.fields,
															i,
															e.target.value
														),
													} )
												}
											>
												{ FIELDS.map( ( f ) => (
													<option
														key={ f }
														value={ f }
													>
														{ fieldLabel( f ) }
													</option>
												) ) }
												<option value="">
													{ __(
														'Do not import this column',
														'mhm-temzilo'
													) }
												</option>
											</select>
										</td>
									</tr>
								);
							} ) }
						</tbody>
					</DataTable>
					{ suggestion.order !== 'none' && (
						<DateCard
							suggestion={ suggestion.order }
							sample={ suggestion.sample }
							order={ file.order || suggestion.order }
							onOrder={ ( order ) => onChange( { order } ) }
						/>
					) }
					{ serviceNames.length > 0 && (
						<ChoiceTable
							caption={ __( 'Services', 'mhm-temzilo' ) }
							head={ [
								__( 'Name in the file', 'mhm-temzilo' ),
								inFile,
								__( 'Service in Temzilo', 'mhm-temzilo' ),
							] }
							rows={ serviceNames }
							label={
								/* translators: %s: service name in the file. */
								__(
									'Service in Temzilo for “%s”',
									'mhm-temzilo'
								)
							}
							options={ [
								...services.map( ( s ) => ( {
									value: s.value,
									label: sprintf(
										/* translators: 1: service name, 2: length in minutes. */
										__( '%1$s (%2$d min)', 'mhm-temzilo' ),
										s.name,
										s.minutes
									),
								} ) ),
								{
									value: '',
									label: __(
										'Do not import this service',
										'mhm-temzilo'
									),
								},
							] }
							value={ ( key ) => file.services[ key ] || '' }
							onPick={ ( key, value ) =>
								onChange( {
									services: {
										...file.services,
										[ key ]: value,
									},
								} )
							}
						/>
					) }
					{ statusNames.length > 0 && (
						<ChoiceTable
							caption={ __( 'Status', 'mhm-temzilo' ) }
							head={ [
								__( 'Status in the file', 'mhm-temzilo' ),
								inFile,
								__( 'These rows', 'mhm-temzilo' ),
							] }
							rows={ statusNames }
							label={
								/* translators: %s: status word in the file. */
								__(
									'What to do with rows that say “%s”',
									'mhm-temzilo'
								)
							}
							options={ [
								{
									value: '',
									label: __( 'Do not import', 'mhm-temzilo' ),
								},
								{
									value: 'yes',
									label: __( 'Import', 'mhm-temzilo' ),
								},
							] }
							value={ ( key ) =>
								file.statuses[ key ] ? 'yes' : ''
							}
							onPick={ ( key, value ) =>
								onChange( {
									statuses: {
										...file.statuses,
										[ key ]: value === 'yes',
									},
								} )
							}
						/>
					) }
					{ problem && <Notice tone="danger">{ problem }</Notice> }
					<div className="mhmui-toolbar">
						<Button
							variant="primary"
							disabled={ suggestion.order === 'mixed' }
							onClick={ onNext }
						>
							{ __( 'Check the rows', 'mhm-temzilo' ) }
						</Button>
					</div>
					<p className="mhmtemzilo-muted">
						{ __(
							'No appointment is added in this step.',
							'mhm-temzilo'
						) }
					</p>
				</>
			) }
		</>
	);
}
