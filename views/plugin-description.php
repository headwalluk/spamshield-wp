<?php
/**
 * Plugin Description Template
 *
 * Printed by Github_Updater in the "View details" panel, which allows only basic HTML.
 *
 * @package SpamShield_WP
 * @since 3.1.0
 */

namespace SpamShield_WP;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

$spamshield_docs_url = 'https://github.com/' . UPDATER_GITHUB_REPO . '/tree/main/docs';

printf(
	'<p>%s</p>',
	/* translators: %s is the plugin name, SpamShield */
	esc_html( sprintf( __( '%s checks contact-form messages, comments, forum posts and new accounts for spam, without a CAPTCHA. Each one is sent to the SpamShield API, and the plugin acts on the answer: spam is refused, and a message it is not sure about is still delivered, marked so you read it carefully.', 'spamshield-wp' ), PLUGIN_NAME ) )
);

printf( '<h4>%s</h4>', esc_html__( 'What it does', 'spamshield-wp' ) );

$spamshield_features = array(
	__( 'Works with Contact Form 7, GenerateBlocks Forms, Fluent Forms, Ninja Forms, Kadence Blocks, WPForms, Gravity Forms, Forminator, Elementor Pro, Beaver Builder, Spectra, Asgaros Forum, WordPress comments and account sign-ups.', 'spamshield-wp' ),
	__( 'Limits failed orders at the WooCommerce checkout, and can refuse checkouts from data centres, where card-testing bots run. This is off until you switch it on.', 'spamshield-wp' ),
	__( 'Adds site-wide rules for countries, alphabets and data centres, all off until you choose them.', 'spamshield-wp' ),
	__( 'Keeps a list of what it checked and why, so a genuine message refused by mistake can be found and answered.', 'spamshield-wp' ),
);

echo '<ul>';
foreach ( $spamshield_features as $spamshield_feature ) {
	printf( '<li>%s</li>', esc_html( $spamshield_feature ) );
}
echo '</ul>';

printf( '<h4>%s</h4>', esc_html__( 'Before you start', 'spamshield-wp' ) );

printf(
	'<p>%s</p>',
	esc_html__( 'You need a SpamShield API key, which starts with ss_. If the API cannot be reached, messages are delivered without being checked.', 'spamshield-wp' )
);

printf(
	'<p>%s</p>',
	esc_html__( 'What a visitor submits, and their IP address, is sent to the API to be checked. Mention this in your privacy policy.', 'spamshield-wp' )
);

printf( '<p><a href="%s">%s</a></p>', esc_url( $spamshield_docs_url ), esc_html__( 'Read the documentation', 'spamshield-wp' ) );
