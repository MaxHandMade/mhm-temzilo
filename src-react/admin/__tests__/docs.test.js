/**
 * docsUrl: docs-site link built from window.mhmTemziloAdmin.docsBase; empty when the base is missing (no link is drawn).
 */
import { docsUrl } from '../shared/docs';

const BASE = 'https://maxhandmade.github.io/mhm-temzilo-docs/docs/';

afterEach( () => {
	delete window.mhmTemziloAdmin;
} );

test( 'docs_url_joins_base_path_and_anchor', () => {
	window.mhmTemziloAdmin = { docsBase: BASE };
	expect( docsUrl( 'getting-started/setup-wizard/' ) ).toBe(
		`${ BASE }getting-started/setup-wizard/`
	);
	expect( docsUrl( 'faq/faq/', 'no-payment-method' ) ).toBe(
		`${ BASE }faq/faq/#no-payment-method`
	);
} );

test( 'docs_url_is_empty_without_base', () => {
	window.mhmTemziloAdmin = {};
	expect( docsUrl( 'faq/faq/', 'time-zone' ) ).toBe( '' );
	delete window.mhmTemziloAdmin;
	expect( docsUrl( 'faq/faq/' ) ).toBe( '' );
} );
