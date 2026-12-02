<?php
/**
 * Security and robustness tests: image option fields (attachment IDs) fed
 * senseless values — negatives, zero, strings, injection payloads, huge
 * integers, and IDs of non-image attachments. The plugin must treat all
 * of them as "no icon" and fall back to defaults without errors, without
 * exposing paths, and without leaking unvalidated data into output.
 *
 * @package iworks-pwa
 */

class TestImageFieldsSecurityTest extends WP_UnitTestCase {

	/**
	 * Base class instance (icon config getters live here).
	 *
	 * @var iWorks_PWA
	 */
	private $pwa;

	/**
	 * Senseless / hostile values for attachment-ID fields.
	 *
	 * @var array
	 */
	private $senseless = array(
		'zero'           => 0,
		'negative'       => -1,
		'huge-int'       => PHP_INT_MAX,
		'string-number'  => '999999',
		'string-text'    => 'not-an-id',
		'sql-injection'  => "1; DROP TABLE wp_posts; --",
		'path-traversal' => '../../../wp-config',
		'absolute-path'  => '/etc/passwd',
		'xss'            => '<script>alert(1)</script>',
		'null-bytes'     => "1\x00.png",
		'array'          => array( 'evil' ),
		'float'          => 12.75,
	);

	public function set_up() {
		parent::set_up();
		$this->pwa = new iWorks_PWA_manifest();
		$method    = new ReflectionMethod( $this->pwa, 'action_init_setup' );
		$method->invoke( $this->pwa );
	}

	public function tear_down() {
		remove_all_filters( 'iworks_pwa_configuration_icons' );
		remove_all_filters( 'pre_option_iworks_pwa_icon_app' );
		parent::tear_down();
	}

	/**
	 * Invoke a protected method on the base class.
	 */
	private function invoke( $name, ...$args ) {
		$method = new ReflectionMethod( 'iWorks_PWA', $name );
		return $method->invoke( $this->pwa, ...$args );
	}

	private function set_option( $name, $value ) {
		update_option( 'iworks_pwa_' . $name, $value );
	}

	/**
	 * The image options' sanitize_callback must reduce every senseless
	 * value to a safe integer (attachment ID or 0).
	 */
	public function test_image_sanitize_callbacks_reduce_to_int() {
		$options = iworks_pwa_get_options();
		$method  = new ReflectionMethod( $options, 'get_option_array' );
		$all     = $method->invoke( $options );
		$image_fields = array();
		foreach ( $all['options'] as $option ) {
			if ( isset( $option['type'] ) && 'image' === $option['type'] ) {
				$image_fields[] = $option;
			}
		}
		$this->assertNotEmpty( $image_fields, 'No image fields found in options config.' );
		foreach ( $image_fields as $option ) {
			$this->assertArrayHasKey(
				'sanitize_callback',
				$option,
				"image option {$option['name']} has no sanitize_callback"
			);
			$this->assertSame(
				'intval',
				$option['sanitize_callback'],
				"image option {$option['name']} sanitize_callback is not intval"
			);
			foreach ( $this->senseless as $label => $value ) {
				$clean = call_user_func( $option['sanitize_callback'], $value );
				$this->assertIsInt( $clean, "{$option['name']} / $label" );
				// No hostile residue of any kind may survive.
				$this->assertStringNotContainsStringIgnoringCaseCaseSafe( 'alert', (string) $clean, "{$option['name']} / $label" );
				$this->assertStringNotContainsStringIgnoringCaseCaseSafe( 'passwd', (string) $clean, "{$option['name']} / $label" );
			}
		}
	}

	/**
	 * str_contains-based helper that never fatals on non-strings.
	 */
	private function assertStringNotContainsStringIgnoringCaseCaseSafe( $needle, $haystack, $message ) {
		$this->assertDoesNotMatchRegularExpression(
			'/' . preg_quote( $needle, '/' ) . '/i',
			$haystack,
			$message
		);
	}

	/**
	 * Negative IDs are nonsense; consumers must clamp them to "no icon"
	 * via the `0 < $value` guards — verify get_configuration_icons()
	 * treats them like empty.
	 */
	public function test_negative_attachment_id_treated_as_empty() {
		$this->set_option( 'icon_app', -5 );
		$this->set_option( 'icon_maskable', -5 );
		$icons = $this->invoke( 'get_configuration_icons' );
		$this->assertIsArray( $icons );
		// Must produce the built-in default set, not attempt to load ID -5.
		foreach ( $icons as $icon ) {
			$this->assertStringNotContainsString( 'icon-pwa-', (string) ( $icon['src'] ?? '' ) );
		}
	}

