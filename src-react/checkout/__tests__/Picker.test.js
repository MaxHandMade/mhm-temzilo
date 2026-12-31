/**
 * Slot picker behaviour tests (Task 9).
 *
 * The 409 path is driven the same way the installed WooCommerce 11.2.1 does it: the checkout POST error body is
 * passed to `processErrorResponse` (wc-blocks-data.js), which calls `core/notices` `createNotice( 'error', message,
 * { id: code, context: data.context || 'wc/cart', isDismissible: true } )`. `notifyLikeWooCommerce` mirrors that call
 * with a real Store API 409 body.
 */
import '@testing-library/jest-dom';
import {
	render,
	screen,
	fireEvent,
	waitFor,
	act,
	within,
} from '@testing-library/react';
import { createReduxStore, register, dispatch, select } from '@wordpress/data';
import apiFetch from '@wordpress/api-fetch';
import { extensionCartUpdate } from '@woocommerce/blocks-checkout';

import Picker from '../Picker';
import DayStrip from '../DayStrip';

// The real `core/notices` store (WooCommerce writes checkout errors there). Loaded by file path: the package entry
// also pulls in @wordpress/components, which is not needed here and is not a runtime dependency of the picker.
// @wordpress/data registers `core/notices` on the default registry itself; registering only when missing.
const path = require( 'path' );
const { store: noticesStore } = require(
	path.join(
		path.dirname( require.resolve( '@wordpress/notices/package.json' ) ),
		'build/store/index.cjs'
	)
);
if ( ! select( 'core/notices' ) ) {
	register( noticesStore );
}

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock(
	'@woocommerce/blocks-checkout',
	() => ( {
		extensionCartUpdate: jest.fn( () => Promise.resolve() ),
		registerCheckoutBlock: jest.fn(),
	} ),
	{ virtual: true }
);
jest.mock(
	'@woocommerce/settings',
	() => ( {
		getSetting: ( key, fallback ) =>
			'mhmtemzilo-slot-picker_data' === key
				? { contactUrl: 'mailto:shop@example.test' }
				: fallback,
	} ),
	{ virtual: true }
);

// Minimal stand-in for WooCommerce's `wc/store/validation` store (same action/selector names).
const VALIDATION = 'wc/store/validation';
register(
	createReduxStore( VALIDATION, {
		reducer( state = {}, action ) {
			switch ( action.type ) {
				case 'SET':
					return { ...state, ...action.errors };
				case 'CLEAR': {
					const next = { ...state };
					delete next[ action.key ];
					return next;
				}
				case 'RESET':
					return {};
			}
			return state;
		},
		actions: {
			setValidationErrors: ( errors ) => ( { type: 'SET', errors } ),
			clearValidationError: ( key ) => ( { type: 'CLEAR', key } ),
			reset: () => ( { type: 'RESET' } ),
		},
		selectors: {
			getValidationError: ( state, key ) => state[ key ],
			getValidationErrors: ( state ) => state,
		},
	} )
);

// Stand-in for `wc/store/checkout` with WooCommerce 11.2.1's `disableCheckoutFor` thunk (wc-blocks-data.js):
// `__internalStartCalculation(); try { return await fn() } finally { __internalFinishCalculation() }`.
const CHECKOUT = 'wc/store/checkout';
register(
	createReduxStore( CHECKOUT, {
		reducer( state = { calculating: 0, before: false }, action ) {
			switch ( action.type ) {
				case 'START':
					return { ...state, calculating: state.calculating + 1 };
				case 'FINISH':
					return { ...state, calculating: state.calculating - 1 };
				case 'BEFORE':
					return { ...state, before: true };
				case 'IDLE':
					return { ...state, before: false };
			}
			return state;
		},
		actions: {
			// Test-only: the status flips WooCommerce makes on every "Place order" press.
			beforeProcessing: () => ( { type: 'BEFORE' } ),
			idle: () => ( { type: 'IDLE' } ),
			disableCheckoutFor:
				( fn ) =>
				async ( { dispatch: storeDispatch } ) => {
					storeDispatch( { type: 'START' } );
					try {
						return await fn();
					} finally {
						storeDispatch( { type: 'FINISH' } );
					}
				},
		},
		selectors: {
			isCalculating: ( state ) => state.calculating > 0,
			isBeforeProcessing: ( state ) => state.before,
		},
	} )
);

/** Real Store API 409 body shape (CheckoutFlow::claim → RouteException). */
const REAL_409 = {
	code: 'mhmtemzilo_slot_taken',
	message:
		'The time you chose was just taken. Please choose another time; your details are kept.',
	data: { status: 409, taken: [ '2026-11-16T07:00:00Z' ] },
};

function notifyLikeWooCommerce( body ) {
	dispatch( noticesStore ).createNotice( 'error', body.message, {
		id: body.code,
		context: body?.data?.context || 'wc/cart',
		isDismissible: true,
	} );
}

const DAYS = [
	{ date: '2026-11-16', open: true, free: 3 },
	{ date: '2026-11-17', open: true, free: 2 },
	{ date: '2026-11-18', open: false, free: 0 },
];
const SLOTS = {
	'2026-11-16': [
		{ start: '2026-11-16T07:00:00Z', label: '10:00' },
		{ start: '2026-11-16T08:00:00Z', label: '11:00' },
		{ start: '2026-11-16T09:00:00Z', label: '12:00' },
	],
	'2026-11-17': [
		{ start: '2026-11-17T07:00:00Z', label: '10:00' },
		{ start: '2026-11-17T08:00:00Z', label: '11:00' },
	],
};

function mockApi( days = DAYS ) {
	apiFetch.mockImplementation( ( { path: requestPath } ) => {
		const url = new URL( requestPath, 'http://x.test' );
		const day = url.searchParams.get( 'day' );
		return Promise.resolve( {
			timezone: 'Europe/Istanbul',
			tz_label: 'Europe/Istanbul (UTC+03:00)',
			days: day ? days.filter( ( d ) => d.date === day ) : days,
			slots: day ? SLOTS[ day ] || [] : [],
		} );
	} );
}

function cart( ext = {} ) {
	return {
		cartItems: [
			{
				key: 'abc',
				id: 42,
				quantity: 1,
				name: 'Consulting',
				prices: {
					price: '75000',
					currency_minor_unit: 2,
					currency_prefix: '',
					currency_suffix: ' ₺',
					currency_decimal_separator: ',',
					currency_thousand_separator: '.',
				},
				extensions: {
					mhmtemzilo: {
						bookable: true,
						min: 1,
						max: 1,
						pricing: 'fixed',
						duration: 60,
						product_id: 42,
						policy: 'Free changes up to 24 hours before.',
						...ext,
					},
				},
			},
		],
	};
}

