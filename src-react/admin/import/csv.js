/**
 * CSV text: decoding a file, splitting it into rows, and writing the rows that were not added. No screen, no network.
 *
 * The first row is the header; `line` is the row number a spreadsheet shows (header = 1), also when a cell holds line
 * breaks or a row is empty.
 */

export const MAX_BYTES = 2 * 1024 * 1024;
export const MAX_ROWS = 2000;

const SEPARATORS = [ ';', ',', '\t' ];

/** A file that cannot be used at all; `code` is turned into a message by the screen. */
export class FileError extends Error {
	constructor( code, value = 0 ) {
		super( code );
		this.code = code;
		this.value = value;
	}
}

const startsWith = ( bytes, head ) =>
	head.every( ( b, i ) => bytes[ i ] === b );

/** Languages whose Windows code page is not the western one. */
const PAGES = {
	'windows-1250': [ 'bs', 'cs', 'hr', 'hu', 'pl', 'ro', 'sk', 'sl', 'sq' ],
	'windows-1251': [ 'be', 'bg', 'mk', 'ru', 'sr', 'uk' ],
	'windows-1253': [ 'el' ],
	'windows-1254': [ 'az', 'tr' ],
	'windows-1255': [ 'he' ],
	'windows-1256': [ 'ar', 'fa' ],
	'windows-1257': [ 'et', 'lt', 'lv' ],
};

/**
 * Bytes to text. UTF-8 and UTF-16 are recognised; bytes that are not valid UTF-8 are read as the Windows code page of
 * the first language that has one of its own. The first row on the screen shows whether that was right.
 *
 * @param {Uint8Array} bytes     File content.
 * @param {...string}  languages Site language, then the user's, e.g. "tr_TR".
 * @return {string} Text without a byte order mark.
 */
export function decode( bytes, ...languages ) {
	// "PK" = XLSX (a ZIP), D0 CF 11 E0 = the older XLS.
	if (
		startsWith( bytes, [ 0x50, 0x4b ] ) ||
		startsWith( bytes, [ 0xd0, 0xcf, 0x11, 0xe0 ] )
	) {
		throw new FileError( 'excel' );
	}
	if ( startsWith( bytes, [ 0xff, 0xfe ] ) ) {
		return new TextDecoder( 'utf-16le' ).decode( bytes );
	}
	if ( startsWith( bytes, [ 0xfe, 0xff ] ) ) {
		return new TextDecoder( 'utf-16be' ).decode( bytes );
	}
	let text;
	try {
		text = new TextDecoder( 'utf-8', { fatal: true } ).decode( bytes );
	} catch ( e ) {
		const page = languages
			.map( ( l ) => String( l ).slice( 0, 2 ).toLowerCase() )
			.map( ( l ) =>
				Object.keys( PAGES ).find( ( p ) => PAGES[ p ].includes( l ) )
			)
			.find( Boolean );
		text = new TextDecoder( page || 'windows-1252' ).decode( bytes );
	}
	if ( text.includes( '\0' ) ) {
		throw new FileError( 'unreadable' );
	}
	return text;
}

/**
 * RFC 4180 rows. A quote inside an unquoted cell is an ordinary character; spaces before an opening quote are not part
 * of the cell.
 *
 * @param {string} text      File text.
 * @param {string} separator One character.
 * @param {number} limit     Stop after this many rows.
 * @return {{rows:Array<Array<string>>, open:number}} Rows, and the number of the row whose quote never closes (0 = none).
 */
function split( text, separator, limit = Infinity ) {
	const rows = [];
	let row = [];
	let cell = '';
	let quoted = false;
	let fresh = true; // Nothing but spaces of this cell has been read.
	const endCell = () => {
		row.push( cell );
		cell = '';
		fresh = true;
	};
	const endRow = () => {
		endCell();
		rows.push( row );
		row = [];
	};
	for ( let i = 0; i < text.length && rows.length < limit; i++ ) {
		const c = text[ i ];
		if ( quoted ) {
			if ( c !== '"' ) {
				cell += c;
			} else if ( text[ i + 1 ] === '"' ) {
				cell += '"';
				i++;
			} else {
				quoted = false;
			}
		} else if ( c === '"' && fresh ) {
			quoted = true;
			fresh = false;
			cell = '';
		} else if ( c === separator ) {
			endCell();
		} else if ( c === '\n' || c === '\r' ) {
			if ( c === '\r' && text[ i + 1 ] === '\n' ) {
				i++;
			}
			endRow();
		} else {
			cell += c;
			fresh = fresh && c.trim() === '';
		}
	}
	if ( rows.length < limit && ( cell !== '' || row.length || ! fresh ) ) {
		endRow();
	}
	return { rows, open: quoted ? rows.length : 0 };
}

