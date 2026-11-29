<?php
/**
 * Option Schema
 *
 * @package SpamShield_WP
 * @since 0.3.0
 */

namespace SpamShield_WP;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * Reads and sanitises options described by a schema entry, for core settings and module options.
 *
 * An entry has type (bool, int, string, email, url, enum, text), default, label, help, and
 * optionally min and max (int), choices (enum), max_length (string), placeholder, depends_on,
 * and sanitize: a callable taking the raw value and returning the value or a WP_Error.
 *
 * @since 0.3.0
 */
class Option_Schema {

	public const TYPE_BOOL   = 'bool';
	public const TYPE_INT    = 'int';
	public const TYPE_STRING = 'string';
	public const TYPE_EMAIL  = 'email';
	public const TYPE_URL    = 'url';
	public const TYPE_ENUM   = 'enum';
	public const TYPE_TEXT   = 'text';

	/**
	 * Read an option, typed and defaulted. An unset option reads as its default, never as 0.
	 *
	 * @param string              $option_key   The option name.
	 * @param array<string,mixed> $schema_entry The schema entry.
	 * @return mixed The value.
	 */
	public static function read( string $option_key, array $schema_entry ): mixed {
		$stored_value = get_option( $option_key, null );

		return null === $stored_value ? $schema_entry['default'] : self::cast( $option_key, $stored_value, $schema_entry );
	}

	/**
	 * Sanitise a submitted value.
	 *
	 * @param mixed               $raw_value    The value from the form; null when the field was absent.
	 * @param array<string,mixed> $schema_entry The schema entry.
	 * @return mixed The value, or a WP_Error saying why it was refused.
	 */
	public static function sanitize( mixed $raw_value, array $schema_entry ): mixed {
		$type            = (string) ( $schema_entry['type'] ?? self::TYPE_STRING );
		$sanitized_value = null;

		if ( isset( $schema_entry['sanitize'] ) && is_callable( $schema_entry['sanitize'] ) ) {
			$sanitized_value = call_user_func( $schema_entry['sanitize'], $raw_value );
		} elseif ( self::TYPE_BOOL === $type ) {
			// An unticked checkbox is absent from the form.
			$sanitized_value = (bool) filter_var( $raw_value, FILTER_VALIDATE_BOOLEAN );
		} elseif ( self::TYPE_INT === $type ) {
			$sanitized_value = self::sanitize_int( $raw_value, $schema_entry );
		} elseif ( self::TYPE_EMAIL === $type ) {
			$sanitized_value = self::sanitize_email( $raw_value );
		} elseif ( self::TYPE_URL === $type ) {
			$sanitized_value = is_string( $raw_value ) ? esc_url_raw( trim( $raw_value ) ) : '';
		} elseif ( self::TYPE_ENUM === $type ) {
			$choices         = is_array( $schema_entry['choices'] ?? null ) ? $schema_entry['choices'] : array();
			$sanitized_value = is_string( $raw_value ) && array_key_exists( $raw_value, $choices ) ? $raw_value : new \WP_Error( 'spamshield_invalid_choice', __( 'That is not one of the choices.', 'spamshield-wp' ) );
		} elseif ( self::TYPE_TEXT === $type ) {
			$sanitized_value = is_string( $raw_value ) ? sanitize_textarea_field( $raw_value ) : '';
		} else {
			$sanitized_value = is_string( $raw_value ) ? self::truncate( sanitize_text_field( $raw_value ), $schema_entry ) : '';
		}

		return $sanitized_value;
	}

	/**
	 * Cast a stored value to the entry's type, clamping an out-of-range integer with a log line.
	 *
	 * @param string              $option_key   The option name, for the log.
	 * @param mixed               $stored_value The stored value.
	 * @param array<string,mixed> $schema_entry The schema entry.
	 * @return mixed The typed value.
	 */
	private static function cast( string $option_key, mixed $stored_value, array $schema_entry ): mixed {
		$type        = (string) ( $schema_entry['type'] ?? self::TYPE_STRING );
		$typed_value = null;

		if ( self::TYPE_BOOL === $type ) {
			$typed_value = (bool) filter_var( $stored_value, FILTER_VALIDATE_BOOLEAN );
		} elseif ( self::TYPE_INT === $type ) {
			$typed_value = is_numeric( $stored_value ) ? (int) $stored_value : (int) $schema_entry['default'];
			$clamped     = max( (int) ( $schema_entry['min'] ?? PHP_INT_MIN ), min( (int) ( $schema_entry['max'] ?? PHP_INT_MAX ), $typed_value ) );

			if ( $clamped !== $typed_value ) {
				write_log( LOG_LEVEL_WARNING, sprintf( '%s holds %d, outside its range; using %d.', $option_key, $typed_value, $clamped ) );
				$typed_value = $clamped;
			}
		} elseif ( self::TYPE_ENUM === $type ) {
			$choices     = is_array( $schema_entry['choices'] ?? null ) ? $schema_entry['choices'] : array();
			$typed_value = is_string( $stored_value ) && array_key_exists( $stored_value, $choices ) ? $stored_value : $schema_entry['default'];
		} else {
			$typed_value = is_scalar( $stored_value ) ? (string) $stored_value : (string) $schema_entry['default'];
		}

		return $typed_value;
	}

	/**
	 * Sanitise an integer against the entry's bounds.
	 *
	 * @param mixed               $raw_value    The value.
	 * @param array<string,mixed> $schema_entry The schema entry.
	 * @return int|\WP_Error The integer, or why it was refused.
	 */
	private static function sanitize_int( mixed $raw_value, array $schema_entry ): int|\WP_Error {
		$minimum = (int) ( $schema_entry['min'] ?? PHP_INT_MIN );
		$maximum = (int) ( $schema_entry['max'] ?? PHP_INT_MAX );
		$result  = new \WP_Error(
			'spamshield_out_of_range',
			/* translators: 1: lowest allowed number, 2: highest allowed number */
			sprintf( __( 'Enter a whole number from %1$d to %2$d.', 'spamshield-wp' ), $minimum, $maximum )
		);

		if ( is_numeric( $raw_value ) && (int) $raw_value >= $minimum && (int) $raw_value <= $maximum ) {
			$result = (int) $raw_value;
		}

		return $result;
	}

	/**
	 * Sanitise an email address; an empty value is allowed.
	 *
	 * @param mixed $raw_value The value.
	 * @return string|\WP_Error The address, empty, or why it was refused.
	 */
	private static function sanitize_email( mixed $raw_value ): string|\WP_Error {
		$trimmed_value = is_string( $raw_value ) ? trim( $raw_value ) : '';
		$result        = sanitize_email( $trimmed_value );

		if ( '' !== $trimmed_value && ! is_email( $result ) ) {
			$result = new \WP_Error( 'spamshield_invalid_email', __( 'That is not a valid email address.', 'spamshield-wp' ) );
		}

		return $result;
	}

	/**
	 * Truncate a string to the entry's max_length, if it has one.
	 *
	 * @param string              $value        The value.
	 * @param array<string,mixed> $schema_entry The schema entry.
	 * @return string The value.
	 */
	private static function truncate( string $value, array $schema_entry ): string {
		return isset( $schema_entry['max_length'] ) ? mb_substr( $value, 0, (int) $schema_entry['max_length'] ) : $value;
	}
}
