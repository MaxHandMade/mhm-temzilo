/**
 * Settings: policy text, retention (months), delete data on uninstall (off by default), link to WooCommerce emails.
 * Only these three rule fields are sent; the booking rules belong to the Working hours screen.
 */
import '@testing-library/jest-dom';
import {
	act,
	fireEvent,
	render,
	screen,
	waitFor,
	within,
} from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';

import App from '../settings/App';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

const RULES = {
	durationDefault: 30,
	leadHours: 24,
	horizonDays: 14,
	bufferMin: 0,
	bankHoldHours: 24,
	cardHoldMin: 45,
	reminderOn: true,
	reminderHours: 24,
	policyText: 'Free changes up to 24 hours before.',
	retentionMonths: 24,
	deleteDataOnUninstall: false,
};

let calls;
let putResult;

beforeEach( () => {
	calls = [];
	putResult = null;
	apiFetch.mockImplementation( ( request ) => {
		calls.push( request );
		if ( ! request.method && request.path.endsWith( '/admin/rules' ) ) {
			return Promise.resolve( RULES );
		}
		if (
			request.method === 'PUT' &&
			request.path.endsWith( '/admin/rules' )
		) {
			return (
				putResult || Promise.resolve( { ...RULES, ...request.data } )
			);
		}
		return Promise.reject( { code: 'unexpected', message: request.path } );
	} );
	window.mhmTemziloAdmin = {
		restRoot: 'http://x.test/wp-json/',
		emailSettingsUrl:
			'http://x.test/wp-admin/admin.php?page=wc-settings&tab=email',
	};
} );

const puts = () => calls.filter( ( c ) => c.method === 'PUT' );

test( 'settings_save_policy_retention_and_uninstall', async () => {
	render( <App /> );
	const policy = await screen.findByLabelText(
		'Cancellation and change policy'
	);
	expect( policy ).toHaveValue( 'Free changes up to 24 hours before.' );
	const wipe = screen.getByLabelText(
		/Delete all Temzilo data when the plugin is deleted/
	);
	expect( wipe ).not.toBeChecked();
	expect(
		screen.getByRole( 'link', { name: 'Open WooCommerce email settings' } )
	).toHaveAttribute(
		'href',
		'http://x.test/wp-admin/admin.php?page=wc-settings&tab=email'
	);

	fireEvent.change( policy, {
		target: { value: 'Cancel up to 24 hours before.' },
	} );
	fireEvent.change( screen.getByLabelText( 'Keep personal details for' ), {
		target: { value: '12' },
	} );
	fireEvent.click( wipe );
	fireEvent.click( screen.getByRole( 'button', { name: 'Save settings' } ) );
	await screen.findByText( 'Settings saved.' );

	expect( puts() ).toHaveLength( 1 );
	expect( puts()[ 0 ].data ).toEqual( {
		policyText: 'Cancel up to 24 hours before.',
		retentionMonths: 12,
		deleteDataOnUninstall: true,
	} );
} );

test( 'settings_retention_must_be_a_whole_month', async () => {
	render( <App /> );
	await screen.findByLabelText( 'Cancellation and change policy' );
	fireEvent.change( screen.getByLabelText( 'Keep personal details for' ), {
		target: { value: '0' },
	} );
	fireEvent.click( screen.getByRole( 'button', { name: 'Save settings' } ) );
	const range = 'Keep personal details for 1 to 120 whole months.';
	expect( await screen.findByText( range ) ).toBeInTheDocument();
	fireEvent.change( screen.getByLabelText( 'Keep personal details for' ), {
		target: { value: '121' },
	} );
	fireEvent.click( screen.getByRole( 'button', { name: 'Save settings' } ) );
	expect( await screen.findByText( range ) ).toBeInTheDocument();
	expect(
		screen.getByLabelText( 'Keep personal details for' )
	).toHaveAttribute( 'max', '120' );
	expect( puts() ).toHaveLength( 0 );

	// A server refusal is shown, not swallowed.
	putResult = Promise.reject( {
		code: 'mhmtemzilo_invalid_value',
		message: 'Hour/month values are out of range.',
	} );
	fireEvent.change( screen.getByLabelText( 'Keep personal details for' ), {
		target: { value: '6' },
	} );
	fireEvent.click( screen.getByRole( 'button', { name: 'Save settings' } ) );
	expect(
		await screen.findByText(
			'One of the values is out of range. Check the numbers and try again.'
		)
	).toBeInTheDocument();
} );