const isEmpty = ( row ) => row.every( ( c ) => c.trim() === '' );

/**
 * The separator that gives most of the first rows the header's number of cells (more than one); with a tie, the one
 * with more cells.
 *
 * @param {string} text File text.
 * @return {string} Separator, or '' when none splits the header.
 */
function separatorOf( text ) {
	let best = { separator: '', same: 0, cells: 1 };
	for ( const separator of SEPARATORS ) {
		const rows = split( text, separator, 20 ).rows.filter(
			( r ) => ! isEmpty( r )
		);
		const cells = rows.length ? rows[ 0 ].length : 0;
		const same = rows.filter( ( r ) => r.length === cells ).length;
		if (
			cells > 1 &&
			( same > best.same || ( same === best.same && cells > best.cells ) )
		) {
			best = { separator, same, cells };
		}
	}
	return best.separator;
}

/**
 * @param {string} text File text.
 * @return {{header:Array<string>, rows:Array<{line:number, cells:Array<string>, whole:boolean}>}} `whole` is false when
 * the row has another number of cells than the header: such a row is shown, never shifted into place.
 */
export function parse( text ) {
	// Excel's own hint line "sep=;".
	const hint = /^sep=(.)\r?\n/i.exec( text );
	const body = hint ? text.slice( hint[ 0 ].length ) : text;
	const separator = hint ? hint[ 1 ] : separatorOf( body );
	if ( separator === '' ) {
		throw new FileError( body.trim() === '' ? 'empty' : 'columns' );
	}
	const { rows, open } = split( body, separator );
	const shift = hint ? 2 : 1;
	if ( open ) {
		throw new FileError( 'quote', open - 1 + shift );
	}
	const first = rows.findIndex( ( r ) => ! isEmpty( r ) );
	const header = rows[ first ].map( ( c ) => c.trim() );
	const data = [];
	rows.forEach( ( cells, i ) => {
		if ( i > first && ! isEmpty( cells ) ) {
			data.push( {
				line: i + shift,
				cells,
				whole: cells.length === header.length,
			} );
		}
	} );
	if ( ! data.length ) {
		throw new FileError( 'empty' );
	}
	if ( data.length > MAX_ROWS ) {
		throw new FileError( 'rows', data.length );
	}
	return { header, rows: data };
}

/** Characters that start a formula, also in full width (Admin\Csv::FORMULA_LEADS). */
const FORMULA =
	/^[\t\r\n]|^[\s\u00A0\u0000-\u001F\u007F]*[=+\-@\uFF1D\uFF0B\uFF0D\uFF20]/;

/**
 * Undoes what our export and other careful programs do to a cell: the apostrophe in front of a formula start, and
 * ="0555…" around a number. Any other apostrophe was typed by somebody and stays.
 *
 * @param {string} value Cell.
 * @return {string} The value before the export.
 */
export function unprotect( value ) {
	const digits = /^="([\d\s+()./-]+)"$/.exec( value );
	if ( digits ) {
		return digits[ 1 ];
	}
	return value.startsWith( "'" ) && FORMULA.test( value.slice( 1 ) )
		? value.slice( 1 )
		: value;
}

function protect( value ) {
	let text = FORMULA.test( value ) ? `'${ value }` : value;
	if ( /^(0\d*|\d{16,})$/.test( value ) ) {
		text = `="${ value }"`; // Csv::phoneCell(): Excel keeps the leading zero.
	}
	return /[;"\r\n]/.test( text ) ? `"${ text.replace( /"/g, '""' ) }"` : text;
}

/**
 * The same format as our export: UTF-8 with a byte order mark, semicolons, formulas made harmless.
 *
 * @param {Array<Array<string>>} rows Rows of cells.
 * @return {string} File text.
 */
export const write = ( rows ) =>
	'\uFEFF' +
	rows
		.map( ( r ) => r.map( ( c ) => protect( c ) ).join( ';' ) + '\r\n' )
		.join( '' );
