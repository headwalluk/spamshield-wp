<?php
/**
 * Contact Form 7 Module
 *
 * @package SpamShield_WP
 * @since 0.3.0
 */

namespace SpamShield_WP\Modules;

use SpamShield_WP\Module;
use SpamShield_WP\Plugin;
use SpamShield_WP\Submission;
use SpamShield_WP\Verdict;

use function SpamShield_WP\build_direct_email_offer;
use function SpamShield_WP\get_neutral_subject_prefix;

use const SpamShield_WP\API_KIND_CONTACT_MESSAGE;
use const SpamShield_WP\DIRECT_EMAIL_RESPONSE_KEY;
use const SpamShield_WP\LOG_LEVEL_DEBUG;
use const SpamShield_WP\LOG_LEVEL_WARNING;
use const SpamShield_WP\MODULE_API_VERSION;
use const SpamShield_WP\VERDICT_NEUTRAL;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * Checks Contact Form 7 submissions as contact-message.
 *
 * Spam is rejected through CF7's own spam status; neutral is delivered with a subject prefix
 * (or rejected, if the site says so); every message's verdict is available as mail tags. A
 * message SpamShield refused can offer the visitor a mailto: link instead (assets/direct-email.js).
 *
 * @since 0.3.0
 */
class Contact_Form_7_Module extends Module {

	/**
	 * Mail tags this module answers, mapped to what they print. _remote_country* are the legacy plugin's.
	 */
	private const MAIL_TAGS = array(
		'_spamshield_verdict'           => 'verdict',
		'_spamshield_score'             => 'score',
		'_spamshield_reasons'           => 'reasons',
		'_spamshield_classification_id' => 'classification_id',
		'_spamshield_country_code'      => 'country',
		'_spamshield_country'           => 'countryName',
		'_remote_country_code'          => 'country',
		'_remote_country'               => 'countryName',
		'_remote_continent'             => 'continentName',
	);

	/**
	 * Form-tag option that keeps a field out of the check: [text your-field spamshield:nocheck].
	 */
	private const NOCHECK_OPTION = 'spamshield:nocheck';

	/**
	 * CF7 base types sent as fields. Choice, file and hidden fields are left out.
	 */
	private const FIELD_BASE_TYPES = array( 'text', 'email', 'tel', 'number', 'url' );


	/**
	 * The verdict for this request's submission, or null before one is checked.
	 *
	 * @var Verdict|null
	 */
	private ?Verdict $current_verdict = null;

	/**
	 * Whether SpamShield (not CF7 or another plugin) refused this request's submission.
	 *
	 * @var bool
	 */
	private bool $is_refused_by_spamshield = false;

	/**
	 * Get the module id.
	 *
	 * @return string The id.
	 */
	public function get_id(): string {
		return 'contact-form-7';
	}

	/**
	 * Get the label.
	 *
	 * @return string The label.
	 */
	public function get_label(): string {
		return 'Contact Form 7';
	}

	/**
	 * Get the description.
	 *
	 * @return string The description.
	 */
	public function get_description(): string {
		return __( 'Checks every Contact Form 7 message before it is sent. Spam is refused with the form\'s own spam message.', 'spamshield-wp' );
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
	 * Check whether Contact Form 7 is loaded.
	 *
	 * @return bool True when it is.
	 */
	public function is_host_available(): bool {
		return defined( 'WPCF7_VERSION' ) && class_exists( 'WPCF7_Submission' );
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
			$this->get_direct_email_schema( __( 'Leave empty to use the first address in the form\'s own To field (on its Mail tab).', 'spamshield-wp' ) )
		);
	}

	/**
	 * Get the legacy plugin's options for the import.
	 *
	 * @return array<string,string> Legacy option keys by option name.
	 */
	public function get_legacy_options(): array {
		return array(
			'enabled'              => 'spam_shield_enable_cf7',
			'direct_email'         => 'spam_shield_enable_cf7_direct',
			'direct_email_address' => 'spam_shield_cf7_direct_email',
			'direct_email_subject' => 'spam_shield_cf7_direct_subject',
		);
	}

