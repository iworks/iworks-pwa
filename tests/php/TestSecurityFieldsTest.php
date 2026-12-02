<?php
/**
 * Security tests: hostile stored values must never reach the generated
 * manifest / service worker. Each field that ends up in generated output
 * is fed known attack payloads and the output must be inert.
 *
 * @package iworks-pwa
 */

class TestSecurityFieldsTest extends WP_UnitTestCase {

	/**
	 * Manifest instance with options initialized.
	 *
	 * @var iWorks_PWA_manifest
	 */
	private $manifest;

	/**
	 * Common XSS / injection payloads used across all fields.
	 *
	 * @var string[]
	 */
	private $payloads = array(
		'script-tag'   => '<script>alert(1)</script>',
		'img-onerror'  => '<img src=x onerror=alert(1)>',
		'js-pseudo'    => 'javascript:alert(1)',
		'event-handler' => '" onmouseover="alert(1)',
		'sql-quote'    => "'; DROP TABLE wp_options; --",
		'single-quote' => "opaque'",
		'backslash'    => 'trail\\',
		'backslash-quote' => "\\'",
		'newline'      => "line1\nalert(1)",
		'template'     => '${alert(1)}',
	);

	public function set_up() {
		parent::set_up();
		$this->manifest = new iWorks_PWA_manifest();
		$method         = new ReflectionMethod( $this->manifest, 'action_init_setup' );
		$method->invoke( $this->manifest );
	}

	public function tear_down() {
		remove_all_filters( 'iworks_pwa_share_target' );
		remove_all_filters( 'iworks_pwa_cache_excluded_patterns' );
		parent::tear_down();
	}

	/**
	 * Invoke a private method with optional arguments.
	 */
	private function invoke( $name, ...$args ) {
		$method = new ReflectionMethod( $this->manifest, $name );
		return $method->invoke( $this->manifest, ...$args );
	}

	private function set_option( $name, $value ) {
		update_option( 'iworks_pwa_' . $name, $value );
	}

	/**
	 * share_target action URL: every payload must either be reduced to a
	 * relative path or fail closed to "/".
	 */
	public function test_share_target_action_hostile_payloads() {
		$this->set_option( 'share_target_enabled', 1 );
		$this->set_option( 'share_target_params', array( 'title' => 'title' ) );
		foreach ( $this->payloads as $label => $payload ) {
			$this->set_option( 'share_target_action', $payload );
			$data = $this->invoke( 'get_share_target' );
			$this->assertArrayHasKey( 'action', $data, "payload: $label" );
			$action = $data['action'];
			// Must never be an absolute or off-site URL.
			$this->assertStringStartsWith( '/', $action, "payload: $label" );
			$this->assertStringNotContainsString( '://', $action, "payload: $label" );
			$this->assertStringNotContainsString( 'alert', $action, "payload: $label" );
		}
	}

	/**
	 * share_target params: hostile keys are dropped by the allow-list; if
	 * nothing valid remains the member fails closed to an empty array.
	 */
	public function test_share_target_params_hostile_keys() {
		$this->set_option( 'share_target_enabled', 1 );
		foreach ( $this->payloads as $label => $payload ) {
			$this->set_option( 'share_target_params', array( $payload => $payload ) );
			$data = $this->invoke( 'get_share_target' );
			$this->assertSame( array(), $data, "payload: $label" );
		}
	}

	/**
	 * share_target params: hostile keys mixed with valid ones leave only
	 * the valid ones.
	 */
	public function test_share_target_params_hostile_keys_mixed() {
		$this->set_option( 'share_target_enabled', 1 );
		foreach ( $this->payloads as $label => $payload ) {
			$this->set_option(
				'share_target_params',
				array(
					$payload => $payload,
					'url'    => 'url',
				)
			);
			$data = $this->invoke( 'get_share_target' );
			$this->assertSame( array( 'url' => 'url' ), $data['params'], "payload: $label" );
		}
	}

	/**
	 * share_target method: only GET/POST survive; everything else falls
	 * back to GET.
	 */
	public function test_share_target_method_hostile_payloads() {
		$this->set_option( 'share_target_enabled', 1 );
		$this->set_option( 'share_target_params', array( 'title' => 'title' ) );
		foreach ( $this->payloads as $label => $payload ) {
			$this->set_option( 'share_target_method', $payload );
			$data = $this->invoke( 'get_share_target' );
			$this->assertContains( $data['method'], array( 'GET', 'POST' ), "payload: $label" );
			$this->assertSame( 'GET', $data['method'], "payload: $label" );
		}
	}

	/**
	 * Service worker excluded patterns: quotes are stripped and every
	 * pattern is JS-string-escaped; payloads must not break out of the
	 * generated string literal.
	 */
	public function test_cache_exclude_urls_hostile_payloads() {
		foreach ( $this->payloads as $label => $payload ) {
			$this->set_option( 'cache_exclude_urls', $payload );
			$result = $this->invoke( 'get_excluded_patterns' );
			if ( '' === $result ) {
				continue;
			}
			$this->assertIsString( $result, "payload: $label" );
			// Every entry must be a closed, escaped single-quoted JS string.
			$this->assertMatchesRegularExpression(
				"/^'(?:[^'\\\\]|\\\\.)*'(?:, '(?:[^'\\\\]|\\\\.)*')*$/",
				$result,
				"payload: $label — not a safe JS string list: $result"
			);
		}
	}

	/**
	 * helper_join_strings: no payload may escape the JS string literal.
	 */
	public function test_helper_join_strings_all_payloads_stay_inside_quotes() {
		foreach ( $this->payloads as $label => $payload ) {
			$escaped = $this->invoke( 'helper_join_strings', $payload );
			$this->assertMatchesRegularExpression(
				"/^'(?:[^'\\\\]|\\\\.)*'$/",
				$escaped,
				"payload: $label — escaped out of quotes: $escaped"
			);
		}
	}
}
