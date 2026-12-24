/**
 * Product tab, "Working hours": general hours or the service's own week, written to the hidden field.
 */
import '@testing-library/jest-dom';
import { fireEvent, render, screen, within } from '@testing-library/react';

import App from '../product-hours/App';
import { daysSummary } from '../shared/hours';

const r = ( from, to ) => ( { from, to } );
const NONE = [ [], [], [], [], [], [], [] ];
const WORK = [ r( '09:00', '12:00' ), r( '13:00', '18:00' ) ];
const GENERAL = [ WORK, WORK, WORK, WORK, WORK, [ r( '10:00', '14:00' ) ], [] ];
const OWN = [ [], [ r( '10:00', '13:00' ) ], [], [], [], [], [] ];
const URL = 'http://x.test/wp-admin/admin.php?page=mhmtemzilo-schedule';

const GENERAL_LABEL = 'General working hours';
const OWN_LABEL = 'Own hours for this service';
const UNREADABLE =
	'The stored hours of this service could not be read, so the general working hours apply. Choose own hours to set them again.';

beforeEach( () => {
	// Day names come from Intl in the page language; pin it so the test does not follow the machine locale.
	document.documentElement.lang = 'en';
} );

function boot( hours, general = GENERAL ) {
	return render(
		<form id="post">
			<App
				hours={
					Array.isArray( hours ) ? JSON.stringify( hours ) : hours
				}
				general={
					Array.isArray( general )
						? JSON.stringify( general )
						: general
				}
				scheduleUrl={ URL }
			/>
		</form>
	);
}

const field = () => document.querySelector( '[name="_mhmappt_hours_json"]' );
const saved = () => JSON.parse( field().value );
const pick = ( name ) => fireEvent.click( screen.getByLabelText( name ) );
const dayBox = ( name ) => screen.getByRole( 'checkbox', { name } );
const type = ( label, value ) =>
	fireEvent.change( screen.getByLabelText( label ), { target: { value } } );

test( 'hours_general_by_default', () => {
	boot( '' );
	const group = screen.getByRole( 'group', { name: 'Working hours' } );
	expect( within( group ).getByLabelText( GENERAL_LABEL ) ).toBeChecked();
	expect( within( group ).getByLabelText( OWN_LABEL ) ).not.toBeChecked();
	expect(
		screen.getByText(
			/^Now: Mon–Fri 09:00–12:00, 13:00–18:00 · Sat 10:00–14:00 · Sun closed\./
		)
	).toBeInTheDocument();
	expect(
		screen.getByRole( 'link', { name: /^Open working hours/ } )
	).toHaveAttribute( 'href', URL );
	expect( field() ).toHaveAttribute( 'type', 'hidden' );
	expect( field() ).toHaveValue( '' );
	expect( screen.queryAllByRole( 'checkbox' ) ).toHaveLength( 0 );
} );

test( 'hours_general_same_every_day', () => {
	boot( '', Array( 7 ).fill( [ r( '08:00', '20:00' ) ] ) );
	expect(
		screen.getByText( /^Now: every day 08:00–20:00\./ )
	).toBeInTheDocument();
} );

test( 'hours_switch_copies_general', () => {
	boot( '' );
	pick( OWN_LABEL );
	expect( saved() ).toEqual( GENERAL );
	expect( screen.queryByText( /^Now:/ ) ).toBeNull();
	expect(
		screen.getByText(
			'This service can only be booked at the times below. Closed days apply here too; extra hours do not.'
		)
	).toBeInTheDocument();
	expect( screen.getByLabelText( 'Monday range 2 end' ) ).toHaveValue(
		'18:00'
	);
	expect( dayBox( 'Sunday' ) ).not.toBeChecked();
} );

test( 'hours_switch_without_general', () => {
	boot( '', NONE );
	pick( OWN_LABEL );
	const day = [ r( '09:00', '17:00' ) ];
	expect( saved() ).toEqual( [ day, day, day, day, day, [], [] ] );
} );

test( 'hours_switch_back_and_forth_keeps_input', () => {
	boot( '' );
	pick( OWN_LABEL );
	type( 'Tuesday range 1 start', '10:00' );
	pick( GENERAL_LABEL );
	expect( field() ).toHaveValue( '' );
	pick( OWN_LABEL );
	expect( saved()[ 1 ][ 0 ] ).toEqual( r( '10:00', '12:00' ) );
	expect( saved()[ 0 ] ).toEqual( WORK );
} );

