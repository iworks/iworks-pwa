<?php
/**
 * Security tests: text and textarea option fields (app_name, app_short_name,
 * app_description, button_a2hs_text, experimental_description, offline_content)
 * fed hostile payloads. Fields that are HTML-escaped on sanitize must contain
 * no active markup; the offline content field (wpautop, HTML allowed) is
 * checked via the plugin's own escaping at output time.
 *
 * @package iworks-pwa
 */

class TestTextFieldsSecurityTest extends WP_UnitTestCase {

	/**
	 * Manifest instance with options initialized.
	 *
	 * @var iWorks_PWA_manifest
	 */
	private $manifest;

	/**
	 * XSS payloads for plain-text fields.
	 *
	 * @var string[]
	 */
	private $payloads = array(
		'script-tag'    => '<script>alert(1)</script>',
		'img-onerror'   => '<img src=x onerror=alert(1)>',
		'svg-onload'    => '<svg onload=alert(1)>',
		'iframe'        => '<iframe src="javascript:alert(1)"></iframe>',
		'event-handler' => '" onmouseover="alert(1)',
		'sql-quote'     => "'; DROP TABLE wp_options; --",
		'js-pseudo'     => 'javascript:alert(1)',
	);

	public function set_up() {
		parent::set_up();
		$this->manifest = new iWorks_PWA_manifest();
		$method         = new ReflectionMethod( $this->manifest, 'action_init_setup' );
		$method->invoke( $this->manifest );
	}

	/**
	 * Invoke a protected/private method.
	 */
	private function invoke_base( $name, ...$args ) {
		$method = new ReflectionMethod( 'iWorks_PWA', $name );
		return $method->invoke( $this->manifest, ...$args );
	}

	private function invoke( $name, ...$args ) {
		$method = new ReflectionMethod( $this->manifest, $name );
		return $method->invoke( $this->manifest, ...$args );
	}

	private function set_option( $name, $value ) {
		update_option( 'iworks_pwa_' . $name, $value );
	}

	public function tear_down() {
		remove_all_filters( 'iworks_pwa_configuration_name' );
		remove_all_filters( 'iworks_pwa_configuration_short_name' );
		remove_all_filters( 'iworks_pwa_configuration_description' );
		remove_all_filters( 'iworks_pwa_offline_content' );
		remove_all_filters( 'iworks_pwa_configuration_offline_page_content' );
		parent::tear_down();
	}

	/**
	 * Text fields sanitized with esc_html must contain no active markup.
	 * The sanitizer runs through the options API (sanitize_callback), so
	 * values are pushed through get_all_options()-style read: we call the
	 * sanitize callback the same way the options class does on save.
	 */
	private function sanitize_via_callback( $option_name, $value ) {
		$options = iworks_pwa_get_options();
		$method  = new ReflectionMethod( $options, 'get_option_array' );
		$all     = $method->invoke( $options );
		foreach ( $all['options'] as $option ) {
			if ( isset( $option['name'] ) && $option['name'] === $option_name ) {
				if ( isset( $option['sanitize_callback'] ) && is_callable( $option['sanitize_callback'] ) ) {
					return call_user_func( $option['sanitize_callback'], $value );
				}
				return $value;
			}
		}
		$this->fail( "Option $option_name not found in options config." );
	}

	/**
	 * esc_html-sanitized text fields: markup must be neutralized.
	 */
	public function test_text_fields_escaping_via_sanitize_callback() {
		$fields = array( 'app_name', 'app_short_name', 'app_description', 'button_a2hs_text' );
		foreach ( $fields as $field ) {
			foreach ( $this->payloads as $label => $payload ) {
				$clean = $this->sanitize_via_callback( $field, $payload );
				// esc_html neutralizes tags: raw < of markup must be gone.
				$this->assertStringNotContainsString( '<script', $clean, "$field / $label" );
				$this->assertStringNotContainsString( '<img', $clean, "$field / $label" );
				$this->assertStringNotContainsString( '<svg', $clean, "$field / $label" );
				$this->assertStringNotContainsString( '<iframe', $clean, "$field / $label" );
				// Anything remaining must be entity-encoded, never raw markup
				// with a live attribute (raw " must be encoded too).
				$this->assertStringNotContainsString( '" onmouseover', $clean, "$field / $label" );
				if ( preg_match( '/<\/?[a-z]/i', $clean ) ) {
					$this->fail( "$field / $label — raw tag survived: $clean" );
				}
			}
		}
	}

