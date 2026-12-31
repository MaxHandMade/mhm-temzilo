/**
 * Import appointments from a CSV file: file and matching → check → result. The browser reads the file; the server gets
 * rows, 25 at a time, and decides about each one. Nothing is written before the check has been seen.
 */
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, _x, sprintf } from '@wordpress/i18n';

import Notice from '../../../vendor/mhm/ui-core/src-react/components/Notice';
import PageHeader from '../../../vendor/mhm/ui-core/src-react/components/PageHeader';
import Widget from '../../../vendor/mhm/ui-core/src-react/components/Widget';

import {
	errorMessage,
	pageData,
	sendImportRows,
	startImport,
} from '../shared/api';
import { FIELDS, guess, missing } from './columns';
import { FileError, MAX_BYTES, decode, parse, unprotect } from './csv';
import { orderOf } from './dates';
import {
	clashes,
	dateTexts,
	distinct,
	patiently,
	prepare,
	run,
	sameService,
	statusKind,
} from './rows';
import StepCheck from './StepCheck';
import StepFile from './StepFile';
import StepResult from './StepResult';
import { fieldLabel, fileError, missingText } from './texts';
import Undo from './Undo';

const stepNames = () => [
	__( 'File and columns', 'mhm-temzilo' ),
	_x( 'Check', 'import step', 'mhm-temzilo' ),
	_x( 'Result', 'import step', 'mhm-temzilo' ),
];

function Progress( { label, done, total, note } ) {
	return (
		<Widget variant="plain" level={ 2 } title={ label }>
			<progress
				className="mhmtemzilo-import__progress"
				aria-label={ label }
				max={ total }
				value={ done }
			/>
			{ note && <p className="mhmtemzilo-muted">{ note }</p> }
		</Widget>
	);
}