const PRODUCTS = [
	{
		id: 12,
		name: 'One to one',
		durationMin: 60,
		minSlots: 1,
		maxSlots: 3,
		pricing: 'per_slot',
		editUrl: 'http://x.test/wp-admin/post.php?post=12&action=edit',
	},
	{
		id: 13,
		name: 'Intro call',
		durationMin: 30,
		minSlots: 1,
		maxSlots: 1,
		pricing: 'fixed',
		editUrl: 'http://x.test/wp-admin/post.php?post=13&action=edit',
	},
];

test( 'settings_lists_bookable_products_with_edit_links', async () => {
	window.mhmTemziloAdmin.bookable = PRODUCTS;
	window.mhmTemziloAdmin.setupLinks = {
		wizard: 'http://x.test/wp-admin/admin.php?page=mhmtemzilo-setup&step=0',
		product:
			'http://x.test/wp-admin/admin.php?page=mhmtemzilo-setup&step=3',
	};
	render( <App /> );
	expect( await screen.findByText( 'One to one' ) ).toBeInTheDocument();
	expect( screen.getByText( '60 min' ) ).toBeInTheDocument();
	expect( screen.getByText( '1–3 hours' ) ).toBeInTheDocument();
	expect( screen.getByText( 'Per slot' ) ).toBeInTheDocument();
	expect( screen.getByText( '1 hour' ) ).toBeInTheDocument();
	expect( screen.getByText( 'Fixed' ) ).toBeInTheDocument();
	const links = screen.getAllByRole( 'link', {
		name: /Open Temzilo tab/,
	} );
	expect( links ).toHaveLength( 2 );
	expect( links[ 0 ].getAttribute( 'href' ) ).toContain(
		'post.php?post=12&action=edit'
	);
	expect( links[ 0 ].getAttribute( 'href' ) ).toContain(
		'#mhmtemzilo_product_data'
	);
	expect(
		screen
			.getByRole( 'link', { name: /New bookable product/ } )
			.getAttribute( 'href' )
	).toContain( 'step=3' );
	// The horizontally scrollable table box is reachable and named for keyboard users.
	const box = screen.getByRole( 'region', {
		name: 'Bookable products table',
	} );
	expect( box ).toHaveAttribute( 'tabindex', '0' );
	expect( box ).toContainElement( screen.getByRole( 'table' ) );
} );

test( 'settings_has_open_wizard_link', async () => {
	window.mhmTemziloAdmin.bookable = PRODUCTS;
	window.mhmTemziloAdmin.setupLinks = {
		wizard: 'http://x.test/wp-admin/admin.php?page=mhmtemzilo-setup&step=0',
		product:
			'http://x.test/wp-admin/admin.php?page=mhmtemzilo-setup&step=3',
	};
	render( <App /> );
	const link = await screen.findByRole( 'link', {
		name: /Open the setup wizard/,
	} );
	expect( link.getAttribute( 'href' ) ).toContain( 'mhmtemzilo-setup' );
} );

test( 'settings_empty_state_links_wizard', async () => {
	window.mhmTemziloAdmin.bookable = [];
	window.mhmTemziloAdmin.setupLinks = {
		wizard: 'http://x.test/wp-admin/admin.php?page=mhmtemzilo-setup&step=0',
		product:
			'http://x.test/wp-admin/admin.php?page=mhmtemzilo-setup&step=3',
	};
	render( <App /> );
	expect(
		await screen.findByText( 'No bookable products yet' )
	).toBeInTheDocument();
	expect( screen.queryByRole( 'table' ) ).not.toBeInTheDocument();
	expect(
		screen
			.getByRole( 'link', { name: /Create your first bookable product/ } )
			.getAttribute( 'href' )
	).toContain( 'step=3' );
} );

