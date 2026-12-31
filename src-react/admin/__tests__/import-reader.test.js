/**
 * CSV import without the screen: decoding, splitting, column guesses, dates, times, rows for the server.
 */
import { TextDecoder, TextEncoder } from 'util';

import {
	FileError,
	MAX_ROWS,
	decode,
	parse,
	unprotect,
	write,
} from '../import/csv';
import { EXPORT_HEADERS, guess, isOwnExport, missing } from '../import/columns';
import { orderOf, splitDateTime, toDay, toTime } from '../import/dates';
import {
	clashes,
	dateTexts,
	distinct,
	patiently,
	prepare,
	run,
	sameService,
	statusKind,
} from '../import/rows';

global.TextDecoder = TextDecoder;

const bytes = ( text ) => new TextEncoder().encode( text );
const code = ( work ) => {
	try {
		work();
	} catch ( e ) {
		return e instanceof FileError ? [ e.code, e.value ] : e;
	}
	return null;
};

describe( 'decode', () => {
	it( 'reads UTF-8 with and without a mark, and UTF-16', () => {
		expect( decode( bytes( 'Ad;Işık' ) ) ).toBe( 'Ad;Işık' );
		expect( decode( bytes( '\uFEFFAd;Işık' ) ) ).toBe( 'Ad;Işık' );
		const le = new Uint8Array( Buffer.from( '\uFEFFAd;Işık', 'utf16le' ) );
		expect( decode( le ) ).toBe( 'Ad;Işık' );
		const be = Buffer.from( '\uFEFFAd;Işık', 'utf16le' ).swap16();
		expect( decode( new Uint8Array( be ) ) ).toBe( 'Ad;Işık' );
	} );

	it( 'falls back to the Windows page of the site language', () => {
		// 0xFE is ş in windows-1254, ţ in windows-1250 and þ in windows-1252.
		const old = new Uint8Array( [ 0x41, 0xfe ] );
		expect( decode( old, 'tr-TR' ) ).toBe( 'Aş' );
		expect( decode( old, 'pl-PL' ) ).toBe( 'Aţ' );
		expect( decode( old, 'de-DE' ) ).toBe( 'Aþ' );
		expect( decode( old ) ).toBe( 'Aþ' );
		expect( decode( old, 'ru_RU' ) ).toBe( 'Aю' );
	} );

	it( 'takes the site language before the language of the user', () => {
		const old = new Uint8Array( [ 0x41, 0xfe ] );
		expect( decode( old, 'tr_TR', 'en-US' ) ).toBe( 'Aş' );
		expect( decode( old, 'en_US', 'tr-TR' ) ).toBe( 'Aş' );
	} );

	it( 'names an Excel file and a binary file', () => {
		expect( code( () => decode( bytes( 'PK\x03\x04…' ) ) ) ).toEqual( [
			'excel',
			0,
		] );
		expect(
			code( () =>
				decode( new Uint8Array( [ 0xd0, 0xcf, 0x11, 0xe0, 1 ] ) )
			)
		).toEqual( [ 'excel', 0 ] );
		expect( code( () => decode( bytes( 'a\0b' ) ) ) ).toEqual( [
			'unreadable',
			0,
		] );
	} );
} );

