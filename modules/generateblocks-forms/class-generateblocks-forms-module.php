<?php
/**
 * GenerateBlocks Forms Module
 *
 * @package SpamShield_WP
 * @since 0.4.0
 */

namespace SpamShield_WP\Modules;

use SpamShield_WP\Module;
use SpamShield_WP\Option_Schema;
use SpamShield_WP\Plugin;
use SpamShield_WP\Submission;
use SpamShield_WP\Verdict;

use function SpamShield_WP\build_direct_email_offer;
use function SpamShield_WP\get_country_name;
use function SpamShield_WP\get_neutral_subject_prefix;

use const SpamShield_WP\API_KIND_CONTACT_MESSAGE;
use const SpamShield_WP\DIRECT_EMAIL_RESPONSE_KEY;
use const SpamShield_WP\LOG_LEVEL_DEBUG;
use const SpamShield_WP\LOG_LEVEL_WARNING;
use const SpamShield_WP\MODULE_API_VERSION;
use const SpamShield_WP\PLUGIN_NAME;
use const SpamShield_WP\TRANSIENT_PREFIX;
use const SpamShield_WP\VERDICT_NEUTRAL;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * Checks GenerateBlocks Pro form submissions as contact-message.
 *
 * Hooked on generateblocks_form_validate_submission, which runs after GenerateBlocks' own
 * honeypot and Turnstile checks and before the submission is stored or any action runs, and
 * whose WP_Error carries a public message back to the visitor. Neutral messages are delivered
 * with a subject prefix (or refused, if the site says so). A refused message can offer a
 * mailto: link (assets/direct-email.js). Notification emails can carry the sender's details.
 *
 * @since 0.4.0
 */
class Generateblocks_Forms_Module extends Module {

	/**
	 * The first GenerateBlocks Pro release with the form hooks used here.
	 */
	private const MINIMUM_PRO_VERSION = '2.6.0';

	/**
	 * The REST route GenerateBlocks forms submit to.
	 */
	private const SUBMIT_ROUTE = '/generateblocks-pro/v1/forms/submit';

	/**
	 * HTML attribute, on a Form Field or its Form Field Control, that keeps the field out of the check.
	 */
	private const NOCHECK_ATTRIBUTE = 'data-spamshield-nocheck';

	/**
	 * Transient prefix for each form's no-check field names, keyed by form id and modified time.
	 */
	private const NOCHECK_TRANSIENT_PREFIX = TRANSIENT_PREFIX . 'gbf_nocheck2_';

	/**
	 * Field types sent as fields. URL fields are left out: a form that asks for a web address
	 * would otherwise be penalised for its links. Choice, hidden and file fields carry no free text.
	 */
	private const FIELD_TYPES = array( 'text', 'email', 'tel', 'number' );

	/**
	 * Opening attribute of the footer cell in GenerateBlocks' HTML notification email, where
	 * the sender rows are spliced in. Without it, the rows are appended as a table of their own.
	 */
	private const EMAIL_FOOTER_ANCHOR = 'bgcolor="#fafafa"';

	/**
	 * The verdict for this request's submission, or null before one is checked.
	 *
	 * @var Verdict|null
	 */
	private ?Verdict $current_verdict = null;

	/**
	 * Whether SpamShield refused this request's submission.
	 *
	 * @var bool
	 */
	private bool $is_refused_by_spamshield = false;

	/**
	 * The refused form's own Send To setting, for the direct-email fallback.
	 *
	 * @var string
	 */
	private string $form_email_to = '';

	/**
	 * Get the module id.
	 *
	 * @return string The id.
	 */
	public function get_id(): string {
		return 'generateblocks-forms';
	}

	/**
	 * Get the label.
	 *
	 * @return string The label.
	 */
	public function get_label(): string {
		return 'GenerateBlocks Forms';
	}