const CHANGES_RULES = {
	selfServiceOn: true,
	selfCancelOn: true,
	cancelCutoffHours: 24,
	rescheduleCutoffHours: 12,
	maxCustomerReschedules: 1,
};

function withChangesRules( over = {} ) {
	const original = apiFetch.getMockImplementation();
	apiFetch.mockImplementation( ( request ) => {
		if ( ! request.method && request.path.endsWith( '/admin/rules' ) ) {
			calls.push( request );
			return Promise.resolve( { ...RULES, ...CHANGES_RULES, ...over } );
		}
		return original( request );
	} );
}

test( 'settings_customer_changes_card_fields_and_payload', async () => {
	withChangesRules();
	window.mhmTemziloAdmin.manageLinkEmailEnabled = true;
	render( <App /> );
	const master = await screen.findByLabelText(
		'Let customers change or cancel their booking online'
	);
	expect( master ).toBeChecked();
	expect( screen.getByLabelText( 'Allow cancelling online' ) ).toBeChecked();
	expect( screen.getByLabelText( 'Cancel up to' ) ).toHaveValue( 24 );
	expect( screen.getByLabelText( 'Change time up to' ) ).toHaveValue( 12 );
	expect( screen.getByLabelText( 'Changes per booking' ) ).toHaveValue( 1 );
	expect(
		screen.getByText( '0 = customers can only cancel' )
	).toBeInTheDocument();
	expect(
		screen.getByText(
			'Cancelling here does not refund the order. Refund in WooCommerce if needed.'
		)
	).toBeInTheDocument();
	expect( screen.queryByText( /is turned off/ ) ).toBeNull();

	const card = screen
		.getByRole( 'heading', { name: 'Customer changes' } )
		.closest( '.mhmui-widget' );
	expect( card.textContent ).not.toMatch(
		/\b(pro|upgrade|premium|unlock)\b/i
	);

	fireEvent.change( screen.getByLabelText( 'Changes per booking' ), {
		target: { value: '2' },
	} );
	fireEvent.click( screen.getByLabelText( 'Allow cancelling online' ) );
	fireEvent.click( screen.getByRole( 'button', { name: 'Save settings' } ) );
	await screen.findByText( 'Settings saved.' );
	expect( puts()[ 0 ].data ).toMatchObject( {
		selfServiceOn: true,
		selfCancelOn: false,
		cancelCutoffHours: 24,
		rescheduleCutoffHours: 12,
		maxCustomerReschedules: 2,
	} );
} );

test( 'settings_customer_changes_warns_when_link_email_is_off', async () => {
	withChangesRules();
	window.mhmTemziloAdmin.manageLinkEmailEnabled = false;
	render( <App /> );
	await screen.findByLabelText(
		'Let customers change or cancel their booking online'
	);
	expect(
		screen.getByText(
			'The email "Booking manage link" is turned off. Guests who ordered without an account will be asked to contact you.'
		)
	).toBeInTheDocument();
	expect(
		screen.getByRole( 'link', { name: 'Email settings' } )
	).toHaveAttribute(
		'href',
		'http://x.test/wp-admin/admin.php?page=wc-settings&tab=email'
	);
} );

test( 'settings_customer_changes_validates_hours', async () => {
	withChangesRules();
	window.mhmTemziloAdmin.manageLinkEmailEnabled = true;
	render( <App /> );
	const cancel = await screen.findByLabelText( 'Cancel up to' );
	fireEvent.change( cancel, { target: { value: '721' } } );
	fireEvent.click( screen.getByRole( 'button', { name: 'Save settings' } ) );
	expect(
		await screen.findByText(
			'Hours must be a whole number from 0 to 720, and changes per booking from 0 to 10.'
		)
	).toBeInTheDocument();
	expect( puts() ).toHaveLength( 0 );
} );

