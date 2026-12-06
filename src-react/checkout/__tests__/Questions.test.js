/**
 * "A few questions" section (Task 17): the pure component and its wiring in the picker.
 */
import '@testing-library/jest-dom';
import {
	render,
	screen,
	fireEvent,
	waitFor,
	act,
} from '@testing-library/react';
import { createReduxStore, register, dispatch, select } from '@wordpress/data';
import apiFetch from '@wordpress/api-fetch';

import Picker from '../Picker';
import Questions, { validateAnswers } from '../Questions';
import { skeleton } from '../../test-utils/skeleton';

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
	() => ( { getSetting: ( key, fallback ) => fallback } ),
	{ virtual: true }
);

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

const QUESTIONS = [
	{
		id: 'rooms',
		type: 'select',
		label: 'How many rooms?',
		required: true,
		help: '',
		options: [ '1', '2', '3' ],
		max: 0,
	},
	{
		id: 'name',
		type: 'text',
		label: 'Your pet name',
		required: false,
		help: '',
		options: [],
		max: 20,
	},
	{
		id: 'notes',
		type: 'textarea',
		label: 'Anything we should know?',
		required: false,
		help: 'Gate code, parking, allergies.',
		options: [],
		max: 500,
	},
	{
		id: 'pets',
		type: 'checkbox',
		label: 'There are pets at home',
		required: false,
		help: 'So we can bring the right equipment.',
		options: [],
		max: 0,
	},
];

describe( 'Questions component', () => {
	test( 'renders_nothing_without_questions', () => {
		const { container } = render(
			<Questions
				questions={ [] }
				values={ {} }
				onChange={ () => {} }
				errors={ {} }
			/>
		);
		expect( container ).toBeEmptyDOMElement();
	} );

	test( 'renders_four_types_with_labels_help_and_hints', () => {
		render(
			<Questions
				questions={ QUESTIONS }
				values={ {} }
				onChange={ () => {} }
				errors={ {} }
			/>
		);
		expect(
			screen.getByRole( 'group', { name: 'A few questions' } )
		).toBeInTheDocument();
		const selectEl = screen.getByLabelText( /How many rooms\?/ );
		expect( selectEl.tagName ).toBe( 'SELECT' );
		expect( screen.getByText( '(required)' ) ).toBeInTheDocument();
		expect( screen.getByLabelText( 'Your pet name' ) ).toHaveAttribute(
			'maxlength',
			'20'
		);
		const area = screen.getByLabelText( 'Anything we should know?' );
		expect( area.tagName ).toBe( 'TEXTAREA' );
		expect( area ).toHaveAttribute( 'maxlength', '500' );
		expect(
			screen.getByText( 'Up to 500 characters.' )
		).toBeInTheDocument();
		expect( area ).toHaveAccessibleDescription(
			/Gate code, parking, allergies\..*Up to 500 characters\./
		);
		expect(
			screen.getByRole( 'checkbox', { name: 'There are pets at home' } )
		).toBeInTheDocument();
	} );

	test( 'error_is_wired_to_the_field', () => {
		render(
			<Questions
				questions={ QUESTIONS }
				values={ {} }
				onChange={ () => {} }
				errors={ { rooms: 'Please answer "How many rooms?".' } }
			/>
		);
		const field = screen.getByLabelText( /How many rooms\?/ );
		expect( field ).toHaveAttribute( 'aria-invalid', 'true' );
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent(
			'Please answer "How many rooms?".'
		);
		expect( field ).toHaveAccessibleDescription(
			'Please answer "How many rooms?".'
		);
	} );

	test( 'validate_required_checkbox_and_max_in_characters', () => {
		const qs = [
			{ ...QUESTIONS[ 3 ], required: true },
			{ ...QUESTIONS[ 1 ], max: 3 },
		];
		expect( validateAnswers( qs, { pets: false, name: 'ççç' } ) ).toEqual( {
			pets: 'Please answer "There are pets at home".',
		} );
		expect(
			Object.keys( validateAnswers( qs, { pets: true, name: 'çççç' } ) )
		).toEqual( [ 'name' ] );
	} );
} );

