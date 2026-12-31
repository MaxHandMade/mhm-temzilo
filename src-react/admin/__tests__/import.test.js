/**
 * CSV import screen: matching, the question about day and month, check, writing, stopping half-way, undo.
 */
import '@testing-library/jest-dom';
import { fireEvent, render, screen, within } from '@testing-library/react';
import { TextDecoder, TextEncoder } from 'util';
import apiFetch from '@wordpress/api-fetch';

import App from '../import/App';
import { leftOver } from '../import/StepResult';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
global.TextDecoder = TextDecoder;

const ID = 'a'.repeat( 32 );
let calls;
let answer;
let handlers;

/**
 * Default server: every row is accepted.
 *
 * @param {Object} row   Sent row.
 * @param {string} write Import id, '' in a dry run.
 * @return {Object} Answer.
 */
const accept = ( row, write ) => ( {
	line: row.line,
	result: 'ok',
	reason: '',
	start: `${ row.start }:00Z`,
	local: row.start,
	minutes: 30,
	...( write ? { id: 100 + row.line } : {} ),
} );

beforeEach( () => {
	document.documentElement.lang = 'en-GB';
	calls = [];
	answer = accept;
	handlers = {
		'POST /import': () => ( { import_id: ID } ),
		'POST /import/rows': ( { rows, import_id: id } ) => ( {
			rows: rows.map( ( r ) => answer( r, id ) ),
		} ),
	};
	apiFetch.mockImplementation( async ( { path, method, data } ) => {
		const route = `${ method } ${ path.replace(
			'/mhmtemzilo/v1/admin',
			''
		) }`;
		calls.push( [ route, data ] );
		return handlers[ route ]( data );
	} );
	window.mhmTemziloAdmin = {
		listUrl: 'http://x.test/wp-admin/admin.php?page=mhm-temzilo',
		services: [
			{ value: '7|0', name: 'Cut', minutes: 30, capacity: 1 },
			{ value: '8|0', name: 'Colour', minutes: 60, capacity: 1 },
		],
		bufferMin: 0,
		exportHeaders: [],
		statusLabels: { confirmed: 'Onaylandı' },
		lastImport: null,
	};
} );

const choose = ( text, over = {} ) => {
	const bytes = new TextEncoder().encode( text );
	fireEvent.change( document.querySelector( 'input[type=file]' ), {
		target: {
			files: [
				{
					name: 'book.csv',
					size: bytes.length,
					arrayBuffer: async () => bytes,
					...over,
				},
			],
		},
	} );
};
const press = ( name ) =>
	fireEvent.click( screen.getByRole( 'button', { name } ) );
const pick = ( name, value ) =>
	fireEvent.change( screen.getByLabelText( name ), { target: { value } } );
const sent = ( route ) =>
	calls.filter( ( [ r ] ) => r === route ).map( ( [ , d ] ) => d );

const HEAD = 'Date;Time;Service;Name;Phone;Email;Notes\n';
const FILE =
	HEAD +
	'2027-01-05;10:00;cut;Elif;0555;elif@x.test;short\n' +
	'2027-01-05;10:15;Cut;Mert;;;\n' +
	'2027-01-06;10:00;Brow;Can;;;\n' +
	'2027-02-31;10:00;Cut;Ece;;;\n';

