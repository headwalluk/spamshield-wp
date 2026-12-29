<?php
/**
 * Settings Page Template
 *
 * @package SpamShield_WP
 * @since 0.3.0
 *
 * Variables available in this template:
 * @var array<string,string> $tabs           Tab labels keyed by slug.
 * @var string               $active_tab     The tab being shown.
 * @var array<string,string> $tab_urls       Tab URLs keyed by slug.
 * @var string               $settings_group The options group for the tab's form.
 * @var array<int,array>     $sections       Sections: title, description, status, rules_in_force, fields.
 * @var bool                 $is_passive     Whether the older Spam Shield plugin is active.
 * @var array<int,array>     $status_rows    General tab: connection status rows (label, value, is_problem).
 * @var array|null           $test_outcome   General tab: the last connection test, or null.
 * @var string               $test_action    The admin-post action for the connection test.
 * @var array<int,array>     $ip_rows        Advanced tab: visitor IP rows.
 * @var array<int,string>    $missing_hosts  Modules tab: labels of modules whose plugin isn't installed.
 * @var string               $tab_intro      What the tab's settings reach; empty for none.
 * @var string               $protection_url The Protection tab's URL.
 * @var string               $delete_action  The admin-post action that deletes the stored API key.
 * @var bool                 $has_dead_key   General tab: a stored key is overridden by the constant.
 */

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

echo '<div class="wrap">';
printf( '<h1>%s</h1>', esc_html( get_admin_page_title() ) );

// Only pages under Settings show the saved notice and errors by themselves.
settings_errors();

if ( $is_passive ) {
	printf(
		'<div class="notice notice-warning inline"><p>%s</p></div>',
		/* translators: 1: the plugin name, SpamShield, 2: the older plugin's name, Spam Shield */
		esc_html( sprintf( __( 'The older %2$s plugin is still active, so %1$s is paused and checks nothing. Settings saved here take effect once it is deactivated.', 'spamshield-wp' ), SpamShield_WP\PLUGIN_NAME, SpamShield_WP\LEGACY_PLUGIN_NAME ) )
	);
}

echo '<nav class="nav-tab-wrapper">';

foreach ( $tabs as $spamshield_tab_slug => $spamshield_tab_label ) {
	printf(
		'<a href="%s" class="nav-tab%s"%s>%s</a>',
		esc_url( $tab_urls[ $spamshield_tab_slug ] ),
		$spamshield_tab_slug === $active_tab ? ' nav-tab-active' : '',
		$spamshield_tab_slug === $active_tab ? ' aria-current="page"' : '',
		esc_html( $spamshield_tab_label )
	);
}

echo '</nav>';

if ( '' !== $tab_intro ) {
	printf( '<p>%s</p>', esc_html( $tab_intro ) );
}

// Status tables: connection on General, visitor IP on Advanced.
$spamshield_status_tables = array(
	array( __( 'Status', 'spamshield-wp' ), $status_rows ),
	array( __( 'Visitor addresses', 'spamshield-wp' ), $ip_rows ),
);

foreach ( $spamshield_status_tables as $spamshield_status_table ) {
	if ( empty( $spamshield_status_table[1] ) ) {
		continue;
	}

	printf( '<h2>%s</h2>', esc_html( $spamshield_status_table[0] ) );
	echo '<table class="widefat striped spamshield-status-table" role="presentation"><tbody>';

	foreach ( $spamshield_status_table[1] as $spamshield_status_row ) {
		printf(
			'<tr><th scope="row">%s</th><td>%s%s</td></tr>',
			esc_html( $spamshield_status_row['label'] ),
			$spamshield_status_row['is_problem'] ? '<span class="dashicons dashicons-warning spamshield-status-problem" aria-hidden="true"></span> ' : '',
			esc_html( $spamshield_status_row['value'] )
		);
	}

	echo '</tbody></table>';
}

if ( ! empty( $status_rows ) ) {
	printf( '<form method="post" action="%s" class="spamshield-test-connection">', esc_url( admin_url( 'admin-post.php' ) ) );
	printf( '<input type="hidden" name="action" value="%s">', esc_attr( $test_action ) );
	wp_nonce_field( $test_action );
	submit_button( __( 'Test connection', 'spamshield-wp' ), 'secondary', 'submit', false );
	echo '</form>';
}

