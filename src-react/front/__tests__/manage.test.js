/**
 * Appointment card manage screen (Task 13): confirmation dialog, requests, error paths, URL clean-up.
 */
import '@testing-library/jest-dom';
import {
	render,
	screen,
	fireEvent,
	waitFor,
	act,
} from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';

import App from '../manage/App';
import { dropAuthFromUrl } from '../manage';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

const booking = {
	id: 7,
	index: 0,
	multi: false,
	when: 'Mon 15 Dec, 10:00–12:00',
	service: 'Deep clean',
	policy: 'Free cancellation up to 24 hours before.',
	days: [ '2026-12-16', '2026-12-17' ],
	current: 'Mon 15 Dec, 10:00',
	deadline: 'Sun, 14 Dec, 10:00',
	cancelDeadline: 'Sun, 14 Dec, 10:00',
	contactUrl: 'mailto:shop@example.test',
};

const slots = [
	{ start: '2026-12-16T07:00:00Z', label: '10:00' },
	{ start: '2026-12-16T09:00:00Z', label: '12:00' },
];

function mount( props = {} ) {
	return render(
		<App
			booking={ booking }
			sequence={ 3 }
			actions={ [ 'cancel', 'reschedule' ] }
			mode="manage"
			{ ...props }
		/>
	);
}

beforeEach( () => {
	apiFetch.mockReset();
} );

