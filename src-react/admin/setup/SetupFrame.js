/**
 * Setup wizard frame (artboard Step1): header (logo + step indicator + "Finish later") and footer (Back / Continue)
 * around the step content. Step 0 is the welcome screen: no step is highlighted.
 */
import { __, _x, sprintf } from '@wordpress/i18n';

import { CheckIcon } from './ui/icons';
import Stepper from './ui/Stepper';

const names = () => [
	__( 'Service', 'mhm-temzilo' ),
	__( 'Hours', 'mhm-temzilo' ),
	__( 'Product', 'mhm-temzilo' ),
	__( 'Checkout', 'mhm-temzilo' ),
	_x( 'Done', 'setup step', 'mhm-temzilo' ),
];

function Logo() {
	return (
		<svg
			width="24"
			height="24"
			viewBox="0 0 24 24"
			fill="none"
			stroke="currentColor"
			strokeWidth="1.8"
			strokeLinecap="round"
			strokeLinejoin="round"
			aria-hidden="true"
		>
			<rect x="3" y="4.5" width="18" height="16" rx="3" />
			<path d="M3 9.5h18M8 2.5v4M16 2.5v4" />
			<path d="M8.5 14.5l2.2 2.2 4.8-4.8" />
		</svg>
	);
}

// Default footer: Back (hidden on the welcome screen) and Continue.
export function StepFooter( {
	onBack,
	onNext,
	canBack = true,
	canNext = true,
	busy = false,
	extra = null,
	nextLabel = '',
} ) {
	return (
		<>
			{ canBack ? (
				<button
					type="button"
					className="mhmtemzilo-setup__back"
					onClick={ onBack }
				>
					{ '← ' }
					{ __( 'Back', 'mhm-temzilo' ) }
				</button>
			) : (
				<span />
			) }
			<div className="mhmtemzilo-setup__actions">
				{ extra }
				{ canNext && (
					<button
						type="button"
						className="mhmtemzilo-setup__next"
						disabled={ busy }
						onClick={ onNext }
					>
						{ nextLabel || __( 'Continue', 'mhm-temzilo' ) }
					</button>
				) }
			</div>
		</>
	);
}

export default function SetupFrame( {
	step,
	total = 5,
	onSkipHref,
	footer,
	doneLabel = '',
	children,
} ) {
	// Step 0 (artboard Main): no step indicator and no footer band; the welcome buttons are the actions.
	const welcome = step === 0;
	// Step 5 (artboard Step5): the step row is replaced by a completion note; the footer is informational.
	const done = step === total;
	return (
		<div className="mhmtemzilo-setup">
			<header className="mhmtemzilo-setup__header">
				<div className="mhmtemzilo-setup__brand">
					<Logo />
					<span>{ __( 'Temzilo', 'mhm-temzilo' ) }</span>
					{ welcome && (
						<small className="mhmtemzilo-setup__label">
							{ __( 'Setup', 'mhm-temzilo' ) }
						</small>
					) }
				</div>
				{ done && doneLabel && (
					<div className="mhmtemzilo-setup__complete">
						<CheckIcon size={ 16 } />
						{ doneLabel }
					</div>
				) }
				{ ! welcome && ! done && (
					<Stepper
						steps={ names().slice( 0, total ) }
						current={ step }
					/>
				) }
				<div className="mhmtemzilo-setup__skip">
					<a href={ onSkipHref }>
						{ welcome
							? __(
									'Skip for now, I’ll finish later',
									'mhm-temzilo'
							  )
							: __( 'Finish later', 'mhm-temzilo' ) }
					</a>
				</div>
			</header>
			{ /* WordPress already renders #wpbody as the main landmark: a second <main> would nest. */ }
			<div className="mhmtemzilo-setup__main">
				{ step > 0 && ! done && (
					<p className="mhmtemzilo-setup__progress">
						{ sprintf(
							/* translators: 1: current step number, 2: total number of steps. */
							__( 'Step %1$d / %2$d', 'mhm-temzilo' ),
							step,
							total
						) }
					</p>
				) }
				{ children }
			</div>
			{ ! welcome && (
				<footer
					className={ `mhmtemzilo-setup__footer${
						done ? ' mhmtemzilo-setup__footer--done' : ''
					}` }
				>
					{ footer }
				</footer>
			) }
		</div>
	);
}