function setup( ext, days ) {
	mockApi( days );
	const setExtensionData = jest.fn();
	const utils = render(
		<Picker
			cart={ cart( ext ) }
			checkoutExtensionData={ { setExtensionData } }
		/>
	);
	return { ...utils, setExtensionData };
}

const timeGroup = () => screen.getByRole( 'group', { name: /choose a time/i } );
const timeButton = ( label ) =>
	within( timeGroup() ).getByRole( 'button', {
		name: new RegExp( `^✓? ?${ label }` ),
	} );
const lastSlots = ( fn ) => {
	const calls = fn.mock.calls.filter(
		( c ) => 'mhmtemzilo' === c[ 0 ] && 'slots' === c[ 1 ]
	);
	return calls.length ? calls[ calls.length - 1 ][ 2 ] : undefined;
};

beforeEach( () => {
	apiFetch.mockReset();
	extensionCartUpdate.mockClear();
	dispatch( VALIDATION ).reset();
	[ 'wc/cart', 'wc/checkout' ].forEach( ( context ) =>
		select( noticesStore )
			.getNotices( context )
			.forEach( ( n ) =>
				dispatch( noticesStore ).removeNotice( n.id, context )
			)
	);
} );

test( 'renders_nothing_without_bookable_line', () => {
	mockApi();
	const { container } = render(
		<Picker
			cart={ {
				cartItems: [
					{
						key: 'x',
						id: 1,
						extensions: { mhmtemzilo: { bookable: false } },
					},
				],
			} }
			checkoutExtensionData={ { setExtensionData: jest.fn() } }
		/>
	);
	expect( container ).toBeEmptyDOMElement();
	expect( apiFetch ).not.toHaveBeenCalled();
} );

test( 'renders_days_and_times_from_api', async () => {
	setup();
	expect(
		screen
			.getByText( /loading free times/i )
			.closest( '[aria-busy="true"]' )
	).not.toBeNull();
	await screen.findByRole( 'group', { name: /choose a time/i } );
	expect( apiFetch.mock.calls[ 0 ][ 0 ].path ).toBe(
		'/mhmtemzilo/v1/availability?product=42'
	);
	const days = within(
		screen.getByRole( 'group', { name: /choose a day/i } )
	).getAllByRole( 'button' );
	expect( days ).toHaveLength( 3 );
	expect( days[ 0 ] ).toHaveAttribute( 'aria-pressed', 'true' );
	expect( days[ 2 ] ).toBeDisabled();
	expect(
		screen.getByText( 'Europe/Istanbul (UTC+03:00)' )
	).toBeInTheDocument();
	await waitFor( () => expect( timeButton( '10:00' ) ).toBeInTheDocument() );
	expect( within( timeGroup() ).getAllByRole( 'button' ) ).toHaveLength( 3 );
	expect(
		screen.getByText( 'Free changes up to 24 hours before.' )
	).toBeInTheDocument();
} );

test( 'single_mode_replaces_selection', async () => {
	const { setExtensionData } = setup();
	await waitFor( () => timeButton( '10:00' ) );
	fireEvent.click( timeButton( '10:00' ) );
	fireEvent.click( timeButton( '11:00' ) );
	expect( timeButton( '10:00' ) ).toHaveAttribute( 'aria-pressed', 'false' );
	expect( timeButton( '11:00' ) ).toHaveAttribute( 'aria-pressed', 'true' );
	expect( lastSlots( setExtensionData ) ).toEqual( [
		'2026-11-16T08:00:00Z',
	] );
} );

test( 'multi_mode_adds_and_removes_and_caps_at_max', async () => {
	const { setExtensionData } = setup( { max: 4, pricing: 'per_slot' } );
	await waitFor( () => timeButton( '10:00' ) );
	fireEvent.click( timeButton( '10:00' ) );
	fireEvent.click( timeButton( '11:00' ) );
	fireEvent.click( timeButton( '12:00' ) );
	// Second day.
	const dayButtons = within(
		screen.getByRole( 'group', { name: /choose a day/i } )
	).getAllByRole( 'button' );
	fireEvent.click( dayButtons[ 1 ] );
	await waitFor( () =>
		expect( within( timeGroup() ).getAllByRole( 'button' ) ).toHaveLength(
			2
		)
	);
	fireEvent.click( timeButton( '10:00' ) );
	expect( lastSlots( setExtensionData ) ).toHaveLength( 4 );
	// Fifth is disabled + status message.
	expect( timeButton( '11:00' ) ).toBeDisabled();
	expect(
		screen.getByText( /you can choose at most 4 times/i )
	).toBeInTheDocument();
	// Remove one via the summary ✕.
	const summary = screen.getByRole( 'list', {
		name: /your selected times/i,
	} );
	expect( within( summary ).getAllByRole( 'listitem' ) ).toHaveLength( 4 );
	fireEvent.click(
		within( summary ).getAllByRole( 'button', { name: /remove/i } )[ 0 ]
	);
	expect( lastSlots( setExtensionData ) ).toHaveLength( 3 );
	expect( timeButton( '11:00' ) ).not.toBeDisabled();
	expect(
		screen.queryByText( /you can choose at most 4 times/i )
	).toBeNull();
	expect( screen.getByText( /3 × 750,00 ₺/ ) ).toBeInTheDocument();
} );

test( 'calls_setExtensionData_with_iso_slots', async () => {
	const { setExtensionData } = setup( { max: 4, pricing: 'per_slot' } );
	await waitFor( () => timeButton( '10:00' ) );
	expect( lastSlots( setExtensionData ) ).toEqual( [] );
	fireEvent.click( timeButton( '12:00' ) );
	fireEvent.click( timeButton( '10:00' ) );
	// Chronological ISO-8601 UTC strings.
	expect( lastSlots( setExtensionData ) ).toEqual( [
		'2026-11-16T07:00:00Z',
		'2026-11-16T09:00:00Z',
	] );
} );