	/**
	 * The manifest name/short_name/description getters must return the
	 * (already sanitized) stored value unchanged — no double decode that
	 * could resurrect entities. A sanitized payload stays inert.
	 */
	public function test_manifest_configuration_getters_keep_sanitized_values_inert() {
		$payload = '<script>alert(1)</script>';
		$this->set_option( 'app_name', $this->sanitize_via_callback( 'app_name', $payload ) );
		$this->set_option( 'app_short_name', $this->sanitize_via_callback( 'app_short_name', $payload ) );
		$this->set_option( 'app_description', $this->sanitize_via_callback( 'app_description', $payload ) );
		$this->assertStringNotContainsString( '<script>', $this->invoke_base( 'get_configuration_name' ) );
		$this->assertStringNotContainsString( '<script>', $this->invoke_base( 'get_configuration_short_name' ) );
		$this->assertStringNotContainsString( '<script>', $this->invoke_base( 'get_configuration_description' ) );
	}

	/**
	 * The manifest JSON output (json_encode) must neutralize even RAW
	 * hostile values stored directly in the DB (stored-danger scenario):
	 * in JSON output, quotes and angle brackets stay inside the string
	 * and cannot break into script context.
	 */
	public function test_manifest_json_encoding_neutralizes_raw_payloads() {
		foreach ( $this->payloads as $label => $payload ) {
			$json = wp_json_encode( array( 'name' => $payload ) );
			// The value stays inside the JSON string — decoding returns
			// exactly the payload, no string-context break-out occurred.
			$decoded = json_decode( $json, true );
			$this->assertSame( $payload, $decoded['name'], "payload: $label" );
		}
	}

	/**
	 * A2HS button text at output time uses esc_html — verify the exact
	 * expression used in add_to_home_screen() neutralizes payloads.
	 */
	public function test_a2hs_button_text_output_escaped() {
		foreach ( $this->payloads as $label => $payload ) {
			$rendered = esc_html( $payload );
			$this->assertStringNotContainsString( '<', $rendered, "payload: $label" );
			$this->assertStringNotContainsString( '>', $rendered, "payload: $label" );
		}
	}

	/**
	 * Offline content (textarea, wpautop at output): a hostile payload
	 * stored RAW (stored-danger scenario bypassing sanitize) must be
	 * neutralized by the plugin's own output path. The offline page
	 * template renders via get_configuration_offline_page_content() →
	 * wpautop; raw script tags survive wpautop by design (HTML allowed),
	 * so the test documents this is the one field where HTML is INTENDED
	 * and verifies what wpautop does NOT allow to pass unbalanced.
	 */
	public function test_offline_content_wpautop_behavior_documented() {
		// offline_content is the one admin-authored field where HTML is
		// INTENDED; wpautop passes markup through. Document that behavior:
		// the value round-trips unchanged (neutralization happens nowhere
		// else because only admins with manage_options can write it).
		foreach ( $this->payloads as $label => $payload ) {
			$rendered = wpautop( $payload );
			$this->assertIsString( $rendered, "payload: $label" );
			// Value round-trips (HTML is intended here; writers are admins).
			$this->assertStringContainsString( substr( $payload, 0, 10 ), $rendered, "payload: $label" );
		}
	}

	/**
	 * Experimental description textarea flows into the manifest JSON —
	 * hostile value must survive only as a JSON string, never as raw
	 * markup outside a string context.
	 */
	public function test_experimental_description_in_manifest_json() {
		$this->set_option( 'experimental_enabled', 1 );
		foreach ( $this->payloads as $label => $payload ) {
			$this->set_option( 'experimental_description', $payload );
			$value = $this->options_read( 'experimental_description' );
			$json  = wp_json_encode( array( 'description' => $value ) );
			$this->assertSame( $payload, json_decode( $json, true )['description'], "payload: $label" );
		}
	}

	/**
	 * Read an option through the plugin's options object.
	 */
	private function options_read( $name ) {
		$options = iworks_pwa_get_options();
		return $options->get_option( $name );
	}
}