describe( 'manage screen', () => {
	it( 'sentence follows the allowed actions', () => {
		const { unmount } = mount();
		expect(
			screen.getByText(
				'You can change or cancel this appointment until Sun, 14 Dec, 10:00.'
			)
		).toBeInTheDocument();
		unmount();

		const cancelOnly = mount( { actions: [ 'cancel' ] } );
		expect(
			screen.getByText(
				'You can cancel this appointment until Sun, 14 Dec, 10:00.'
			)
		).toBeInTheDocument();
		cancelOnly.unmount();

		mount( { actions: [ 'reschedule' ] } );
		expect(
			screen.getByText(
				'You can change the time of this appointment until Sun, 14 Dec, 10:00.'
			)
		).toBeInTheDocument();
	} );

	it( 'closed days cannot be chosen', async () => {
		apiFetch.mockResolvedValue( { slots } );
		mount( { booking: { ...booking, closed: [ '2026-12-17' ] } } );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Change time' } )
		);
		await screen.findByRole( 'button', { name: '10:00' } );
		expect(
			screen.getByRole( 'button', { name: /17.*closed/ } )
		).toBeDisabled();
		expect( screen.getByRole( 'button', { name: /16/ } ) ).toBeEnabled();
	} );

	it( 'opens a modal dialog with deadline, policy and refund sentence, and traps focus', () => {
		mount();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Cancel appointment' } )
		);
		const dialog = screen.getByRole( 'dialog' );
		expect( dialog ).toHaveAttribute( 'aria-modal', 'true' );
		expect( dialog ).toHaveAccessibleName( 'Cancel this appointment?' );
		expect( dialog ).toHaveTextContent(
			'You can cancel online until Sun, 14 Dec, 10:00.'
		);
		expect( dialog ).toHaveTextContent( booking.policy );
		expect( dialog ).toHaveTextContent(
			'Cancelling does not refund your payment automatically. Please contact the shop about any refund.'
		);
		const keep = screen.getByRole( 'button', { name: 'Keep appointment' } );
		const yes = screen.getByRole( 'button', { name: 'Yes, cancel' } );
		expect( keep ).toHaveFocus();
		yes.focus();
		fireEvent.keyDown( yes, { key: 'Tab' } );
		expect( keep ).toHaveFocus();
		fireEvent.keyDown( keep, { key: 'Tab', shiftKey: true } );
		expect( yes ).toHaveFocus();
		fireEvent.keyDown( yes, { key: 'Escape' } );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
	} );

	it( 'is a real modal: fixed overlay on <body>, background inert, backdrop click closes, focus returns to the opener', () => {
		const { container } = mount();
		const opener = screen.getByRole( 'button', {
			name: 'Cancel appointment',
		} );
		fireEvent.click( opener );
		const overlay = document.body.querySelector(
			'.mhmtemzilo-manage__overlay'
		);
		expect( overlay ).not.toBeNull();
		expect( overlay.parentElement.parentElement ).toBe( document.body );
		expect( container ).toHaveAttribute( 'inert' );
		// A click inside the dialog does not close it.
		fireEvent.mouseDown( screen.getByRole( 'dialog' ) );
		expect( screen.getByRole( 'dialog' ) ).toBeInTheDocument();
		fireEvent.mouseDown( overlay );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
		expect( container ).not.toHaveAttribute( 'inert' );
		expect(
			document.body.querySelector( '.mhmtemzilo-manage__overlay' )
		).toBeNull();
		expect( opener ).toHaveFocus();

		// "Keep appointment" and Escape return focus as well.
		fireEvent.click( opener );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Keep appointment' } )
		);
		expect( opener ).toHaveFocus();
		fireEvent.click( opener );
		fireEvent.keyDown( screen.getByRole( 'dialog' ), { key: 'Escape' } );
		expect( opener ).toHaveFocus();
	} );

	it( 'returns focus to "Change time" when the picker closes', async () => {
		apiFetch.mockResolvedValue( { slots } );
		mount();
		const opener = screen.getByRole( 'button', { name: 'Change time' } );
		fireEvent.click( opener );
		await screen.findByRole( 'button', { name: '10:00' } );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Keep current time' } )
		);
		expect(
			screen.getByRole( 'button', { name: 'Change time' } )
		).toHaveFocus();
	} );

	it( 'explains a stale booking', async () => {
		apiFetch.mockRejectedValue( {
			code: 'mhmtemzilo_stale',
			message: 'server text',
			data: { status: 409 },
		} );
		mount();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Cancel appointment' } )
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Yes, cancel' } )
		);
		await waitFor( () =>
			expect( screen.getByRole( 'status' ) ).toHaveTextContent(
				'This booking changed in the meantime. Please reload the page.'
			)
		);
	} );

	it( 'a guest with a token whose link expires mid-session can ask for a new link', async () => {
		apiFetch.mockRejectedValue( {
			code: 'mhmtemzilo_not_found',
			message: 'x',
			data: { status: 404 },
		} );
		mount( { auth: 'tok', orderKey: 'wc_order_abc' } );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Change time' } )
		);
		expect(
			await screen.findByRole( 'button', { name: 'Send me a new link' } )
		).toBeInTheDocument();
	} );

	it( 'sends expect_sequence on cancel and announces the result politely', async () => {
		apiFetch.mockResolvedValue( {
			message: 'Your appointment has been cancelled.',
			booking: {
				status: 'cancelled',
				sequence: 4,
				date: 'December 15, 2026',
				time: '10:00–12:00',
				manage: {},
			},
		} );
		mount();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Cancel appointment' } )
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Yes, cancel' } )
		);
		await waitFor( () =>
			expect( screen.getByRole( 'status' ) ).toHaveTextContent(
				'Your appointment has been cancelled.'
			)
		);
		expect( screen.getByRole( 'status' ) ).toHaveAttribute(
			'aria-live',
			'polite'
		);
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/mhmtemzilo/v1/manage/7/cancel',
			method: 'POST',
			data: { expect_sequence: 3 },
		} );
		expect(
			screen.queryByRole( 'button', { name: 'Change time' } )
		).toBeNull();
	} );

	it( 'opens the picker on the first open day the server names (G3)', async () => {
		apiFetch.mockResolvedValue( { slots } );
		mount( {
			booking: {
				...booking,
				days: [ '2026-12-15', '2026-12-16', '2026-12-17' ],
				firstDay: '2026-12-17',
			},
		} );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Change time' } )
		);
		await screen.findByRole( 'button', { name: '12:00' } );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/mhmtemzilo/v1/manage/7/slots?day=2026-12-17',
		} );
	} );

	it( 'falls back to the first listed day without a first open day', async () => {
		apiFetch.mockResolvedValue( { slots } );
		mount( { booking: { ...booking, firstDay: '' } } );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Change time' } )
		);
		await screen.findByRole( 'button', { name: '12:00' } );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/mhmtemzilo/v1/manage/7/slots?day=2026-12-16',
		} );
	} );

	it( 'moves focus to the result line after a successful cancel (G5)', async () => {
		apiFetch.mockResolvedValue( {
			message: 'Your appointment has been cancelled.',
			booking: { status: 'cancelled', sequence: 4, manage: {} },
		} );
		mount();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Cancel appointment' } )
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Yes, cancel' } )
		);
		await waitFor( () =>
			expect( screen.getByRole( 'status' ) ).toHaveTextContent(
				'Your appointment has been cancelled.'
			)
		);
		expect( screen.getByRole( 'status' ) ).toHaveFocus();
	} );

	it( 'keeps focus on "Change time" after a move when it is still offered', async () => {
		apiFetch.mockImplementation( ( req ) =>
			req.path.includes( '/slots' )
				? Promise.resolve( { slots } )
				: Promise.resolve( {
						message: 'Your appointment has been moved.',
						booking: {
							status: 'confirmed',
							sequence: 4,
							date: 'December 16, 2026',
							time: '12:00–14:00',
							manage: { reschedule: { allowed: true } },
						},
					} )
		);
		mount();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Change time' } )
		);
		fireEvent.click(
			await screen.findByRole( 'button', { name: '12:00' } )
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: /^Move to .*12:00$/ } )
		);
		await waitFor( () =>
			expect(
				screen.getByRole( 'button', { name: 'Change time' } )
			).toHaveFocus()
		);
	} );

	it( 'shows the new time and deadlines in the block and the cancel dialog after a move', async () => {
		apiFetch.mockImplementation( ( req ) =>
			req.path.includes( '/slots' )
				? Promise.resolve( { slots } )
				: Promise.resolve( {
						message: 'Your appointment has been moved.',
						booking: {
							status: 'confirmed',
							sequence: 4,
							date: 'December 16, 2026',
							time: '12:00–14:00',
							when: 'December 16, 2026, 12:00–14:00',
							current: 'December 16, 2026, 12:00–14:00',
							deadline: 'December 15, 2026, 12:00',
							cancelDeadline: 'December 15, 2026, 12:00',
							manage: { cancel: { allowed: true } },
						},
					} )
		);
		mount( { booking: { ...booking, multi: true } } );
		expect( screen.getByText( booking.when ) ).toBeInTheDocument();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Change time' } )
		);
		fireEvent.click(
			await screen.findByRole( 'button', { name: '12:00' } )
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: /^Move to .*12:00$/ } )
		);
		expect(
			await screen.findByText( 'December 16, 2026, 12:00–14:00' )
		).toBeInTheDocument();
		expect( screen.queryByText( booking.when ) ).toBeNull();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Cancel appointment' } )
		);
		const dialog = screen.getByRole( 'dialog' );
		expect( dialog ).toHaveTextContent( 'December 16, 2026, 12:00–14:00' );
		expect( dialog ).toHaveTextContent(
			'You can cancel online until December 15, 2026, 12:00.'
		);
	} );

	it( 'leaves the refund sentence out when nothing was paid', () => {
		mount( { booking: { ...booking, refundNote: false } } );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Cancel appointment' } )
		);
		expect( screen.getByRole( 'dialog' ) ).not.toHaveTextContent(
			/refund/i
		);
	} );

	it( 'sends auth in the body for guests and expect_sequence on move', async () => {
		apiFetch.mockImplementation( ( req ) =>
			req.path.includes( '/slots' )
				? Promise.resolve( { slots } )
				: Promise.resolve( {
						message: 'Your appointment has been moved.',
						booking: {
							status: 'confirmed',
							sequence: 4,
							date: 'December 16, 2026',
							time: '12:00–14:00',
							manage: {},
						},
					} )
		);
		mount( { auth: 'tok123' } );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Change time' } )
		);
		const time = await screen.findByRole( 'button', { name: '12:00' } );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/mhmtemzilo/v1/manage/7/slots?day=2026-12-16&auth=tok123',
		} );
		fireEvent.click( time );
		fireEvent.click(
			screen.getByRole( 'button', { name: /^Move to .*12:00$/ } )
		);
		await waitFor( () =>
			expect( screen.getByRole( 'status' ) ).toHaveTextContent(
				'Your appointment has been moved. December 16, 2026, 12:00–14:00'
			)
		);
		expect( apiFetch ).toHaveBeenLastCalledWith( {
			path: '/mhmtemzilo/v1/manage/7/reschedule',
			method: 'POST',
			data: {
				start: '2026-12-16T09:00:00Z',
				expect_sequence: 3,
				auth: 'tok123',
			},
		} );
	} );

	it( 'refreshes the grid after a 409 slot_taken', async () => {
		let moves = 0;
		apiFetch.mockImplementation( ( req ) => {
			if ( req.path.includes( '/slots' ) ) {
				return Promise.resolve( { slots } );
			}
			moves++;
			return Promise.reject( {
				code: 'mhmtemzilo_slot_taken',
				message:
					'This time was just taken. Please choose another time.',
				data: { status: 409 },
			} );
		} );
		mount();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Change time' } )
		);
		fireEvent.click(
			await screen.findByRole( 'button', { name: '10:00' } )
		);
		const slotCalls = () =>
			apiFetch.mock.calls.filter( ( c ) =>
				c[ 0 ].path.includes( '/slots' )
			).length;
		expect( slotCalls() ).toBe( 1 );
		fireEvent.click( screen.getByRole( 'button', { name: /^Move to/ } ) );
		await waitFor( () => expect( slotCalls() ).toBe( 2 ) );
		expect( moves ).toBe( 1 );
		expect( screen.getByRole( 'status' ) ).toHaveTextContent(
			'This time was just taken. Please choose another time.'
		);
		expect(
			screen.getByRole( 'button', { name: 'Move to…' } )
		).toBeDisabled();
	} );

	it( 'shows the neutral expired text and a new-link button on 404', async () => {
		apiFetch.mockRejectedValue( {
			code: 'mhmtemzilo_not_found',
			message: 'x',
			data: { status: 404 },
		} );
		mount( { auth: 'old', orderKey: 'wc_order_abc' } );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Cancel appointment' } )
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Yes, cancel' } )
		);
		await screen.findByRole( 'button', { name: 'Send me a new link' } );
		expect(
			screen.getAllByText(
				'This link has expired or is not valid. Request a new one.'
			).length
		).toBeGreaterThan( 0 );
	} );

	it( 'requests a link and shows the 202 message', async () => {
		apiFetch.mockResolvedValue( {
			message:
				'We have emailed a secure link to the address on this order. It works for 30 minutes.',
		} );
		mount( {
			mode: 'link',
			actions: [ 'cancel', 'reschedule' ],
			orderKey: 'wc_order_abc',
		} );
		expect(
			screen.getByText(
				'We will email a secure link to the address on this order.'
			)
		).toBeInTheDocument();
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Send me a link' } )
			);
		} );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/mhmtemzilo/v1/manage/7/link',
			method: 'POST',
			data: { key: 'wc_order_abc' },
		} );
		expect( screen.getByRole( 'status' ) ).toHaveTextContent(
			'It works for 30 minutes.'
		);
	} );

	it( 'says what a guest without a link can still do', () => {
		const until = ' this appointment until Sun, 14 Dec, 10:00.';
		const { unmount } = mount( { mode: 'link', actions: [ 'cancel' ] } );
		expect(
			screen.getByText( 'You can cancel' + until )
		).toBeInTheDocument();
		expect( screen.queryByText( /change/i ) ).not.toBeInTheDocument();
		unmount();
		mount( { mode: 'link', actions: [ 'cancel', 'reschedule' ] } );
		expect(
			screen.getByText( 'You can change or cancel' + until )
		).toBeInTheDocument();
	} );

	it( 'drops mhmappt_auth from the address bar on load', () => {
		window.history.replaceState(
			{},
			'',
			'/order-received/5/?key=wc_order_x&mhmappt_auth=TOK&x=1#top'
		);
		dropAuthFromUrl();
		expect( window.location.search ).toBe( '?key=wc_order_x&x=1' );
		expect( window.location.hash ).toBe( '#top' );
		expect( window.location.href ).not.toContain( 'mhmappt_auth' );
	} );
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

describe( 'manage screen day strip', () => {
	it( 'brings the day the picker opens on into view, once', async () => {
		const { scrollBy, restore } = mockStrip( { left: 800, right: 890 } );
		try {
			apiFetch.mockResolvedValue( { slots } );
			mount( { booking: { ...booking, firstDay: '2026-12-17' } } );
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Change time' } )
			);
			fireEvent.click(
				await screen.findByRole( 'button', { name: '10:00' } )
			);
			// Later renders leave the strip where the customer put it.
			expect( scrollBy.mock.calls ).toEqual( [
				[ { left: 800, behavior: 'instant' } ],
			] );
		} finally {
			restore();
		}
	} );
} );