test( 'per_slot_calls_extensionCartUpdate_with_count', async () => {
	setup( { max: 4, pricing: 'per_slot' } );
	await waitFor( () => timeButton( '10:00' ) );
	fireEvent.click( timeButton( '10:00' ) );
	// Quantity already 1 → no update for the first slot.
	expect( extensionCartUpdate ).not.toHaveBeenCalled();
	fireEvent.click( timeButton( '11:00' ) );
	await waitFor( () =>
		expect( extensionCartUpdate ).toHaveBeenLastCalledWith( {
			namespace: 'mhmtemzilo',
			data: { count: 2 },
		} )
	);
} );

test( 'fixed_pricing_never_updates_cart', async () => {
	setup( { max: 4, pricing: 'fixed' } );
	await waitFor( () => timeButton( '10:00' ) );
	fireEvent.click( timeButton( '10:00' ) );
	fireEvent.click( timeButton( '11:00' ) );
	expect( extensionCartUpdate ).not.toHaveBeenCalled();
} );

const sentCounts = () =>
	extensionCartUpdate.mock.calls.map( ( [ call ] ) => call.data.count );

test( 'fixed_pricing_sets_a_cart_quantity_above_one_back_to_one', async () => {
	mockApi();
	const line = cart( { max: 4, pricing: 'fixed' } );
	line.cartItems[ 0 ].quantity = 2;
	render(
		<Picker
			cart={ line }
			checkoutExtensionData={ { setExtensionData: jest.fn() } }
		/>
	);
	await waitFor( () => timeButton( '10:00' ) );
	expect( extensionCartUpdate ).not.toHaveBeenCalled();
	fireEvent.click( timeButton( '10:00' ) );
	await waitFor( () => expect( sentCounts() ).toEqual( [ 1 ] ) );
	// Confirmed: neither a second time nor its removal sends anything again.
	fireEvent.click( timeButton( '11:00' ) );
	fireEvent.click( timeButton( '11:00' ) );
	expect( sentCounts() ).toEqual( [ 1 ] );
} );

test( 'fixed_pricing_sends_the_count_again_after_a_failed_update', async () => {
	extensionCartUpdate.mockImplementationOnce( () =>
		Promise.reject( { code: 'x' } )
	);
	mockApi();
	const line = cart( { pricing: 'fixed' } );
	line.cartItems[ 0 ].quantity = 2;
	render(
		<Picker
			cart={ line }
			checkoutExtensionData={ { setExtensionData: jest.fn() } }
		/>
	);
	await waitFor( () => timeButton( '10:00' ) );
	fireEvent.click( timeButton( '10:00' ) );
	await screen.findByRole( 'alert' );
	// One time only: another pick keeps the number of picks, and must still send.
	fireEvent.click( timeButton( '11:00' ) );
	await waitFor( () => expect( sentCounts() ).toEqual( [ 1, 1 ] ) );
} );

test( 'blocks_submit_without_selection', async () => {
	setup();
	await waitFor( () => timeButton( '10:00' ) );
	expect(
		select( VALIDATION ).getValidationError( 'mhmtemzilo-slots' )
	).toEqual(
		expect.objectContaining( {
			message: expect.stringMatching( /choose/i ),
			hidden: true,
		} )
	);
	fireEvent.click( timeButton( '10:00' ) );
	await waitFor( () =>
		expect(
			select( VALIDATION ).getValidationError( 'mhmtemzilo-slots' )
		).toBeUndefined()
	);
	// Deselect → blocked again.
	fireEvent.click( timeButton( '10:00' ) );
	await waitFor( () =>
		expect(
			select( VALIDATION ).getValidationError( 'mhmtemzilo-slots' )
		).toBeDefined()
	);
} );

test( 'shows_validation_message_once_woocommerce_unhides_it', async () => {
	setup();
	await waitFor( () => timeButton( '10:00' ) );
	act( () => {
		dispatch( VALIDATION ).setValidationErrors( {
			'mhmtemzilo-slots': {
				message: 'Choose a day and time for your booking.',
				hidden: false,
			},
		} );
	} );
	expect(
		await screen.findByText( 'Choose a day and time for your booking.' )
	).toBeInTheDocument();
} );

test( 'on_409_refetches_and_shows_alert', async () => {
	const { setExtensionData } = setup();
	await waitFor( () => timeButton( '10:00' ) );
	fireEvent.click( timeButton( '10:00' ) );
	const callsBefore = apiFetch.mock.calls.length;
	act( () => notifyLikeWooCommerce( REAL_409 ) );
	const alert = await screen.findByRole( 'alert' );
	expect( alert ).toHaveTextContent(
		/10:00 was just taken by someone else/i
	);
	expect( lastSlots( setExtensionData ) ).toEqual( [] );
	await waitFor( () =>
		expect( apiFetch.mock.calls.length ).toBeGreaterThanOrEqual(
			callsBefore + 2
		)
	);
	expect(
		apiFetch.mock.calls.slice( callsBefore ).map( ( c ) => c[ 0 ].path )
	).toEqual(
		expect.arrayContaining( [
			'/mhmtemzilo/v1/availability?product=42',
			'/mhmtemzilo/v1/availability?product=42&day=2026-11-16',
		] )
	);
	// WooCommerce's generic notice is consumed so the message is not shown twice.
	expect( select( noticesStore ).getNotices( 'wc/cart' ) ).toHaveLength( 0 );
	expect(
		select( VALIDATION ).getValidationError( 'mhmtemzilo-slots' )
	).toBeDefined();
} );

test( 'busy_and_quota_show_message_and_keep_selection', async () => {
	const { setExtensionData } = setup();
	await waitFor( () => timeButton( '10:00' ) );
	fireEvent.click( timeButton( '10:00' ) );
	act( () =>
		notifyLikeWooCommerce( {
			code: 'mhmtemzilo_hold_quota',
			message: 'x',
			data: { status: 429 },
		} )
	);
	expect( await screen.findByRole( 'alert' ) ).toHaveTextContent(
		/too many bookings awaiting payment/i
	);
	expect( lastSlots( setExtensionData ) ).toEqual( [
		'2026-11-16T07:00:00Z',
	] );
	act( () =>
		notifyLikeWooCommerce( {
			code: 'mhmtemzilo_busy',
			message: 'x',
			data: { status: 409 },
		} )
	);
	expect( await screen.findByRole( 'alert' ) ).toHaveTextContent(
		/being processed/i
	);
	expect( lastSlots( setExtensionData ) ).toEqual( [
		'2026-11-16T07:00:00Z',
	] );
} );

