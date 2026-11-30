/**
 * Step 1 (artboard Step1): service type + appointment length. Continue saves `durationDefault` only; the type is
 * kept in the wizard state (suggestions, default product name) and not stored.
 */
import { __, sprintf } from '@wordpress/i18n';

import { api } from '../../shared/api';
import { STEP } from '../../schedule/validate';
import ChipGroup from '../ui/ChipGroup';
import ChoiceCard from '../ui/ChoiceCard';
import { InfoIcon, KindIcon } from '../ui/icons';

export const DURATIONS = [ 30, 45, 60, 90, 120 ];
// Mirrors `Rules::DURATION_MAX` (PHP).
const MAX_DURATION = 480;

/**
 * Length typed into "Other…".
 *
 * @param {string} text Raw input.
 * @return {number|null} Whole minutes (15-minute multiple, 15 to 480), else null.
 */
export function parseCustom( text ) {
	const t = String( text ).trim();
	if ( ! /^\d+$/.test( t ) ) {
		return null;
	}
	const n = Number( t );
	return n >= STEP && n <= MAX_DURATION && n % STEP === 0 ? n : null;
}

/**
 * Continue handler: validates, then PUT /rules {durationDefault}. Throws an Error with a user message.
 *
 * @param {Object} wiz Wizard state.
 */
export async function saveService( wiz ) {
	const minutes = wiz.durationCustom
		? parseCustom( wiz.customText )
		: wiz.durationMin;
	if ( minutes === null ) {
		throw new Error(
			__(
				'The appointment length must be a multiple of 15 minutes (15 to 480).',
				'mhm-temzilo'
			)
		);
	}
	await api.put( '/rules', { durationDefault: minutes } );
	// Continue counts as choosing the service type, so the ready screen shows the default one too.
	return { kindSet: true };
}

/**
 * @param {string} kind Service type key.
 * @return {string} Display title.
 */
export function kindTitle( kind ) {
	const titles = {
		consulting: __( 'Consulting', 'mhm-temzilo' ),
		lesson: __( 'Lesson / training', 'mhm-temzilo' ),
		session: __( 'Appointment / session', 'mhm-temzilo' ),
		other: __( 'Another service', 'mhm-temzilo' ),
	};
	return titles[ kind ] || titles.other;
}

export default function Service( { wiz, update } ) {
	const kinds = [
		[
			'consulting',
			__( 'Consulting', 'mhm-temzilo' ),
			__( 'Meetings, coaching, online sessions', 'mhm-temzilo' ),
		],
		[
			'lesson',
			__( 'Lesson / training', 'mhm-temzilo' ),
			__( 'Private lessons, courses, workshops', 'mhm-temzilo' ),
		],
		[
			'session',
			__( 'Appointment / session', 'mhm-temzilo' ),
			__( 'Clinic, therapy, beauty', 'mhm-temzilo' ),
		],
		[
			'other',
			__( 'Another service', 'mhm-temzilo' ),
			__( 'Anything sold by the hour', 'mhm-temzilo' ),
		],
	];
	const options = [
		...DURATIONS.map( ( m ) => ( {
			value: String( m ),
			label: sprintf(
				/* translators: %d: number of minutes. */
				__( '%d min', 'mhm-temzilo' ),
				m
			),
		} ) ),
		{ value: 'custom', label: __( 'Other…', 'mhm-temzilo' ) },
	];
	const selected = wiz.durationCustom ? 'custom' : String( wiz.durationMin );
	const question = __( 'How long does one appointment take?', 'mhm-temzilo' );

	const pick = ( value ) => {
		if ( value === 'custom' ) {
			update( {
				durationCustom: true,
				customText: wiz.customText || String( wiz.durationMin ),
			} );
		} else {
			update( { durationCustom: false, durationMin: Number( value ) } );
		}
	};
	const typed = ( text ) => {
		const n = parseCustom( text );
		update( {
			customText: text,
			...( n === null ? {} : { durationMin: n } ),
		} );
	};

	return (
		<div className="mhmtemzilo-step">
			<div>
				<h1>{ __( 'What do you sell?', 'mhm-temzilo' ) }</h1>
				<p className="mhmtemzilo-step__lead">
					{ __(
						'We will suggest lengths and wording based on your choice. All of it can be changed.',
						'mhm-temzilo'
					) }
				</p>
			</div>

			<fieldset className="mhmtemzilo-step__fieldset">
				<legend className="screen-reader-text">
					{ __( 'Service type', 'mhm-temzilo' ) }
				</legend>
				<div className="mhmtemzilo-kinds">
					{ kinds.map( ( [ value, title, description ] ) => (
						<ChoiceCard
							key={ value }
							name="mhmtemzilo-kind"
							value={ value }
							checked={ wiz.kind === value }
							onChange={ ( v ) =>
								update( { kind: v, kindSet: true } )
							}
							icon={ <KindIcon kind={ value } /> }
							title={ title }
							description={ description }
						/>
					) ) }
				</div>
			</fieldset>

			<div className="mhmtemzilo-step__fieldset">
				<h2 className="mhmtemzilo-step__legend">{ question }</h2>
				<ChipGroup
					name="mhmtemzilo-duration"
					label={ question }
					options={ options }
					value={ selected }
					onChange={ pick }
				/>
				{ wiz.durationCustom && (
					<label
						htmlFor="mhmtemzilo-duration-minutes"
						className="mhmtemzilo-step__custom"
					>
						<span>{ __( 'Minutes', 'mhm-temzilo' ) }</span>
						<input
							id="mhmtemzilo-duration-minutes"
							type="number"
							inputMode="numeric"
							min={ STEP }
							max={ MAX_DURATION }
							step={ STEP }
							value={ wiz.customText }
							onChange={ ( e ) => typed( e.target.value ) }
						/>
					</label>
				) }
				<p className="mhmtemzilo-step__note">
					<InfoIcon />
					<span>
						{ __(
							'This is the length of one hour a customer picks. For customers who want 2–3 hours, step 3 lets you turn on “more than one hour”.',
							'mhm-temzilo'
						) }
					</span>
				</p>
			</div>
		</div>
	);
}
