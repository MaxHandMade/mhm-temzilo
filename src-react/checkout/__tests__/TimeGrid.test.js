/**
 * Time buttons show the remaining seats only when a product has more than one seat per time.
 */
import '@testing-library/jest-dom';
import { render, screen, within } from '@testing-library/react';

import TimeGrid from '../TimeGrid';

const grid = ( slots ) => (
	<TimeGrid slots={ slots } selected={ new Set() } onToggle={ () => {} } />
);

test( 'shows_seats_left_when_capacity_above_one', () => {
	render(
		grid( [
			{
				start: '2026-11-17T07:00:00Z',
				label: '10:00',
				seatsLeft: 2,
				capacity: 3,
			},
			{
				start: '2026-11-17T08:00:00Z',
				label: '11:00',
				seatsLeft: 1,
				capacity: 3,
			},
		] )
	);
	const group = screen.getByRole( 'group', { name: /choose a time/i } );
	const [ a, b ] = within( group ).getAllByRole( 'button' );
	expect( a ).toHaveTextContent( '10:00' );
	expect( a ).toHaveTextContent( '2 seats left' );
	expect( b ).toHaveTextContent( '1 seat left' );
	expect( b ).not.toHaveTextContent( '1 seats left' );
} );

test( 'shows_nothing_extra_when_capacity_is_one_or_absent', () => {
	const { container } = render(
		grid( [
			{ start: '2026-11-17T07:00:00Z', label: '10:00' },
			{
				start: '2026-11-17T08:00:00Z',
				label: '11:00',
				seatsLeft: 1,
				capacity: 1,
			},
		] )
	);
	expect(
		container.querySelector( '.mhmtemzilo-picker__time-meta' )
	).toBeNull();
} );
