/**
 * "A few questions" section of the checkout picker: the product's booking questions (text, textarea, select,
 * checkbox). Pure component: values and errors come in as props, changes go out through `onChange`.
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Validation store key of one question.
 *
 * @param {string} id Question id.
 * @return {string} Store key.
 */
export const questionKey = ( id ) => `mhmtemzilo-answer-${ id }`;

/**
 * DOM id of a question's field.
 *
 * @param {string} id Question id.
 * @return {string} DOM id.
 */
const fieldId = ( id ) => `mhmtemzilo-q-${ id }`;

/**
 * Length in characters (not UTF-16 units), like the server's mb_strlen.
 *
 * @param {string} text Text to measure.
 * @return {number} Number of characters.
 */
const charCount = ( text ) => Array.from( String( text ) ).length;

/**
 * Whether an answer counts as given.
 *
 * @param {Object}         question Question.
 * @param {string|boolean} value    Current value.
 * @return {boolean} True when answered.
 */
function isAnswered( question, value ) {
	if ( 'checkbox' === question.type ) {
		return true === value;
	}
	return 'string' === typeof value && '' !== value.trim();
}

/**
 * Client-side validation (required and max length); the server validates again.
 *
 * @param {Array}  questions Questions of the product.
 * @param {Object} values    `{ id: string|boolean }`.
 * @return {Object} `{ id: message }` for the invalid questions only.
 */
export function validateAnswers( questions, values ) {
	const errors = {};
	questions.forEach( ( q ) => {
		const value = values[ q.id ];
		if ( q.required && ! isAnswered( q, value ) ) {
			errors[ q.id ] = sprintf(
				/* translators: %s: the question. */
				__( 'Please answer "%s".', 'mhm-temzilo' ),
				q.label
			);
			return;
		}
		if (
			q.max > 0 &&
			'string' === typeof value &&
			charCount( value ) > q.max
		) {
			errors[ q.id ] = sprintf(
				/* translators: 1: the question, 2: maximum number of characters. */
				__(
					'The answer to "%1$s" is too long (at most %2$d characters).',
					'mhm-temzilo'
				),
				q.label,
				q.max
			);
		}
	} );
	return errors;
}

/**
 * Request payload: only given answers, never empty strings or false.
 *
 * @param {Array}  questions Questions of the product.
 * @param {Object} values    `{ id: string|boolean }`.
 * @return {Object} `{ id: string|true }`.
 */
export function answersPayload( questions, values ) {
	const out = {};
	questions.forEach( ( q ) => {
		const value = values[ q.id ];
		if ( 'checkbox' === q.type ) {
			if ( true === value ) {
				out[ q.id ] = true;
			}
		} else if ( 'string' === typeof value && '' !== value.trim() ) {
			out[ q.id ] = value;
		}
	} );
	return out;
}

function Question( { question, value, error, onChange } ) {
	const { id, type, label, required, help, options = [], max = 0 } = question;
	const fid = fieldId( id );
	const helpId = help ? `${ fid }-help` : '';
	const hintId = 'textarea' === type && max > 0 ? `${ fid }-hint` : '';
	const errorId = error ? `${ fid }-error` : '';
	const describedBy =
		[ helpId, hintId, errorId ].filter( Boolean ).join( ' ' ) || undefined;
	const common = {
		id: fid,
		'aria-describedby': describedBy,
		'aria-invalid': error ? 'true' : undefined,
		'aria-required': required ? 'true' : undefined,
	};
	const requiredMark = required ? (
		<span className="mhmtemzilo-questions__required">
			{ ' ' }
			{ __( '(required)', 'mhm-temzilo' ) }
		</span>
	) : null;
	const helpText = help ? (
		<p id={ helpId } className="mhmtemzilo-questions__help">
			{ help }
		</p>
	) : null;
	const errorText = error ? (
		<p id={ errorId } className="mhmtemzilo-questions__error" role="alert">
			{ error }
		</p>
	) : null;
	const cls = `mhmtemzilo-questions__field mhmtemzilo-questions__field--${ type }${
		error ? ' has-error' : ''
	}`;

	if ( 'checkbox' === type ) {
		return (
			<div className={ cls }>
				<div className="mhmtemzilo-questions__check">
					<input
						{ ...common }
						type="checkbox"
						checked={ true === value }
						onChange={ ( e ) => onChange( id, e.target.checked ) }
					/>
					<label htmlFor={ fid }>
						{ label }
						{ requiredMark }
					</label>
				</div>
				{ helpText }
				{ errorText }
			</div>
		);
	}

	let control;
	if ( 'select' === type ) {
		control = (
			<select
				{ ...common }
				className="mhmtemzilo-questions__control"
				value={ 'string' === typeof value ? value : '' }
				onChange={ ( e ) => onChange( id, e.target.value ) }
			>
				<option value="">{ __( 'Choose…', 'mhm-temzilo' ) }</option>
				{ options.map( ( opt ) => (
					<option key={ opt } value={ opt }>
						{ opt }
					</option>
				) ) }
			</select>
		);
	} else if ( 'textarea' === type ) {
		control = (
			<textarea
				{ ...common }
				className="mhmtemzilo-questions__control"
				rows={ 3 }
				maxLength={ max > 0 ? max : undefined }
				value={ 'string' === typeof value ? value : '' }
				onChange={ ( e ) => onChange( id, e.target.value ) }
			/>
		);
	} else {
		control = (
			<input
				{ ...common }
				className="mhmtemzilo-questions__control"
				type="text"
				maxLength={ max > 0 ? max : undefined }
				value={ 'string' === typeof value ? value : '' }
				onChange={ ( e ) => onChange( id, e.target.value ) }
			/>
		);
	}

	return (
		<div className={ cls }>
			<label className="mhmtemzilo-questions__label" htmlFor={ fid }>
				{ label }
				{ requiredMark }
			</label>
			{ helpText }
			{ control }
			{ hintId ? (
				<p id={ hintId } className="mhmtemzilo-questions__hint">
					{ sprintf(
						/* translators: %d: maximum number of characters. */
						__( 'Up to %d characters.', 'mhm-temzilo' ),
						max
					) }
				</p>
			) : null }
			{ errorText }
		</div>
	);
}

/**
 * @param {Object}   props
 * @param {Array}    props.questions Questions of the product (empty: renders nothing).
 * @param {Object}   props.values    `{ id: string|boolean }`.
 * @param {Function} props.onChange  `( id, value )`.
 * @param {Object}   props.errors    `{ id: message }`: only the errors to show now.
 */
export default function Questions( {
	questions,
	values,
	onChange,
	errors = {},
} ) {
	if ( ! questions || ! questions.length ) {
		return null;
	}
	return (
		<fieldset className="mhmtemzilo-questions">
			<legend className="mhmtemzilo-questions__title">
				{ __( 'A few questions', 'mhm-temzilo' ) }
			</legend>
			{ questions.map( ( q ) => (
				<Question
					key={ q.id }
					question={ q }
					value={ values[ q.id ] }
					error={ errors[ q.id ] }
					onChange={ onChange }
				/>
			) ) }
		</fieldset>
	);
}