	/**
	 * Add the CF7 hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'wpcf7_spam', array( $this, 'filter_spam' ), 20, 2 );
		add_filter( 'wpcf7_mail_components', array( $this, 'filter_mail_components' ), 20, 3 );
		add_filter( 'wpcf7_special_mail_tags', array( $this, 'filter_special_mail_tags' ), 20, 4 );
		add_filter( 'wpcf7_remote_ip_addr', array( $this, 'filter_remote_ip_addr' ) );
		add_filter( 'wpcf7_feedback_response', array( $this, 'filter_feedback_response' ), 20, 2 );
		add_action( 'wpcf7_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
	}

	/**
	 * Check a submission CF7 hasn't already marked as spam, and mark it when SpamShield says so.
	 *
	 * @param mixed $is_spam    Whether CF7 or another plugin already found spam.
	 * @param mixed $submission The WPCF7_Submission.
	 * @return mixed True to mark it spam; the incoming value otherwise.
	 */
	public function filter_spam( mixed $is_spam, mixed $submission ): mixed {
		$contact_form = $submission instanceof \WPCF7_Submission ? $submission->get_contact_form() : null;

		if ( true === $is_spam || ! $contact_form instanceof \WPCF7_ContactForm ) {
			return $is_spam;
		}

		$this->current_verdict = $this->check( $this->build_submission( $submission, $contact_form ) );
		$is_refused            = $this->current_verdict->is_spam() || ( $this->current_verdict->is_neutral() && true === $this->get_option( 'reject_neutral' ) );

		if ( $is_refused ) {
			$submission->add_spam_log(
				array(
					'agent'  => 'spamshield',
					'reason' => self::summarise_reasons( $this->current_verdict ),
				)
			);

			$this->log_block( $this->current_verdict, array( 'form' => $contact_form->id() ) );
		}

		$this->is_refused_by_spamshield = $is_refused;

		return $is_refused ? true : $is_spam;
	}

	/**
	 * Add the direct-email offer to CF7's response for a message SpamShield refused.
	 *
	 * @param mixed $response CF7's REST response: status, message and so on.
	 * @param mixed $result   The submission result.
	 * @return mixed The response.
	 */
	public function filter_feedback_response( mixed $response, mixed $result ): mixed {
		$submission   = \WPCF7_Submission::get_instance();
		$contact_form = $submission instanceof \WPCF7_Submission ? $submission->get_contact_form() : null;
		$is_offered   = $this->is_refused_by_spamshield && true === $this->get_option( 'direct_email' ) && is_array( $response ) && 'spam' === ( $response['status'] ?? null );
		$address      = $is_offered && $contact_form instanceof \WPCF7_ContactForm ? $this->get_direct_email_address( $contact_form ) : '';

		if ( $is_offered && '' === $address ) {
			$this->log( LOG_LEVEL_WARNING, 'Direct email is on, but there is no address to offer: set one, or a valid To on the form.' );
		} elseif ( '' !== $address ) {
			$response[ DIRECT_EMAIL_RESPONSE_KEY ] = build_direct_email_offer( $address, (string) $this->get_option( 'direct_email_subject' ) );
		} else {
			// Not refused by SpamShield, or the offer is off.
		}

		return $response;
	}

	/**
	 * Enqueue the direct-email script wherever CF7 enqueues its own, while the offer is on.
	 */
	public function enqueue_scripts(): void {
		if ( true === $this->get_option( 'direct_email' ) ) {
			wp_enqueue_script( 'spamshield-cf7-direct-email', $this->get_url( 'assets/direct-email.js' ), array(), $this->get_version(), true );
		}
	}

