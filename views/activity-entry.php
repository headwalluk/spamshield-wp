<?php
/**
 * Activity Entry Template
 *
 * @package SpamShield_WP
 * @since 0.6.0
 *
 * Variables available in this template:
 * @var array<string,mixed>|null $entry      The entry, or null when it doesn't exist.
 * @var string                   $page_url   The Activity page's URL.
 * @var string                   $delete_url The nonced URL that deletes the entry.
 */

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

echo '<div class="wrap spamshield-activity-entry">';
printf( '<p><a href="%s">&larr; %s</a></p>', esc_url( $page_url ), esc_html__( 'All activity', 'spamshield-wp' ) );

if ( null === $entry ) {
	printf( '<h1>%s</h1><p>%s</p></div>', esc_html__( 'Entry not found', 'spamshield-wp' ), esc_html__( 'It may have been deleted, or removed when it passed the retention period.', 'spamshield-wp' ) );
	return;
}

$spamshield_status_pill = SpamShield_WP\get_activity_status_pill( $entry );
$spamshield_entry_time  = SpamShield_WP\format_activity_time( (string) $entry['created_gmt'] );
$spamshield_details     = $entry['details'];
$spamshield_client      = is_array( $spamshield_details['client'] ?? null ) ? $spamshield_details['client'] : array();
$spamshield_reasons     = is_array( $spamshield_details['reasonMessages'] ?? null ) ? $spamshield_details['reasonMessages'] : array();

printf(
	'<h1>%s <span class="spamshield-pill %s">%s</span></h1>',
	esc_html( '' !== $entry['subject'] ? $entry['subject'] : SpamShield_WP\get_activity_kind_label( (string) $entry['object_type'] ) ),
	esc_attr( $spamshield_status_pill['class'] ),
	esc_html( $spamshield_status_pill['label'] )
);

if ( ! empty( $spamshield_reasons ) ) {
	printf( '<h2>%s</h2><ul class="spamshield-reasons">', esc_html__( 'Why', 'spamshield-wp' ) );

	foreach ( $spamshield_reasons as $spamshield_reason ) {
		printf( '<li>%s</li>', esc_html( (string) $spamshield_reason ) );
	}

	echo '</ul>';
}

// Each row: label, then the value; empty values are left out.
$spamshield_location = array_filter( array( (string) ( $spamshield_client['countryName'] ?? '' ), (string) ( $spamshield_client['continentName'] ?? '' ) ) );
$spamshield_rows     = array(
	array( _x( 'When', 'activity detail', 'spamshield-wp' ), $spamshield_entry_time['date'] . ' (' . $spamshield_entry_time['ago'] . ')' ),
	array( _x( 'Source', 'activity detail; which form or plugin', 'spamshield-wp' ), SpamShield_WP\get_activity_module_label( (string) $entry['module_id'] ) . ', ' . SpamShield_WP\get_activity_kind_label( (string) $entry['object_type'] ) ),
	array( _x( 'Name', 'activity detail; sender\'s name', 'spamshield-wp' ), (string) $entry['author_name'] ),
	array( _x( 'Email', 'activity detail; sender\'s email address', 'spamshield-wp' ), (string) $entry['author_email'] ),
	array( _x( 'Website', 'activity detail; sender\'s website', 'spamshield-wp' ), (string) ( $spamshield_details['authorUrl'] ?? '' ) ),
	array( _x( 'IP address', 'activity detail', 'spamshield-wp' ), (string) $entry['ip'] ),
	array( _x( 'Location', 'activity detail; country and continent', 'spamshield-wp' ), implode( ', ', $spamshield_location ) ),
	array( _x( 'Network', 'activity detail; kind of internet connection', 'spamshield-wp' ), true === ( $spamshield_client['isDataCenter'] ?? null ) ? __( 'Data centre, VPN or proxy', 'spamshield-wp' ) : '' ),
	array( _x( 'Browser', 'activity detail; the user agent', 'spamshield-wp' ), (string) ( $spamshield_details['userAgent'] ?? '' ) ),
	array( _x( 'Score', 'activity detail; spam score', 'spamshield-wp' ), null === $entry['score'] ? '' : number_format_i18n( (float) $entry['score'], 1 ) ),
	array( _x( 'Reference', 'activity detail; the form\'s id for the submission', 'spamshield-wp' ), (string) $entry['reference'] ),
	array( _x( 'Classification', 'activity detail; SpamShield\'s id for the check', 'spamshield-wp' ), (string) $entry['classification_id'] ),
);

echo '<table class="widefat striped spamshield-detail" role="presentation"><tbody>';

foreach ( $spamshield_rows as $spamshield_row ) {
	if ( '' !== $spamshield_row[1] ) {
		printf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html( $spamshield_row[0] ), esc_html( $spamshield_row[1] ) );
	}
}

echo '</tbody></table>';

printf( '<h2>%s</h2>', esc_html_x( 'Message', 'activity detail heading', 'spamshield-wp' ) );
printf( '<div class="spamshield-message">%s</div>', '' !== $entry['body'] ? esc_html( (string) $entry['body'] ) : sprintf( '<em>%s</em>', esc_html__( '(no message)', 'spamshield-wp' ) ) );

$spamshield_fields = is_array( $spamshield_details['fields'] ?? null ) ? $spamshield_details['fields'] : array();

if ( ! empty( $spamshield_fields ) ) {
	printf( '<h2>%s</h2>', esc_html_x( 'Other fields', 'heading; the other fields of a web form', 'spamshield-wp' ) );
	echo '<table class="widefat striped spamshield-detail" role="presentation"><tbody>';

	foreach ( $spamshield_fields as $spamshield_field_name => $spamshield_field_value ) {
		printf(
			'<tr><th scope="row">%s</th><td>%s</td></tr>',
			esc_html( (string) $spamshield_field_name ),
			esc_html( is_scalar( $spamshield_field_value ) ? (string) $spamshield_field_value : (string) wp_json_encode( $spamshield_field_value ) )
		);
	}

	echo '</tbody></table>';
}

echo '<p class="spamshield-entry-actions">';

if ( is_email( $entry['author_email'] ) ) {
	printf(
		'<a class="button button-primary" href="%s">%s</a> ',
		esc_url( 'mailto:' . rawurlencode( (string) $entry['author_email'] ) . '?subject=' . rawurlencode( 'Re: ' . $entry['subject'] ) ),
		esc_html__( 'Reply by email', 'spamshield-wp' )
	);
}

printf( '<a class="button button-link-delete" href="%s">%s</a>', esc_url( $delete_url ), esc_html_x( 'Delete', 'verb; button label', 'spamshield-wp' ) );
echo '</p></div>';