	/**
	 * Get the description.
	 *
	 * @return string The description.
	 */
	public function get_description(): string {
		return __( 'Checks every GenerateBlocks Pro form message before it is stored or sent. The visitor is told a refused message was not sent.', 'spamshield-wp' );
	}

	/**
	 * Get the module API version.
	 *
	 * @return int The version.
	 */
	public function get_api_version(): int {
		return MODULE_API_VERSION;
	}

	/**
	 * Check whether GenerateBlocks Pro is new enough, and its forms are switched on.
	 *
	 * @return bool True when they are.
	 */
	public function is_host_available(): bool {
		return defined( 'GENERATEBLOCKS_PRO_VERSION' )
			&& version_compare( (string) GENERATEBLOCKS_PRO_VERSION, self::MINIMUM_PRO_VERSION, '>=' )
			&& function_exists( 'generateblocks_pro_forms_enabled' )
			&& true === (bool) generateblocks_pro_forms_enabled()
			&& class_exists( 'GenerateBlocks_Pro_Form_Processor' );
	}

	/**
	 * Get the API kinds.
	 *
	 * @return array<int,string> The kinds.
	 */
	public function get_object_types(): array {
		return array( API_KIND_CONTACT_MESSAGE );
	}

	/**
	 * Get the option schema.
	 *
	 * @return array<string,array<string,mixed>> The schema.
	 */
	public function get_option_schema(): array {
		return array_merge(
			array( 'reject_neutral' => $this->get_reject_neutral_schema() ),
			$this->get_direct_email_schema( __( 'Leave empty to use the first address in the form\'s own Send To setting.', 'spamshield-wp' ) ),
			array(
				'sender_details' => array(
					'type'    => Option_Schema::TYPE_BOOL,
					'default' => false,
					'label'   => __( 'Add the sender\'s details to notification emails', 'spamshield-wp' ),
					/* translators: %s is the plugin name, SpamShield */
					'help'    => sprintf( __( 'Adds the sender\'s IP address, country and %s\'s verdict to the foot of the email you receive. The confirmation email to the visitor is never changed.', 'spamshield-wp' ), PLUGIN_NAME ),
				),
			)
		);
	}

	/**
	 * Get the legacy plugin's options for the import.
	 *
	 * @return array<string,string> Legacy option keys by option name.
	 */
	public function get_legacy_options(): array {
		return array(
			'enabled'              => 'spam_shield_enable_generateblocks_forms',
			'direct_email'         => 'spam_shield_enable_generateblocks_forms_direct',
			'direct_email_address' => 'spam_shield_generateblocks_forms_direct_email',
			'direct_email_subject' => 'spam_shield_generateblocks_forms_direct_subject',
			'sender_details'       => 'spam_shield_generateblocks_forms_sender_details',
		);
	}

	/**
	 * Add the GenerateBlocks hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'generateblocks_form_validate_submission', array( $this, 'filter_validate_submission' ), 10, 4 );
		add_filter( 'generateblocks_form_email_args', array( $this, 'filter_email_args' ), 20, 4 );
		add_filter( 'rest_post_dispatch', array( $this, 'filter_rest_post_dispatch' ), 10, 3 );
		add_action( 'wp_footer', array( $this, 'enqueue_scripts' ), 5 );
	}

	/**
	 * Check a submission, refusing it with a public message when SpamShield says so.
	 *
	 * @param mixed $sanitized_fields Fields keyed by name, each value, label and type; a WP_Error if already refused.
	 * @param mixed $form_id          The gblocks_form post id.
	 * @param mixed $form_settings    The form's config.
	 * @param mixed $context          Request context: form_id, post_id, page_url.
	 * @return mixed The fields, or a WP_Error refusing the submission.
	 */
	public function filter_validate_submission( mixed $sanitized_fields, mixed $form_id, mixed $form_settings, mixed $context ): mixed {
		if ( ! is_array( $sanitized_fields ) || ! is_numeric( $form_id ) ) {
			return $sanitized_fields;
		}

		$this->current_verdict = $this->check( $this->build_submission( $sanitized_fields, (int) $form_id ) );
		$is_refused            = $this->current_verdict->is_spam() || ( $this->current_verdict->is_neutral() && true === $this->get_option( 'reject_neutral' ) );
		$validated_fields      = $sanitized_fields;

		if ( $is_refused ) {
			$refused_message  = __( 'Sorry, our spam filter stopped your message, so it was not sent.', 'spamshield-wp' );
			$validated_fields = new \WP_Error( 'spamshield_spam', $refused_message, array( 'public_message' => $refused_message ) );

			$this->is_refused_by_spamshield = true;
			$this->form_email_to            = is_array( $form_settings ) && is_string( $form_settings['emailTo'] ?? null ) ? $form_settings['emailTo'] : '';
			$this->log_block( $this->current_verdict, array( 'form' => (int) $form_id ) );
		}

		return $validated_fields;
	}