	/**
	 * Prefix the subject of the site's own notification (not the autoresponder) for a neutral message.
	 *
	 * @param mixed $components   Mail components: subject, sender, body and so on.
	 * @param mixed $contact_form The form.
	 * @param mixed $mail         The WPCF7_Mail being composed.
	 * @return mixed The components.
	 */
	public function filter_mail_components( mixed $components, mixed $contact_form, mixed $mail ): mixed {
		$subject_prefix = get_neutral_subject_prefix();
		$is_neutral     = $this->current_verdict instanceof Verdict && VERDICT_NEUTRAL === $this->current_verdict->get_verdict();

		if ( $is_neutral && '' !== $subject_prefix && is_array( $components ) && is_string( $components['subject'] ?? null ) && $mail instanceof \WPCF7_Mail && 'mail' === $mail->name() ) {
			$components['subject'] = $subject_prefix . ' ' . $components['subject'];
		}

		return $components;
	}

	/**
	 * Answer the SpamShield mail tags, and the legacy plugin's country tags.
	 *
	 * @param mixed $output   The value so far; null when no callback has answered.
	 * @param mixed $tag_name The tag name, e.g. _spamshield_verdict.
	 * @param mixed $is_html  Whether the mail is HTML.
	 * @param mixed $mail_tag The WPCF7_MailTag.
	 * @return mixed The value.
	 */
	public function filter_special_mail_tags( mixed $output, mixed $tag_name, mixed $is_html = false, mixed $mail_tag = null ): mixed {
		if ( ! is_string( $tag_name ) || ! isset( self::MAIL_TAGS[ $tag_name ] ) ) {
			return $output;
		}

		$tag_value = '';
		$verdict   = $this->current_verdict;
		$tag_field = self::MAIL_TAGS[ $tag_name ];

		if ( ! $verdict instanceof Verdict ) {
			// Not checked: the tag prints empty rather than as itself.
		} elseif ( 'verdict' === $tag_field ) {
			$tag_value = $verdict->get_verdict();
		} elseif ( 'score' === $tag_field ) {
			$tag_value = null === $verdict->get_score() ? '' : (string) $verdict->get_score();
		} elseif ( 'reasons' === $tag_field ) {
			$tag_value = self::summarise_reasons( $verdict );
		} elseif ( 'classification_id' === $tag_field ) {
			$tag_value = (string) $verdict->get_classification_id();
		} else {
			$tag_value = $verdict->get_client_field( $tag_field );
		}

		return true === $is_html ? esc_html( $tag_value ) : $tag_value;
	}

	/**
	 * Give CF7 the resolved visitor IP for its own records and [_remote_ip].
	 *
	 * @param mixed $ip_address CF7's address, from REMOTE_ADDR.
	 * @return mixed The visitor IP when known, otherwise CF7's.
	 */
	public function filter_remote_ip_addr( mixed $ip_address ): mixed {
		return Plugin::instance()->get_visitor_ip()->get_ip() ?? $ip_address;
	}

	/**
	 * Get the address to offer: the setting, else the first valid address in the form's To field.
	 *
	 * @param \WPCF7_ContactForm $contact_form The form.
	 * @return string The address, or an empty string when there is none.
	 */
	private function get_direct_email_address( \WPCF7_ContactForm $contact_form ): string {
		$address = (string) $this->get_option( 'direct_email_address' );

		if ( '' === $address ) {
			$mail_properties = $contact_form->prop( 'mail' );
			$recipient_list  = is_array( $mail_properties ) && is_string( $mail_properties['recipient'] ?? null ) ? wpcf7_mail_replace_tags( $mail_properties['recipient'] ) : '';
			$valid_addresses = array_values( array_filter( array_map( 'trim', explode( ',', (string) $recipient_list ) ), 'is_email' ) );
			$address         = $valid_addresses[0] ?? '';
		}

		return $address;
	}