describe( 'Questions in the picker', () => {
	const DAYS = [ { date: '2026-11-16', open: true, free: 3 } ];
	const SLOT = { start: '2026-11-16T07:00:00Z', label: '10:00' };

	function mockApi() {
		apiFetch.mockImplementation( ( { path } ) => {
			const day = new URL( path, 'http://x.test' ).searchParams.get(
				'day'
			);
			return Promise.resolve( {
				timezone: 'Europe/Istanbul',
				tz_label: 'Europe/Istanbul',
				days: DAYS,
				slots: day ? [ SLOT ] : [],
			} );
		} );
	}
	function cart( extra ) {
		return {
			cartItems: [
				{
					key: 'a',
					id: 42,
					quantity: 1,
					prices: { price: '1000', currency_minor_unit: 2 },
					extensions: {
						mhmtemzilo: {
							bookable: true,
							min: 1,
							max: 1,
							pricing: 'fixed',
							duration: 60,
							product_id: 42,
							policy: '',
							...extra,
						},
					},
				},
			],
		};
	}
	function setup( extra ) {
		mockApi();
		const setExtensionData = jest.fn();
		const utils = render(
			<Picker
				cart={ cart( extra ) }
				checkoutExtensionData={ { setExtensionData } }
			/>
		);
		return { ...utils, setExtensionData };
	}
	const answersCalls = ( fn ) =>
		fn.mock.calls.filter(
			( c ) => 'mhmtemzilo' === c[ 0 ] && 'answers' === c[ 1 ]
		);
	const lastAnswers = ( fn ) => {
		const calls = answersCalls( fn );
		return calls.length ? calls[ calls.length - 1 ][ 2 ] : undefined;
	};
	const ready = () =>
		screen.findByRole( 'group', { name: /choose a time/i } );

	beforeEach( () => {
		apiFetch.mockReset();
		dispatch( VALIDATION ).reset();
	} );

	test( 'section_appears_under_the_times_for_a_product_with_questions', async () => {
		setup( { questions: QUESTIONS } );
		await ready();
		expect(
			screen.getByRole( 'group', { name: 'A few questions' } )
		).toBeInTheDocument();
		expect( screen.getAllByRole( 'textbox' ).length ).toBe( 2 );
	} );

	test( 'answers_payload_omits_empty_and_sends_given', async () => {
		const { setExtensionData } = setup( { questions: QUESTIONS } );
		await ready();
		expect( lastAnswers( setExtensionData ) ).toEqual( {} );
		fireEvent.change( screen.getByLabelText( /How many rooms\?/ ), {
			target: { value: '3' },
		} );
		fireEvent.click(
			screen.getByRole( 'checkbox', { name: 'There are pets at home' } )
		);
		await waitFor( () =>
			expect( lastAnswers( setExtensionData ) ).toEqual( {
				rooms: '3',
				pets: true,
			} )
		);
		// Cleared again: omitted, never null or "".
		fireEvent.change( screen.getByLabelText( /How many rooms\?/ ), {
			target: { value: '' },
		} );
		fireEvent.click(
			screen.getByRole( 'checkbox', { name: 'There are pets at home' } )
		);
		await waitFor( () =>
			expect( lastAnswers( setExtensionData ) ).toEqual( {} )
		);
	} );

	test( 'required_error_is_hidden_first_then_shown_and_focused', async () => {
		setup( { questions: QUESTIONS } );
		await ready();
		const key = 'mhmtemzilo-answer-rooms';
		const entry = select( VALIDATION ).getValidationError( key );
		expect( entry ).toEqual( {
			message: 'Please answer "How many rooms?".',
			hidden: true,
		} );
		expect( screen.queryByRole( 'alert' ) ).toBeNull();
		// "Place order" makes the store errors visible (same message).
		act( () => {
			dispatch( VALIDATION ).setValidationErrors( {
				[ key ]: { message: entry.message, hidden: false },
			} );
		} );
		const field = screen.getByLabelText( /How many rooms\?/ );
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent(
			entry.message
		);
		await waitFor( () => expect( field ).toHaveFocus() );
		// Answering clears the error.
		fireEvent.change( field, { target: { value: '2' } } );
		await waitFor( () =>
			expect(
				select( VALIDATION ).getValidationError( key )
			).toBeUndefined()
		);
		expect( screen.queryByRole( 'alert' ) ).toBeNull();
	} );

	test( 'values_of_removed_questions_are_dropped', async () => {
		mockApi();
		const setExtensionData = jest.fn();
		const props = { checkoutExtensionData: { setExtensionData } };
		const { rerender } = render(
			<Picker cart={ cart( { questions: QUESTIONS } ) } { ...props } />
		);
		await ready();
		fireEvent.click(
			screen.getByRole( 'checkbox', { name: 'There are pets at home' } )
		);
		await waitFor( () =>
			expect( lastAnswers( setExtensionData ) ).toEqual( { pets: true } )
		);
		rerender(
			<Picker
				cart={ cart( { questions: [ QUESTIONS[ 1 ] ] } ) }
				{ ...props }
			/>
		);
		await waitFor( () =>
			expect( lastAnswers( setExtensionData ) ).toEqual( {} )
		);
	} );

	test( 'list_emptying_sends_empty_answers_and_clears_question_keys', async () => {
		mockApi();
		const setExtensionData = jest.fn();
		const props = { checkoutExtensionData: { setExtensionData } };
		const { rerender } = render(
			<Picker cart={ cart( { questions: QUESTIONS } ) } { ...props } />
		);
		await ready();
		fireEvent.click(
			screen.getByRole( 'checkbox', { name: 'There are pets at home' } )
		);
		await waitFor( () =>
			expect( lastAnswers( setExtensionData ) ).toEqual( { pets: true } )
		);
		expect(
			select( VALIDATION ).getValidationError( 'mhmtemzilo-answer-rooms' )
		).toBeDefined();
		rerender( <Picker cart={ cart( { questions: [] } ) } { ...props } /> );
		await waitFor( () =>
			expect( lastAnswers( setExtensionData ) ).toEqual( {} )
		);
		expect(
			select( VALIDATION ).getValidationError( 'mhmtemzilo-answer-rooms' )
		).toBeUndefined();
		expect(
			screen.queryByRole( 'group', { name: 'A few questions' } )
		).toBeNull();
	} );

	test( 'time_error_precedes_the_questions_section', async () => {
		setup( { questions: QUESTIONS } );
		await ready();
		act( () => {
			dispatch( VALIDATION ).setValidationErrors( {
				'mhmtemzilo-slots': { message: 'Pick a time.', hidden: false },
			} );
		} );
		const error = await screen.findByText( 'Pick a time.' );
		const fieldset = screen.getByRole( 'group', {
			name: 'A few questions',
		} );
		expect(
			// eslint-disable-next-line no-bitwise
			error.compareDocumentPosition( fieldset ) &
				window.Node.DOCUMENT_POSITION_FOLLOWING
		).toBeTruthy();
		expect( fieldset.nextElementSibling ).toBeNull();
	} );

	test( 'no_questions_means_no_section_no_answers_call_and_same_dom', async () => {
		const plain = setup( {} );
		await ready();
		expect(
			screen.queryByRole( 'group', { name: 'A few questions' } )
		).toBeNull();
		expect( answersCalls( plain.setExtensionData ) ).toHaveLength( 0 );
		expect(
			Object.keys( select( VALIDATION ).getValidationErrors() )
		).toEqual( [ 'mhmtemzilo-slots' ] );
		const withEmpty = skeleton( plain.container );
		plain.unmount();
		const other = setup( { questions: [] } );
		await ready();
		expect( skeleton( other.container ) ).toBe( withEmpty );
		expect( answersCalls( other.setExtensionData ) ).toHaveLength( 0 );
	} );
} );
