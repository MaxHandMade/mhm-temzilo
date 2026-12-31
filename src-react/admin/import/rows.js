/**
 * From the file's rows and the owner's answers to what the server gets, and from the server's answers to what the
 * screen shows. No screen, no network of its own.
 */
import { splitDateTime, toDay, toTime } from './dates';

export const BATCH = 25;

/** Longest value per field, as the server takes it; a longer one never reaches the request. */
const LENGTHS = { name: 190, phone: 60, email: 190 };

const STATUS_IMPORT = [
	'confirmed',
	'approved',
	'accepted',
	'active',
	'scheduled',
];
const STATUS_SKIP = [
	'cancelled',
	'canceled',
	'no-show',
	'rejected',
	'declined',
	'expired',
	'completed',
];

// Comparable form of a service name or status: case and spaces at the ends do not count.
export const keyOf = ( value ) => String( value ).trim().toLowerCase();

/**
 * What a status word means without asking.
 *
 * @param {string} value  Cell.
 * @param {Object} labels Our own labels in the site language, by status.
 * @return {string} 'import' | 'skip' | 'ask'.
 */
export function statusKind( value, labels = {} ) {
	const key = keyOf( value );
	const own = ( names ) =>
		names.some( ( n ) => labels[ n ] && keyOf( labels[ n ] ) === key );
	if ( STATUS_IMPORT.includes( key ) || own( [ 'confirmed' ] ) ) {
		return 'import';
	}
	return STATUS_SKIP.includes( key ) ||
		own( [ 'cancelled', 'expired', 'no_show', 'completed' ] )
		? 'skip'
		: 'ask';
}

/**
 * The different values of one column, in order of appearance.
 *
 * @param {Array<Object>} rows   Parsed rows.
 * @param {number}        column Column, -1 = none.
 * @return {Array<{key:string, value:string, count:number}>} Values.
 */
export function distinct( rows, column ) {
	const out = new Map();
	for ( const row of column < 0 ? [] : rows ) {
		if ( ! row.whole ) {
			continue;
		}
		const value = row.cells[ column ].trim();
		const known = out.get( keyOf( value ) );
		if ( known ) {
			known.count++;
		} else {
			out.set( keyOf( value ), { key: keyOf( value ), value, count: 1 } );
		}
	}
	return [ ...out.values() ];
}

/**
 * The service to preselect: the only one with an equal name.
 *
 * @param {string}        value    Name in the file.
 * @param {Array<Object>} services Bookable services { value, name }.
 * @return {string} Its value, or '' (do not import).
 */
export function sameService( value, services ) {
	const equal = services.filter(
		( s ) => keyOf( s.name ) === keyOf( value )
	);
	return equal.length === 1 ? equal[ 0 ].value : '';
}

/**
 * Every date cell that is read, for the question about day and month.
 *
 * @param {Array<Object>} rows   Parsed rows.
 * @param {Array<string>} fields Field per column.
 * @return {Array<string>} Date texts.
 */
export function dateTexts( rows, fields ) {
	const at = fields.includes( 'datetime' )
		? fields.indexOf( 'datetime' )
		: fields.indexOf( 'date' );
	const end = fields.indexOf( 'end' );
	const out = [];
	for ( const row of rows ) {
		if ( row.whole ) {
			out.push(
				...[ at, end ]
					.filter( ( i ) => i >= 0 )
					.map( ( i ) => splitDateTime( row.cells[ i ] ).date )
			);
		}
	}
	return out;
}

/**
 * @param {Object} get   Cell reader.
 * @param {string} order Order of day and month.
 * @return {{start:string, end:string, reason:string}} Times for the server; `reason` when one cannot be read.
 */
function times( get, order ) {
	let day;
	let time;
	if ( get.has( 'datetime' ) ) {
		( { date: day, time } = splitDateTime( get( 'datetime' ) ) );
	} else {
		const cell = splitDateTime( get( 'date' ) );
		day = cell.date;
		// Spreadsheets write a bare date as "05.01.2027 00:00"; any other time there contradicts the time column.
		if ( cell.time && /[1-9]/.test( cell.time ) ) {
			day = '';
		}
		time = get( 'start' );
	}
	day = toDay( day, order );
	time = toTime( time );
	if ( ! day || ! time ) {
		return { start: '', end: '', reason: 'time' };
	}
	const start = `${ day }T${ time }`;
	const last = get( 'end' );
	if ( last === '' ) {
		return { start, end: '', reason: '' };
	}
	const cell = splitDateTime( last );
	const endDay = cell.time ? toDay( cell.date, order ) : day;
	const endTime = toTime( cell.time || cell.date );
	return endDay && endTime
		? { start, end: `${ endDay }T${ endTime }`, reason: '' }
		: { start, end: '', reason: 'end' };
}

/**
 * Turns the rows into requests. A row the server need not see says why.
 *
 * @param {Object}        input
 * @param {Array<Object>} input.rows     Parsed rows.
 * @param {Array<string>} input.fields   Field per column.
 * @param {string}        input.order    'dmy' | 'mdy'.
 * @param {Object}        input.services Service value by key of the name in the file ('' = do not import).
 * @param {Object}        input.statuses Whether to import, by key of the status.
 * @return {Array<Object>} { line, cells, name, service, when, result, reason, send }: `result` is '' while `send` waits
 * for the server.
 */