	/**
	 * Prefix a neutral message's subject, and add the sender's details, in the site's own notification.
	 *
	 * @param mixed $email_args       to, subject, body and headers.
	 * @param mixed $sanitized_fields The fields.
	 * @param mixed $form_settings    The form's config.
	 * @param mixed $context          Request context.
	 * @return mixed The email arguments.
	 */
	public function filter_email_args( mixed $email_args, mixed $sanitized_fields, mixed $form_settings, mixed $context ): mixed {
		$subject_prefix = get_neutral_subject_prefix();
		$is_neutral     = $this->current_verdict instanceof Verdict && VERDICT_NEUTRAL === $this->current_verdict->get_verdict();

		if ( is_array( $email_args ) && $is_neutral && '' !== $subject_prefix && is_string( $email_args['subject'] ?? null ) ) {
			$email_args['subject'] = $subject_prefix . ' ' . $email_args['subject'];
		}

		if ( is_array( $email_args ) && is_string( $email_args['body'] ?? null ) && true === $this->get_option( 'sender_details' ) ) {
			$email_args['body'] = $this->add_sender_details( $email_args['body'], self::is_html_email( $email_args ) );
		}

		return $email_args;
	}

	/**
	 * Add the direct-email offer to GenerateBlocks' response for a message SpamShield refused.
	 *
	 * GenerateBlocks builds its error payload with no filter of its own, so the key is added to
	 * the dispatched response. Its form script passes the payload to gb-form:error listeners.
	 *
	 * @param mixed $response The REST response.
	 * @param mixed $server   The REST server.
	 * @param mixed $request  The REST request.
	 * @return mixed The response.
	 */
	public function filter_rest_post_dispatch( mixed $response, mixed $server, mixed $request ): mixed {
		$is_offered = $this->is_refused_by_spamshield
			&& $request instanceof \WP_REST_Request
			&& self::SUBMIT_ROUTE === $request->get_route()
			&& $response instanceof \WP_REST_Response
			&& is_array( $response->get_data() )
			&& true === $this->get_option( 'direct_email' );
		$address    = $is_offered ? $this->get_direct_email_address() : '';

		if ( $is_offered && '' === $address ) {
			$this->log( LOG_LEVEL_WARNING, 'Direct email is on, but there is no address to offer: set one, or a valid Send To on the form.' );
		} elseif ( '' !== $address ) {
			$response_data                              = $response->get_data();
			$response_data[ DIRECT_EMAIL_RESPONSE_KEY ] = build_direct_email_offer( $address, (string) $this->get_option( 'direct_email_subject' ) );
			$response->set_data( $response_data );
		} else {
			// Not refused by SpamShield, or the offer is off.
		}

		return $response;
	}