	/**
	 * Map a CF7 submission onto a contact-message Submission.
	 *
	 * Textareas make the body; the first email field is the author's email; the first text
	 * field named like name or subject fills those; other text-like fields go in fields.
	 * With no textarea, every text-like value becomes the body.
	 *
	 * @param \WPCF7_Submission  $submission   The submission.
	 * @param \WPCF7_ContactForm $contact_form The form.
	 * @return Submission The submission.
	 */
	private function build_submission( \WPCF7_Submission $submission, \WPCF7_ContactForm $contact_form ): Submission {
		$author         = array();
		$content        = array();
		$fields         = array();
		$body_parts     = array();
		$fallback_parts = array();

		foreach ( $contact_form->scan_form_tags() as $form_tag ) {
			$field_name  = is_string( $form_tag->name ?? null ) ? $form_tag->name : '';
			$base_type   = is_string( $form_tag->basetype ?? null ) ? $form_tag->basetype : '';
			$field_value = '' !== $field_name ? self::flatten_posted_value( $submission->get_posted_data( $field_name ) ) : '';

			if ( '' === $field_value || $form_tag->has_option( self::NOCHECK_OPTION ) ) {
				continue;
			}

			if ( in_array( $base_type, self::FIELD_BASE_TYPES, true ) ) {
				$fallback_parts[] = $field_value;
			}

			if ( 'textarea' === $base_type ) {
				$body_parts[] = $field_value;
			} elseif ( 'email' === $base_type && ! isset( $author['email'] ) ) {
				$author['email'] = $field_value;
			} elseif ( 'text' === $base_type && ! isset( $author['name'] ) && str_contains( $field_name, 'name' ) ) {
				$author['name'] = $field_value;
			} elseif ( 'text' === $base_type && ! isset( $content['subject'] ) && str_contains( $field_name, 'subject' ) ) {
				$content['subject'] = $field_value;
			} elseif ( in_array( $base_type, self::FIELD_BASE_TYPES, true ) ) {
				$fields[ $field_name ] = $field_value;
			} else {
				// Choice, file, acceptance and other fields are not sent.
			}
		}

		$content['body'] = implode( "\n\n", $body_parts );

		// The API scores an empty body as malformed (content.sanity), so a form with no message
		// field sends its text values as the body instead, as the legacy plugin did.
		if ( '' === $content['body'] ) {
			$content['body'] = implode( ' ', $fallback_parts );
			$fields          = array();
			$this->log( LOG_LEVEL_DEBUG, sprintf( 'Form %d has no message field; its text values are sent as the body.', $contact_form->id() ) );
		}

		return new Submission(
			object_type: API_KIND_CONTACT_MESSAGE,
			reference: sprintf( 'cf7-%d-%s', $contact_form->id(), strtolower( wp_generate_password( 12, false ) ) ),
			author: $author,
			content: $content,
			fields: $fields,
			user_id: get_current_user_id()
		);
	}

	/**
	 * Turn a posted value into one trimmed string: arrays (checkboxes, selects) are joined.
	 *
	 * @param mixed $posted_value The value from get_posted_data().
	 * @return string The value.
	 */
	private static function flatten_posted_value( mixed $posted_value ): string {
		$flat_value = '';

		if ( is_array( $posted_value ) ) {
			$flat_value = implode( ', ', array_filter( array_map( fn( $item ) => is_scalar( $item ) ? trim( (string) $item ) : '', $posted_value ) ) );
		} elseif ( is_scalar( $posted_value ) ) {
			$flat_value = trim( (string) $posted_value );
		} else {
			// Anything else is not a field value.
		}

		return $flat_value;
	}

	/**
	 * Summarise a verdict's positive-scoring reasons for CF7's spam log and the reasons mail tag.
	 *
	 * @param Verdict $verdict The verdict.
	 * @return string The summary.
	 */
	private static function summarise_reasons( Verdict $verdict ): string {
		$reason_messages = $verdict->get_reason_messages();

		return sprintf( 'SpamShield: %s (%s)', $verdict->get_verdict(), empty( $reason_messages ) ? $verdict->get_reason() : implode( '; ', $reason_messages ) );
	}
}