test( 'settings_customer_changes_card_hidden_without_rule_fields', async () => {
	render( <App /> );
	await screen.findByLabelText( 'Cancellation and change policy' );
	expect(
		screen.queryByRole( 'heading', { name: 'Customer changes' } )
	).toBeNull();
} );

test( 'settings_customer_changes_canvas_copy', async () => {
	withChangesRules( { leadHours: 12 } );
	window.mhmTemziloAdmin.manageLinkEmailEnabled = true;
	render( <App /> );
	await screen.findByLabelText(
		'Let customers change or cancel their booking online'
	);
	expect(
		screen.getByText(
			"Shown on the order page and in booking emails. Off by default. You can turn it on or off per product in the product's Temzilo tab."
		)
	).toBeInTheDocument();
	expect(
		screen.getAllByText( 'hours before the appointment' )
	).toHaveLength( 2 );
	expect(
		screen.getByText(
			'The new time still follows "Earliest booking" (12 hours). Example: with a 48-hour change window, a customer 50 hours before the appointment can pick a new time from 24 hours ahead.'
		)
	).toBeInTheDocument();
} );

/* Calendar subscription (1.5.0, canvas states A–D). */

const FEED_URL = `http://x.test/?mhmappt_feed=${ '7f3c9a1e'.repeat( 4 ) }`;
const NEW_URL = `http://x.test/?mhmappt_feed=${ 'c41d07e9'.repeat( 4 ) }`;
const FEED_ON = 'Show appointments in my calendar app';

/**
 * Rules with the two calendar fields, and the two calendar-feed routes.
 *
 * @param {Object}   over       Rule overrides.
 * @param {Object}   feed       Route answers.
 * @param {Function} feed.get   GET /calendar-feed.
 * @param {Function} feed.renew POST /calendar-feed/renew.
 */
function withCalendar( over = {}, { get, renew } = {} ) {
	const original = apiFetch.getMockImplementation();
	let rules = {
		...RULES,
		calendarFeedOn: false,
		calendarFeedNames: false,
		...over,
	};
	apiFetch.mockImplementation( ( request ) => {
		const { path, method } = request;
		if ( path.endsWith( '/admin/rules' ) ) {
			calls.push( request );
			if ( method === 'PUT' ) {
				rules = { ...rules, ...request.data };
			}
			return Promise.resolve( rules );
		}
		if ( path.endsWith( '/admin/calendar-feed' ) ) {
			calls.push( request );
			return get ? get() : Promise.resolve( { url: FEED_URL } );
		}
		if ( path.endsWith( '/admin/calendar-feed/renew' ) ) {
			calls.push( request );
			return renew ? renew() : Promise.resolve( { url: NEW_URL } );
		}
		return original( request );
	} );
}

const feedCalls = () =>
	calls.filter( ( c ) => c.path.includes( '/calendar-feed' ) );
const urlField = () => screen.findByLabelText( 'Secret calendar address' );

/**
 * Replaces the two copy mechanisms for one test (jsdom has neither).
 *
 * @param {Object|undefined}   clipboard navigator.clipboard.
 * @param {Function|undefined} exec      document.execCommand.
 */
function withCopy( clipboard, exec ) {
	Object.defineProperty( window.navigator, 'clipboard', {
		value: clipboard,
		configurable: true,
	} );
	document.execCommand = exec;
}

test( 'calendar_card_off_by_default', async () => {
	withCalendar();
	render( <App /> );
	const box = await screen.findByLabelText( FEED_ON );
	expect( box ).not.toBeChecked();
	expect( box ).toHaveAccessibleDescription( /Off by default\.$/ );
	expect(
		screen.queryByLabelText( 'Secret calendar address' )
	).not.toBeInTheDocument();
	expect(
		screen.queryByLabelText( "Also show the customer's name" )
	).not.toBeInTheDocument();
	expect( feedCalls() ).toHaveLength( 0 );

	// Between "Customer changes" and "Personal data".
	const titles = screen
		.getAllByRole( 'heading', { level: 2 } )
		.map( ( h ) => h.textContent );
	expect( titles.indexOf( 'Calendar subscription' ) ).toBe(
		titles.indexOf( 'Personal data' ) - 1
	);
} );