describe( 'parse', () => {
	it( 'finds the separator by the rows, not by the header alone', () => {
		for ( const s of [ ';', ',', '\t' ] ) {
			const text = [ 'Date', 'Name, first', 'Time' ]
				.map( ( h ) => ( s === ',' ? `"${ h }"` : h ) )
				.join( s );
			const file = parse( `${ text }\n1${ s }2${ s }3\n` );
			expect( file.header ).toEqual( [ 'Date', 'Name, first', 'Time' ] );
			expect( file.rows[ 0 ].cells ).toEqual( [ '1', '2', '3' ] );
		}
	} );

	it( 'follows RFC 4180 and counts rows as a spreadsheet does', () => {
		const file = parse(
			'a;b\r\n"x ""y""";"line 1\nline 2"\r\n\r\n;\r\n5" pipe;last'
		);
		expect( file.rows ).toEqual( [
			{ line: 2, cells: [ 'x "y"', 'line 1\nline 2' ], whole: true },
			{ line: 5, cells: [ '5" pipe', 'last' ], whole: true },
		] );
	} );

	it( 'marks a row with another number of cells and does not shift it', () => {
		const file = parse( 'a;b;c\n1;2;3\n1;2\n1;2;3;4\n1;2;3' );
		expect( file.rows.map( ( r ) => r.whole ) ).toEqual( [
			true,
			false,
			false,
			true,
		] );
	} );

	it( 'reads a quote after a space as an opening quote', () => {
		const file = parse( 'a, b\n1, "Veli, Ali" \n2,x "y"\n3,""' );
		expect( file.rows.map( ( r ) => r.cells[ 1 ].trim() ) ).toEqual( [
			'Veli, Ali',
			'x "y"',
			'',
		] );
	} );

	it( "takes Excel's separator line", () => {
		const file = parse( 'sep=,\na,b\n1,2' );
		expect( file.header ).toEqual( [ 'a', 'b' ] );
		expect( file.rows[ 0 ].line ).toBe( 3 );
	} );

	it( 'stops at a file that cannot be used', () => {
		expect( code( () => parse( '' ) ) ).toEqual( [ 'empty', 0 ] );
		expect( code( () => parse( 'a;b\n' ) ) ).toEqual( [ 'empty', 0 ] );
		expect( code( () => parse( 'only one\nx' ) ) ).toEqual( [
			'columns',
			0,
		] );
		expect( code( () => parse( 'a;b\n1;2\n"3;4\n5;6\n' ) ) ).toEqual( [
			'quote',
			3,
		] );
		const rows = ( n ) => 'a;b\n' + '1;2\n'.repeat( n );
		expect( parse( rows( MAX_ROWS ) ).rows ).toHaveLength( MAX_ROWS );
		expect( code( () => parse( rows( MAX_ROWS + 1 ) ) ) ).toEqual( [
			'rows',
			MAX_ROWS + 1,
		] );
	} );
} );

describe( 'own export', () => {
	const values = [
		'=HYPERLINK("http://x.test")',
		'+90 555',
		'  -5',
		'＝1',
		'@a',
		'\u00A0=x',
		'plain; "quoted"',
		'a\nb',
		'',
	];

	it( 'gives a protected cell back as it was', () => {
		const file = parse(
			write( [
				[ 'a', 'b' ],
				...values.map( ( v ) => [ v, 'x' ] ),
			] ).slice( 1 )
		);
		expect( file.rows.map( ( r ) => unprotect( r.cells[ 0 ] ) ) ).toEqual(
			values
		);
		expect( file.rows[ 0 ].cells[ 0 ] ).toBe(
			'\'=HYPERLINK("http://x.test")'
		);
	} );

	it( 'keeps the leading zero of a phone number', () => {
		const text = write( [ [ '0555', '12', '01/02' ] ] );
		expect( text ).toBe( '\uFEFF"=""0555""";12;01/02\r\n' );
	} );

	it( 'leaves an apostrophe that somebody typed', () => {
		expect( unprotect( "'t Hart" ) ).toBe( "'t Hart" );
		expect( unprotect( '="05551234567"' ) ).toBe( '05551234567' );
		expect( unprotect( '="+90 (555) 12-34"' ) ).toBe( '+90 (555) 12-34' );
		expect( unprotect( '="A1"' ) ).toBe( '="A1"' );
	} );

	it( 'is known by its whole header', () => {
		const local = [
			'Tarih',
			'Saat',
			'Hizmet',
			'Ad',
			'Telefon',
			'E-posta',
			'Randevu durumu',
			'Ödeme durumu',
			'Sipariş no',
			'Cevaplar',
		];
		expect( isOwnExport( local, local ) ).toBe( true );
		expect(
			isOwnExport( [ ...EXPORT_HEADERS, 'Answers', 'X' ], local )
		).toBe( true );
		expect( isOwnExport( local.slice( 0, 5 ), local ) ).toBe( false );
		expect( guess( local, [], local ) ).toEqual( [
			'date',
			'start',
			'service',
			'name',
			'phone',
			'email',
			'status',
			'',
			'',
			'',
		] );
	} );
} );

describe( 'column guesses', () => {
	it( 'knows common names and uses a field once', () => {
		expect(
			guess(
				[
					'Event Type Name',
					'Start Date & Time',
					'End Date & Time',
					'Invitee First Name',
					'Invitee Last Name',
					'Invitee Email',
					'E-mail',
					'Notes',
				],
				[],
				[]
			)
		).toEqual( [
			'service',
			'datetime',
			'end',
			'first_name',
			'last_name',
			'email',
			'',
			'',
		] );
	} );

	it( 'knows the names our own screen uses', () => {
		const labels = { name: 'Müşteri adı', status: 'Durum' };
		expect(
			guess( [ 'DURUM', 'müşteri adı', '' ], [], [], labels )
		).toEqual( [ 'status', 'name', '' ] );
	} );

	it( 'sees a date and time in one cell', () => {
		const names = [ 'Start time', 'Customer' ];
		expect( guess( names, [ '2027-01-05 10:00' ], [] )[ 0 ] ).toBe(
			'datetime'
		);
		expect( guess( names, [ '10:00' ], [] )[ 0 ] ).toBe( 'start' );
		expect(
			guess( [ 'Date', 'x' ], [ '05.01.2027 00:00' ], [] )[ 0 ]
		).toBe( 'date' );
	} );

	it( 'says what is missing', () => {
		expect( missing( [ 'date', 'service', 'last_name' ] ) ).toEqual( [
			'start',
		] );
		expect( missing( [ 'datetime', 'service', 'name' ] ) ).toEqual( [] );
		expect( missing( [ '', '' ] ) ).toEqual( [
			'date',
			'start',
			'service',
			'name',
		] );
	} );
} );