	/**
	 * Enqueue the direct-email script when a form rendered on this page and the offer is on.
	 *
	 * GenerateBlocks enqueues its form script while rendering the block, after
	 * wp_enqueue_scripts, so this runs on wp_footer ahead of the footer scripts.
	 */
	public function enqueue_scripts(): void {
		if ( wp_script_is( 'generateblocks-form', 'enqueued' ) && true === $this->get_option( 'direct_email' ) ) {
			wp_enqueue_script( 'spamshield-gb-forms-direct-email', $this->get_url( 'assets/direct-email.js' ), array( 'generateblocks-form' ), $this->get_version(), true );
		}
	}

	/**
	 * Get the address to offer: the setting, else the first valid address in the form's Send To.
	 *
	 * @return string The address, or an empty string when there is none.
	 */
	private function get_direct_email_address(): string {
		$address         = (string) $this->get_option( 'direct_email_address' );
		$valid_addresses = array_values( array_filter( array_map( 'trim', explode( ',', $this->form_email_to ) ), 'is_email' ) );

		return '' !== $address ? $address : ( $valid_addresses[0] ?? '' );
	}

	/**
	 * Map GenerateBlocks' sanitised fields onto a contact-message Submission.
	 *
	 * Textareas make the body; the first email field is the author's email; the first text
	 * field named like name or subject fills those; other text, email, tel and number fields
	 * go in fields. With no textarea, those values become the body.
	 *
	 * @param array<string,mixed> $sanitized_fields Fields keyed by name: value, label, type.
	 * @param int                 $form_id          The form.
	 * @return Submission The submission.
	 */
	private function build_submission( array $sanitized_fields, int $form_id ): Submission {
		$excluded_names = $this->get_nocheck_field_names( $form_id );
		$author         = array();
		$content        = array();
		$fields         = array();
		$body_parts     = array();
		$fallback_parts = array();

		foreach ( $sanitized_fields as $field_name => $field_entry ) {
			$field_name  = (string) $field_name;
			$field_type  = is_array( $field_entry ) && is_string( $field_entry['type'] ?? null ) ? $field_entry['type'] : '';
			$field_value = is_array( $field_entry ) && is_scalar( $field_entry['value'] ?? null ) ? trim( (string) $field_entry['value'] ) : '';

			if ( '' === $field_value || in_array( $field_name, $excluded_names, true ) ) {
				continue;
			}

			if ( in_array( $field_type, self::FIELD_TYPES, true ) ) {
				$fallback_parts[] = $field_value;
			}

			if ( 'textarea' === $field_type ) {
				$body_parts[] = $field_value;
			} elseif ( 'email' === $field_type && ! isset( $author['email'] ) ) {
				$author['email'] = $field_value;
			} elseif ( 'text' === $field_type && ! isset( $author['name'] ) && str_contains( $field_name, 'name' ) ) {
				$author['name'] = $field_value;
			} elseif ( 'text' === $field_type && ! isset( $content['subject'] ) && str_contains( $field_name, 'subject' ) ) {
				$content['subject'] = $field_value;
			} elseif ( in_array( $field_type, self::FIELD_TYPES, true ) ) {
				$fields[ $field_name ] = $field_value;
			} else {
				// URL, choice, hidden and file fields are not sent.
			}
		}

		$content['body'] = implode( "\n\n", $body_parts );

		// The API scores an empty body as malformed (content.sanity), so a form with no message
		// field sends its text values as the body instead.
		if ( '' === $content['body'] ) {
			$content['body'] = implode( ' ', $fallback_parts );
			$fields          = array();
			$this->log( LOG_LEVEL_DEBUG, sprintf( 'Form %d has no message field; its text values are sent as the body.', $form_id ) );
		}

		return new Submission(
			object_type: API_KIND_CONTACT_MESSAGE,
			reference: sprintf( 'gb-%d-%s', $form_id, strtolower( wp_generate_password( 12, false ) ) ),
			author: $author,
			content: $content,
			fields: $fields,
			user_id: get_current_user_id()
		);
	}