test( 'three_steps_from_file_to_result', async () => {
	const { container } = render( <App /> );
	expect( screen.getByRole( 'heading', { level: 1 } ) ).toHaveTextContent(
		'Import appointments from a CSV file'
	);
	choose( FILE );
	await screen.findByText( 'book.csv' );

	// Step 1: guesses; equal names only; no question about ISO dates.
	expect( screen.getByLabelText( /column “Name” holds/ ) ).toHaveValue(
		'name'
	);
	expect( screen.getByLabelText( /column “Notes” holds/ ) ).toHaveValue( '' );
	expect( screen.getByLabelText( /Temzilo for “cut”/ ) ).toHaveValue( '7|0' );
	expect( screen.getByLabelText( /Temzilo for “Brow”/ ) ).toHaveValue( '' );
	expect( screen.queryByText( 'Dates' ) ).toBeNull();
	expect( calls ).toEqual( [] );

	// Step 2: nothing written.
	press( 'Check the rows' );
	await screen.findByText( '2 of 4 rows will be added.' );
	expect( calls ).toHaveLength( 1 );
	expect( sent( 'POST /import/rows' )[ 0 ] ).toEqual( {
		import_id: '',
		dry_run: true,
		rows: [
			{
				line: 2,
				product_id: 7,
				variation_id: 0,
				start: '2027-01-05T10:00',
				name: 'Elif',
				phone: '0555',
				email: 'elif@x.test',
			},
			{
				line: 3,
				product_id: 7,
				variation_id: 0,
				start: '2027-01-05T10:15',
				name: 'Mert',
				phone: '',
				email: '',
			},
		],
	} );
	// What cannot be added is open first.
	expect(
		screen.getByText( 'Date or time could not be read' )
	).toBeInTheDocument();
	expect( screen.queryByText( 'Elif' ) ).toBeNull();
	fireEvent.click( screen.getByRole( 'link', { name: /To be added/ } ) );
	expect( screen.getByText( 'Elif' ) ).toBeInTheDocument();
	expect( screen.getAllByText( 'Cut' ) ).toHaveLength( 2 ); // The service it goes to, not the word in the file.
	expect(
		screen.getByText( 'Tue, 5 January 2027, 10:00' )
	).toBeInTheDocument();
	expect( screen.getByText( 'May be taken by row 2' ) ).toBeInTheDocument();
	expect(
		screen.getByLabelText( /\(1 of 2 have an email address\)/ )
	).toBeChecked();

	// Step 3: only accepted rows are written; the server has the last word.
	answer = ( row, id ) =>
		row.line === 3
			? { line: 3, result: 'bad', reason: 'taken' }
			: accept( row, id );
	press( 'Add 2 appointments' );
	await screen.findByText( '1 appointment was added to the calendar.' );
	expect( sent( 'POST /import' ) ).toEqual( [ { total: 2, notify: true } ] );
	const write = sent( 'POST /import/rows' )[ 1 ];
	expect( [ write.import_id, write.dry_run ] ).toEqual( [ ID, false ] );
	expect( write.rows.map( ( r ) => r.line ) ).toEqual( [ 2, 3 ] );
	expect( screen.getByText( '3 rows were not added' ) ).toBeInTheDocument();
	expect(
		screen.getByRole( 'link', { name: 'Go to appointments' } )
	).toHaveAttribute( 'href', window.mhmTemziloAdmin.listUrl );
	expect(
		container.querySelector( '[aria-current=step]' )
	).toHaveTextContent( '3. Result' );
	expect( container.querySelector( '[role=group]' ) ).toHaveFocus();
} );

test( 'a_date_that_reads_two_ways_must_be_answered', async () => {
	render( <App /> );
	choose( HEAD + '05/01/2027;10:00;Cut;Elif;;;\n' );
	const day = await screen.findByRole( 'group', {
		name: 'Which day is “05/01/2027”?',
	} );
	const [ dmy, mdy ] = within( day ).getAllByRole( 'radio' );
	expect( dmy ).not.toBeChecked();
	expect( mdy ).not.toBeChecked();
	press( 'Check the rows' );
	expect(
		screen.getByText( 'Choose which day “05/01/2027” is.' )
	).toBeInTheDocument();
	expect( calls ).toEqual( [] );

	fireEvent.click( mdy );
	press( 'Check the rows' );
	await screen.findByText( '1 of 1 rows will be added.' );
	expect( sent( 'POST /import/rows' )[ 0 ].rows[ 0 ].start ).toBe(
		'2027-05-01T10:00'
	);
} );

test( 'a_suggested_order_is_shown_and_can_be_switched', async () => {
	render( <App /> );
	choose(
		HEAD + '13/01/2027;10:00;Cut;Elif;;;\n05/01/2027;10:00;Cut;Mert;;;\n'
	);
	const order = await screen.findByLabelText( 'Order in the file' );
	expect( order ).toHaveValue( 'dmy' );
	expect( screen.getByText( /Tuesday/ ) ).toHaveTextContent( '2027' );
	pick( 'Order in the file', 'mdy' );
	expect( screen.getByText( /Saturday/ ) ).toHaveTextContent( 'May' );
} );

test( 'mixed_dates_stop_the_import', async () => {
	render( <App /> );
	choose(
		HEAD + '13/01/2027;10:00;Cut;Elif;;;\n01/13/2027;10:00;Cut;Mert;;;\n'
	);
	await screen.findByText( /written in two ways/ );
	press( 'Check the rows' );
	expect( calls ).toEqual( [] );
} );

test( 'files_that_cannot_be_used_are_explained', async () => {
	render( <App /> );
	choose( 'PK\x03\x04' );
	expect( await screen.findByText( /This is an Excel file/ ) ).toBeVisible();
	choose( FILE, { size: 3 * 1024 * 1024 } );
	expect( await screen.findByText( /larger than 2 MB/ ) ).toBeVisible();
	choose( HEAD + '1;2;3;4;5;6;7\n'.repeat( 2001 ) );
	expect( await screen.findByText( /2001 rows/ ) ).toBeVisible();
	expect( screen.queryByText( 'Columns' ) ).toBeNull();
} );

