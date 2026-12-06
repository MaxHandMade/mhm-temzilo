/**
 * Product edit screen entry: mounts the question editor on #mhmtemzilo-questions-root.
 * Initial data comes from the node's `data-questions` attribute (no inline script).
 */
import { createRoot } from '@wordpress/element';

import Editor from './Editor';

const node = document.getElementById( 'mhmtemzilo-questions-root' );
if ( node ) {
	let initial = [];
	try {
		initial = JSON.parse( node.dataset.questions || '[]' );
	} catch ( e ) {
		initial = [];
	}
	createRoot( node ).render( <Editor initial={ initial } /> );
}