	/**
	 * Get the names of fields the form marks with data-spamshield-nocheck, cached per form version.
	 *
	 * The submission carries only value, label and type per field, so the marker is read from
	 * the form's blocks. The cache key includes the form's modified time, so an edit applies at once.
	 *
	 * @param int $form_id The form.
	 * @return array<int,string> The field names.
	 */
	private function get_nocheck_field_names( int $form_id ): array {
		$form_post      = get_post( $form_id );
		$excluded_names = array();

		if ( ! $form_post instanceof \WP_Post ) {
			$this->log( LOG_LEVEL_WARNING, sprintf( 'Form %d not found; no fields excluded from the check.', $form_id ) );
		} else {
			$transient_name = self::NOCHECK_TRANSIENT_PREFIX . $form_id . '_' . md5( (string) $form_post->post_modified_gmt );
			$cached_names   = get_transient( $transient_name );

			if ( is_array( $cached_names ) ) {
				$excluded_names = $cached_names;
			} else {
				$excluded_names = array_values( array_unique( self::find_nocheck_field_names( parse_blocks( $form_post->post_content ) ) ) );
				set_transient( $transient_name, $excluded_names, WEEK_IN_SECONDS );
			}
		}

		return $excluded_names;
	}

	/**
	 * Find the no-check field names in a list of blocks, recursively.
	 *
	 * @param array<int,mixed> $blocks Parsed blocks.
	 * @return array<int,string> The field names.
	 */
	private static function find_nocheck_field_names( array $blocks ): array {
		$excluded_names = array();

		foreach ( $blocks as $block ) {
			// The field name is sanitize_key()'d, as GenerateBlocks Pro keys submitted fields.
			$block_name   = is_array( $block ) ? (string) ( $block['blockName'] ?? '' ) : '';
			$block_attrs  = is_array( $block ) && is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			$inner_blocks = is_array( $block ) && is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
			$field_name   = is_string( $block_attrs['fieldName'] ?? null ) ? sanitize_key( $block_attrs['fieldName'] ) : '';

			if ( 'generateblocks-pro/form-field' !== $block_name ) {
				$excluded_names = array_merge( $excluded_names, self::find_nocheck_field_names( $inner_blocks ) );
			} elseif ( '' !== $field_name && ( self::is_nocheck_marked( $block_attrs ) || self::has_marked_control( $inner_blocks ) ) ) {
				$excluded_names[] = $field_name;
			} else {
				// A field without the marker is checked.
			}
		}

		return $excluded_names;
	}

	/**
	 * Check whether any Form Field Control below a field carries the marker.
	 *
	 * @param array<int,mixed> $blocks The field's inner blocks.
	 * @return bool True when one does.
	 */
	private static function has_marked_control( array $blocks ): bool {
		$is_marked = false;

		foreach ( $blocks as $block ) {
			$block_attrs  = is_array( $block ) && is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			$inner_blocks = is_array( $block ) && is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
			$is_control   = is_array( $block ) && 'generateblocks-pro/form-field-control' === ( $block['blockName'] ?? '' );
			$is_marked    = ( $is_control && self::is_nocheck_marked( $block_attrs ) ) || self::has_marked_control( $inner_blocks );

			if ( $is_marked ) {
				break;
			}
		}

		return $is_marked;
	}

	/**
	 * Check a block's HTML attributes for the marker. Present is on; "false" or "0" is off.
	 *
	 * @param array<string,mixed> $block_attrs The block's attributes.
	 * @return bool True when marked.
	 */
	private static function is_nocheck_marked( array $block_attrs ): bool {
		$html_attributes = is_array( $block_attrs['htmlAttributes'] ?? null ) ? $block_attrs['htmlAttributes'] : array();
		$marker_value    = array_key_exists( self::NOCHECK_ATTRIBUTE, $html_attributes ) ? strtolower( trim( (string) $html_attributes[ self::NOCHECK_ATTRIBUTE ] ) ) : null;

		return null !== $marker_value && ! in_array( $marker_value, array( 'false', '0' ), true );
	}

