/**
 * Dates and times as they stand in the file. Nothing is guessed silently: a day that does not exist is not read, and
 * the order of day and month is an answer the owner sees (and can switch). Time zones are the server's business: a time
 * without an offset goes there as the site's wall clock.
 */

const DATE = /^(\d{1,4})\s*([-/.])\s*(\d{1,2})\s*\2\s*(\d{1,4})$/;
const DATE_AND_TIME =
	/^(\d{1,4}\s*[-/.]\s*\d{1,2}\s*[-/.]\s*\d{1,4})(?:T|,?\s+)(.+)$/i;
const TIME =
	/^(\d{1,2})[:.](\d{2})(?::(\d{2})(?:\.\d+)?)?\s*(?:([ap])\.?m\.?)?\s*(z|[+-]\d{2}:?\d{2})?$/i;

const two = ( n ) => String( n ).padStart( 2, '0' );

/**
 * @param {string} text Cell.
 * @return {{year:number, a:number, b:number, order:string}|null} `order` 'ymd' when the year comes first, else '' and
 * `a`, `b` are the two numbers in the file's order.
 */
function parts( text ) {
	const m = DATE.exec( text.trim() );
	if ( ! m ) {
		return null;
	}
	const [ first, a, last ] = [ m[ 1 ], m[ 3 ], m[ 4 ] ];
	if ( first.length === 4 && last.length <= 2 ) {
		return { year: +first, a: +a, b: +last, order: 'ymd' };
	}
	return first.length <= 2 && last.length === 4
		? { year: +last, a: +first, b: +a, order: '' }
		: null;
}

/**
 * Date and time of one cell apart; a cell with a date alone has no time.
 *
 * @param {string} text Cell.
 * @return {{date:string, time:string}} Parts.
 */
export function splitDateTime( text ) {
	const m = DATE_AND_TIME.exec( String( text ).trim() );
	return m
		? { date: m[ 1 ], time: m[ 2 ].trim() }
		: { date: String( text ).trim(), time: '' };
}

/**
 * @param {string} text  Date.
 * @param {string} order 'dmy' | 'mdy', used only when the year is not first.
 * @return {string} `Y-m-d`, or '' when it cannot be read or the day does not exist.
 */
export function toDay( text, order ) {
	const p = parts( text );
	if ( ! p || ( ! p.order && order !== 'dmy' && order !== 'mdy' ) ) {
		return '';
	}
	const monthFirst = p.order === 'ymd' || order === 'mdy';
	const [ month, day ] = monthFirst ? [ p.a, p.b ] : [ p.b, p.a ];
	const date = new Date( Date.UTC( p.year, month - 1, day ) );
	return p.year > 999 &&
		date.getUTCMonth() === month - 1 &&
		date.getUTCDate() === day
		? `${ p.year }-${ two( month ) }-${ two( day ) }`
		: '';
}

/**
 * What the file says about the order of day and month.
 *
 * @param {Array<string>} texts Date cells.
 * @return {{order:string, sample:string}} order: 'none' (no such date, nothing to ask) | 'dmy' | 'mdy' | 'mixed' | ''
 * (the file does not tell). When every date reads the same in both orders there is nothing to ask either: 'dmy'.
 * `sample`: a date to show, one that reads differently in the two orders if there is one.
 */
export function orderOf( texts ) {
	let sample = '';
	let telling = false;
	let dmy = false;
	let mdy = false;
	for ( const text of texts ) {
		const p = parts( text );
		if ( ! p || p.order ) {
			continue;
		}
		dmy = dmy || ( p.a > 12 && p.b <= 12 );
		mdy = mdy || ( p.b > 12 && p.a <= 12 );
		const both = p.a <= 12 && p.b <= 12 && p.a !== p.b;
		if ( ! sample || ( both && ! telling ) ) {
			sample = text.trim();
			telling = both;
		}
	}
	if ( ! sample ) {
		return { order: 'none', sample };
	}
	if ( dmy && mdy ) {
		return { order: 'mixed', sample };
	}
	if ( mdy ) {
		return { order: 'mdy', sample };
	}
	return { order: dmy || ! telling ? 'dmy' : '', sample };
}

/**
 * `14:30`, `14.30`, `2:30 PM`, with or without seconds and an offset.
 *
 * @param {string} text Cell.
 * @return {string} `HH:MM[:SS][offset]`, or '' when it cannot be read.
 */
export function toTime( text ) {
	const m = TIME.exec( String( text ).trim() );
	if ( ! m ) {
		return '';
	}
	let hour = +m[ 1 ];
	if ( m[ 4 ] ) {
		if ( hour < 1 || hour > 12 ) {
			return '';
		}
		hour = ( hour % 12 ) + ( m[ 4 ].toLowerCase() === 'p' ? 12 : 0 );
	}
	if ( hour > 23 || +m[ 2 ] > 59 || +( m[ 3 ] || 0 ) > 59 ) {
		return '';
	}
	const offset = ( m[ 5 ] || '' )
		.toUpperCase()
		.replace( /^([+-]\d{2})(\d{2})$/, '$1:$2' );
	const seconds = m[ 3 ] && m[ 3 ] !== '00' ? `:${ m[ 3 ] }` : '';
	return `${ two( hour ) }:${ m[ 2 ] }${ seconds }${ offset }`;
}
