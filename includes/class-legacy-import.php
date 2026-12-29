<?php
/**
 * Legacy Import
 *
 * @package SpamShield_WP
 * @since 0.4.0
 */

namespace SpamShield_WP;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * Copies the legacy spam-shield plugin's settings into settings that have never been saved.
 *
 * Runs on admin requests while the plugin is active, so not until the legacy plugin is
 * deactivated, and changes made to it while both were installed are not missed. Each new
 * option is considered once: a module added in a later release still gets its legacy values.
 * The legacy options are read, never changed. OPTION_LEGACY_IMPORT holds
 * array{considered:array<int,string>, imported:array<int,string>, pending_notice:array<int,string>,
 * imported_at:int}.
 *
 * @since 0.4.0
 */
class Legacy_Import {

	/**
	 * Import every candidate not considered before, unless the plugin is passive.
	 */
	public static function maybe_run(): void {
		if ( ! Plugin::instance()->is_active() ) {
			return;
		}

		$import_record  = self::get_record();
		$new_candidates = array_diff_key( self::build_candidates(), array_flip( $import_record['considered'] ) );
		$imported_keys  = array();

		foreach ( $new_candidates as $option_key => $candidate_value ) {
			if ( null === get_option( $option_key, null ) ) {
				add_option( $option_key, $candidate_value );
				$imported_keys[] = $option_key;
			}
		}

		if ( ! empty( $new_candidates ) ) {
			$import_record['considered']     = array_merge( $import_record['considered'], array_keys( $new_candidates ) );
			$import_record['imported']       = array_merge( $import_record['imported'], $imported_keys );
			$import_record['pending_notice'] = array_merge( $import_record['pending_notice'], $imported_keys );
			$import_record['imported_at']    = time();

			update_option( OPTION_LEGACY_IMPORT, $import_record, false );

			write_log( LOG_LEVEL_INFO, sprintf( 'Legacy settings import: %s.', empty( $imported_keys ) ? 'nothing new to copy' : 'copied ' . implode( ', ', $imported_keys ) ) );
		}
	}

	/**
	 * Get the keys imported since the admin notice was last shown.
	 *
	 * @return array<int,string> The option keys.
	 */
	public static function get_pending_notice_keys(): array {
		return self::get_record()['pending_notice'];
	}

	/**
	 * Mark the admin notice as shown.
	 */
	public static function clear_pending_notice(): void {
		$import_record = self::get_record();

		$import_record['pending_notice'] = array();
		update_option( OPTION_LEGACY_IMPORT, $import_record, false );
	}

	/**
	 * Read the import record, filling any missing list.
	 *
	 * @return array{considered:array<int,string>, imported:array<int,string>, pending_notice:array<int,string>, imported_at:int} The record.
	 */
	private static function get_record(): array {
		$stored_record = get_option( OPTION_LEGACY_IMPORT );
		$stored_record = is_array( $stored_record ) ? $stored_record : array();
		$import_record = array( 'imported_at' => (int) ( $stored_record['imported_at'] ?? 0 ) );

		foreach ( array( 'considered', 'imported', 'pending_notice' ) as $list_name ) {
			$import_record[ $list_name ] = is_array( $stored_record[ $list_name ] ?? null ) ? array_values( array_filter( $stored_record[ $list_name ], 'is_string' ) ) : array();
		}

		return $import_record;
	}

	/**
	 * Build the value each new option would take from the legacy options that exist.
	 *
	 * @return array<string,mixed> Values keyed by new option key; options with no usable legacy value are absent.
	 */
	private static function build_candidates(): array {
		$candidates      = array();
		$legacy_rule_on  = get_option( LEGACY_OPTION_COUNTRY_RULE_ON, null );
		$legacy_mode     = get_option( LEGACY_OPTION_COUNTRY_RULE_MODE, null );
		$legacy_codes    = get_option( LEGACY_OPTION_COUNTRY_RULE_CODES, null );
		$legacy_script   = get_option( LEGACY_OPTION_SCRIPT_RULE, null );
		$legacy_dc_block = get_option( LEGACY_OPTION_BLOCK_DATA_CENTRES, null );

		if ( null !== $legacy_rule_on ) {
			$is_rule_on                             = (bool) filter_var( $legacy_rule_on, FILTER_VALIDATE_BOOLEAN );
			$is_known_mode                          = in_array( $legacy_mode, array( COUNTRY_RULE_BLOCK_LIST, COUNTRY_RULE_ALLOW_LIST ), true );
			$candidates[ OPTION_COUNTRY_RULE_MODE ] = $is_rule_on && $is_known_mode ? $legacy_mode : COUNTRY_RULE_OFF;
		}

		if ( is_string( $legacy_codes ) ) {
			// Codes the new list doesn't know are dropped rather than refusing the whole list.
			$known_codes                             = array_filter( parse_country_codes( $legacy_codes ), __NAMESPACE__ . '\is_known_country_code' );
			$candidates[ OPTION_COUNTRY_RULE_CODES ] = Plugin::instance()->get_settings()->sanitize_country_codes( implode( ',', $known_codes ) );
		}

		if ( 'non-latin' === $legacy_script ) {
			$candidates[ OPTION_SCRIPT_RULE ] = SCRIPT_RULE_NON_LATIN;
		} elseif ( 'none' === $legacy_script ) {
			$candidates[ OPTION_SCRIPT_RULE ] = SCRIPT_RULE_OFF;
		} else {
			// Unset, or a mode the legacy plugin never shipped.
		}

		if ( null !== $legacy_dc_block ) {
			$candidates[ OPTION_BLOCK_DATA_CENTRES ] = (bool) filter_var( $legacy_dc_block, FILTER_VALIDATE_BOOLEAN );
		}

		foreach ( Plugin::instance()->get_module_registry()->get_modules() as $module ) {
			$candidates = array_merge( $candidates, self::build_module_candidates( $module ) );
		}

		return array_filter( $candidates, fn( $candidate_value ) => ! is_wp_error( $candidate_value ) );
	}

	/**
	 * Build the values a module's options would take from its declared legacy options.
	 *
	 * @param Module $module The module.
	 * @return array<string,mixed> Values keyed by option key; refused values are WP_Errors.
	 */
	private static function build_module_candidates( Module $module ): array {
		$module_candidates = array();
		$option_schema     = $module->get_option_schema();

		foreach ( $module->get_legacy_options() as $option_name => $legacy_key ) {
			$schema_entry = 'enabled' === $option_name ? Module_Registry::get_enabled_schema( $module ) : ( $option_schema[ $option_name ] ?? null );
			$legacy_value = get_option( $legacy_key, null );

			if ( ! is_array( $schema_entry ) ) {
				write_log( LOG_LEVEL_WARNING, sprintf( 'Module %s maps %s to an option it does not declare; skipped.', $module->get_id(), $legacy_key ) );
			} elseif ( null !== $legacy_value ) {
				$module_candidates[ $module->get_option_key( $option_name ) ] = Plugin::instance()->get_settings()->sanitize( $module->convert_legacy_value( $option_name, $legacy_value ), $schema_entry );
			} else {
				// The legacy plugin never stored it.
			}
		}

		return $module_candidates;
	}
}
