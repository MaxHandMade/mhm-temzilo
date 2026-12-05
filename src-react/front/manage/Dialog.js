/**
 * Confirmation dialog: `role="dialog"`, focus trap, Escape closes, focus returns to the opener.
 */
import { useEffect, useRef } from '@wordpress/element';

const FOCUSABLE =
	'button:not([disabled]), a[href], input:not([disabled]), [tabindex]:not([tabindex="-1"])';

export default function Dialog( { titleId, onClose, children } ) {
	const ref = useRef( null );

	useEffect( () => {
		const doc = ref.current?.ownerDocument || document;
		const opener = doc.activeElement;
		const first = ref.current?.querySelector( FOCUSABLE );
		if ( first ) {
			first.focus();
		}
		return () => {
			if ( opener && 'function' === typeof opener.focus ) {
				opener.focus();
			}
		};
	}, [] );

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
		const firstItem = items[ 0 ];
		const lastItem = items[ items.length - 1 ];
		if (
			event.shiftKey &&
			ref.current.ownerDocument.activeElement === firstItem
		) {
			event.preventDefault();
			lastItem.focus();
		} else if (
			! event.shiftKey &&
			ref.current.ownerDocument.activeElement === lastItem
		) {
			event.preventDefault();
			firstItem.focus();
		}
	};

	return (
		// eslint-disable-next-line jsx-a11y/no-noninteractive-element-interactions
		<div
			ref={ ref }
			className="mhmtemzilo-manage__dialog"
			role="dialog"
			aria-modal="true"
			aria-labelledby={ titleId }
			onKeyDown={ onKeyDown }
		>
			{ children }
		</div>
	);
}