describe( 'dates', () => {
	it( 'asks when no row tells the order', () => {
		expect( orderOf( [ '05/01/2027', '07/01/2027' ] ) ).toEqual( {
			order: '',
			sample: '05/01/2027',
		} );
	} );

	it( 'suggests an order and shows a date that depends on it', () => {
		expect( orderOf( [ '13/01/2027', '05/01/2027' ] ) ).toEqual( {
			order: 'dmy',
			sample: '05/01/2027',
		} );
		expect( orderOf( [ '01/13/2027' ] ).order ).toBe( 'mdy' );
		expect( orderOf( [ '13/01/2027', '01/13/2027' ] ).order ).toBe(
			'mixed'
		);
		expect( orderOf( [ '2027-01-05', '' ] ).order ).toBe( 'none' );
		// Nothing depends on the order: no question.
		expect( orderOf( [ '05/05/2027' ] ).order ).toBe( 'dmy' );
		expect( orderOf( [ '31/31/2027' ] ).order ).toBe( 'dmy' );
	} );

	it( 'never rolls a day over', () => {
		expect( toDay( '31/02/2027', 'dmy' ) ).toBe( '' );
		expect( toDay( '29.02.2028', 'dmy' ) ).toBe( '2028-02-29' );
		expect( toDay( '2027-02-29', '' ) ).toBe( '' );
		expect( toDay( '05/01/2027', 'dmy' ) ).toBe( '2027-01-05' );
		expect( toDay( '05/01/2027', 'mdy' ) ).toBe( '2027-05-01' );
		expect( toDay( '05/01/2027', '' ) ).toBe( '' );
		expect( toDay( '2027/1/5', 'dmy' ) ).toBe( '2027-01-05' );
		for ( const bad of [ '5 Jan 2027', '05/01/27', '05/01-2027', '' ] ) {
			expect( toDay( bad, 'dmy' ) ).toBe( '' );
		}
	} );

	it( 'reads times with and without an offset', () => {
		const times = {
			'14:30': '14:30',
			'14.30': '14:30',
			'9:05': '09:05',
			'2:30 PM': '14:30',
			'2:30\u202Fpm': '14:30',
			'12:15 a.m.': '00:15',
			'12:15 PM': '12:15',
			'14:30:00': '14:30',
			'14:30:20': '14:30:20',
			'14:30Z': '14:30Z',
			'14:30:00.000+0300': '14:30+03:00',
			'24:00': '',
			'14:60': '',
			'13:00 PM': '',
			'14:30 m': '',
			1430: '',
			'': '',
		};
		for ( const [ text, want ] of Object.entries( times ) ) {
			expect( [ text, toTime( text ) ] ).toEqual( [ text, want ] );
		}
	} );

	it( 'takes date and time apart', () => {
		expect( splitDateTime( '2027-01-05T10:00:00Z' ) ).toEqual( {
			date: '2027-01-05',
			time: '10:00:00Z',
		} );
		expect( splitDateTime( '01/05/2027, 2:30 PM' ) ).toEqual( {
			date: '01/05/2027',
			time: '2:30 PM',
		} );
		expect( splitDateTime( '05.01.2027' ) ).toEqual( {
			date: '05.01.2027',
			time: '',
		} );
	} );
} );

