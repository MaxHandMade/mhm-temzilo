/**
 * Jest configuration for the React test suites (src-react/** /__tests__).
 *
 * @wordpress/scripts 37 no longer supplies the WordPress Jest defaults (test-unit-js runs Vitest).
 * This keeps the existing Jest suites on the published WordPress preset, as documented in
 * node_modules/@wordpress/scripts/docs/vitest-migration.md ("Keep an existing Jest suite").
 */
module.exports = {
	preset: '@wordpress/jest-preset-default',
	transform: {
		'\\.[jt]sx?$': [
			'babel-jest',
			{ presets: [ '@wordpress/babel-preset-default' ] },
		],
	},
};
