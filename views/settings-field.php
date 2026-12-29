<?php
/**
 * Settings Field Template: one form-table row.
 *
 * @package SpamShield_WP
 * @since 0.3.0
 *
 * Variables available in this template:
 * @var array<string,mixed> $spamshield_field The field, set by the settings page loop: key,
 *                                            type, label, help, placeholder, choices, min, max,
 *                                            depends_on, display, value_note, value,
 *                                            is_readonly, readonly_note, key_state.
 */

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

$spamshield_field_id   = 'spamshield-field-' . sanitize_html_class( $spamshield_field['key'] );
$spamshield_depends_on = '' !== $spamshield_field['depends_on'] ? sprintf( ' data-spamshield-depends-on="%s"', esc_attr( $spamshield_field['depends_on'] ) ) : '';
$spamshield_help       = '' !== $spamshield_field['help'] ? sprintf( '<p class="description">%s</p>', esc_html( $spamshield_field['help'] ) ) : '';

if ( '' !== $spamshield_field['value_note'] ) {
	$spamshield_help = sprintf( '<p><strong>%s</strong></p>', esc_html( $spamshield_field['value_note'] ) ) . $spamshield_help;
}

if ( $spamshield_field['is_readonly'] ) {
	$spamshield_help .= sprintf( '<p class="description"><strong>%s</strong></p>', esc_html( $spamshield_field['readonly_note'] ) );
}