export function prepare( { rows, fields, order, services, statuses } ) {
	return rows.map( ( row ) => {
		const get = ( field ) => {
			const i = fields.indexOf( field );
			return i < 0 ? '' : ( row.cells[ i ] ?? '' ).trim();
		};
		get.has = ( field ) => fields.includes( field );
		const name =
			get( 'name' ) ||
			[ get( 'first_name' ), get( 'last_name' ) ]
				.filter( Boolean )
				.join( ' ' );
		const item = {
			line: row.line,
			cells: row.cells,
			name,
			service: get( 'service' ),
			when: get.has( 'datetime' )
				? get( 'datetime' )
				: `${ get( 'date' ) } ${ get( 'start' ) }`.trim(),
			email: get( 'email' ),
			result: 'bad',
			reason: '',
			send: null,
		};
		if ( ! row.whole ) {
			return { ...item, reason: 'cells' };
		}
		if ( get.has( 'status' ) && ! statuses[ keyOf( get( 'status' ) ) ] ) {
			return { ...item, result: 'skip', reason: 'status' };
		}
		const service = services[ keyOf( item.service ) ];
		if ( ! service ) {
			return { ...item, result: 'skip', reason: 'service_off' };
		}
		const { start, end, reason } = times( get, order );
		if ( reason ) {
			return { ...item, reason };
		}
		const who = { name, phone: get( 'phone' ), email: item.email };
		if (
			Object.keys( LENGTHS ).some(
				( f ) => [ ...who[ f ] ].length > LENGTHS[ f ]
			)
		) {
			return { ...item, reason: 'text' };
		}
		const [ product, variation ] = service.split( '|' ).map( Number );
		return {
			...item,
			result: '',
			send: {
				line: row.line,
				product_id: product,
				variation_id: variation || 0,
				start,
				...( end ? { end } : {} ),
				...who,
			},
		};
	} );
}

// The service of a sent row, as the page data names it.
export const serviceOf = ( send ) =>
	`${ send.product_id }|${ send.variation_id }`;

const wait = ( ms ) => new Promise( ( done ) => setTimeout( done, ms ) );

/**
 * One request, repeated while the server is busy or out of reach. Repeating is safe: a row that this import has
 * already written is answered with its appointment, not written again.
 *
 * @param {Function} request () => Promise.
 * @param {number}   tries   Attempts in all.
 * @param {number}   pause   First pause in ms; it doubles.
 * @return {Promise<Object>} Answer.
 */
export async function patiently( request, tries = 4, pause = 1500 ) {
	for ( let i = 1; ; i++ ) {
		try {
			return await request();
		} catch ( e ) {
			const status = e?.data?.status;
			if ( i >= tries || ( status && status < 500 ) ) {
				throw e;
			}
			await wait( pause * 2 ** ( i - 1 ) );
		}
	}
}

/**
 * Sends the rows in batches, one after the other, and joins the answers to them.
 *
 * @param {Array<Object>} items  Prepared rows; those without `send` stay as they are.
 * @param {Function}      send   ( rows ) => Promise<{rows}>.
 * @param {Function}      onStep ( items, sent ) after every batch: the rows with the answers so far.
 * @return {Promise<Array<Object>>} All rows with results.
 */
export async function run( items, send, onStep = () => {} ) {
	let out = items;
	const waiting = items.filter( ( i ) => i.send );
	for ( let i = 0; i < waiting.length; i += BATCH ) {
		const batch = waiting.slice( i, i + BATCH ).map( ( r ) => r.send );
		const { rows } = await patiently( () => send( batch ) );
		const answers = new Map( rows.map( ( r ) => [ r.line, r ] ) );
		out = out.map( ( item ) =>
			item.send && answers.has( item.line )
				? { ...item, ...answers.get( item.line ) }
				: item
		);
		onStep( out, Math.min( i + BATCH, waiting.length ) );
	}
	return out;
}

/**
 * Rows to be added that want the same time as an earlier row of the file. The server cannot see this in a dry run; it
 * decides when the rows are written.
 *
 * @param {Array<Object>} items    Checked rows.
 * @param {Array<Object>} services Services { value, capacity }.
 * @param {number}        pause    Break after an appointment, minutes.
 * @return {Map<number, number>} Row number → the earlier row's number.
 */
export function clashes( items, services, pause = 0 ) {
	const seats = new Map( services.map( ( s ) => [ s.value, s.capacity ] ) );
	const taken = [];
	const out = new Map();
	for ( const item of items ) {
		if ( item.result !== 'ok' || ! item.send ) {
			continue;
		}
		const from = Date.parse( item.start );
		const to = from + ( item.minutes + pause ) * 60000;
		const product = item.send.product_id;
		const near = taken.filter( ( t ) => t.from < to && from < t.to );
		const other = near.find(
			( t ) => t.product !== product || t.from !== from
		);
		const full =
			near.length >= ( seats.get( serviceOf( item.send ) ) || 1 );
		if ( other || full ) {
			out.set( item.line, ( other || near[ 0 ] ).line );
		} else {
			taken.push( { from, to, product, line: item.line } );
		}
	}
	return out;
}