export default function App() {
	const data = pageData();
	const services = data.services || [];
	const local = data.exportHeaders || [];
	const labels = data.statusLabels || {};

	const [ step, setStep ] = useState( 1 );
	const [ file, setFile ] = useState( null );
	const [ reading, setReading ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ problem, setProblem ] = useState( '' );
	const [ items, setItems ] = useState( [] );
	const [ notify, setNotify ] = useState( true );
	const [ importId, setImportId ] = useState( '' );
	const [ undone, setUndone ] = useState( false ); // The last import, from the first step.
	const [ over, setOver ] = useState( false ); // Another import took the place of this one.
	const [ busy, setBusy ] = useState( null ); // { kind: 'check'|'add'|'undo', done, total }
	const body = useRef( null );
	const seen = useRef( 1 );

	const heading = `${ step }-${ busy && busy.kind !== 'undo' ? 1 : 0 }`;
	useEffect( () => {
		// A new step replaces the content: focus goes to its start, not back to the top of the page.
		if ( seen.current !== heading && seen.current !== 1 ) {
			body.current?.focus();
		}
		seen.current = heading;
	}, [ heading ] );

	const writing = !! busy && busy.kind !== 'check';
	useEffect( () => {
		if ( ! writing ) {
			return undefined;
		}
		const warn = ( e ) => e.preventDefault();
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ writing ] );

	const at = ( field ) => ( file ? file.fields.indexOf( field ) : -1 );
	const suggestion = useMemo(
		() =>
			file
				? orderOf( dateTexts( file.rows, file.fields ) )
				: { order: 'none', sample: '' },
		[ file ]
	);
	const serviceNames = distinct( file ? file.rows : [], at( 'service' ) );
	const statuses = distinct( file ? file.rows : [], at( 'status' ) );
	const statusNames = statuses.filter(
		( s ) => statusKind( s.value, labels ) === 'ask'
	);
	const order = file?.order || suggestion.order;

	// Services with an equal name are chosen as soon as a column is the service column; choices already made stay.
	const withServices = ( next ) => {
		const names = distinct( next.rows, next.fields.indexOf( 'service' ) );
		const known = Object.fromEntries(
			names.map( ( n ) => [ n.key, sameService( n.value, services ) ] )
		);
		return { ...next, services: { ...known, ...next.services } };
	};

	const read = async ( chosen ) => {
		setReading( true );
		setError( '' );
		setProblem( '' );
		setFile( null );
		try {
			if ( chosen.size > MAX_BYTES ) {
				throw new FileError( 'size' );
			}
			const { header, rows } = parse(
				decode(
					new Uint8Array( await chosen.arrayBuffer() ),
					data.siteLocale || '',
					document.documentElement.lang
				)
			);
			const clean = rows.map( ( r ) => ( {
				...r,
				cells: r.cells.map( unprotect ),
			} ) );
			const first = clean.find( ( r ) => r.whole );
			setFile(
				withServices( {
					name: chosen.name,
					header,
					rows: clean,
					fields: guess(
						header,
						first ? first.cells : [],
						local,
						Object.fromEntries(
							FIELDS.map( ( f ) => [ f, fieldLabel( f ) ] )
						)
					),
					order: '',
					services: {},
					statuses: {},
				} )
			);
		} catch ( e ) {
			setError( fileError( e ) );
		}
		setReading( false );
	};

	const change = ( part ) => {
		setProblem( '' );
		// Another date column asks its own question about day and month.
		setFile(
			withServices( {
				...file,
				...( part.fields ? { order: '' } : {} ),
				...part,
			} )
		);
	};

	const check = async () => {
		const [ lacking ] = missing( file.fields );
		if ( lacking ) {
			setProblem( missingText( lacking ) );
			return;
		}
		if ( order === '' ) {
			setProblem(
				sprintf(
					/* translators: %s: a date from the file, e.g. 05/01/2027. */
					__( 'Choose which day “%s” is.', 'mhm-temzilo' ),
					suggestion.sample
				)
			);
			return;
		}
		const prepared = prepare( {
			rows: file.rows,
			fields: file.fields,
			order,
			services: file.services,
			statuses: Object.fromEntries(
				statuses.map( ( s ) => {
					const kind = statusKind( s.value, labels );
					return [
						s.key,
						kind === 'import' ||
							( kind === 'ask' && !! file.statuses[ s.key ] ),
					];
				} )
			),
		} );
		const total = prepared.filter( ( i ) => i.send ).length;
		setProblem( '' );
		setError( '' );
		setBusy( { kind: 'check', done: 0, total } );
		try {
			setItems(
				await run(
					prepared,
					( rows ) => sendImportRows( rows ),
					( all, done ) => setBusy( { kind: 'check', done, total } )
				)
			);
			setStep( 2 );
		} catch ( e ) {
			setProblem( errorMessage( e ) );
		}
		setBusy( null );
	};

	// Writes the rows still waiting; `known` = the import to go on with.
	const add = async ( list, known ) => {
		const total = list.filter( ( i ) => i.send ).length;
		const before = list.filter( ( i ) => i.id ).length;
		setError( '' );
		setBusy( { kind: 'add', done: before, total } );
		let id = known;
		try {
			if ( ! id ) {
				( { import_id: id } = await patiently( () =>
					startImport( total, notify )
				) );
				setImportId( id );
			}
			setItems( list );
			await run(
				list,
				( rows ) => sendImportRows( rows, id ),
				( all, done ) => {
					setItems( all );
					setBusy( { kind: 'add', done, total } );
				}
			);
			setStep( 3 );
		} catch ( e ) {
			setError( errorMessage( e ) );
			setOver( e?.code === 'mhmtemzilo_import_over' );
			// Not even started: the check stays open.
			if ( id ) {
				setStep( 3 );
			}
		}
		setBusy( null );
	};

	const names = stepNames();
	const toList = {
		label: __( 'Appointments', 'mhm-temzilo' ),
		href: data.listUrl,
	};
	const back =
		step === 2
			? {
					label: names[ 0 ],
					href: '#',
					onClick: ( e ) => {
						e.preventDefault();
						setError( '' );
						setStep( 1 );
					},
				}
			: toList;
	const last = data.lastImport;

	let content;
	if ( busy && busy.kind === 'check' ) {
		content = (
			<Progress
				label={ __( 'Checking the rows…', 'mhm-temzilo' ) }
				done={ busy.done }
				total={ busy.total }
			/>
		);
	} else if ( busy && busy.kind === 'add' ) {
		content = (
			<Progress
				label={ sprintf(
					/* translators: 1: rows done, 2: rows in all. */
					__( 'Adding: %1$d of %2$d', 'mhm-temzilo' ),
					busy.done,
					busy.total
				) }
				done={ busy.done }
				total={ busy.total }
				note={ __(
					'Keep this page open until it has finished. If it is closed, the appointments added so far stay; import the same file again to go on.',
					'mhm-temzilo'
				) }
			/>
		);
	} else if ( step === 1 ) {
		content = (
			<StepFile
				file={ file }
				reading={ reading }
				error={ error }
				problem={ problem }
				services={ services }
				suggestion={ suggestion }
				serviceNames={ serviceNames }
				statusNames={ statusNames }
				onFile={ read }
				onChange={ change }
				onNext={ check }
				undo={
					last &&
					! file && (
						<Undo
							id={ last.id }
							count={ last.count }
							title={ __( 'Last import', 'mhm-temzilo' ) }
							intro={ sprintf(
								/* translators: %d: number of appointments. */
								_n(
									'Your last import added %d appointment.',
									'Your last import added %d appointments.',
									last.count,
									'mhm-temzilo'
								),
								last.count
							) }
							onBusy={ ( on ) =>
								setBusy( on ? { kind: 'undo' } : null )
							}
							onDone={ () => setUndone( true ) }
						/>
					)
				}
			/>
		);
	} else if ( step === 2 ) {
		content = (
			<StepCheck
				items={ items }
				services={ services }
				clash={ clashes( items, services, data.bufferMin || 0 ) }
				error={ error }
				replaces={ !! data.replacesImport && ! undone }
				notify={ notify }
				onNotify={ setNotify }
				onBack={ () => {
					setError( '' );
					setStep( 1 );
				} }
				onAdd={ () =>
					// Only what the check accepted is written; the rest keeps its reason.
					add(
						items.map( ( i ) =>
							i.result === 'ok'
								? { ...i, result: '' }
								: { ...i, send: null }
						),
						''
					)
				}
			/>
		);
	} else {
		content = (
			<StepResult
				file={ file }
				items={ items }
				importId={ importId }
				error={ error }
				listUrl={ data.listUrl }
				onResume={ over ? undefined : () => add( items, importId ) }
				onBusy={ ( on ) => setBusy( on ? { kind: 'undo' } : null ) }
			/>
		);
	}

	return (
		<div className="mhmtemzilo-import">
			<PageHeader
				level={ 1 }
				title={ __(
					'Import appointments from a CSV file',
					'mhm-temzilo'
				) }
				back={ busy ? undefined : back }
			/>
			<ol
				className="mhmtemzilo-import__steps"
				aria-label={ __( 'Steps', 'mhm-temzilo' ) }
			>
				{ names.map( ( name, i ) => (
					<li
						key={ name }
						aria-current={ i + 1 === step ? 'step' : undefined }
					>
						{ `${ i + 1 }. ${ name }` }
					</li>
				) ) }
			</ol>
			<div
				ref={ body }
				className="mhmtemzilo-import__body"
				role="group"
				aria-label={ names[ step - 1 ] }
				tabIndex={ -1 }
			>
				{ services.length === 0 ? (
					<Notice tone="warning">
						{ __(
							'There is no bookable service yet. Add one first; then the appointments of the file can be matched to it.',
							'mhm-temzilo'
						) }
					</Notice>
				) : (
					content
				) }
			</div>
		</div>
	);
}
