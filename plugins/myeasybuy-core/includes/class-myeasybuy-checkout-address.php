<?php
/**
 * Collapse checkout address required-field errors into one reminder.
 *
 * @package MyEasyBuy_Core
 */

defined( 'ABSPATH' ) || exit;

/**
 * Classic checkout (purchase and forwarding) address-error helper.
 */
class MyEasyBuy_Checkout_Address {

	/**
	 * Address field suffixes that belong to the billing/shipping form.
	 *
	 * @var array<int, string>
	 */
	private const ADDRESS_FIELDS = array(
		'first_name',
		'last_name',
		'company',
		'country',
		'address_1',
		'address_2',
		'city',
		'state',
		'postcode',
	);

	/**
	 * Register hooks.
	 */
	public static function init(): void {
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'collapse_address_errors' ), 99, 2 );
	}

	/**
	 * Replace a stack of address required-field errors with one reminder.
	 *
	 * Payment, terms, email, phone, and policy-consent errors are left intact.
	 *
	 * @param array    $data   Posted checkout data.
	 * @param WP_Error $errors Validation errors.
	 */
	public static function collapse_address_errors( $data, $errors ): void {
		unset( $data );

		if ( ! $errors instanceof WP_Error ) {
			return;
		}

		$codes          = $errors->get_error_codes();
		$required_codes = array();
		foreach ( $codes as $code ) {
			if ( is_string( $code ) && self::is_address_required_code( $code ) ) {
				$required_codes[] = $code;
			}
		}

		$stripped_continue = self::strip_enter_address_notices( $errors );
		$has_address_gap   = ! empty( $required_codes ) || $stripped_continue;

		if ( ! $has_address_gap ) {
			return;
		}

		foreach ( $required_codes as $code ) {
			$errors->remove( $code );
		}

		// When the address is incomplete, drop field-format errors for the same
		// address fields so the customer still sees a single reminder.
		foreach ( $errors->get_error_codes() as $code ) {
			if ( is_string( $code ) && self::is_address_validation_code( $code ) ) {
				$errors->remove( $code );
			}
		}

		self::strip_empty_country_notices( $errors );

		if ( ! $errors->get_error_messages( 'myeasybuy_address_required' ) ) {
			$errors->add( 'myeasybuy_address_required', self::reminder_message() );
		}
	}

	/**
	 * @param string $code WP_Error code.
	 */
	private static function is_address_required_code( string $code ): bool {
		return (bool) preg_match( '/^(billing|shipping)_(' . self::field_pattern() . ')_required$/', $code );
	}

	/**
	 * @param string $code WP_Error code.
	 */
	private static function is_address_validation_code( string $code ): bool {
		return (bool) preg_match( '/^(billing|shipping)_(' . self::field_pattern() . ')_validation$/', $code );
	}

	/**
	 * Alternation of address field suffixes for regex use.
	 */
	private static function field_pattern(): string {
		return implode( '|', array_map( static function ( $field ) { return preg_quote( $field, '/' ); }, self::ADDRESS_FIELDS ) );
	}

	/**
	 * Remove only the generic "Please enter an address to continue." shipping notices.
	 *
	 * Leaves "we do not ship to…" and "no shipping method" on the same error code.
	 *
	 * @param WP_Error $errors Validation errors.
	 * @return bool True when at least one continue-notice was removed.
	 */
	private static function strip_enter_address_notices( WP_Error $errors ): bool {
		$messages = $errors->get_error_messages( 'shipping' );
		if ( empty( $messages ) ) {
			return false;
		}

		$kept    = array();
		$removed = false;
		foreach ( $messages as $message ) {
			if ( self::is_enter_address_notice( (string) $message ) ) {
				$removed = true;
				continue;
			}
			$kept[] = (string) $message;
		}

		if ( ! $removed ) {
			return false;
		}

		$errors->remove( 'shipping' );
		foreach ( $kept as $message ) {
			$errors->add( 'shipping', $message );
		}

		return true;
	}

	/**
	 * "Please enter a billing country" is also a missing-address case.
	 *
	 * Invalid or disallowed country codes are left in place.
	 *
	 * @param WP_Error $errors Validation errors.
	 */
	private static function strip_empty_country_notices( WP_Error $errors ): void {
		$messages = $errors->get_error_messages( 'billing_country_validation' );
		if ( empty( $messages ) ) {
			return;
		}

		$empty_needles = array(
			'Please enter a billing country.',
			__( 'Please enter a billing country.', 'woocommerce' ),
			'This store cannot accept your order without a billing country.',
			__( 'This store cannot accept your order without a billing country.', 'woocommerce' ),
		);
		$empty_needles = array_map( array( __CLASS__, 'normalize_notice' ), $empty_needles );

		$kept = array();
		foreach ( $messages as $message ) {
			$plain = self::normalize_notice( (string) $message );
			if ( in_array( $plain, $empty_needles, true ) ) {
				continue;
			}
			$kept[] = (string) $message;
		}

		$errors->remove( 'billing_country_validation' );
		foreach ( $kept as $message ) {
			$errors->add( 'billing_country_validation', $message, array( 'id' => 'billing_country' ) );
		}
	}

	/**
	 * @param string $message Error HTML or text.
	 */
	private static function is_enter_address_notice( string $message ): bool {
		$plain = self::normalize_notice( $message );
		$known = array(
			'Please enter an address to continue.',
			__( 'Please enter an address to continue.', 'woocommerce' ),
		);
		$known = array_map( array( __CLASS__, 'normalize_notice' ), $known );

		return in_array( $plain, $known, true );
	}

	/**
	 * @param string $message Error HTML or text.
	 */
	private static function normalize_notice( string $message ): string {
		$plain = wp_strip_all_tags( html_entity_decode( $message, ENT_QUOTES, 'UTF-8' ) );
		$plain = preg_replace( '/\s+/', ' ', $plain );

		return trim( (string) $plain );
	}

	/**
	 * One reminder in the site language (Chinese UI or English fallback).
	 */
	private static function reminder_message(): string {
		if ( self::is_chinese_ui() ) {
			return '请先填写完整的收货地址再下单';
		}

		return 'Please complete your shipping address before placing the order.';
	}

	/**
	 * Detect Chinese UI via locale or the wtranslator language cookie.
	 */
	private static function is_chinese_ui(): bool {
		$candidates = array();
		if ( function_exists( 'determine_locale' ) ) {
			$candidates[] = determine_locale();
		}
		if ( function_exists( 'get_locale' ) ) {
			$candidates[] = get_locale();
		}
		if ( function_exists( 'get_user_locale' ) && is_user_logged_in() ) {
			$candidates[] = get_user_locale();
		}
		if ( isset( $_COOKIE['wtranslator_lang'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$candidates[] = sanitize_text_field( wp_unslash( (string) $_COOKIE['wtranslator_lang'] ) );
		}

		foreach ( $candidates as $code ) {
			$norm = strtolower( str_replace( '-', '_', (string) $code ) );
			if ( str_starts_with( $norm, 'zh' ) ) {
				return true;
			}
		}

		return false;
	}
}