test( 'calendar_card_unsaved', async () => {
	withCalendar();
	render( <App /> );
	fireEvent.click( await screen.findByLabelText( FEED_ON ) );
	expect(
		screen.getByText( 'The address is created when you save the settings.' )
	).toBeInTheDocument();
	expect(
		screen.queryByLabelText( 'Secret calendar address' )
	).not.toBeInTheDocument();
	expect( feedCalls() ).toHaveLength( 0 );
} );

test( 'calendar_card_saved', async () => {
	withCalendar();
	window.mhmTemziloAdmin.docsBase = 'http://docs.test/docs/';
	render( <App /> );
	fireEvent.click( await screen.findByLabelText( FEED_ON ) );
	fireEvent.click( screen.getByRole( 'button', { name: 'Save settings' } ) );
	const field = await urlField();
	expect( field ).toHaveValue( FEED_URL );
	expect( field ).toHaveAttribute( 'readonly' );
	expect( puts()[ 0 ].data ).toMatchObject( {
		calendarFeedOn: true,
		calendarFeedNames: false,
	} );
	expect(
		screen.queryByText(
			'The address is created when you save the settings.'
		)
	).not.toBeInTheDocument();
	expect(
		screen.getByRole( 'link', { name: /How to add it to a calendar/ } )
	).toHaveAttribute(
		'href',
		'http://docs.test/docs/configuration/calendar-subscription/'
	);

	// The name option is sent with the next save; unticking hides the address at once.
	fireEvent.click( screen.getByLabelText( "Also show the customer's name" ) );
	fireEvent.click( screen.getByRole( 'button', { name: 'Save settings' } ) );
	await waitFor( () => expect( puts() ).toHaveLength( 2 ) );
	expect( puts()[ 1 ].data ).toMatchObject( {
		calendarFeedOn: true,
		calendarFeedNames: true,
	} );
	await waitFor( () => expect( feedCalls() ).toHaveLength( 2 ) );
	fireEvent.click( screen.getByLabelText( FEED_ON ) );
	expect(
		screen.queryByLabelText( 'Secret calendar address' )
	).not.toBeInTheDocument();
} );

test( 'calendar_help_link_needs_the_docs_base', async () => {
	withCalendar( { calendarFeedOn: true } );
	render( <App /> );
	await urlField();
	expect(
		screen.queryByRole( 'link', { name: /How to add it to a calendar/ } )
	).not.toBeInTheDocument();
} );

test( 'calendar_card_missing_fields', async () => {
	render( <App /> );
	await screen.findByLabelText( 'Cancellation and change policy' );
	expect(
		screen.queryByRole( 'heading', { name: 'Calendar subscription' } )
	).not.toBeInTheDocument();
	fireEvent.click( screen.getByRole( 'button', { name: 'Save settings' } ) );
	await screen.findByText( 'Settings saved.' );
	expect( Object.keys( puts()[ 0 ].data ) ).toEqual( [
		'policyText',
		'retentionMonths',
		'deleteDataOnUninstall',
	] );
} );

const COPY_FAILED = 'Could not copy. Select the address and copy it yourself.';

const granted = () => ( { writeText: jest.fn( () => Promise.resolve() ) } );
const denied = () => ( {
	writeText: jest.fn( () => Promise.reject( new Error( 'denied' ) ) ),
} );

/** Opens the card with an address and clicks Copy. */
async function clickCopy() {
	withCalendar( { calendarFeedOn: true } );
	render( <App /> );
	const field = await urlField();
	await act( async () => {
		fireEvent.click( screen.getByRole( 'button', { name: 'Copy' } ) );
	} );
	return field;
}