	/**
	 * Add the sender's details to a notification body: rows in the HTML footer, or lines of text.
	 *
	 * @param string $email_body The body.
	 * @param bool   $is_html    Whether the email is HTML.
	 * @return string The body.
	 */
	private function add_sender_details( string $email_body, bool $is_html ): string {
		$verdict        = $this->current_verdict;
		$country_code   = $verdict instanceof Verdict ? $verdict->get_client_field( 'country' ) : '';
		$sender_ip      = $verdict instanceof Verdict && '' !== $verdict->get_client_field( 'ip' ) ? $verdict->get_client_field( 'ip' ) : (string) Plugin::instance()->get_visitor_ip()->get_ip();
		$detail_rows    = array_filter(
			array(
				_x( 'Sender IP', 'email footer label; the sender\'s IP address', 'spamshield-wp' ) => $sender_ip,
				/* translators: 1: country name, 2: two-letter country code */
				_x( 'Country', 'email footer label; the sender\'s country', 'spamshield-wp' ) => '' !== $country_code ? sprintf( __( '%1$s (%2$s)', 'spamshield-wp' ), get_country_name( $country_code ), $country_code ) : '',
				_x( 'Continent', 'email footer label; the sender\'s continent', 'spamshield-wp' ) => $verdict instanceof Verdict ? $verdict->get_client_field( 'continentName' ) : '',
				PLUGIN_NAME => $verdict instanceof Verdict ? $verdict->get_verdict() : '',
			)
		);
		$updated_body   = $email_body;
		$anchor_offset  = strpos( $email_body, self::EMAIL_FOOTER_ANCHOR );
		$closing_offset = false === $anchor_offset ? false : strpos( $email_body, '</table>', $anchor_offset );

		if ( empty( $detail_rows ) ) {
			// Nothing known about the sender.
		} elseif ( ! $is_html ) {
			foreach ( $detail_rows as $row_label => $row_value ) {
				$updated_body .= sprintf( "\n%s: %s", mb_strtoupper( $row_label ), $row_value );
			}
		} elseif ( false === $closing_offset ) {
			$this->log( LOG_LEVEL_WARNING, 'The notification email has no footer table to add the sender details to; appended instead.' );
			$updated_body .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">' . self::build_detail_rows_html( $detail_rows ) . '</table>';
		} else {
			$updated_body = substr_replace( $email_body, self::build_detail_rows_html( $detail_rows ), $closing_offset, 0 );
		}

		return $updated_body;
	}

	/**
	 * Render the sender rows in GenerateBlocks' own footer markup.
	 *
	 * @param array<string,string> $detail_rows Values keyed by label.
	 * @return string The rows.
	 */
	private static function build_detail_rows_html( array $detail_rows ): string {
		$rows_html = '';

		foreach ( $detail_rows as $row_label => $row_value ) {
			$rows_html .= sprintf(
				'<tr><td valign="top" style="color:#767676;font-family:Arial,sans-serif;font-size:12px;line-height:1.5;padding:3px 14px 3px 0;">%s</td><td valign="top" style="color:#444444;font-family:Arial,sans-serif;font-size:13px;line-height:1.5;padding:3px 0;">%s</td></tr>',
				esc_html( mb_strtoupper( $row_label ) ),
				esc_html( $row_value )
			);
		}

		return $rows_html;
	}

	/**
	 * Check whether GenerateBlocks is sending the notification as HTML, from its Content-Type header.
	 *
	 * @param array<string,mixed> $email_args The email arguments.
	 * @return bool True for HTML.
	 */
	private static function is_html_email( array $email_args ): bool {
		$email_headers = is_array( $email_args['headers'] ?? null ) ? $email_args['headers'] : array();

		return ! empty( array_filter( $email_headers, fn( $email_header ) => is_string( $email_header ) && false !== stripos( $email_header, 'text/html' ) ) );
	}
}
