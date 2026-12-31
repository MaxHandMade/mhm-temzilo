/**
 * Appointment detail history: customer-made changes are labelled "(by the customer)".
 */
import '@testing-library/jest-dom';
import { render, screen } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';

import App from '../detail/App';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

const detail = {
	id: 7,
	starts_at: '2026-11-17T08:30:00Z',
	ends_at: '2026-11-17T09:00:00Z',
	local_date: '2026-11-17',
	local_time: '11:30',
	product: { id: 11, name: 'Consulting' },
	customer: { name: 'Ada', phone: '0555', email: 'ada@example.test' },
	status: 'cancelled',
	payment_state: 'on_site',
	order: { id: 1, url: 'http://x.test/order/1' },
	location: 'Online',
	events: [
		{
			type: 'status',
			actor: 'system',
			data: { from: 'confirmed', to: 'cancelled', reason: 'customer' },
			created_at: '2026-11-09T18:41:00Z',
		},
		{
			type: 'rescheduled',
			actor: 'system',
			data: {
				from: '2026-11-17T08:30:00Z',
				to: '2026-11-18T08:30:00Z',
				counted: true,
				by: 'customer',
			},
			created_at: '2026-11-09T18:40:00Z',
		},
	],
	minutes_to_start: 3000,
	reschedule_count: 1,
	sequence: 4,
	hold_expires_at: null,
};

beforeEach( () => {
	apiFetch.mockImplementation( () => Promise.resolve( detail ) );
	window.mhmTemziloAdmin = {
		restRoot: 'http://x.test/wp-json/',
		listUrl: 'http://x.test/l',
		detailUrl: 'http://x.test/d=',
		today: '2026-11-17',
		timezone: 'Europe/Istanbul',
		tzLabel: 'Europe/Istanbul',
	};
} );

test( 'history_labels_customer_actions', async () => {
	render( <App id={ 7 } /> );
	const history = await screen.findByRole( 'list', { name: 'History' } );
	expect( history.textContent.match( /\(by the customer\)/g ) ).toHaveLength(
		2
	);
} );

test( 'an_imported_appointment_does_not_claim_a_confirmation', async () => {
	apiFetch.mockImplementation( () =>
		Promise.resolve( {
			...detail,
			events: [
				{
					type: 'mailed_confirmed',
					actor: 'system',
					data: { sequence: 0, quiet: true },
					created_at: '2026-11-09T18:41:00Z',
				},
			],
		} )
	);
	render( <App id={ 7 } /> );
	const history = await screen.findByRole( 'list', { name: 'History' } );
	expect( history ).toHaveTextContent( 'no confirmation email sent' );
	expect( history ).not.toHaveTextContent( 'Confirmation handled' );
} );
