/**
 * Product tab: "Questions for the customer" editor.
 * Looks like a WooCommerce product panel (form-field classes), no ui-core. The whole list is written to the hidden
 * field `_mhmappt_questions_json`; the server validates it again on save (Questions::validateForSave).
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

const MAX_QUESTIONS = 10;
const DEFAULT_MAX = { text: 500, textarea: 1000 };
const CEILING = { text: 1000, textarea: 2000 };

const TYPES = () => [
	{ value: 'text', label: __( 'Short text', 'mhm-temzilo' ) },
	{ value: 'textarea', label: __( 'Long text', 'mhm-temzilo' ) },
	{ value: 'select', label: __( 'Choice', 'mhm-temzilo' ) },
	{ value: 'checkbox', label: __( 'Checkbox', 'mhm-temzilo' ) },
];

let keySeq = 0;
const nextKey = () => {
	keySeq += 1;
	return `qk${ keySeq }`;
};

/**
 * Initial value (data attribute) -> editor rows. Saved rows keep their id forever (`locked`).
 *
 * @param {*} initial Parsed list.
 * @return {Array} Rows.
 */
const toRows = ( initial ) =>
	( Array.isArray( initial ) ? initial : [] )
		.filter(
			( x ) => x && 'object' === typeof x && 'string' === typeof x.id
		)
		.slice( 0, MAX_QUESTIONS )
		.map( ( x ) => ( {
			key: nextKey(),
			locked: true,
			id: x.id,
			type: x.type || 'text',
			label: String( x.label || '' ),
			required: !! x.required,
			help: String( x.help || '' ),
			max: x.max ? String( x.max ) : '',
			optionsText: Array.isArray( x.options )
				? x.options.join( '\n' )
				: '',
		} ) );

const slug = ( label ) =>
	String( label )
		.toLowerCase()
		.normalize( 'NFKD' )
		.replace( /[̀-ͯ]/g, '' )
		.replace( /[^a-z0-9]+/g, '-' )
		.replace( /^-+|-+$/g, '' )
		.slice( 0, 30 );

/**
 * Ids: saved rows keep theirs; new rows derive one from the label (slug + numeric suffix when taken).
 *
 * @param {Array} rows Rows.
 * @return {string[]} Ids in row order.
 */
const assignIds = ( rows ) => {
	const taken = new Set(
		rows.filter( ( r ) => r.locked ).map( ( r ) => r.id )
	);
	return rows.map( ( r ) => {
		if ( r.locked ) {
			return r.id;
		}
		const base = slug( r.label ) || 'q';
		let id = base;
		for ( let n = 2; taken.has( id ); n++ ) {
			id = `${ base }-${ n }`;
		}
		taken.add( id );
		return id;
	} );
};

const serialise = ( rows ) => {
	const ids = assignIds( rows );
	return rows.map( ( r, i ) => {
		const out = {
			id: ids[ i ],
			type: r.type,
			label: r.label,
			required: r.required,
			help: r.help,
		};
		if ( DEFAULT_MAX[ r.type ] ) {
			const n = parseInt( r.max, 10 );
			out.max = n > 0 ? n : DEFAULT_MAX[ r.type ];
		} else if ( 'select' === r.type ) {
			out.options = r.optionsText
				.split( '\n' )
				.map( ( o ) => o.trim() )
				.filter( Boolean );
		}
		return out;
	} );
};

/**
 * Type change: keep `max` only when it fits the new type's range; otherwise fall back to that type's default.
 *
 * @param {Object} r    Row.
 * @param {string} type New type.
 * @return {Object} Row changes.
 */
const changeType = ( r, type ) => {
	const n = parseInt( r.max, 10 );
	const fits = CEILING[ type ] && n >= 1 && n <= CEILING[ type ];
	return { type, max: fits ? r.max : '' };
};

const row = {
	display: 'flex',
	flexWrap: 'wrap',
	gap: '8px',
	alignItems: 'center',
};
const box = {
	border: '1px solid #dcdcde',
	borderRadius: '4px',
	padding: '10px 12px',
	margin: '8px 12px 8px 0',
	display: 'flex',
	flexDirection: 'column',
	gap: '8px',
	background: '#fff',
};
const reset = { float: 'none', width: 'auto', margin: 0, padding: 0 };

