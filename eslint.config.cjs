/**
 * ESLint (flat) configuration — @wordpress/scripts 37 + the WordPress lint config, Jest rules for the test suites.
 * Follows node_modules/@wordpress/scripts/docs/vitest-migration.md ("Keep Jest lint rules").
 *
 * `@woocommerce/*` packages are not installed from npm: at runtime they come from WooCommerce's registered scripts
 * (window.wc.*, see webpack.config.js), so the import resolver treats them as core modules.
 */
const wpPlugin = require( '@wordpress/eslint-plugin' );
const jestPlugin = require( 'eslint-plugin-jest' );

module.exports = [
	{ ignores: [ '**/build/**', '**/node_modules/**', '**/vendor/**' ] },
	...wpPlugin.configs.recommended,
	{
		languageOptions: {
			parserOptions: {
				requireConfigFile: false,
				babelOptions: {
					presets: [ require.resolve( '@wordpress/babel-preset-default' ) ],
				},
			},
		},
		settings: {
			'import/core-modules': [ '@woocommerce/blocks-checkout', '@woocommerce/settings' ],
		},
		rules: {
			// ESLint 9 changed the default to caughtErrors: 'all'. Keep the ESLint 8 behaviour the code was written
			// against: an unused `catch ( e )` binding is allowed (the error is deliberately ignored there).
			// Merged with the WordPress option (ignoreRestSiblings) instead of replacing it.
			'no-unused-vars': [ 'error', { ignoreRestSiblings: true, caughtErrors: 'none' } ],
		},
	},
	{
		...jestPlugin.configs[ 'flat/recommended' ],
		files: [
			'**/@(test|__tests__)/**/*.{js,jsx,ts,tsx,mjs,cjs}',
			'**/*.@(test|spec).{js,jsx,ts,tsx,mjs,cjs}',
		],
	},
];