test( 'not_together_keeps_the_selection', async () => {
	const { setExtensionData } = setup();
	await waitFor( () => timeButton( '10:00' ) );
	fireEvent.click( timeButton( '10:00' ) );
	const requests = apiFetch.mock.calls.length;
	act( () =>
		notifyLikeWooCommerce( {
			code: 'mhmtemzilo_not_together',
			message: 'x',
			data: { status: 409 },
		} )
	);
	expect( await screen.findByRole( 'alert' ) ).toHaveTextContent(
		'These times cannot be booked together. Please choose other times.'
	);
	expect( lastSlots( setExtensionData ) ).toEqual( [
		'2026-11-16T07:00:00Z',
	] );
	expect( apiFetch.mock.calls ).toHaveLength( requests );
} );

const refresh = () =>
	act( () => {
		window.dispatchEvent( new window.Event( 'mhmtemzilo-refresh-times' ) );
	} );

test( 'refresh_event_clears_and_reloads', async () => {
	const { setExtensionData } = setup();
	await waitFor( () => timeButton( '10:00' ) );
	fireEvent.click( timeButton( '10:00' ) );
	const before = apiFetch.mock.calls.length;
	refresh();
	// Quiet: the times stay on screen while the new ones are fetched.
	expect( timeGroup() ).toBeInTheDocument();
	expect( lastSlots( setExtensionData ) ).toEqual( [] );
	await waitFor( () =>
		expect( apiFetch.mock.calls ).toHaveLength( before + 2 )
	);
	expect(
		apiFetch.mock.calls.slice( before ).map( ( c ) => c[ 0 ].path )
	).toEqual( [
		'/mhmtemzilo/v1/availability?product=42',
		'/mhmtemzilo/v1/availability?product=42&day=2026-11-16',
	] );
	expect( timeButton( '10:00' ) ).toHaveAttribute( 'aria-pressed', 'false' );
	expect( screen.queryByRole( 'alert' ) ).toBeNull();
} );

test( 'old_times_cannot_be_chosen_while_the_new_ones_load', async () => {
	const { setExtensionData } = setup();
	await waitFor( () => timeButton( '10:00' ) );
	const answer = apiFetch.getMockImplementation();
	let release;
	const gate = new Promise( ( resolve ) => ( release = resolve ) );
	apiFetch.mockImplementation( ( args ) =>
		gate.then( () => answer( args ) )
	);
	refresh();
	expect( timeButton( '10:00' ) ).toBeDisabled();
	fireEvent.click( timeButton( '10:00' ) );
	expect( lastSlots( setExtensionData ) ).toEqual( [] );
	await act( async () => release() );
	await waitFor( () => expect( timeButton( '10:00' ) ).toBeEnabled() );
	fireEvent.click( timeButton( '10:00' ) );
	expect( lastSlots( setExtensionData ) ).toEqual( [
		'2026-11-16T07:00:00Z',
	] );
} );

test( 'a_new_order_attempt_clears_the_message_of_the_last_one', async () => {
	setup();
	await waitFor( () => timeButton( '10:00' ) );
	fireEvent.click( timeButton( '10:00' ) );
	const busy = {
		code: 'mhmtemzilo_busy',
		message: 'x',
		data: { status: 409 },
	};
	act( () => notifyLikeWooCommerce( busy ) );
	expect( await screen.findByRole( 'alert' ) ).toBeInTheDocument();
	// The next attempt fails for another reason (a declined card): WooCommerce shows that one, ours is over.
	pressPlaceOrder();
	await waitFor( () => expect( screen.queryByRole( 'alert' ) ).toBeNull() );
	act( () => notifyLikeWooCommerce( busy ) );
	expect( await screen.findByRole( 'alert' ) ).toBeInTheDocument();
} );

test( 'refresh_event_listener_is_removed_on_unmount', async () => {
	const added = jest.spyOn( window, 'addEventListener' );
	const removed = jest.spyOn( window, 'removeEventListener' );
	const { unmount } = setup();
	await waitFor( () => timeButton( '10:00' ) );
	const ours = ( spy ) =>
		spy.mock.calls
			.filter( ( c ) => 'mhmtemzilo-refresh-times' === c[ 0 ] )
			.map( ( c ) => c[ 1 ] );
	expect( ours( added ) ).toHaveLength( 1 );
	unmount();
	expect( ours( removed ) ).toEqual( ours( added ) );
	const before = apiFetch.mock.calls.length;
	refresh();
	expect( apiFetch.mock.calls ).toHaveLength( before );
	added.mockRestore();
	removed.mockRestore();
} );

test( 'empty_horizon_shows_contact_state', async () => {
	setup( {}, [
		{ date: '2026-11-16', open: true, free: 0 },
		{ date: '2026-11-17', open: false, free: 0 },
		{ date: '2026-11-18', open: true, free: 0 },
	] );
	// Today + 2-day horizon.
	expect(
		await screen.findByText( /no free times in the next 2 days/i )
	).toBeInTheDocument();
	expect(
		screen.getByRole( 'link', { name: /contact us/i } )
	).toHaveAttribute( 'href', 'mailto:shop@example.test' );
	expect(
		screen.queryByRole( 'group', { name: /choose a time/i } )
	).toBeNull();
	expect(
		select( VALIDATION ).getValidationError( 'mhmtemzilo-slots' )
	).toBeDefined();
} );

test( 'load_error_offers_retry', async () => {
	apiFetch.mockImplementationOnce( () =>
		Promise.reject( new Error( 'net' ) )
	);
	const setExtensionData = jest.fn();
	render(
		<Picker
			cart={ cart() }
			checkoutExtensionData={ { setExtensionData } }
		/>
	);
	const retry = await screen.findByRole( 'button', { name: /try again/i } );
	mockApi();
	fireEvent.click( retry );
	await waitFor( () => expect( timeButton( '10:00' ) ).toBeInTheDocument() );
} );

test( 'keyboard_operable_buttons_have_aria_pressed', async () => {
	setup( { max: 4 } );
	await waitFor( () => timeButton( '10:00' ) );
	const all = [
		...within(
			screen.getByRole( 'group', { name: /choose a day/i } )
		).getAllByRole( 'button' ),
		...within( timeGroup() ).getAllByRole( 'button' ),
	];
	all.filter( ( b ) => ! b.disabled ).forEach( ( b ) => {
		expect( b.tagName ).toBe( 'BUTTON' );
		expect( b ).toHaveAttribute( 'type', 'button' );
		expect( b ).toHaveAttribute( 'aria-pressed' );
	} );
	const b = timeButton( '11:00' );
	b.focus();
	expect( b ).toHaveFocus();
	fireEvent.click( b );
	expect( timeButton( '11:00' ) ).toHaveAttribute( 'aria-pressed', 'true' );
	expect( timeButton( '11:00' ) ).toHaveFocus();
} );

