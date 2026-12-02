/**
 * Playwright config for the end-to-end tests.
 *
 * Extends the config of `@wordpress/scripts`, which logs in to WordPress
 * before the tests run. Requires a running `wp-env` with the seeded base
 * data, see the README in this directory.
 */
const path = require( 'path' );

const artifacts = path.join( __dirname, 'artifacts' );

process.env.WP_BASE_URL ??= 'http://localhost:8888';

// `wp-scripts` defaults to `artifacts` in the working directory, keep it all here.
process.env.WP_ARTIFACTS_PATH = artifacts;
process.env.STORAGE_STATE_PATH = path.join( artifacts, 'storage-states/admin.json' );

const { defineConfig, devices } = require( '@playwright/test' );
const baseConfig = require( '@wordpress/scripts/config/playwright.config.js' );

module.exports = defineConfig( {
	...baseConfig,
	testDir: './specs',
	outputDir: path.join( artifacts, 'test-results' ),
	webServer: undefined,
	reporter: [
		[ 'list' ],
		[
			'html',
			{ outputFolder: path.join( artifacts, 'report' ), open: 'never' },
		],
	],
	use: {
		...baseConfig.use,
		// Every run documents itself: a video, a trace and screenshots per test.
		video: 'on',
		trace: 'on',
		screenshot: 'on',
	},
	projects: [
		{
			name: 'chromium',
			use: {
				...devices[ 'Desktop Chrome' ],
				viewport: { width: 1440, height: 900 },
			},
		},
	],
} );