test( 'calendar_copy_uses_the_clipboard', async () => {
	const clipboard = granted();
	withCopy( clipboard, undefined );
	await clickCopy();
	expect(
		await screen.findByRole( 'button', { name: 'Copied' } )
	).toBeInTheDocument();
	expect( clipboard.writeText ).toHaveBeenCalledWith( FEED_URL );
	expect( screen.queryByText( COPY_FAILED ) ).not.toBeInTheDocument();
} );

test( 'calendar_copy_without_the_clipboard_api', async () => {
	const exec = jest.fn( () => true );
	withCopy( undefined, exec ); // Plain http.
	await clickCopy();
	expect(
		await screen.findByRole( 'button', { name: 'Copied' } )
	).toBeInTheDocument();
	expect( exec ).toHaveBeenCalledWith( 'copy' );
	expect( screen.queryByText( COPY_FAILED ) ).not.toBeInTheDocument();
} );

test.each( [
	[ 'execCommand refuses', () => undefined, () => false ],
	[ 'no execCommand', () => undefined, undefined ],
	[ 'clipboard denied', denied, () => false ],
] )( 'calendar_copy_failure_is_said: %s', async ( _name, clipboard, exec ) => {
	withCopy( clipboard(), exec );
	const field = await clickCopy();
	expect( await screen.findByText( COPY_FAILED ) ).toBeInTheDocument();
	expect(
		screen.queryByRole( 'button', { name: 'Copied' } )
	).not.toBeInTheDocument();
	// Left selected, ready for Ctrl+C.
	expect( field ).toHaveFocus();
	expect( field.selectionEnd - field.selectionStart ).toBe( FEED_URL.length );
} );

const RENEW_QUESTION =
	'The old address stops working at once. You have to replace it in every calendar you added it to.';

test( 'calendar_renew', async () => {
	withCalendar( { calendarFeedOn: true } );
	render( <App /> );
	const field = await urlField();
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Create a new address' } )
	);
	expect( screen.getByText( RENEW_QUESTION ) ).toBeInTheDocument();
	expect( feedCalls().filter( ( c ) => c.method ) ).toHaveLength( 0 );

	fireEvent.click(
		screen.getByRole( 'button', { name: 'Create a new address' } )
	);
	await screen.findByText(
		'The new address is ready. The old address no longer works.'
	);
	expect( field ).toHaveValue( NEW_URL );
	expect( feedCalls().filter( ( c ) => c.method === 'POST' ) ).toHaveLength(
		1
	);
} );

test( 'calendar_renew_failure_keeps_the_address', async () => {
	withCalendar(
		{ calendarFeedOn: true },
		{
			renew: () =>
				Promise.reject( {
					code: 'mhmtemzilo_invalid_state',
					message: 'The calendar subscription is switched off.',
				} ),
		}
	);
	render( <App /> );
	const field = await urlField();
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Create a new address' } )
	);
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Create a new address' } )
	);
	expect(
		await screen.findByText( 'The calendar subscription is switched off.' )
	).toBeInTheDocument();
	expect( field ).toHaveValue( FEED_URL );
	expect(
		screen.queryByText( /The new address is ready/ )
	).not.toBeInTheDocument();
} );

/** Confirms "Create a new address". */
const askForNew = () => {
	for ( let i = 0; i < 2; i++ ) {
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Create a new address' } )
		);
	}
};

test( 'calendar_renewal_with_a_lost_answer_shows_the_address_that_works', async () => {
	// 1.5.2: the server replaced the address, the answer never arrived.
	let stored = FEED_URL;
	withCalendar(
		{ calendarFeedOn: true },
		{
			get: () => Promise.resolve( { url: stored } ),
			renew: () => {
				stored = NEW_URL;
				return Promise.reject( {
					code: 'fetch_error',
					message: 'You are probably offline.',
				} );
			},
		}
	);
	render( <App /> );
	const field = await urlField();
	askForNew();
	await waitFor( () => expect( field ).toHaveValue( NEW_URL ) );
	expect(
		await screen.findByText( /The new address is ready/ )
	).toBeInTheDocument();
	expect(
		screen.queryByText( 'You are probably offline.' )
	).not.toBeInTheDocument();
} );