describe( 'answers of the owner', () => {
	it( 'knows some status words and asks for the rest', () => {
		const labels = {
			confirmed: 'Onaylandı',
			cancelled: 'İptal edildi',
			held: 'Tutuldu',
		};
		expect( statusKind( ' ONAYLANDI ', {} ) ).toBe( 'ask' );
		expect( statusKind( 'Onaylandı', labels ) ).toBe( 'import' );
		expect( statusKind( 'Approved', labels ) ).toBe( 'import' );
		expect( statusKind( 'İptal edildi', labels ) ).toBe( 'skip' );
		expect( statusKind( 'No-Show', labels ) ).toBe( 'skip' );
		expect( statusKind( 'Tutuldu', labels ) ).toBe( 'ask' );
		expect( statusKind( '', labels ) ).toBe( 'ask' );
	} );

	it( 'preselects only the one equal name', () => {
		const services = [
			{ value: '1|0', name: 'Saç kesimi' },
			{ value: '2|0', name: 'Boya' },
			{ value: '3|0', name: 'boya' },
		];
		expect(
			sameService( ' saç KESIMI'.replace( 'I', 'i' ), services )
		).toBe( '1|0' );
		expect( sameService( 'Saç', services ) ).toBe( '' );
		expect( sameService( 'Boya', services ) ).toBe( '' );
	} );

	it( 'counts the different values', () => {
		const { rows } = parse( 'a;b\nx;1\nX ;1\ny;1\nz' );
		expect( distinct( rows, 0 ) ).toEqual( [
			{ key: 'x', value: 'x', count: 2 },
			{ key: 'y', value: 'y', count: 1 },
		] );
		expect( distinct( rows, -1 ) ).toEqual( [] );
	} );
} );

describe( 'rows for the server', () => {
	const fields = [
		'date',
		'start',
		'end',
		'service',
		'name',
		'phone',
		'email',
		'status',
	];
	const read = ( lines ) =>
		prepare( {
			rows: parse( 'a;b;c;d;e;f;g;h\n' + lines.join( '\n' ) ).rows,
			fields,
			order: 'dmy',
			services: { cut: '7|0', brow: '' },
			statuses: { ok: true, no: false },
		} );

	it( 'sends what can be read', () => {
		const [ item ] = read( [
			'05.01.2027;10:00;10:30;Cut;Elif;0555;e@x.test;ok',
		] );
		expect( item.send ).toEqual( {
			line: 2,
			product_id: 7,
			variation_id: 0,
			start: '2027-01-05T10:00',
			end: '2027-01-05T10:30',
			name: 'Elif',
			phone: '0555',
			email: 'e@x.test',
		} );
		expect( item.result ).toBe( '' );
	} );

	it( 'says why a row stays here', () => {
		const items = read( [
			'05.01.2027;10:00;;Cut;Elif;;;no',
			'05.01.2027;10:00;;Brow;Elif;;;ok',
			'31.02.2027;10:00;;Cut;Elif;;;ok',
			'05.01.2027;10;;Cut;Elif;;;ok',
			'05.01.2027;10:00;later;Cut;Elif;;;ok',
			`05.01.2027;10:00;;Cut;${ 'a'.repeat( 191 ) };;;ok`,
			'05.01.2027;10:00;Cut',
			'05.01.2027 09:00;10:00;;Cut;Elif;;;ok',
		] );
		expect( items.map( ( i ) => `${ i.result }:${ i.reason }` ) ).toEqual( [
			'skip:status',
			'skip:service_off',
			'bad:time',
			'bad:time',
			'bad:end',
			'bad:text',
			'bad:cells',
			'bad:time',
		] );
		expect( items.every( ( i ) => i.send === null ) ).toBe( true );
	} );

	it( 'joins two name columns and keeps an exact moment', () => {
		const [ item ] = prepare( {
			rows: parse(
				'a;b;c;d;e\nAda;Lovelace;Cut;2027-01-05T10:00:00+01:00;11:00'
			).rows,
			fields: [ 'first_name', 'last_name', 'service', 'datetime', 'end' ],
			order: '',
			services: { cut: '7|9' },
			statuses: {},
		} );
		expect( item.send ).toMatchObject( {
			name: 'Ada Lovelace',
			start: '2027-01-05T10:00+01:00',
			end: '2027-01-05T11:00',
			product_id: 7,
			variation_id: 9,
		} );
	} );

	it( 'asks about every date that is read, also the end', () => {
		const { rows } = parse( 'a;b\n05/01/2027 10:00;05/13/2027 11:00' );
		expect( dateTexts( rows, [ 'datetime', 'end' ] ) ).toEqual( [
			'05/01/2027',
			'05/13/2027',
		] );
	} );

	it( 'sends 25 at a time and joins the answers', async () => {
		const items = read(
			Array.from(
				{ length: 30 },
				() => '05.01.2027;10:00;;Cut;Elif;;;ok'
			).concat( '05.01.2027;10:00;;Cut;Elif;;;no' )
		);
		const sizes = [];
		const steps = [];
		const done = await run(
			items,
			( rows ) => {
				sizes.push( rows.length );
				return Promise.resolve( {
					rows: rows.map( ( r ) => ( {
						line: r.line,
						result: 'ok',
						reason: '',
					} ) ),
				} );
			},
			( all, sent ) => steps.push( sent )
		);
		expect( sizes ).toEqual( [ 25, 5 ] );
		expect( steps ).toEqual( [ 25, 30 ] );
		expect( done.filter( ( i ) => i.result === 'ok' ) ).toHaveLength( 30 );
		expect( done[ 30 ].reason ).toBe( 'status' );
	} );

	it( 'repeats a busy or lost request, not a refused one', async () => {
		const busy = { data: { status: 503 } };
		const request = jest
			.fn()
			.mockRejectedValueOnce( busy )
			.mockRejectedValueOnce( { code: 'fetch_error' } )
			.mockResolvedValue( 'done' );
		await expect( patiently( request, 4, 1 ) ).resolves.toBe( 'done' );
		expect( request ).toHaveBeenCalledTimes( 3 );

		const over = jest.fn().mockRejectedValue( { data: { status: 409 } } );
		await expect( patiently( over, 4, 1 ) ).rejects.toEqual( {
			data: { status: 409 },
		} );
		expect( over ).toHaveBeenCalledTimes( 1 );

		const dead = jest.fn().mockRejectedValue( busy );
		await expect( patiently( dead, 3, 1 ) ).rejects.toBe( busy );
		expect( dead ).toHaveBeenCalledTimes( 3 );
	} );

	it( 'marks later rows that want a taken time', () => {
		const at = ( line, start, product = 1 ) => ( {
			line,
			start: `2027-01-05T${ start }:00Z`,
			minutes: 30,
			result: 'ok',
			send: { product_id: product, variation_id: 0 },
		} );
		const services = [
			{ value: '1|0', capacity: 1 },
			{ value: '2|0', capacity: 2 },
		];
		const found = ( items, pause ) => [
			...clashes( items, services, pause ),
		];
		expect(
			found( [ at( 2, '10:00' ), at( 3, '10:30' ), at( 4, '10:15' ) ] )
		).toEqual( [ [ 4, 2 ] ] );
		expect( found( [ at( 2, '10:00' ), at( 3, '10:30' ) ], 15 ) ).toEqual( [
			[ 3, 2 ],
		] );
		expect(
			found( [
				at( 2, '10:00', 2 ),
				at( 3, '10:00', 2 ),
				at( 4, '10:00', 2 ),
				at( 5, '10:00', 1 ),
			] )
		).toEqual( [
			[ 4, 2 ],
			[ 5, 2 ],
		] );
	} );
} );