test( 'a_field_is_used_once_and_needed_ones_are_asked_for', async () => {
	render( <App /> );
	choose( FILE );
	await screen.findByText( 'book.csv' );
	pick( /column “Notes” holds/, 'name' );
	expect( screen.getByLabelText( /column “Name” holds/ ) ).toHaveValue( '' );
	pick( /column “Notes” holds/, 'datetime' );
	expect( screen.getByLabelText( /column “Date” holds/ ) ).toHaveValue( '' );
	expect( screen.getByLabelText( /column “Time” holds/ ) ).toHaveValue( '' );
	press( 'Check the rows' );
	expect(
		screen.getByText( 'Choose a column for the customer name.' )
	).toBeInTheDocument();
	expect( calls ).toEqual( [] );
} );

test( 'unknown_status_words_are_the_owners_choice', async () => {
	render( <App /> );
	choose(
		'Date;Time;Service;Name;Status\n' +
			'2027-01-05;10:00;Cut;Elif;Onaylandı\n' +
			'2027-01-05;11:00;Cut;Mert;cancelled\n' +
			'2027-01-05;12:00;Cut;Can;Waiting\n' +
			'2027-01-05;13:00;Cut;Ece;\n'
	);
	const waiting = await screen.findByLabelText( /that say “Waiting”/ );
	expect( waiting ).toHaveValue( '' );
	expect( screen.getByLabelText( /that say “\(empty\)”/ ) ).toHaveValue( '' );
	expect( screen.queryByLabelText( /that say “Onaylandı”/ ) ).toBeNull();
	pick( /that say “Waiting”/, 'yes' );
	press( 'Check the rows' );
	await screen.findByText( '2 of 4 rows will be added.' );
	expect(
		sent( 'POST /import/rows' )[ 0 ].rows.map( ( r ) => r.name )
	).toEqual( [ 'Elif', 'Can' ] );
} );

test( 'without_the_box_the_import_does_not_notify', async () => {
	render( <App /> );
	choose( FILE );
	await screen.findByText( 'book.csv' );
	press( 'Check the rows' );
	fireEvent.click( await screen.findByRole( 'checkbox' ) );
	press( 'Add 2 appointments' );
	await screen.findByText( '2 appointments were added to the calendar.' );
	expect( sent( 'POST /import' )[ 0 ].notify ).toBe( false );
} );

const MANY =
	HEAD +
	Array.from(
		{ length: 30 },
		( x, i ) => `2027-01-05;10:00;Cut;Person ${ i };;;\n`
	).join( '' );

test( 'a_stopped_import_goes_on_with_the_rows_left', async () => {
	render( <App /> );
	choose( MANY );
	await screen.findByText( 'book.csv' );
	press( 'Check the rows' );
	await screen.findByText( '30 of 30 rows will be added.' );
	const working = handlers[ 'POST /import/rows' ];
	let n = 0;
	handlers[ 'POST /import/rows' ] = ( data ) => {
		if ( ++n === 2 ) {
			throw { code: 'x', message: 'Broken.', data: { status: 400 } };
		}
		return working( data );
	};
	press( 'Add 30 appointments' );
	expect(
		await screen.findByText( /The import stopped with 5 rows left/ )
	).toHaveTextContent( '25 appointments were added to the calendar.' );
	press( 'Continue' );
	await screen.findByText( '30 appointments were added to the calendar.' );
	expect( sent( 'POST /import' ) ).toHaveLength( 1 );
	const last = calls[ calls.length - 1 ][ 1 ];
	expect( last.import_id ).toBe( ID );
	expect( last.rows.map( ( r ) => r.line ) ).toEqual( [
		27, 28, 29, 30, 31,
	] );
} );

test( 'an_import_that_was_replaced_cannot_go_on', async () => {
	render( <App /> );
	choose( FILE );
	await screen.findByText( 'book.csv' );
	press( 'Check the rows' );
	await screen.findByText( '2 of 4 rows will be added.' );
	handlers[ 'POST /import/rows' ] = () => {
		throw {
			code: 'mhmtemzilo_import_over',
			message: 'Not the current one.',
			data: { status: 409 },
		};
	};
	press( 'Add 2 appointments' );
	await screen.findByText( /Not the current one/ );
	expect( screen.queryByRole( 'button', { name: 'Continue' } ) ).toBeNull();
} );

test( 'an_import_that_does_not_start_leaves_the_check_open', async () => {
	render( <App /> );
	choose( FILE );
	await screen.findByText( 'book.csv' );
	press( 'Check the rows' );
	await screen.findByText( '2 of 4 rows will be added.' );
	handlers[ 'POST /import' ] = () => {
		throw { code: 'x', message: 'No room.', data: { status: 400 } };
	};
	press( 'Add 2 appointments' );
	await screen.findByText( 'No room.' );
	expect(
		screen.getByRole( 'button', { name: 'Add 2 appointments' } )
	).toBeInTheDocument();
	press( 'Back' );
	expect( screen.getByText( 'book.csv' ) ).toBeInTheDocument();
} );

