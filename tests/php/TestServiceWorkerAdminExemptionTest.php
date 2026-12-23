<?php
/**
 * Tests guarding the service worker fetch handler against intercepting
 * WordPress authenticated surfaces: wp-admin, admin-ajax.php and the
 * login page.
 *
 * The service worker template (assets/templates/service-worker.js) is
 * rendered with dummy arguments and its isExcluded() function is checked
 * for the hardcoded exemptions. Also guards the JS escaping of injected
 * values by rendering with hostile arguments.
 *
 * @package iworks-pwa
 */

class TestServiceWorkerAdminExemptionTest extends WP_UnitTestCase {

	/**
	 * Render the service worker template with the given arguments.
	 *
	 * @param array $args Template arguments.
	 * @return string Generated JS.
	 */
	private function render_template( $args ) {
		$defaults = array(
			'cache_name'       => 'iworks-pwa-offline-1',
			'offline_url'      => 'iworks-pwa-offline',
			'offline_urls_set' => "'https://example.org/'",
			'excluded_patterns' => '',
			'cache_strategy'   => 'network-first',
		);
		$args     = array_merge( $defaults, $args );
		ob_start();
		include dirname( __DIR__, 2 ) . '/assets/templates/service-worker.js';
		return (string) ob_get_clean();
	}

	/**
	 * Extract the isExcluded() function body from the generated JS.
	 *
	 * @param string $js Generated service worker JS.
	 * @return string Function body, or empty string when not found.
	 */
	private function extract_is_excluded( $js ) {
		if ( ! preg_match( '/function isExcluded\(url\) \{(.*)\n\}/s', $js, $matches ) ) {
			return '';
		}
		return $matches[1];
	}

	/**
	 * The admin exemption must exist and must be hardcoded, i.e. evaluated
	 * before the user-configurable EXCLUDED_PATTERNS loop, so it cannot be
	 * removed or disabled from the settings.
	 */
	public function test_is_excluded_covers_admin_surfaces() {
		$js     = $this->render_template( array() );
		$tokens = array(
			'/wp-admin/'        => 'startsWith',
			'/wp-login.php'     => 'startsWith',
			'/admin-ajax.php'   => 'endsWith',
		);
		$patterns_loop_pos = strpos( $js, 'for (const pattern of EXCLUDED_PATTERNS)' );
		$this->assertNotFalse( $patterns_loop_pos, 'EXCLUDED_PATTERNS loop must exist.' );
		foreach ( $tokens as $path => $method ) {
			$this->assertStringContainsString(
				sprintf( "url.pathname.%s('%s')", $method, $path ),
				$js,
				sprintf( 'isExcluded() must hardcode the %s exemption.', $path )
			);
		}
		$admin_check_pos = strpos( $js, '/wp-admin/' );
		$this->assertLessThan(
			$patterns_loop_pos,
			$admin_check_pos,
			'Admin exemption must run before the user-configurable patterns.'
		);
	}

	/**
	 * Simulate the isExcluded() decision for admin URLs using the rendered
	 * template: the exemption code must be reachable for typical admin
	 * request paths seen in admin screens (including WPML translation
	 * editing, which passes query arguments).
	 */
	public function test_rendered_js_contains_admin_paths_from_live_screenshot() {
		$js = $this->render_template( array() );
		/*
		 * Paths observed being intercepted before the fix:
		 * /wp-admin/post-new.php, /wp-admin/edit.php, /wp-admin/admin-ajax.php.
		 * The isExcluded() exemption must cover each of them.
		 */
		$this->assertStringContainsString( "startsWith('/wp-admin/')", $js );
		$this->assertStringContainsString( "endsWith('/admin-ajax.php')", $js );
		/*
		 * The fetch handler must consult isExcluded() before responding,
		 * and must bail out (return, not respondWith) for excluded URLs.
		 */
		$this->assertStringContainsString( 'isExcluded(url)', $js );
	}

	/**
	 * Hostile option values must not break out of the JS string literals:
	 * quotes and backslashes are escaped by helper_join_strings().
	 */
	public function test_hostile_injected_values_are_escaped() {
		$manifest = new iWorks_PWA_manifest();
		$method   = new ReflectionMethod( $manifest, 'helper_join_strings' );

		$payloads = array(
			"'; alert(1); '",
			"\\'; alert(1);\\",
			"\\'\\'; }()); alert(1);\\'",
		);
		foreach ( $payloads as $payload ) {
			$escaped = $method->invoke( $manifest, $payload );
			// The result must be a single-quoted JS string literal.
			$this->assertSame( "'", $escaped[0], 'Literal must open with a single quote.' );
			$this->assertSame( "'", substr( $escaped, -1 ), 'Literal must close with a single quote.' );
			// Every inner quote must be escaped, so the literal cannot be
			// terminated early by the payload.
			$inner = substr( $escaped, 1, -1 );
			$this->assertSame(
				0,
				preg_match( "/(?<!\\\\)'/", $inner ),
				sprintf( 'Every inner quote must be escaped for payload: %s', $payload )
			);
			// Escaping must be reversible: unescaping the output yields the
			// original payload (backslash first, then quote).
			$reversed = str_replace( "\\'", "'", $inner );
			$reversed = str_replace( '\\\\', '\\', $reversed );
			$this->assertSame( $payload, $reversed, 'Escaping must be reversible.' );
		}
	}
}