describe( 'our own export comes back in every language', () => {
	const { readFileSync, readdirSync } = require( 'fs' );
	const dir = `${ process.cwd() }/languages/`;
	const files = readdirSync( dir ).filter( ( f ) => f.endsWith( '.po' ) );

	it( 'covers the eight translations', () => {
		expect( files ).toHaveLength( 8 );
	} );

	it.each( files )( '%s', ( file ) => {
		const entries = readFileSync( dir + file, 'utf8' )
			.split( /\r?\n\r?\n/ )
			.map( ( entry ) => entry.split( /\r?\n/ ) );
		const t = ( text ) => {
			const entry = entries.find(
				( lines ) =>
					lines.includes( `msgid "${ text }"` ) &&
					! lines.some( ( l ) => l.startsWith( 'msgctxt' ) )
			);
			const found = entry
				.find( ( l ) => l.startsWith( 'msgstr "' ) )
				.slice( 8, -1 );
			expect( found ).not.toBe( '' );
			return found;
		};
		// The order of Admin\Csv::headers().
		const local = [ ...EXPORT_HEADERS, 'Answers' ].map( ( h ) => t( h ) );
		const label = t( 'Confirmed' );
		const line = [
			'2027-01-05',
			'10:00',
			'Cut; "short"',
			'-Elif',
			'05550102030',
			'elif@example.com',
			label,
			'',
			'',
			'a: b',
		];
		const [ header, row ] = [
			parse( write( [ local, line ] ) ).header,
			parse( write( [ local, line ] ) ).rows[ 0 ],
		];
		expect( isOwnExport( header, local ) ).toBe( true );
		expect( row.cells.map( unprotect ) ).toEqual( line );
		expect( guess( header, line, local ) ).toEqual( [
			'date',
			'start',
			'service',
			'name',
			'phone',
			'email',
			'status',
			'',
			'',
			'',
		] );
		expect( statusKind( label, { confirmed: label } ) ).toBe( 'import' );
	} );
} );