printf( '<tr%s>', $spamshield_depends_on ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from esc_attr() above.

if ( SpamShield_WP\Option_Schema::TYPE_BOOL === $spamshield_field['type'] ) {
	printf( '<th scope="row">%s</th><td>', esc_html( $spamshield_field['label'] ) );
	printf(
		'<label for="%s"><input type="checkbox" name="%s" id="%s" value="1"%s%s> %s</label>',
		esc_attr( $spamshield_field_id ),
		esc_attr( $spamshield_field['key'] ),
		esc_attr( $spamshield_field_id ),
		checked( true, (bool) $spamshield_field['value'], false ),
		disabled( $spamshield_field['is_readonly'], true, false ),
		esc_html( $spamshield_field['label'] )
	);
} elseif ( SpamShield_WP\Option_Schema::TYPE_TEXT === $spamshield_field['type'] ) {
	printf( '<th scope="row"><label for="%s">%s</label></th><td>', esc_attr( $spamshield_field_id ), esc_html( $spamshield_field['label'] ) );
	printf(
		'<textarea name="%s" id="%s" rows="4" class="large-text code" placeholder="%s"%s>%s</textarea>',
		esc_attr( $spamshield_field['key'] ),
		esc_attr( $spamshield_field_id ),
		esc_attr( $spamshield_field['placeholder'] ),
		disabled( $spamshield_field['is_readonly'], true, false ),
		esc_textarea( (string) $spamshield_field['value'] )
	);
} elseif ( SpamShield_WP\Option_Schema::TYPE_ENUM === $spamshield_field['type'] && 'radio' === $spamshield_field['display'] ) {
	printf( '<th scope="row">%s</th><td><fieldset><legend class="screen-reader-text">%s</legend>', esc_html( $spamshield_field['label'] ), esc_html( $spamshield_field['label'] ) );

	foreach ( $spamshield_field['choices'] as $spamshield_choice_value => $spamshield_choice_label ) {
		printf(
			'<label><input type="radio" name="%s" value="%s"%s%s> %s</label><br>',
			esc_attr( $spamshield_field['key'] ),
			esc_attr( (string) $spamshield_choice_value ),
			checked( (string) $spamshield_field['value'], (string) $spamshield_choice_value, false ),
			disabled( $spamshield_field['is_readonly'], true, false ),
			esc_html( (string) $spamshield_choice_label )
		);
	}

	echo '</fieldset>';
} elseif ( SpamShield_WP\Option_Schema::TYPE_ENUM === $spamshield_field['type'] ) {
	printf( '<th scope="row"><label for="%s">%s</label></th><td>', esc_attr( $spamshield_field_id ), esc_html( $spamshield_field['label'] ) );
	printf( '<select name="%s" id="%s"%s>', esc_attr( $spamshield_field['key'] ), esc_attr( $spamshield_field_id ), disabled( $spamshield_field['is_readonly'], true, false ) );

	foreach ( $spamshield_field['choices'] as $spamshield_choice_value => $spamshield_choice_label ) {
		printf( '<option value="%s"%s>%s</option>', esc_attr( (string) $spamshield_choice_value ), selected( (string) $spamshield_field['value'], (string) $spamshield_choice_value, false ), esc_html( (string) $spamshield_choice_label ) );
	}

	echo '</select>';
} elseif ( SpamShield_WP\Option_Schema::TYPE_INT === $spamshield_field['type'] ) {
	printf( '<th scope="row"><label for="%s">%s</label></th><td>', esc_attr( $spamshield_field_id ), esc_html( $spamshield_field['label'] ) );
	printf(
		'<input type="number" name="%s" id="%s" value="%s" class="small-text"%s%s%s>',
		esc_attr( $spamshield_field['key'] ),
		esc_attr( $spamshield_field_id ),
		esc_attr( (string) $spamshield_field['value'] ),
		null === $spamshield_field['min'] ? '' : sprintf( ' min="%d"', (int) $spamshield_field['min'] ),
		null === $spamshield_field['max'] ? '' : sprintf( ' max="%d"', (int) $spamshield_field['max'] ),
		disabled( $spamshield_field['is_readonly'], true, false )
	);
} elseif ( 'secret' === $spamshield_field['display'] && ! $spamshield_field['is_readonly'] ) {
	// Never prefilled: the stored value stays on the server, and empty keeps it.
	printf( '<th scope="row"><label for="%s">%s</label></th><td>', esc_attr( $spamshield_field_id ), esc_html( $spamshield_field['label'] ) );
	printf(
		'<input type="password" name="%s" id="%s" value="" class="regular-text code" placeholder="%s" autocomplete="new-password" spellcheck="false" data-spamshield-api-key-pattern="%s">',
		esc_attr( $spamshield_field['key'] ),
		esc_attr( $spamshield_field_id ),
		esc_attr( $spamshield_field['placeholder'] ),
		esc_attr( trim( SpamShield_WP\API_KEY_PATTERN, '/' ) )
	);
} else {
	printf( '<th scope="row"><label for="%s">%s</label></th><td>', esc_attr( $spamshield_field_id ), esc_html( $spamshield_field['label'] ) );
	printf(
		'<input type="%s" name="%s" id="%s" value="%s" class="regular-text" placeholder="%s"%s>',
		esc_attr( SpamShield_WP\Option_Schema::TYPE_EMAIL === $spamshield_field['type'] ? 'email' : 'text' ),
		esc_attr( $spamshield_field['key'] ),
		esc_attr( $spamshield_field_id ),
		esc_attr( (string) $spamshield_field['value'] ),
		esc_attr( $spamshield_field['placeholder'] ),
		disabled( $spamshield_field['is_readonly'], true, false )
	);
}

echo $spamshield_help; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from esc_html() above.

if ( SpamShield_WP\Settings_Page::API_KEY_STATE_STORED === $spamshield_field['key_state'] ) {
	printf(
		'<div class="spamshield-key-note"><p><span class="dashicons dashicons-info" aria-hidden="true"></span> %s</p><p>%s</p><pre class="spamshield-key-snippet"><code>%s</code></pre></div>',
		esc_html__( 'This key is stored in the WordPress database. That works, but wp-config.php is a more robust place for it: every copy and backup of the database carries the key with it, so a staging site copied from this one would use it too.', 'spamshield-wp' ),
		/* translators: %s is the plugin name, SpamShield */
		esc_html( sprintf( __( 'To move it, create a new key in your %s account and add it to wp-config.php like this. This page then offers to delete the stored key.', 'spamshield-wp' ), SpamShield_WP\PLUGIN_NAME ) ),
		esc_html( sprintf( "define( '%s', 'ss_…' );", SpamShield_WP\CONFIG_API_KEY ) )
	);
} elseif ( SpamShield_WP\Settings_Page::API_KEY_STATE_BOTH === $spamshield_field['key_state'] ) {
	printf(
		'<div class="spamshield-key-note is-warning"><p><span class="dashicons dashicons-warning" aria-hidden="true"></span> %s</p><p><button type="submit" form="spamshield-delete-stored-key" class="button">%s</button></p></div>',
		/* translators: %s is the name of a wp-config.php constant */
		esc_html( sprintf( __( 'A key is also stored in the WordPress database, but %s in wp-config.php is the one in use. The stored key can, and should, be deleted: it stays in every copy and backup of the database.', 'spamshield-wp' ), SpamShield_WP\CONFIG_API_KEY ) ),
		esc_html__( 'Delete the stored key', 'spamshield-wp' )
	);
} else {
	// No key, or the constant alone: the field and its help say enough.
}

if ( 'secret' === $spamshield_field['display'] && ! $spamshield_field['is_readonly'] ) {
	// Filled and shown by settings.js once the field holds a whole ss_ key.
	printf(
		'<div class="spamshield-key-note" data-spamshield-key-offer="%s" hidden><p><span class="dashicons dashicons-info" aria-hidden="true"></span> %s</p><p>%s</p><pre class="spamshield-key-snippet"><code></code></pre><p><button type="button" class="button" data-spamshield-copy data-spamshield-copied-label="%s">%s</button></p></div>',
		esc_attr( SpamShield_WP\CONFIG_API_KEY ),
		/* translators: %s is the plugin name, SpamShield */
		esc_html( sprintf( __( 'You can save the key here now, and %s will use it. wp-config.php is a more robust place for it, though: every copy and backup of the database carries a stored key with it.', 'spamshield-wp' ), SpamShield_WP\PLUGIN_NAME ) ),
		esc_html__( 'To use wp-config.php instead, add this line to it, above the line that says "That\'s all, stop editing!", and leave this field empty. If you save the key here, you can still move it later, but you will need to create a new key to do so.', 'spamshield-wp' ),
		esc_attr_x( 'Copied', 'button label; text was copied to the clipboard', 'spamshield-wp' ),
		esc_html_x( 'Copy', 'verb; button label', 'spamshield-wp' )
	);
}

echo '</td></tr>';
