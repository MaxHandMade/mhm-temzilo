/**
 * CSV import page entry (Admin\Menu: admin.php?page=mhmtemzilo-import, hidden from the menu).
 */
import { createRoot } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import ErrorBoundary from '../../../vendor/mhm/ui-core/src-react/components/ErrorBoundary';
import App from './App';
import '../shared/admin.scss';
import './import.scss';

const root = document.getElementById( 'mhmtemzilo-admin-root' );
if ( root ) {
	createRoot( root ).render(
		<ErrorBoundary
			fallback={
				<p>
					{ __(
						'This screen could not be shown. Reload the page.',
						'mhm-temzilo'
					) }
				</p>
			}
		>
			<App />
		</ErrorBoundary>
	);
}
