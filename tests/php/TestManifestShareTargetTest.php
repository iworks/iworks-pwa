<?php
/**
 * Tests for iWorks_PWA_manifest private helpers: get_share_target()
 * and helper_join_strings().
 *
 * @package iworks-pwa
 */

class TestManifestShareTargetTest extends WP_UnitTestCase {

	/**
	 * Manifest instance with options initialized.
	 *
	 * @var iWorks_PWA_manifest
	 */
	private $manifest;

	public function set_up() {
		parent::set_up();
		$this->manifest = new iWorks_PWA_manifest();
		$method         = new ReflectionMethod( $this->manifest, 'action_init_setup' );
		$method->invoke( $this->manifest );
	}

	public function tear_down() {
		delete_option( 'iworks_pwa_share_target_enabled' );
		delete_option( 'iworks_pwa_share_target_params' );
		delete_option( 'iworks_pwa_share_target_method' );
		delete_option( 'iworks_pwa_share_target_action' );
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

	public function test_share_target_omitted_when_disabled() {
		$this->set_option( 'share_target_enabled', 0 );
		$this->set_option( 'share_target_params', array( 'title' => 'title' ) );
		$this->assertSame( array(), $this->invoke( 'get_share_target' ) );
	}

	public function test_share_target_omitted_when_no_params() {
		$this->set_option( 'share_target_enabled', 1 );
		$this->assertSame( array(), $this->invoke( 'get_share_target' ) );
		$this->set_option( 'share_target_params', array() );
		$this->assertSame( array(), $this->invoke( 'get_share_target' ) );
	}

	public function test_share_target_default_configuration() {
		$this->set_option( 'share_target_enabled', 1 );
		$this->set_option(
			'share_target_params',
			array(
				'title' => 'title',
				'text'  => 'text',
				'url'   => 'url',
			)
		);
		$data = $this->invoke( 'get_share_target' );
		$this->assertSame( '/', $data['action'] );
		$this->assertSame( 'GET', $data['method'] );
		$this->assertSame(
			array(
				'title' => 'title',
				'text'  => 'text',
				'url'   => 'url',
			),
			$data['params']
		);
	}

	public function test_share_target_params_sanitized_against_allow_list() {
		$this->set_option( 'share_target_enabled', 1 );
		$this->set_option(
			'share_target_params',
			array(
				'<script>alert(1)</script>' => 'x',
				'javascript:alert(1)'       => 'x',
				'url'                       => 'url',
			)
		);
		$data = $this->invoke( 'get_share_target' );
		$this->assertSame( array( 'url' => 'url' ), $data['params'] );
	}

	public function test_share_target_invalid_method_falls_back_to_get() {
		$this->set_option( 'share_target_enabled', 1 );
		$this->set_option( 'share_target_params', array( 'title' => 'title' ) );
		$this->set_option( 'share_target_method', 'DELETE' );
		$this->assertSame( 'GET', $this->invoke( 'get_share_target' )['method'] );
	}

	public function test_share_target_post_method_allowed() {
		$this->set_option( 'share_target_enabled', 1 );
		$this->set_option( 'share_target_params', array( 'title' => 'title' ) );
		$this->set_option( 'share_target_method', 'POST' );
		$this->assertSame( 'POST', $this->invoke( 'get_share_target' )['method'] );
	}

	public function test_share_target_action_forced_relative() {
		$this->set_option( 'share_target_enabled', 1 );
		$this->set_option( 'share_target_params', array( 'title' => 'title' ) );
		$this->set_option( 'share_target_action', 'https://evil.example.com/steal' );
		$this->assertSame( '/steal', $this->invoke( 'get_share_target' )['action'] );
	}

	public function test_share_target_action_empty_defaults_to_root() {
		$this->set_option( 'share_target_enabled', 1 );
		$this->set_option( 'share_target_params', array( 'title' => 'title' ) );
		$this->set_option( 'share_target_action', '' );
		$this->assertSame( '/', $this->invoke( 'get_share_target' )['action'] );
	}

	public function test_share_target_filter_applies() {
		$this->set_option( 'share_target_enabled', 1 );
		$this->set_option( 'share_target_params', array( 'title' => 'title' ) );
		add_filter(
			'iworks_pwa_share_target',
			function ( $share_target ) {
				$share_target['action'] = '/filtered/';
				return $share_target;
			}
		);
		$this->assertSame( '/filtered/', $this->invoke( 'get_share_target' )['action'] );
		remove_all_filters( 'iworks_pwa_share_target' );
	}

	/**
	 * helper_join_strings: JS string escaping.
	 */
	public function test_join_strings_simple() {
		$this->assertSame( "'foo'", $this->invoke( 'helper_join_strings', 'foo' ) );
	}

	public function test_join_strings_escapes_single_quotes() {
		$this->assertSame( "'a\\'b'", $this->invoke( 'helper_join_strings', "a'b" ) );
	}

	public function test_join_strings_escapes_backslashes_first() {
		// A trailing backslash must not escape the closing quote.
		$this->assertSame( "'a\\\\'", $this->invoke( 'helper_join_strings', 'a\\' ) );
		$this->assertSame( "'\\\\'", $this->invoke( 'helper_join_strings', '\\' ) );
	}

	public function test_join_strings_backslash_and_quote_combo() {
		// Input: \' — must become \\\' (backslash doubled, then quote escaped).
		$this->assertSame( "'\\\\\\''", $this->invoke( 'helper_join_strings', "\\'" ) );
	}
}