test( 'calendar_renewal_failure_does_not_stand_next_to_the_earlier_success', async () => {
	let stored = FEED_URL;
	let fails = false;
	withCalendar(
		{ calendarFeedOn: true },
		{
			get: () => Promise.resolve( { url: stored } ),
			renew: () => {
				if ( fails ) {
					return Promise.reject( {
						code: 'fetch_error',
						message: 'You are probably offline.',
					} );
				}
				stored = NEW_URL;
				return Promise.resolve( { url: stored } );
			},
		}
	);
	render( <App /> );
	await urlField();
	askForNew();
	await screen.findByText( /The new address is ready/ );
	fails = true;
	askForNew();
	expect(
		await screen.findByText( 'You are probably offline.' )
	).toBeInTheDocument();
	expect(
		screen.queryByText( /The new address is ready/ )
	).not.toBeInTheDocument();
} );

test( 'calendar_renewal_failure_stays_visible_when_the_address_cannot_be_read', async () => {
	let first = true;
	const offline = () =>
		Promise.reject( {
			code: 'fetch_error',
			message: 'You are probably offline.',
		} );
	withCalendar(
		{ calendarFeedOn: true },
		{
			get: () => {
				if ( first ) {
					first = false;
					return Promise.resolve( { url: FEED_URL } );
				}
				return offline();
			},
			renew: offline,
		}
	);
	render( <App /> );
	const field = await urlField();
	askForNew();
	expect(
		await screen.findByText( 'You are probably offline.' )
	).toBeInTheDocument();
	await waitFor( () => expect( feedCalls() ).toHaveLength( 3 ) );
	expect( field ).toHaveValue( FEED_URL );
	await waitFor( () =>
		expect(
			screen.getByRole( 'button', { name: 'Save settings' } )
		).not.toHaveAttribute( 'aria-disabled' )
	);
} );

test( 'calendar_renewal_refused_because_it_was_switched_off_elsewhere', async () => {
	let on = true;
	withCalendar(
		{ calendarFeedOn: true },
		{
			get: () => Promise.resolve( { url: on ? FEED_URL : '' } ),
			renew: () => {
				on = false;
				return Promise.reject( {
					code: 'mhmtemzilo_invalid_state',
					message: 'The calendar subscription is switched off.',
				} );
			},
		}
	);
	render( <App /> );
	await urlField();
	askForNew();
	expect(
		await screen.findByText( 'The calendar subscription is switched off.' )
	).toBeInTheDocument();
	await waitFor( () =>
		expect(
			screen.queryByLabelText( 'Secret calendar address' )
		).not.toBeInTheDocument()
	);
} );

test( 'calendar_late_answer_does_not_bring_the_old_address_back', async () => {
	let answer;
	let first = true;
	withCalendar(
		{ calendarFeedOn: true },
		{
			get: () => {
				if ( first ) {
					first = false;
					return Promise.resolve( { url: FEED_URL } );
				}
				return new Promise( ( resolve ) => ( answer = resolve ) );
			},
		}
	);
	render( <App /> );
	const field = await urlField();
	fireEvent.click( screen.getByRole( 'button', { name: 'Save settings' } ) );
	await waitFor( () => expect( answer ).toBeDefined() );
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Create a new address' } )
	);
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Create a new address' } )
	);
	await waitFor( () => expect( field ).toHaveValue( NEW_URL ) );
	await act( async () => answer( { url: FEED_URL } ) );
	expect( field ).toHaveValue( NEW_URL );
} );

