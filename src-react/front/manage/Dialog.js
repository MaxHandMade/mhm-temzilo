/**
 * Modal confirmation dialog: a fixed overlay with a dimmed backdrop portalled to <body>, `role="dialog"` +
 * `aria-modal`, focus trap, Escape / backdrop click close, the rest of the page is made `inert` while it is open.
 * Returning focus to the opener is the caller's job (the opener may re-render).
 */
import { createPortal, useEffect, useRef, useState } from '@wordpress/element';

const FOCUSABLE =
	'button:not([disabled]), a[href], input:not([disabled]), [tabindex]:not([tabindex="-1"])';

export default function Dialog( { titleId, onClose, children } ) {
	const [ host ] = useState( () => {
		const el = document.createElement( 'div' );
		el.className = 'mhmtemzilo-manage__overlay-host';
		return el;
	} );
	const ref = useRef( null );

	// Mount the host, make everything else inert, focus the first control.
	useEffect( () => {
		document.body.appendChild( host );
		const inerted = [ ...document.body.children ].filter(
			( el ) => el !== host && ! el.hasAttribute( 'inert' )
		);
		inerted.forEach( ( el ) => el.setAttribute( 'inert', '' ) );
		const first = ref.current?.querySelector( FOCUSABLE );
		if ( first ) {
			first.focus();
		}
		return () => {
			inerted.forEach( ( el ) => el.removeAttribute( 'inert' ) );
			host.remove();
		};
	}, [ host ] );

	const onKeyDown = ( event ) => {
		if ( 'Escape' === event.key ) {
			event.stopPropagation();
			onClose();
			return;
		}
		if ( 'Tab' !== event.key || ! ref.current ) {
			return;
		}
		const items = [ ...ref.current.querySelectorAll( FOCUSABLE ) ];
		if ( ! items.length ) {
			return;
		}
		const active = host.ownerDocument.activeElement;
		const firstItem = items[ 0 ];
		const lastItem = items[ items.length - 1 ];
		if ( event.shiftKey && active === firstItem ) {
			event.preventDefault();
			lastItem.focus();
		} else if ( ! event.shiftKey && active === lastItem ) {
			event.preventDefault();
			firstItem.focus();
		}
	};

	return createPortal(
		// eslint-disable-next-line jsx-a11y/no-static-element-interactions
		<div
			className="mhmtemzilo-manage__overlay"
			onMouseDown={ ( event ) => {
				if ( event.target === event.currentTarget ) {
					onClose();
				}
			} }
			onKeyDown={ onKeyDown }
		>
			<div
				ref={ ref }
				className="mhmtemzilo-manage__dialog"
				role="dialog"
				aria-modal="true"
				aria-labelledby={ titleId }
			>
				{ children }
			</div>
		</div>,
		host
	);
}
