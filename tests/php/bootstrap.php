<?php
/**
 * PHPUnit bootstrap for the iWorks PWA plugin tests.
 *
 * Requires the WordPress test library (wordpress-tests-lib) pointed to by
 * the WP_TESTS_DIR environment variable, and the PHPUnit Polyfills package
 * pointed to by WP_TESTS_PHPUNIT_POLYFILLS_PATH (usually vendor/yoast).
 *
 * @package iworks-pwa
 */

$_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $_tests_dir ) {
	$_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}
if ( ! file_exists( $_tests_dir . '/includes/functions.php' ) ) {
	echo "WordPress test library not found. Set WP_TESTS_DIR (see README.md).\n";
	exit( 1 );
}

// Give access to tests_add_filter() function.
require_once $_tests_dir . '/includes/functions.php';

/**
 * Manually load the plugin being tested.
 */
function _manually_load_plugin() {
	require dirname( __DIR__, 2 ) . '/iworks-pwa.php';
}
tests_add_filter( 'muplugins_loaded', '_manually_load_plugin' );

// Polyfills path.
if ( ! getenv( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' ) ) {
	$polyfills = dirname( __DIR__, 2 ) . '/vendor/yoast/phpunit-polyfills';
	if ( is_dir( $polyfills ) ) {
		putenv( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH=' . $polyfills );
	}
}

// Use a dedicated config (separate test DB) when present.
$local_config = __DIR__ . '/wp-tests-config.php';
if ( file_exists( $local_config ) ) {
	putenv( 'WP_TESTS_CONFIG_FILE_PATH=' . $local_config );
	$_ENV['WP_TESTS_CONFIG_FILE_PATH'] = $local_config;
}

// Isolate tests from the live uploads directory.
tests_add_filter(
	'pre_option_upload_path',
	function () {
		return __DIR__ . '/data/uploads';
	}
);
tests_add_filter(
	'pre_option_upload_url_path',
	function () {
		return 'http://example.org/wp-content/uploads';
	}
);

require $_tests_dir . '/includes/bootstrap.php';
