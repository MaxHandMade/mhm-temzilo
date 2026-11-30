/**
 * Step 0 (artboard Main): welcome. Has its own buttons; the frame footer is empty on this step.
 */
import { __ } from '@wordpress/i18n';

import { ArrowRightIcon } from '../ui/icons';

export default function Welcome( { onStart, skipHref } ) {
	const items = [
		[
			__( 'What do you sell?', 'mhm-temzilo' ),
			__(
				'Service type and the length of one appointment',
				'mhm-temzilo'
			),
		],
		[
			__( 'When do you work?', 'mhm-temzilo' ),
			__( 'Open days and time ranges', 'mhm-temzilo' ),
		],
		[
			__( 'Which product?', 'mhm-temzilo' ),
			__(
				'Price and how many hours can be booked at once',
				'mhm-temzilo'
			),
		],
		[
			__( 'Checkout page', 'mhm-temzilo' ),
			__(
				'We check the page where the time picker appears',
				'mhm-temzilo'
			),
		],
		[
			__( 'Ready', 'mhm-temzilo' ),
			__( 'Product page and a test booking', 'mhm-temzilo' ),
		],
	];
	return (
		<div className="mhmtemzilo-welcome">
			<div className="mhmtemzilo-welcome__intro">
				<span className="mhmtemzilo-welcome__badge">
					{ __( '5 steps · about 3 minutes', 'mhm-temzilo' ) }
				</span>
				<h1>
					{ __(
						'A store ready for bookings, in a few questions.',
						'mhm-temzilo'
					) }
				</h1>
				<p>
					{ __(
						'We will ask what you sell and when you work, set up your product together and check your checkout page. Every answer can be changed later from the normal settings screens.',
						'mhm-temzilo'
					) }
				</p>
				<div className="mhmtemzilo-welcome__actions">
					<button
						type="button"
						className="mhmtemzilo-setup__next"
						onClick={ onStart }
					>
						{ __( 'Let’s start', 'mhm-temzilo' ) }
						<ArrowRightIcon />
					</button>
					<a href={ skipHref }>
						{ __( 'I’ll set it up myself', 'mhm-temzilo' ) }
					</a>
				</div>
			</div>
			<ol className="mhmtemzilo-welcome__list">
				{ items.map( ( [ title, text ], i ) => (
					<li key={ title }>
						<span aria-hidden="true">{ i + 1 }</span>
						<div>
							<strong>{ title }</strong>
							<small>{ text }</small>
						</div>
					</li>
				) ) }
			</ol>
		</div>
	);
}
