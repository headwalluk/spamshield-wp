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
 * The type names a schema entry can use, for core settings and module options.
 *
 * An entry has type (bool, int, string, email, url, enum, text), default, label, help, and
 * optionally min and max (int), choices (enum), max_length (string), placeholder, depends_on,
 * and sanitize: a callable taking the raw value and returning the value or a WP_Error.
 * Settings reads and sanitises options by their entries.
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
}
