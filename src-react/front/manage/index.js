/**
 * Entry of `build/front/manage.js`: mounts the manage UI into every `.mhmtemzilo-manage[data-mode]` root of the order page.
 * Data comes from `data-` attributes (no inline script): booking, sequence, actions, auth/key, REST root, nonce.
 */
import apiFetch from '@wordpress/api-fetch';
import { createRoot } from '@wordpress/element';

import './style.scss';
import App from './App';

export const AUTH_PARAM = 'mhmappt_auth';

/**
 * Removes the guest token from the address bar (browser history and analytics scripts must not keep it).
 */
export function dropAuthFromUrl() {
	try {
		const url = new URL( window.location.href );
		if ( url.searchParams.has( AUTH_PARAM ) ) {
			url.searchParams.delete( AUTH_PARAM );
			window.history.replaceState(
				window.history.state,
				'',
				url.pathname + url.search + url.hash
			);
		}
	} catch ( e ) {
		// Address cannot be parsed: leave it.
	}
}

function json( value, fallback ) {
	try {
		return JSON.parse( value );
	} catch ( e ) {
		return fallback;
	}
}

export function init() {
	dropAuthFromUrl();
	const roots = [
		...document.querySelectorAll( '.mhmtemzilo-manage[data-mode]' ),
	];
	const first = roots[ 0 ];
	if ( first && 'function' === typeof apiFetch.use ) {
		if ( first.dataset.root ) {
			apiFetch.use(
				apiFetch.createRootURLMiddleware( first.dataset.root )
			);
		}
		const nonce = roots.map( ( r ) => r.dataset.nonce ).find( Boolean );
		if ( nonce ) {
			apiFetch.use( apiFetch.createNonceMiddleware( nonce ) );
		}
	}
	roots.forEach( ( el ) => {
		const booking = json( el.dataset.booking, null );
		if ( ! booking ) {
			return;
		}
		createRoot( el ).render(
			<App
				booking={ booking }
				sequence={ Number( el.dataset.sequence ) }
				auth={ el.dataset.auth || '' }
				actions={ json( el.dataset.actions, [] ) }
				mode={ el.dataset.mode }
				orderKey={ el.dataset.key || '' }
				expired={ '1' === el.dataset.expired }
			/>
		);
	} );
}

init();