test( 'calendar_copied_is_announced', async () => {
	withCopy( granted(), undefined );
	withCalendar( { calendarFeedOn: true } );
	render( <App /> );
	const field = await urlField();
	// The live region has to be there, empty, before the text arrives.
	const status = within(
		field.closest( '.mhmtemzilo-calendar__address' )
	).getByRole( 'status' );
	expect( status ).toBeEmptyDOMElement();
	await act( async () => {
		fireEvent.click( screen.getByRole( 'button', { name: 'Copy' } ) );
	} );
	expect( status ).toHaveTextContent( 'Copied' );
} );

test( 'calendar_save_waits_for_a_running_renewal', async () => {
	let renewed;
	withCalendar(
		{ calendarFeedOn: true },
		{ renew: () => new Promise( ( resolve ) => ( renewed = resolve ) ) }
	);
	render( <App /> );
	const field = await urlField();
	const save = screen.getByRole( 'button', { name: 'Save settings' } );
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Create a new address' } )
	);
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Create a new address' } )
	);
	await waitFor( () => expect( renewed ).toBeDefined() );
	// The button stays focusable: the lock is aria-disabled, not `disabled`.
	expect( save ).toHaveAttribute( 'aria-disabled', 'true' );
	// The GET that follows a save would still read the old address here.
	await act( async () => {
		fireEvent.click( save );
	} );
	await act( async () => renewed( { url: NEW_URL } ) );
	expect( field ).toHaveValue( NEW_URL );
	expect(
		screen.getByText(
			'The new address is ready. The old address no longer works.'
		)
	).toBeInTheDocument();
	expect( save ).not.toHaveAttribute( 'aria-disabled' );
} );

/**
 * A new address is asked for while "Save settings" is still running; the save answers first.
 *
 * @param {Object} changes What the server stores with that save.
 */
async function renewDuringSave( changes = {} ) {
	let saved;
	let renewed;
	withCalendar(
		{ calendarFeedOn: true },
		{ renew: () => new Promise( ( resolve ) => ( renewed = resolve ) ) }
	);
	const answer = apiFetch.getMockImplementation();
	apiFetch.mockImplementation( ( request ) =>
		request.method === 'PUT'
			? new Promise( ( resolve ) => ( saved = resolve ) )
			: answer( request )
	);
	render( <App /> );
	await urlField();
	fireEvent.click( screen.getByRole( 'button', { name: 'Save settings' } ) );
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Create a new address' } )
	);
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Create a new address' } )
	);
	await waitFor( () => expect( renewed ).toBeDefined() );
	await act( async () =>
		saved( {
			...RULES,
			calendarFeedOn: true,
			calendarFeedNames: false,
			...changes,
		} )
	);
	await act( async () => renewed( { url: NEW_URL } ) );
}

test( 'calendar_new_address_wins_over_a_running_save', async () => {
	await renewDuringSave();
	expect( await urlField() ).toHaveValue( NEW_URL );
	expect(
		screen.getByText( /The new address is ready/ )
	).toBeInTheDocument();
} );

test( 'calendar_switched_off_by_a_running_save_shows_no_new_address', async () => {
	await renewDuringSave( { calendarFeedOn: false } );
	expect(
		screen.queryByLabelText( 'Secret calendar address' )
	).not.toBeInTheDocument();
	expect(
		screen.queryByText( /The new address is ready/ )
	).not.toBeInTheDocument();
} );

test( 'calendar_address_error', async () => {
	withCalendar(
		{ calendarFeedOn: true },
		{ get: () => Promise.reject( { message: 'No connection.' } ) }
	);
	render( <App /> );
	const error = await screen.findByText( 'No connection.' );
	expect( error.closest( '.mhmui-widget' ) ).toHaveTextContent(
		'Calendar subscription'
	);
	expect(
		screen.queryByLabelText( 'Secret calendar address' )
	).not.toBeInTheDocument();
	expect( screen.getByLabelText( FEED_ON ) ).toBeEnabled();
	expect(
		screen.getByRole( 'button', { name: 'Save settings' } )
	).toBeEnabled();
} );