test( 'hours_field_holds_seven_days', () => {
	const own = [ [], [ r( '10:00', '13:00' ), r( '20:00', '24:00' ) ] ].concat(
		NONE.slice( 2 )
	);
	boot( own );
	expect( screen.getByLabelText( OWN_LABEL ) ).toBeChecked();
	expect( saved() ).toEqual( own );
	// A time input cannot show 24:00; an end typed as midnight is stored as the end of the day.
	expect( screen.getByLabelText( 'Tuesday range 2 end' ) ).toHaveValue(
		'23:59'
	);
	type( 'Tuesday range 1 end', '12:00' );
	expect( saved()[ 1 ] ).toEqual( [
		r( '10:00', '12:00' ),
		r( '20:00', '24:00' ),
	] );
	fireEvent.click( dayBox( 'Saturday' ) );
	expect( saved() ).toHaveLength( 7 );
	expect( saved()[ 5 ] ).toEqual( [ r( '09:00', '17:00' ) ] );
	expect( screen.queryByRole( 'alert' ) ).toBeNull();
} );

test( 'hours_error_at_the_day', () => {
	boot( '' );
	pick( OWN_LABEL );
	type( 'Tuesday range 2 start', '11:00' );
	const tuesday = screen.getByRole( 'group', { name: 'Tuesday' } );
	const alert = within( tuesday ).getByRole( 'alert' );
	expect( alert ).toHaveTextContent(
		'Tuesday: 09:00–12:00 and 11:00–18:00 overlap. Ranges on the same day must not overlap.'
	);
	expect( screen.getAllByRole( 'alert' ) ).toHaveLength( 1 );
	const start = screen.getByLabelText( 'Tuesday range 2 start' );
	expect( start ).toBeInvalid();
	expect( start ).toHaveAccessibleDescription( alert.textContent );
	expect( screen.getByLabelText( 'Monday range 1 start' ) ).toBeValid();
	// The typed value is sent, so the server refuses the save as well.
	expect( saved()[ 1 ] ).toEqual( [
		r( '09:00', '12:00' ),
		r( '11:00', '18:00' ),
	] );
	type( 'Tuesday range 2 start', '12:00' );
	expect( screen.queryByRole( 'alert' ) ).toBeNull();
	expect( start ).toBeValid();
} );

test( 'hours_all_closed', () => {
	boot( OWN );
	fireEvent.click( dayBox( 'Tuesday' ) );
	const alert = screen.getByRole( 'alert' );
	expect( alert ).toHaveTextContent( 'At least one day must be open.' );
	expect( dayBox( 'Tuesday' ) ).toHaveAccessibleDescription(
		'At least one day must be open.'
	);
	expect( saved() ).toEqual( NONE );
	fireEvent.click( dayBox( 'Tuesday' ) );
	expect( screen.queryByRole( 'alert' ) ).toBeNull();
	expect( saved() ).toEqual( OWN );
} );

// What ProductTab prints when the stored value is no valid week (ProductHoursTest pins the same word).
test( 'hours_unreadable_wait_for_a_choice', () => {
	boot( 'unreadable' );
	const general = screen.getByLabelText( GENERAL_LABEL );
	expect( general ).toBeChecked();
	expect( general ).toHaveAccessibleDescription( UNREADABLE );
	expect( screen.getByText( /^Now: Mon–Fri/ ) ).toBeInTheDocument();
	expect( field() ).toBeNull();
	pick( OWN_LABEL );
	expect( screen.queryByText( UNREADABLE ) ).toBeNull();
	expect( saved() ).toEqual( GENERAL );
	pick( GENERAL_LABEL );
	expect( screen.queryByText( UNREADABLE ) ).toBeNull();
	expect( field() ).toHaveValue( '' );
} );

test( 'hours_general_has_no_unreadable_message', () => {
	boot( '' );
	expect( screen.queryByText( UNREADABLE ) ).toBeNull();
} );