export default function Editor( { initial } ) {
	const [ rows, setRows ] = useState( () => toRows( initial ) );
	const full = rows.length >= MAX_QUESTIONS;

	const patch = ( i, change ) =>
		setRows( ( list ) =>
			list.map( ( r, j ) => ( j === i ? { ...r, ...change } : r ) )
		);
	const move = ( i, d ) =>
		setRows( ( list ) => {
			const next = list.slice();
			[ next[ i ], next[ i + d ] ] = [ next[ i + d ], next[ i ] ];
			return next;
		} );
	const add = () =>
		setRows( ( list ) =>
			list.length >= MAX_QUESTIONS
				? list
				: [
						...list,
						{
							key: nextKey(),
							locked: false,
							id: '',
							type: 'text',
							label: '',
							required: false,
							help: '',
							max: '',
							optionsText: '',
						},
					]
		);

	return (
		<div className="mhmtemzilo-questions">
			<input
				type="hidden"
				name="_mhmappt_questions_json"
				value={ JSON.stringify( serialise( rows ) ) }
			/>
			<p className="form-field" style={ reset }>
				<span className="description">
					{ sprintf(
						/* translators: %d: how many questions the service has now. */
						__(
							'Shown under the time picker at checkout. Do not ask for health or other sensitive information. %d of 10.',
							'mhm-temzilo'
						),
						rows.length
					) }
				</span>
			</p>
			{ rows.map( ( r, i ) => {
				const n = i + 1;
				const id = `mhmtemzilo-q-${ r.key }`;
				return (
					<div key={ r.key } style={ box }>
						<div style={ row }>
							<strong style={ { minWidth: '22px' } }>
								{ n }.
							</strong>
							<label htmlFor={ `${ id }-type` } style={ reset }>
								{ __( 'Type', 'mhm-temzilo' ) }
							</label>
							<select
								id={ `${ id }-type` }
								value={ r.type }
								onChange={ ( e ) =>
									patch( i, changeType( r, e.target.value ) )
								}
							>
								{ TYPES().map( ( t ) => (
									<option key={ t.value } value={ t.value }>
										{ t.label }
									</option>
								) ) }
							</select>
							<label htmlFor={ `${ id }-label` } style={ reset }>
								{ __( 'Question', 'mhm-temzilo' ) }
							</label>
							<input
								id={ `${ id }-label` }
								type="text"
								value={ r.label }
								maxLength={ 190 }
								style={ {
									flex: '1 1 220px',
									float: 'none',
									width: 'auto',
								} }
								onChange={ ( e ) =>
									patch( i, { label: e.target.value } )
								}
							/>
							<span style={ { ...row, gap: '4px' } }>
								<input
									id={ `${ id }-req` }
									type="checkbox"
									className="checkbox"
									checked={ r.required }
									style={ { float: 'none', margin: 0 } }
									onChange={ ( e ) =>
										patch( i, {
											required: e.target.checked,
										} )
									}
								/>
								<label
									htmlFor={ `${ id }-req` }
									style={ reset }
								>
									{ __( 'Required', 'mhm-temzilo' ) }
								</label>
							</span>
							<span
								style={ {
									...row,
									gap: '4px',
									marginLeft: 'auto',
								} }
							>
								<button
									type="button"
									className="button"
									disabled={ i === 0 }
									aria-label={ sprintf(
										/* translators: %d: question number. */
										__(
											'Move question %d up',
											'mhm-temzilo'
										),
										n
									) }
									onClick={ () => move( i, -1 ) }
								>
									↑
								</button>
								<button
									type="button"
									className="button"
									disabled={ i === rows.length - 1 }
									aria-label={ sprintf(
										/* translators: %d: question number. */
										__(
											'Move question %d down',
											'mhm-temzilo'
										),
										n
									) }
									onClick={ () => move( i, 1 ) }
								>
									↓
								</button>
								<button
									type="button"
									className="button"
									aria-label={ sprintf(
										/* translators: %d: question number. */
										__(
											'Remove question %d',
											'mhm-temzilo'
										),
										n
									) }
									onClick={ () =>
										setRows( ( list ) =>
											list.filter( ( _, j ) => j !== i )
										)
									}
								>
									{ __( 'Remove', 'mhm-temzilo' ) }
								</button>
							</span>
						</div>
						{ 'select' === r.type && (
							<div style={ row }>
								<label
									htmlFor={ `${ id }-opts` }
									style={ reset }
								>
									{ __(
										'Options (one per line, 2–20)',
										'mhm-temzilo'
									) }
								</label>
								<textarea
									id={ `${ id }-opts` }
									rows={ 4 }
									value={ r.optionsText }
									style={ {
										flex: '1 1 260px',
										float: 'none',
										width: 'auto',
									} }
									onChange={ ( e ) =>
										patch( i, {
											optionsText: e.target.value,
										} )
									}
								/>
							</div>
						) }
						{ DEFAULT_MAX[ r.type ] && (
							<div style={ row }>
								<label
									htmlFor={ `${ id }-max` }
									style={ reset }
								>
									{ __( 'Max characters', 'mhm-temzilo' ) }
								</label>
								<input
									id={ `${ id }-max` }
									type="number"
									min={ 1 }
									max={ CEILING[ r.type ] }
									value={ r.max || DEFAULT_MAX[ r.type ] }
									style={ { width: '100px', float: 'none' } }
									onChange={ ( e ) =>
										patch( i, { max: e.target.value } )
									}
								/>
							</div>
						) }
						<div style={ row }>
							<label htmlFor={ `${ id }-help` } style={ reset }>
								{ __( 'Help text (optional)', 'mhm-temzilo' ) }
							</label>
							<input
								id={ `${ id }-help` }
								type="text"
								value={ r.help }
								maxLength={ 300 }
								style={ {
									flex: '1 1 260px',
									float: 'none',
									width: 'auto',
								} }
								onChange={ ( e ) =>
									patch( i, { help: e.target.value } )
								}
							/>
						</div>
					</div>
				);
			} ) }
			<p className="form-field" style={ { ...reset, ...row } }>
				<button
					type="button"
					className="button"
					disabled={ full }
					onClick={ add }
				>
					{ __( 'Add question', 'mhm-temzilo' ) }
				</button>
				{ full && (
					<span className="description">
						{ __(
							'A service can ask up to 10 questions.',
							'mhm-temzilo'
						) }
					</span>
				) }
			</p>
		</div>
	);
}