test( 'conflict_alert_is_not_doubled_by_validation_message', async () => {
	setup();
	await waitFor( () => timeButton( '10:00' ) );
	fireEvent.click( timeButton( '10:00' ) );
	act( () => notifyLikeWooCommerce( REAL_409 ) );
	await screen.findByRole( 'alert' );
	// WooCommerce unhides validation errors after a failed checkout.
	act( () => {
		dispatch( VALIDATION ).setValidationErrors( {
			'mhmtemzilo-slots': {
				message: 'Choose a day and time for your booking.',
				hidden: false,
			},
		} );
	} );
	await waitFor( () =>
		expect( apiFetch.mock.calls.length ).toBeGreaterThanOrEqual( 4 )
	);
	await waitFor( () => expect( timeButton( '11:00' ) ).toBeInTheDocument() );
	expect( screen.getAllByRole( 'alert' ) ).toHaveLength( 1 );
	// A new choice clears the alert.
	fireEvent.click( timeButton( '11:00' ) );
	expect( screen.queryByRole( 'alert' ) ).toBeNull();
} );

test( 'placed_before_payment_step_inside_checkout_form', async () => {
	mockApi();
	const { PlacedPicker } = require( '../index' );
	const form = document.createElement( 'form' );
	form.className = 'wc-block-checkout__form';
	form.innerHTML =
		'<fieldset id="contact-fields"></fieldset><fieldset id="billing-fields"></fieldset>' +
		'<div class="wp-block-woocommerce-checkout-payment-block"><fieldset id="payment-method"></fieldset></div>' +
		'<div class="wc-block-checkout__actions"></div><div id="tail"></div>';
	document.body.appendChild( form );
	render(
		<PlacedPicker
			cart={ cart( { max: 4, pricing: 'per_slot' } ) }
			checkoutExtensionData={ { setExtensionData: jest.fn() } }
		/>,
		{ container: form.querySelector( '#tail' ) }
	);
	await waitFor( () => timeButton( '10:00' ) );
	const ids = [ ...form.children ].map( ( c ) => c.id || c.className );
	expect( ids ).toEqual( [
		'contact-fields',
		'billing-fields',
		'mhmtemzilo-picker-host',
		'wp-block-woocommerce-checkout-payment-block',
		'wc-block-checkout__actions',
		'tail',
	] );
	expect( form.querySelector( '#tail .mhmtemzilo-picker' ) ).toBeNull();
	form.remove();
} );

test( 'host_moves_before_payment_step_that_mounts_later', async () => {
	mockApi();
	const { PlacedPicker } = require( '../index' );
	const form = document.createElement( 'form' );
	form.className = 'wc-block-checkout__form';
	form.innerHTML =
		'<fieldset id="contact-fields"></fieldset><div class="wc-block-checkout__actions"></div><div id="tail"></div>';
	document.body.appendChild( form );
	render(
		<PlacedPicker
			cart={ cart( { max: 4, pricing: 'per_slot' } ) }
			checkoutExtensionData={ { setExtensionData: jest.fn() } }
		/>,
		{ container: form.querySelector( '#tail' ) }
	);
	await waitFor( () => timeButton( '10:00' ) );
	fireEvent.click( timeButton( '10:00' ) );
	const payment = document.createElement( 'fieldset' );
	payment.id = 'payment-method';
	// Observed on the real page: the step mounts later and lands before the host.
	form.insertBefore(
		payment,
		form.querySelector( '.mhmtemzilo-picker-host' )
	);
	await waitFor( () =>
		expect(
			[ ...form.children ].map( ( c ) => c.id || c.className )
		).toEqual( [
			'contact-fields',
			'mhmtemzilo-picker-host',
			'payment-method',
			'wc-block-checkout__actions',
			'tail',
		] )
	);
	// Moving the host keeps the React state (selection survives).
	expect( timeButton( '10:00' ) ).toHaveAttribute( 'aria-pressed', 'true' );
	form.remove();
} );

test( 'count_update_failure_rolls_back_and_resends', async () => {
	extensionCartUpdate.mockImplementationOnce( () =>
		Promise.reject( { code: 'mhmtemzilo_busy', message: 'x' } )
	);
	setup( { max: 4, pricing: 'per_slot' } );
	await waitFor( () => timeButton( '10:00' ) );
	fireEvent.click( timeButton( '10:00' ) );
	fireEvent.click( timeButton( '11:00' ) );
	expect( await screen.findByRole( 'alert' ) ).toHaveTextContent(
		/being processed/i
	);
	expect( extensionCartUpdate ).toHaveBeenCalledTimes( 1 );
	// Cart is still at 1: deselect (count 1 = cart, nothing to send) and reselect → count 2 is sent again.
	fireEvent.click( timeButton( '11:00' ) );
	fireEvent.click( timeButton( '11:00' ) );
	await waitFor( () =>
		expect( extensionCartUpdate ).toHaveBeenCalledTimes( 2 )
	);
	expect( extensionCartUpdate ).toHaveBeenLastCalledWith( {
		namespace: 'mhmtemzilo',
		data: { count: 2 },
	} );
} );

test( 'count_is_sent_again_when_it_returns_to_the_cart_quantity_in_flight', async () => {
	// Cart 2: the first pick sends 1; before the answer the second pick brings the count back to 2.
	const finish = [];
	const wait = () => new Promise( ( resolve ) => finish.push( resolve ) );
	extensionCartUpdate
		.mockImplementationOnce( wait )
		.mockImplementationOnce( wait );
	mockApi();
	const two = cart( { max: 4, pricing: 'per_slot' } );
	two.cartItems[ 0 ].quantity = 2;
	render(
		<Picker
			cart={ two }
			checkoutExtensionData={ { setExtensionData: jest.fn() } }
		/>
	);
	await waitFor( () => timeButton( '10:00' ) );
	fireEvent.click( timeButton( '10:00' ) );
	fireEvent.click( timeButton( '11:00' ) );
	const counts = () =>
		extensionCartUpdate.mock.calls.map( ( [ call ] ) => call.data.count );
	await waitFor( () => expect( counts() ).toEqual( [ 1, 2 ] ) );
	await act( async () => finish.forEach( ( done ) => done() ) );
	// Settled at 2: going to 1 and back is sent both times.
	fireEvent.click( timeButton( '11:00' ) );
	await waitFor( () => expect( counts() ).toEqual( [ 1, 2, 1 ] ) );
} );

