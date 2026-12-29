<?php
/**
 * Activity Functions
 *
 * Links, labels and formatting for activity entries, shared by the Activity screen, the
 * Dashboard widget and the modules that link to an entry. Private to the plugin.
 *
 * @package SpamShield_WP
 * @since 3.1.0
 */

namespace SpamShield_WP;

// Block direct access.
defined( 'ABSPATH' ) || die();

/**
 * Get the Activity page's URL.
 *
 * @param array<string,string> $query_args Extra query arguments, e.g. a view.
 * @return string The URL.
 */
function get_activity_page_url( array $query_args = array() ): string {
	return add_query_arg( array_merge( array( 'page' => ACTIVITY_PAGE_SLUG ), $query_args ), admin_url( 'admin.php' ) );
}

/**
 * Get one entry's URL.
 *
 * @param int $entry_id The entry id.
 * @return string The URL.
 */
function get_activity_entry_url( int $entry_id ): string {
	return get_activity_page_url( array( 'entry' => (string) $entry_id ) );
}

/**
 * Get the nonced URL that deletes one entry.
 *
 * @param int $entry_id The entry id.
 * @return string The URL.
 */
function get_activity_delete_url( int $entry_id ): string {
	return wp_nonce_url(
		get_activity_page_url(
			array(
				'action' => 'delete',
				'entry'  => (string) $entry_id,
			)
		),
		ACTION_DELETE_ACTIVITY . '_' . $entry_id
	);
}

/**
 * Get a view's label: Blocked, Uncertain, Allowed, Flood.
 *
 * @param string $view An Activity_Log::VIEW_* value.
 * @return string The label.
 */
function get_activity_view_label( string $view ): string {
	$view_labels = array(
		Activity_Log::VIEW_ALL       => _x( 'All', 'activity filter', 'spamshield-wp' ),
		Activity_Log::VIEW_BLOCKED   => _x( 'Blocked', 'activity status; refused as spam', 'spamshield-wp' ),
		Activity_Log::VIEW_UNCERTAIN => _x( 'Uncertain', 'activity status; delivered but flagged as possible spam', 'spamshield-wp' ),
		Activity_Log::VIEW_ALLOWED   => _x( 'Allowed', 'activity status; delivered', 'spamshield-wp' ),
		Activity_Log::VIEW_FLOOD     => _x( 'Flood', 'activity status; refused for sending too often', 'spamshield-wp' ),
	);

	return $view_labels[ $view ] ?? $view;
}

/**
 * Get the status pill for an entry: its view's label, or Not checked for an unchecked delivery.
 *
 * @param array<string,mixed> $entry An entry.
 * @return array{label:string,class:string} The label and the pill's modifier class.
 */
function get_activity_status_pill( array $entry ): array {
	$entry_view = (string) ( $entry['view'] ?? Plugin::instance()->get_activity_log()->get_entry_view( $entry ) );
	$status     = array(
		'label' => get_activity_view_label( $entry_view ),
		'class' => 'is-' . $entry_view,
	);

	if ( Activity_Log::VIEW_ALLOWED === $entry_view && VERDICT_NONE === ( $entry['verdict'] ?? '' ) ) {
		$status = array(
			'label' => _x( 'Not checked', 'activity status; delivered without a spam check', 'spamshield-wp' ),
			'class' => 'is-unchecked',
		);
	}

	return $status;
}

/**
 * Get a module's label from the registry, or its id when it is no longer registered.
 *
 * @param string $module_id The module id; empty for the public function.
 * @return string The label.
 */
function get_activity_module_label( string $module_id ): string {
	$module = '' !== $module_id ? Plugin::instance()->get_module_registry()->get_module( $module_id ) : null;
	$label  = $module_id;

	if ( $module instanceof Module ) {
		$label = $module->get_label();
	} elseif ( '' === $module_id ) {
		$label = _x( 'Custom code', 'activity source; checked by the site\'s own code', 'spamshield-wp' );
	} else {
		// A module that is no longer registered keeps its id.
	}

	return $label;
}

/**
 * Get an API kind's label.
 *
 * @param string $object_type The API kind.
 * @return string The label, or the kind itself.
 */
function get_activity_kind_label( string $object_type ): string {
	$kind_labels = array(
		API_KIND_CONTACT_MESSAGE => _x( 'Contact message', 'kind of submission; a message sent through a contact form', 'spamshield-wp' ),
		API_KIND_COMMENT         => _x( 'Comment', 'kind of submission; a reader\'s comment under a blog post', 'spamshield-wp' ),
		API_KIND_FORUM_POST      => _x( 'Forum post', 'kind of submission', 'spamshield-wp' ),
	);

	return $kind_labels[ $object_type ] ?? $object_type;
}

/**
 * Format an entry's time in the site's time zone.
 *
 * @param string $created_gmt The stored UTC time.
 * @return array{date:string,ago:string} The date and time, and how long ago.
 */
function format_activity_time( string $created_gmt ): array {
	$timestamp = (int) strtotime( $created_gmt . ' UTC' );

	return array(
		'date' => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp ),
		/* translators: %s is a length of time, e.g. 5 mins */
		'ago'  => sprintf( __( '%s ago', 'spamshield-wp' ), human_time_diff( $timestamp ) ),
	);
}

/**
 * Get the start of a message, on one line.
 *
 * @param string $body The message.
 * @return string The excerpt.
 */
function get_activity_excerpt( string $body ): string {
	$single_line = trim( (string) preg_replace( '/\s+/u', ' ', $body ) );

	return mb_strlen( $single_line ) > ACTIVITY_EXCERPT_CHARS ? mb_substr( $single_line, 0, ACTIVITY_EXCERPT_CHARS - 1 ) . '…' : $single_line;
}