test.each( [
	[ 'no JSON', '[[{"from":' ],
	[ 'not seven days', '[]' ],
	[ 'no list', '{"a":1}' ],
	[ 'no ranges', '[1,2,3,4,5,6,7]' ],
] )( 'hours_broken_data_attribute: %s', ( name, raw ) => {
	boot( raw );
	expect( screen.getByLabelText( GENERAL_LABEL ) ).toBeChecked();
	// Nothing is sent until the shop owner chooses: an empty field would clear hours that this screen could not show.
	expect( field() ).toBeNull();
	pick( OWN_LABEL );
	expect( saved() ).toEqual( GENERAL );
	pick( GENERAL_LABEL );
	expect( field() ).toHaveValue( '' );
} );

test( 'hours_broken_general_attribute', () => {
	boot( '', 'x' );
	pick( OWN_LABEL );
	expect( saved()[ 0 ] ).toEqual( [ r( '09:00', '17:00' ) ] );
} );

// Midnight is shown as 23:59, off the 15-minute step: the browser would refuse to submit the whole product form, without a
// visible message when another tab is open.
test( 'hours_inputs_do_not_block_the_product_form', () => {
	boot( [ [ r( '20:00', '24:00' ) ] ].concat( NONE.slice( 1 ) ) );
	type( 'Monday range 1 start', '20:10' );
	expect( document.getElementById( 'post' ).checkValidity() ).toBe( true );
	expect( screen.getByLabelText( 'Monday range 1 end' ).form ).toBeNull();
	expect( field().form ).toBe( document.getElementById( 'post' ) );
} );

test( 'hours_focus_stays_at_the_day_after_removing_a_range', () => {
	boot( '' );
	pick( OWN_LABEL );
	const remove = screen.getByRole( 'button', {
		name: 'Remove Tuesday range 2',
	} );
	remove.focus();
	fireEvent.click( remove );
	expect( dayBox( 'Tuesday' ) ).toHaveFocus();
	// Some browsers do not focus a clicked button: then nothing was lost and nothing is moved.
	document.activeElement.blur();
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Add a range to Friday' } )
	);
	expect( document.body ).toHaveFocus();
} );

describe( 'mounting', () => {
	const mount = ( attributes ) => {
		document.body.innerHTML = '<div id="mhmtemzilo-hours-root"></div>';
		Object.assign( document.body.firstChild.dataset, attributes );
		jest.isolateModules( () => {
			// The entry's own React: a second copy has its own act().
			require( 'react' ).act( () => {
				require( '../product-hours' );
			} );
		} );
	};

	afterEach( () => {
		jest.dontMock( '../shared/WeekEditor' );
		document.body.innerHTML = '';
	} );

	test( 'hours_editor_reads_the_data_attributes', () => {
		mount( {
			hours: JSON.stringify( OWN ),
			general: JSON.stringify( GENERAL ),
			scheduleUrl: URL,
		} );
		expect( saved() ).toEqual( OWN );
	} );

	test( 'hours_failed_editor_leaves_no_field', () => {
		jest.doMock( '../shared/WeekEditor', () => () => {
			throw new Error( 'broken' );
		} );
		mount( {
			hours: JSON.stringify( OWN ),
			general: JSON.stringify( GENERAL ),
			scheduleUrl: URL,
		} );
		expect( field() ).toBeNull();
		expect( document.body ).toHaveTextContent(
			'The working hours could not be shown. Reload the page. Saving the product now does not change them.'
		);
		expect( console ).toHaveErrored();
	} );
} );

test( 'days_summary', () => {
	const names = [ 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su' ];
	const open = ( ...list ) =>
		daysSummary(
			NONE.map( ( d, i ) => ( list.includes( i ) ? WORK : d ) ),
			names
		);
	expect( open( 0, 1, 2, 3, 4 ) ).toBe( 'Mo–Fr' );
	expect( open( 5, 6 ) ).toBe( 'Sa, Su' );
	expect( open( 1, 3, 5 ) ).toBe( 'Tu, Th, Sa' );
	expect( open( 0, 1, 2, 5, 6 ) ).toBe( 'Mo–We, Sa, Su' );
	expect( open( 0, 1, 2, 3, 4, 5, 6 ) ).toBe( 'Mo–Su' );
	expect( open() ).toBe( '' );
} );