test( 'a_failed_update_keeps_the_quantity_an_earlier_request_set', async () => {
	// Cart 2 → 1 succeeds, the following 2 fails: the cart is at 1, so choosing two times must be sent again.
	extensionCartUpdate
		.mockImplementationOnce( () => Promise.resolve() )
		.mockImplementationOnce( () =>
			Promise.reject( { code: 'mhmtemzilo_busy', message: 'x' } )
		);
	mockApi();
	const two = cart( { max: 4, pricing: 'per_slot' } );
	two.cartItems[ 0 ].quantity = 2;
	render(
		<Picker
			cart={ two }
			checkoutExtensionData={ { setExtensionData: jest.fn() } }
		/>
	);
	await waitFor( () => timeButton( '10:00' ) );
	fireEvent.click( timeButton( '10:00' ) );
	fireEvent.click( timeButton( '11:00' ) );
	await screen.findByRole( 'alert' );
	const counts = () =>
		extensionCartUpdate.mock.calls.map( ( [ call ] ) => call.data.count );
	expect( counts() ).toEqual( [ 1, 2 ] );
	fireEvent.click( timeButton( '11:00' ) );
	fireEvent.click( timeButton( '11:00' ) );
	await waitFor( () => expect( counts() ).toEqual( [ 1, 2, 2 ] ) );
} );

test( 'submit_disabled_while_count_update_in_flight', async () => {
	let finish;
	extensionCartUpdate.mockImplementationOnce(
		() =>
			new Promise( ( resolve ) => {
				finish = resolve;
			} )
	);
	setup( { max: 4, pricing: 'per_slot' } );
	await waitFor( () => timeButton( '10:00' ) );
	fireEvent.click( timeButton( '10:00' ) );
	fireEvent.click( timeButton( '11:00' ) );
	await waitFor( () =>
		expect( select( CHECKOUT ).isCalculating() ).toBe( true )
	);
	await act( async () => {
		finish();
	} );
	expect( select( CHECKOUT ).isCalculating() ).toBe( false );
} );

test( 'qty_mismatch_shows_message_and_resyncs', async () => {
	setup( { max: 4, pricing: 'per_slot' } );
	await waitFor( () => timeButton( '10:00' ) );
	fireEvent.click( timeButton( '10:00' ) );
	fireEvent.click( timeButton( '11:00' ) );
	await waitFor( () =>
		expect( extensionCartUpdate ).toHaveBeenCalledTimes( 1 )
	);
	act( () =>
		notifyLikeWooCommerce( {
			code: 'mhmtemzilo_qty_mismatch',
			message: 'x',
			data: { status: 400 },
		} )
	);
	expect( await screen.findByRole( 'alert' ) ).toHaveTextContent(
		/quantity in your cart/i
	);
	await waitFor( () =>
		expect( extensionCartUpdate ).toHaveBeenCalledTimes( 2 )
	);
	expect( extensionCartUpdate ).toHaveBeenLastCalledWith( {
		namespace: 'mhmtemzilo',
		data: { count: 2 },
	} );
	expect( select( noticesStore ).getNotices( 'wc/cart' ) ).toHaveLength( 0 );
} );

test( 'not_bookable_has_own_message_and_refreshes', async () => {
	const { setExtensionData } = setup();
	await waitFor( () => timeButton( '10:00' ) );
	fireEvent.click( timeButton( '10:00' ) );
	const before = apiFetch.mock.calls.length;
	act( () =>
		notifyLikeWooCommerce( {
			code: 'mhmtemzilo_not_bookable',
			message: 'x',
			data: { status: 400 },
		} )
	);
	const alert = await screen.findByRole( 'alert' );
	expect( alert ).toHaveTextContent( /can no longer be booked/i );
	expect( alert ).not.toHaveTextContent( /someone else/i );
	expect( lastSlots( setExtensionData ) ).toEqual( [] );
	await waitFor( () =>
		expect( apiFetch.mock.calls.length ).toBeGreaterThan( before )
	);
} );

test( 'notice_in_wc_checkout_context_is_handled', async () => {
	setup();
	await waitFor( () => timeButton( '10:00' ) );
	fireEvent.click( timeButton( '10:00' ) );
	act( () =>
		notifyLikeWooCommerce( {
			...REAL_409,
			data: { ...REAL_409.data, context: 'wc/checkout' },
		} )
	);
	expect( await screen.findByRole( 'alert' ) ).toHaveTextContent(
		/just taken/i
	);
	expect( select( noticesStore ).getNotices( 'wc/checkout' ) ).toHaveLength(
		0
	);
} );

test( 'host_without_anchor_waits_in_form_and_moves_later', async () => {
	mockApi();
	const { PlacedPicker } = require( '../index' );
	const form = document.createElement( 'form' );
	form.className = 'wc-block-checkout__form';
	form.innerHTML =
		'<fieldset id="contact-fields"></fieldset><div id="tail"></div>';
	document.body.appendChild( form );
	render(
		<PlacedPicker
			cart={ cart( { max: 4, pricing: 'per_slot' } ) }
			checkoutExtensionData={ { setExtensionData: jest.fn() } }
		/>,
		{ container: form.querySelector( '#tail' ) }
	);
	await waitFor( () => timeButton( '10:00' ) );
	expect(
		form.querySelector( '.mhmtemzilo-picker-host .mhmtemzilo-picker' )
	).not.toBeNull();
	const actions = document.createElement( 'div' );
	actions.className = 'wc-block-checkout__actions';
	form.appendChild( actions );
	await waitFor( () =>
		expect(
			form.querySelector( '.mhmtemzilo-picker-host' ).nextElementSibling
		).toBe( actions )
	);
	form.remove();
} );

