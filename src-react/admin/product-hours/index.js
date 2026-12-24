/**
 * Product edit screen entry: mounts the working hours editor on #mhmtemzilo-hours-root.
 * Initial data comes from the node's `data-` attributes (no inline script).
 */
import { createRoot } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import ErrorBoundary from '../../../vendor/mhm/ui-core/src-react/components/ErrorBoundary';
import App from './App';
import './product-hours.scss';

const node = document.getElementById( 'mhmtemzilo-hours-root' );
if ( node ) {
	const { hours, general, scheduleUrl } = node.dataset;
	createRoot( node ).render(
		<ErrorBoundary
			fallback={
				<p>
					{ __(
						'The working hours could not be shown. Reload the page. Saving the product now does not change them.',
						'mhm-temzilo'
					) }
				</p>
			}
		>
			<App
				hours={ hours }
				general={ general }
				scheduleUrl={ scheduleUrl }
			/>
		</ErrorBoundary>
	);
}