	/**
	 * get_configuration_icons() with senseless icon_app values must fall
	 * back to the default icon set (or empty), never error and never
	 * return attacker-controlled content.
	 */
	public function test_icons_with_senseless_attachment_ids_fall_back() {
		foreach ( $this->senseless as $label => $value ) {
			$this->set_option( 'icon_app', $value );
			$this->set_option( 'icon_maskable', 0 );
			$icons = $this->invoke( 'get_configuration_icons' );
			$this->assertIsArray( $icons, "payload: $label" );
			foreach ( $icons as $icon ) {
				// Every returned icon must be a safe local asset.
				$src = isset( $icon['src'] ) ? (string) $icon['src'] : '';
				$this->assertStringNotContainsString( '..', $src, "payload: $label" );
				$this->assertStringNotContainsString( '/etc/', $src, "payload: $label" );
				$this->assertStringNotContainsString( 'wp-config', $src, "payload: $label" );
				$this->assertStringNotContainsString( '<', $src, "payload: $label" );
				if ( '' !== $src && 0 === strpos( $src, 'http' ) ) {
					// Local site URL only — no off-site injection.
					$this->assertStringStartsWith( home_url(), $src, "payload: $label" );
				}
			}
		}
	}

	/**
	 * Real attachment ID that is NOT an image (e.g. a text file) must be
	 * treated like no icon: wp_get_image_editor fails, defaults are used.
	 */
	public function test_non_image_attachment_id_falls_back_to_defaults() {
		// Create a non-image attachment.
		$attachment_id = self::factory()->attachment->create_object(
			'hello.txt',
			0,
			array(
				'post_mime_type' => 'text/plain',
				'post_type'      => 'attachment',
			)
		);
		$this->set_option( 'icon_app', $attachment_id );
		$this->set_option( 'icon_maskable', 0 );
		$icons = $this->invoke( 'get_configuration_icons' );
		$this->assertIsArray( $icons );
		// Either defaults or empty — but never the text file path.
		foreach ( $icons as $icon ) {
			$this->assertStringNotContainsString( 'hello.txt', (string) ( $icon['src'] ?? '' ) );
		}
	}

	/**
	 * Valid PNG attachment must still work (control test) — proves the
	 * fallbacks above are due to invalid input, not broken handling.
	 */
	public function test_valid_image_attachment_still_works() {
		$attachment_id = self::factory()->attachment->create_object(
			DIR_TESTDATA . '/images/test-image.png',
			0,
			array(
				'post_mime_type' => 'image/png',
				'post_type'      => 'attachment',
			)
		);
		$this->set_option( 'icon_app', $attachment_id );
		$this->set_option( 'icon_maskable', 0 );
		$icons = $this->invoke( 'get_configuration_icons' );
		$this->assertIsArray( $icons );
		$this->assertNotEmpty( $icons, 'Valid PNG should produce icons.' );
	}

	/**
	 * Deleted attachment (dangling ID) must fall back cleanly — common
	 * real-world senseless state.
	 */
	public function test_dangling_attachment_id_falls_back() {
		$attachment_id = self::factory()->attachment->create_object(
			DIR_TESTDATA . '/images/test-image.png',
			0,
			array(
				'post_mime_type' => 'image/png',
				'post_type'      => 'attachment',
			)
		);
		wp_delete_attachment( $attachment_id, true );
		$this->set_option( 'icon_app', $attachment_id );
		$icons = $this->invoke( 'get_configuration_icons' );
		$this->assertIsArray( $icons );
	}

	/**
	 * icon src values that reach the manifest must never contain query
	 * injection or encoded payloads even when the stored option was
	 * manipulated directly (stored-danger scenario).
	 */
	public function test_manifest_icon_src_never_leaks_paths() {
		$this->set_option( 'icon_app', '../../../secret' );
		$this->set_option( 'icon_maskable', 0 );
		$icons = $this->invoke( 'get_configuration_icons' );
		foreach ( $icons as $icon ) {
			$src = (string) ( $icon['src'] ?? '' );
			$this->assertDoesNotMatchRegularExpression( '#\.\./#', $src );
			$this->assertDoesNotMatchRegularExpression( '/%2e%2e/i', $src );
			$this->assertStringNotContainsString( 'secret', $src );
		}
	}
}
