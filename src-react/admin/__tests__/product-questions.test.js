/**
 * Product tab question editor: add, remove, reorder, hidden JSON field, choice options, 10-question cap.
 */
import '@testing-library/jest-dom';
import { render, screen, fireEvent } from '@testing-library/react';

import Editor from '../product-questions/Editor';

const q = ( id, over = {} ) => ( {
	id,
	type: 'text',
	label: `Question ${ id }`,
	required: false,
	help: '',
	max: 500,
	...over,
} );

const hidden = ( container ) =>
	JSON.parse(
		container.querySelector( 'input[name="_mhmappt_questions_json"]' ).value
	);

describe( 'product question editor', () => {
	test( 'renders the initial list into the hidden field unchanged', () => {
		const { container } = render(
			<Editor initial={ [ q( 'a' ), q( 'b' ) ] } />
		);
		expect( hidden( container ).map( ( x ) => x.id ) ).toEqual( [
			'a',
			'b',
		] );
		expect( screen.getByText( /2 of 10/ ) ).toBeInTheDocument();
	} );

	test( 'empty list serialises to []', () => {
		const { container } = render( <Editor initial={ [] } /> );
		expect( hidden( container ) ).toEqual( [] );
	} );

	test( 'add creates a row with a generated id; label edits derive it for new rows only', () => {
		const { container } = render( <Editor initial={ [ q( 'a' ) ] } /> );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Add question' } )
		);
		const inputs = screen.getAllByLabelText( 'Question' );
		fireEvent.change( inputs[ 1 ], {
			target: { value: 'How many rooms?' },
		} );
		fireEvent.change( inputs[ 0 ], { target: { value: 'Renamed first' } } );
		const list = hidden( container );
		expect( list ).toHaveLength( 2 );
		expect( list[ 0 ].id ).toBe( 'a' );
		expect( list[ 0 ].label ).toBe( 'Renamed first' );
		expect( list[ 1 ].id ).toMatch( /^how-many-rooms/ );
	} );

	test( 'new row ids stay unique and valid for empty or non-latin labels', () => {
		const { container } = render( <Editor initial={ [] } /> );
		const add = screen.getByRole( 'button', { name: 'Add question' } );
		fireEvent.click( add );
		fireEvent.click( add );
		const ids = hidden( container ).map( ( x ) => x.id );
		expect( new Set( ids ).size ).toBe( 2 );
		ids.forEach( ( id ) => expect( id ).toMatch( /^[a-z0-9_-]{1,40}$/ ) );
	} );

	test( 'remove drops that row', () => {
		const { container } = render(
			<Editor initial={ [ q( 'a' ), q( 'b' ), q( 'c' ) ] } />
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Remove question 2' } )
		);
		expect( hidden( container ).map( ( x ) => x.id ) ).toEqual( [
			'a',
			'c',
		] );
	} );

	test( 'move up and down reorder; ends are disabled', () => {
		const { container } = render(
			<Editor initial={ [ q( 'a' ), q( 'b' ), q( 'c' ) ] } />
		);
		expect(
			screen.getByRole( 'button', { name: 'Move question 1 up' } )
		).toBeDisabled();
		expect(
			screen.getByRole( 'button', { name: 'Move question 3 down' } )
		).toBeDisabled();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Move question 3 up' } )
		);
		expect( hidden( container ).map( ( x ) => x.id ) ).toEqual( [
			'a',
			'c',
			'b',
		] );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Move question 1 down' } )
		);
		expect( hidden( container ).map( ( x ) => x.id ) ).toEqual( [
			'c',
			'a',
			'b',
		] );
	} );

	test( 'choice type shows options, one per line, written as an array', () => {
		const { container } = render( <Editor initial={ [ q( 'a' ) ] } /> );
		expect(
			screen.queryByLabelText( /Options \(one per line/ )
		).toBeNull();
		fireEvent.change( screen.getByLabelText( 'Type' ), {
			target: { value: 'select' },
		} );
		fireEvent.change( screen.getByLabelText( /Options \(one per line/ ), {
			target: { value: '1\n 2 \n\n3+' },
		} );
		const row = hidden( container )[ 0 ];
		expect( row.type ).toBe( 'select' );
		expect( row.options ).toEqual( [ '1', '2', '3+' ] );
		expect( row.max ).toBeUndefined();
	} );

	test( 'max characters field only for text and long text, with defaults', () => {
		const { container } = render(
			<Editor initial={ [ q( 'a', { max: undefined } ) ] } />
		);
		expect( screen.getByLabelText( 'Max characters' ) ).toHaveValue( 500 );
		fireEvent.change( screen.getByLabelText( 'Type' ), {
			target: { value: 'textarea' },
		} );
		expect( screen.getByLabelText( 'Max characters' ) ).toHaveValue( 1000 );
		fireEvent.change( screen.getByLabelText( 'Max characters' ), {
			target: { value: '300' },
		} );
		expect( hidden( container )[ 0 ].max ).toBe( 300 );
		fireEvent.change( screen.getByLabelText( 'Type' ), {
			target: { value: 'checkbox' },
		} );
		expect( screen.queryByLabelText( 'Max characters' ) ).toBeNull();
		expect( hidden( container )[ 0 ].max ).toBeUndefined();
	} );

	test( 'type change clamps max into the new range, else resets to the default', () => {
		const { container } = render(
			<Editor initial={ [ q( 'a', { type: 'textarea', max: 1500 } ) ] } />
		);
		fireEvent.change( screen.getByLabelText( 'Type' ), {
			target: { value: 'text' },
		} );
		expect( screen.getByLabelText( 'Max characters' ) ).toHaveValue( 500 );
		expect( hidden( container )[ 0 ].max ).toBe( 500 );
		fireEvent.change( screen.getByLabelText( 'Max characters' ), {
			target: { value: '800' },
		} );
		fireEvent.change( screen.getByLabelText( 'Type' ), {
			target: { value: 'textarea' },
		} );
		expect( hidden( container )[ 0 ].max ).toBe( 800 );
	} );

	test( 'required and help text are written', () => {
		const { container } = render( <Editor initial={ [ q( 'a' ) ] } /> );
		fireEvent.click( screen.getByLabelText( 'Required' ) );
		fireEvent.change( screen.getByLabelText( /Help text/ ), {
			target: { value: 'Hint' },
		} );
		const row = hidden( container )[ 0 ];
		expect( row.required ).toBe( true );
		expect( row.help ).toBe( 'Hint' );
	} );

	test( 'Add is disabled at 10 questions and explains why', () => {
		const ten = Array.from( { length: 10 }, ( _, i ) => q( `q${ i }` ) );
		render( <Editor initial={ ten } /> );
		expect(
			screen.getByRole( 'button', { name: 'Add question' } )
		).toBeDisabled();
		expect(
			screen.getByText( 'A service can ask up to 10 questions.' )
		).toBeInTheDocument();
		expect( screen.getByText( /10 of 10/ ) ).toBeInTheDocument();
	} );

	test( 'a hostile initial value is ignored without throwing', () => {
		const { container } = render( <Editor initial={ 'oops' } /> );
		expect( hidden( container ) ).toEqual( [] );
	} );
} );