test( 'host_removed_and_observer_disconnected_on_unmount', async () => {
	mockApi();
	const disconnect = jest.spyOn(
		window.MutationObserver.prototype,
		'disconnect'
	);
	const { PlacedPicker } = require( '../index' );
	const form = document.createElement( 'form' );
	form.className = 'wc-block-checkout__form';
	form.innerHTML =
		'<fieldset id="payment-method"></fieldset><div id="tail"></div>';
	document.body.appendChild( form );
	// The host observer is the one that watches the checkout form (the picker's own theme observer watches html/body).
	const observe = jest.spyOn( window.MutationObserver.prototype, 'observe' );
	const { unmount } = render(
		<PlacedPicker
			cart={ cart( { max: 4, pricing: 'per_slot' } ) }
			checkoutExtensionData={ { setExtensionData: jest.fn() } }
		/>,
		{ container: form.querySelector( '#tail' ) }
	);
	await waitFor( () => timeButton( '10:00' ) );
	const hostObservers = () =>
		new Set(
			observe.mock.instances.filter(
				( _, i ) => observe.mock.calls[ i ][ 0 ] === form
			)
		);
	const host = [ ...hostObservers() ];
	const hostDisconnects = () =>
		disconnect.mock.instances.filter( ( o ) => host.includes( o ) ).length;
	expect( host ).toHaveLength( 1 );
	const calls = hostDisconnects();
	unmount();
	expect( form.querySelector( '.mhmtemzilo-picker-host' ) ).toBeNull();
	expect( hostDisconnects() ).toBe( calls + 1 );
	observe.mockRestore();
	disconnect.mockRestore();
	form.remove();
} );

test( 'picker_sets_ink_paper_vars_on_root', async () => {
	document.body.style.backgroundColor = 'rgb(17, 17, 17)';
	// jsdom does not inherit `color`; a rule on the root stands in for the theme's inherited text colour.
	const sheet = document.createElement( 'style' );
	sheet.textContent = '.mhmtemzilo-picker { color: rgb(238, 238, 238); }';
	document.head.appendChild( sheet );
	const { container } = setup();
	await waitFor( () => timeButton( '10:00' ) );
	const root = container.querySelector( '.mhmtemzilo-picker' );
	expect( root.style.getPropertyValue( '--mhmtemzilo-ink' ) ).toBe(
		'rgb(238, 238, 238)'
	);
	expect( root.style.getPropertyValue( '--mhmtemzilo-paper' ) ).toBe(
		'rgb(17, 17, 17)'
	);
	document.body.removeAttribute( 'style' );
	sheet.remove();
} );

test( 'place_order_without_pick_scrolls_and_focuses_first_day', async () => {
	const scroll = jest.fn();
	window.HTMLElement.prototype.scrollIntoView = scroll;
	const { container } = setup();
	await waitFor( () => timeButton( '10:00' ) );
	expect( scroll ).not.toHaveBeenCalled();
	// WooCommerce unhides every validation error when "Place order" is pressed.
	act( () => {
		dispatch( VALIDATION ).setValidationErrors( {
			'mhmtemzilo-slots': {
				message: 'Choose a day and time for your booking.',
				hidden: false,
			},
		} );
	} );
	await waitFor( () => expect( scroll ).toHaveBeenCalled() );
	const first = container.querySelector(
		'.mhmtemzilo-picker__days button.mhmtemzilo-picker__day:not(:disabled)'
	);
	expect( first ).toHaveFocus();
	delete window.HTMLElement.prototype.scrollIntoView;
} );

const unhideOurs = () =>
	act( () => {
		dispatch( VALIDATION ).setValidationErrors( {
			'mhmtemzilo-slots': {
				message: 'Choose a day and time for your booking.',
				hidden: false,
			},
		} );
	} );
const pressPlaceOrder = () =>
	act( () => {
		dispatch( CHECKOUT ).beforeProcessing();
		dispatch( CHECKOUT ).idle();
	} );

test( 'second_place_order_attempt_refocuses_first_day', async () => {
	const scroll = jest.fn();
	window.HTMLElement.prototype.scrollIntoView = scroll;
	const { container } = setup();
	await waitFor( () => timeButton( '10:00' ) );
	unhideOurs();
	const first = container.querySelector(
		'.mhmtemzilo-picker__days button.mhmtemzilo-picker__day:not(:disabled)'
	);
	await waitFor( () => expect( first ).toHaveFocus() );
	const callsAfterFirst = scroll.mock.calls.length;
	const other = document.createElement( 'button' );
	document.body.appendChild( other );
	other.focus();
	expect( first ).not.toHaveFocus();
	// Error already visible: only the status transition is new.
	pressPlaceOrder();
	await waitFor( () => expect( first ).toHaveFocus() );
	expect( scroll.mock.calls.length ).toBeGreaterThan( callsAfterFirst );
	other.remove();
	delete window.HTMLElement.prototype.scrollIntoView;
} );

test( 'no_focus_when_another_validation_error_is_visible', async () => {
	const scroll = jest.fn();
	window.HTMLElement.prototype.scrollIntoView = scroll;
	const { container } = setup();
	await waitFor( () => timeButton( '10:00' ) );
	act( () => {
		dispatch( VALIDATION ).setValidationErrors( {
			'billing-email': { message: 'Enter an email.', hidden: false },
		} );
	} );
	unhideOurs();
	pressPlaceOrder();
	await new Promise( ( r ) => setTimeout( r, 250 ) );
	expect( scroll ).not.toHaveBeenCalled();
	expect(
		container.querySelector( '.mhmtemzilo-picker__day.is-active' )
	).not.toHaveFocus();
	delete window.HTMLElement.prototype.scrollIntoView;
} );

test( 'ink_vars_follow_theme_class_toggle_and_observer_disconnects', async () => {
	const disconnect = jest.spyOn(
		window.MutationObserver.prototype,
		'disconnect'
	);
	document.body.style.backgroundColor = 'rgb(255, 255, 255)';
	const sheet = document.createElement( 'style' );
	sheet.textContent = '.mhmtemzilo-picker { color: rgb(20, 20, 20); }';
	document.head.appendChild( sheet );
	const { container, unmount } = setup();
	await waitFor( () => timeButton( '10:00' ) );
	const root = container.querySelector( '.mhmtemzilo-picker' );
	expect( root.style.getPropertyValue( '--mhmtemzilo-paper' ) ).toBe(
		'rgb(255, 255, 255)'
	);
	// Theme switches to dark by changing the body (class/style), not the OS preference.
	document.body.style.backgroundColor = 'rgb(240, 240, 240)';
	sheet.textContent = '.mhmtemzilo-picker { color: rgb(30, 30, 30); }';
	document.body.className = 'is-dark';
	await waitFor( () =>
		expect( root.style.getPropertyValue( '--mhmtemzilo-ink' ) ).toBe(
			'rgb(30, 30, 30)'
		)
	);
	disconnect.mockClear();
	unmount();
	expect( disconnect ).toHaveBeenCalled();
	disconnect.mockRestore();
	document.body.removeAttribute( 'style' );
	document.body.removeAttribute( 'class' );
	sheet.remove();
} );