test( 'the_last_import_can_be_undone_from_the_first_step', async () => {
	window.mhmTemziloAdmin.lastImport = { id: ID, at: 1, count: 40 };
	handlers[ `DELETE /import/${ ID }` ] = ( { after } ) =>
		after === 0
			? { deleted: 24, kept: 1, after: 90, done: false }
			: { deleted: 13, kept: 2, after: 120, done: true };
	render( <App /> );
	expect(
		screen.getByText( /Your last import added 40 appointments/ )
	).toBeInTheDocument();
	press( 'Undo the import' );
	expect( calls ).toEqual( [] );
	press( 'Delete 40 appointments' );
	const done = await screen.findByText( /37 appointments deleted/ );
	expect( done ).toHaveTextContent( '3 were kept' );
	expect( calls.map( ( [ , d ] ) => d.after ) ).toEqual( [ 0, 90 ] );
	expect(
		screen.getByRole( 'button', { name: 'Choose a CSV file' } )
	).toBeInTheDocument();
} );

test( 'the_check_says_when_the_last_import_is_replaced', async () => {
	const WARNING = /the last import can no longer be undone/;
	const check = async () => {
		choose( HEAD + '2027-01-05;10:00;Cut;Elif;;;\n' );
		await screen.findByRole( 'button', { name: 'Check the rows' } );
		press( 'Check the rows' );
		await screen.findByText( '1 of 1 rows will be added.' );
	};
	window.mhmTemziloAdmin.lastImport = { id: ID, at: 1, count: 1 };
	window.mhmTemziloAdmin.replacesImport = true;
	handlers[ `DELETE /import/${ ID }` ] = () => ( {
		deleted: 1,
		kept: 0,
		after: 9,
		done: true,
	} );
	const first = render( <App /> );
	await check();
	expect( screen.getByText( WARNING ) ).toBeInTheDocument();
	first.unmount();

	// Undone a moment ago: nothing is lost any more.
	render( <App /> );
	press( 'Undo the import' );
	press( 'Delete 1 appointment' );
	await screen.findByText( /1 appointment deleted/ );
	await check();
	expect( screen.queryByText( WARNING ) ).not.toBeInTheDocument();
} );

test( 'a_protected_phone_of_another_program_is_read', async () => {
	render( <App /> );
	choose( HEAD + '2027-01-05;10:00;Cut;Elif;"=""05550102030""";;\n' );
	await screen.findByText( 'book.csv' );
	press( 'Check the rows' );
	await screen.findByRole( 'button', { name: 'Add 1 appointment' } );
	expect( sent( 'POST /import/rows' )[ 0 ].rows[ 0 ].phone ).toBe(
		'05550102030'
	);
} );

test( 'after_an_undo_the_result_no_longer_says_added', async () => {
	handlers[ `DELETE /import/${ ID }` ] = () => ( {
		deleted: 2,
		kept: 0,
		after: 2,
		done: true,
	} );
	render( <App /> );
	choose( FILE );
	await screen.findByText( 'book.csv' );
	press( 'Check the rows' );
	await screen.findByRole( 'button', { name: 'Add 2 appointments' } );
	press( 'Add 2 appointments' );
	await screen.findByText( '2 appointments were added to the calendar.' );
	press( 'Undo the import' );
	press( 'Delete 2 appointments' );
	await screen.findByText( /2 appointments deleted/ );
	expect( screen.queryByText( /were added to the calendar/ ) ).toBeNull();
} );

test( 'without_a_service_there_is_nothing_to_choose', () => {
	window.mhmTemziloAdmin.services = [];
	render( <App /> );
	expect(
		screen.getByText( /There is no bookable service yet/ )
	).toBeInTheDocument();
	expect( document.querySelector( 'input[type=file]' ) ).toBeNull();
} );

test( 'the_left_over_file_keeps_the_cells_and_adds_the_reason', () => {
	const text = leftOver( { header: [ 'a', 'b' ] }, [
		{ cells: [ '=1+1', 'x;y' ], result: 'bad', reason: 'taken' },
		{ cells: [ 'short' ], result: 'bad', reason: 'cells' },
		{ cells: [ '1', '2', '3' ], result: '', reason: '' },
	] );
	expect( text ).toBe(
		'\uFEFFa;b;Reason\r\n' +
			'\'=1+1;"x;y";That time is taken\r\n' +
			'short;;The row has too many or too few cells\r\n' +
			'1;2;3;Could not be added\r\n'
	);
} );