if ( is_array( $test_outcome ) && $test_outcome['is_success'] ) {
	$spamshield_quota       = is_array( $test_outcome['account']['quota'] ?? null ) ? $test_outcome['account']['quota'] : array();
	$spamshield_caller_site = $test_outcome['caller']['site'] ?? null;

	printf( '<div class="notice notice-success inline"><p><strong>%s</strong></p><ul class="spamshield-connection-details">', esc_html__( 'Connected.', 'spamshield-wp' ) );
	/* translators: %s is the SpamShield account's name */
	printf( '<li>%s</li>', esc_html( sprintf( __( 'Account: %s', 'spamshield-wp' ), (string) ( $test_outcome['account']['title'] ?? '' ) ) ) );

	if ( true === ( $spamshield_quota['isLimited'] ?? false ) ) {
		/* translators: 1: calls used today, 2: the daily allowance, 3: calls left */
		printf( '<li>%s</li>', esc_html( sprintf( __( 'Quota: %1$s of %2$s used today, %3$s left.', 'spamshield-wp' ), number_format_i18n( (int) ( $spamshield_quota['usedToday'] ?? 0 ) ), number_format_i18n( (int) ( $spamshield_quota['daily'] ?? 0 ) ), number_format_i18n( (int) ( $spamshield_quota['remaining'] ?? 0 ) ) ) ) );
	} else {
		printf( '<li>%s</li>', esc_html__( 'Quota: no daily limit.', 'spamshield-wp' ) );
	}

	if ( is_array( $spamshield_caller_site ) ) {
		/* translators: %s is a domain name */
		printf( '<li>%s</li>', esc_html( sprintf( __( 'This site is recognised as %s.', 'spamshield-wp' ), (string) ( $spamshield_caller_site['domain'] ?? '' ) ) ) );
	} else {
		/* translators: %s is a domain name */
		printf( '<li>%s</li>', esc_html( sprintf( __( 'This site (%s) is not attributed to a site in the account. Checks still work.', 'spamshield-wp' ), (string) ( $test_outcome['caller']['domain'] ?? '' ) ) ) );
	}

	echo '</ul></div>';
} elseif ( is_array( $test_outcome ) ) {
	printf(
		'<div class="notice notice-error inline"><p><strong>%s</strong> %s</p></div>',
		esc_html__( 'The connection test failed.', 'spamshield-wp' ),
		esc_html( (string) $test_outcome['explanation'] )
	);
} else {
	// No test has been run.
}

if ( ! empty( $sections ) ) {
	echo '<form method="post" action="options.php">';
	settings_fields( $settings_group );

	foreach ( $sections as $spamshield_section ) {
		printf( '<h2>%s</h2>', esc_html( $spamshield_section['title'] ) );

		if ( '' !== $spamshield_section['status'] ) {
			printf( '<p><strong>%s</strong></p>', esc_html( $spamshield_section['status'] ) );
		}

		if ( '' !== $spamshield_section['rules_in_force'] ) {
			printf(
				'<p>%s <a href="%s">%s</a></p>',
				esc_html( $spamshield_section['rules_in_force'] ),
				esc_url( $protection_url ),
				esc_html__( 'Change them on the Protection tab', 'spamshield-wp' )
			);
		}

		if ( '' !== $spamshield_section['description'] ) {
			printf( '<p>%s</p>', esc_html( $spamshield_section['description'] ) );
		}

		echo '<table class="form-table" role="presentation"><tbody>';

		foreach ( $spamshield_section['fields'] as $spamshield_field ) {
			require SPAMSHIELD_WP_PATH . 'views/settings-field.php';
		}

		echo '</tbody></table>';
	}

	submit_button();
	echo '</form>';
} elseif ( SpamShield_WP\SETTINGS_TAB_MODULES === $active_tab ) {
	/* translators: %s is the plugin name, SpamShield */
	printf( '<p>%s</p>', esc_html( sprintf( __( 'None of the plugins %s works with is installed.', 'spamshield-wp' ), SpamShield_WP\PLUGIN_NAME ) ) );
} else {
	// Nothing to configure on this tab.
}

// The field's delete button submits this through its form attribute; forms can't nest.
if ( $has_dead_key ) {
	printf( '<form id="spamshield-delete-stored-key" method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );
	printf( '<input type="hidden" name="action" value="%s">', esc_attr( $delete_action ) );
	wp_nonce_field( $delete_action );
	echo '</form>';
}

if ( ! empty( $missing_hosts ) ) {
	printf(
		'<details><summary>%s</summary><p>%s</p></details>',
		esc_html__( 'Not detected on this site', 'spamshield-wp' ),
		esc_html( implode( ', ', $missing_hosts ) )
	);
}

echo '</div>';