test( 'pick_range_uses_the_server_end_label_in_site_format', async () => {
	apiFetch.mockImplementation( ( { path: requestPath } ) => {
		const day = new URL( requestPath, 'http://x.test' ).searchParams.get(
			'day'
		);
		return Promise.resolve( {
			timezone: 'Europe/Istanbul',
			tz_label: 'Europe/Istanbul (UTC+03:00)',
			days: DAYS,
			slots: day
				? [
						{
							start: '2026-11-16T07:00:00Z',
							label: '10:00 am',
							end: '11:00 am',
						},
					]
				: [],
		} );
	} );
	render(
		<Picker
			cart={ cart( { max: 4, pricing: 'per_slot' } ) }
			checkoutExtensionData={ { setExtensionData: jest.fn() } }
		/>
	);
	await waitFor( () => timeButton( '10:00 am' ) );
	fireEvent.click( timeButton( '10:00 am' ) );
	expect( screen.getByText( /10:00 am–11:00 am/ ) ).toBeInTheDocument();
} );

test( 'pick_range_falls_back_to_the_computed_end_without_end_label', async () => {
	setup( { max: 4, pricing: 'per_slot' } );
	await waitFor( () => timeButton( '10:00' ) );
	fireEvent.click( timeButton( '10:00' ) );
	expect( screen.getByText( /10:00–11:00/ ) ).toBeInTheDocument();
} );

test( 'pick_range_omits_the_end_when_a_12_hour_label_has_no_end', async () => {
	apiFetch.mockImplementation( ( { path: requestPath } ) => {
		const day = new URL( requestPath, 'http://x.test' ).searchParams.get(
			'day'
		);
		return Promise.resolve( {
			timezone: 'Europe/Istanbul',
			tz_label: 'Europe/Istanbul (UTC+03:00)',
			days: DAYS,
			// A filter rebuilt the slot without `end` on a 12-hour site.
			slots: day
				? [ { start: '2026-11-16T07:00:00Z', label: '10:00 am' } ]
				: [],
		} );
	} );
	render(
		<Picker
			cart={ cart( { max: 4, pricing: 'per_slot' } ) }
			checkoutExtensionData={ { setExtensionData: jest.fn() } }
		/>
	);
	await waitFor( () => timeButton( '10:00 am' ) );
	fireEvent.click( timeButton( '10:00 am' ) );
	expect( screen.queryByText( /NaN/ ) ).toBeNull();
	expect( screen.getByText( /· 10:00 am$/ ) ).toBeInTheDocument();
} );

// jsdom lays nothing out: the list spans 0-700 and the pressed day sits where `at` says.
function mockStrip( at, direction ) {
	const scrollBy = jest.fn();
	const original = window.getComputedStyle;
	window.Element.prototype.scrollBy = scrollBy;
	const rects = jest
		.spyOn( window.Element.prototype, 'getBoundingClientRect' )
		.mockImplementation( function () {
			if ( this.classList.contains( 'mhmtemzilo-picker__day-list' ) ) {
				return { left: 0, right: 700 };
			}
			return 'true' === this.getAttribute( 'aria-pressed' )
				? at
				: { left: 0, right: 0 };
		} );
	const styles = jest
		.spyOn( window, 'getComputedStyle' )
		.mockImplementation( ( el, pseudo ) => {
			const style = original.call( window, el, pseudo );
			if (
				direction &&
				el.classList.contains( 'mhmtemzilo-picker__day-list' )
			) {
				Object.defineProperty( style, 'direction', {
					value: direction,
				} );
			}
			return style;
		} );
	const restore = () => {
		rects.mockRestore();
		styles.mockRestore();
		delete window.Element.prototype.scrollBy;
	};
	return { scrollBy, restore };
}

test.each( [
	[ 'after the strip', { left: 800, right: 890 }, '', 800 ],
	[ 'before the strip', { left: -200, right: -110 }, '', -200 ],
	[ 'cut by its edge', { left: 650, right: 740 }, '', 650 ],
	[ 'right to left', { left: -190, right: -100 }, 'rtl', -800 ],
] )(
	'the_active_day_is_brought_into_view: %s',
	async ( name, at, direction, left ) => {
		const { scrollBy, restore } = mockStrip( at, direction );
		try {
			setup();
			await waitFor( () => timeButton( '10:00' ) );
			expect( scrollBy.mock.calls ).toEqual( [
				[ { left, behavior: 'instant' } ],
			] );
		} finally {
			restore();
		}
	}
);

test( 'a_fully_visible_active_day_is_not_moved', async () => {
	const { scrollBy, restore } = mockStrip( { left: 100, right: 190 } );
	try {
		setup();
		await waitFor( () => timeButton( '10:00' ) );
		fireEvent.click( screen.getByRole( 'button', { name: /17/ } ) );
		await waitFor( () => timeButton( '11:00' ) );
		expect( scrollBy ).not.toHaveBeenCalled();
	} finally {
		restore();
	}
} );

test.each( [
	[ 'left to right', '', 700 ],
	[ 'right to left', 'rtl', -700 ],
] )( 'the_arrows_page_through_the_days: %s', ( name, direction, step ) => {
	const { scrollBy, restore } = mockStrip(
		{ left: 0, right: 90 },
		direction
	);
	const width = jest
		.spyOn( window.Element.prototype, 'clientWidth', 'get' )
		.mockReturnValue( 700 );
	try {
		render( <DayStrip days={ DAYS } activeDay="" onPick={ () => {} } /> );
		fireEvent.click( screen.getByRole( 'button', { name: 'Next days' } ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Previous days' } )
		);
		expect( scrollBy.mock.calls.map( ( c ) => c[ 0 ].left ) ).toEqual( [
			step,
			-step,
		] );
	} finally {
		width.mockRestore();
		restore();
	}
} );

test( 'without_an_active_day_the_strip_stays', () => {
	const { scrollBy, restore } = mockStrip( { left: 800, right: 890 } );
	try {
		render( <DayStrip days={ DAYS } activeDay="" onPick={ () => {} } /> );
		expect( scrollBy ).not.toHaveBeenCalled();
	} finally {
		restore();
	}
} );
