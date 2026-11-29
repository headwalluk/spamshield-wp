<?php
/**
 * Kadence Blocks Module
 *
 * @package SpamShield_WP
 * @since 0.8.0
 */

namespace SpamShield_WP\Modules;

use SpamShield_WP\Module;
use SpamShield_WP\Submission;
use SpamShield_WP\Verdict;

use function SpamShield_WP\get_neutral_subject_prefix;

use const SpamShield_WP\API_KIND_CONTACT_MESSAGE;
use const SpamShield_WP\LOG_LEVEL_DEBUG;
use const SpamShield_WP\MODULE_API_VERSION;
use const SpamShield_WP\PLUGIN_NAME;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * Checks Kadence Blocks form submissions as contact-message: the Advanced Form block and the older Form block.
 *
 * Advanced Form: checked on kadence_blocks_advanced_form_submission_reject, after Kadence's own
 * field and CAPTCHA checks and before any action runs; a refusal is shown through
 * kadence_blocks_advanced_form_submission_reject_message. Form: Kadence offers no hook between
 * its checks and its actions, so the module runs on the form's AJAX action just before Kadence
 * (priority 9), reads the form's fields from its block, and refuses through Kadence's own
 * process_bail(), which answers the request and ends it. Both render the refusal as HTML, so the
 * direct-email offer is a mailto: link. A neutral message's email to the site gets the subject
 * prefix through wp_mail, matched on the form's recipient, once per request.
 *
 * @since 0.8.0
 */
class Kadence_Blocks_Module extends Module {

	/**
	 * CSS class, in an Advanced Form field's Additional CSS class setting, that keeps the field out of the check.
	 */
	private const NOCHECK_CLASS = 'spamshield-nocheck';

	/**
	 * Field types sent as fields. URL fields are left out, as in the other contact modules;
	 * choice, date, hidden, file and consent fields carry no free text.
	 */
	private const FIELD_TYPES = array( 'text', 'email', 'tel', 'telephone', 'number' );

	/**
	 * The Form block's fields when the block stores none: Kadence's own default name, email and message.
	 */
	private const DEFAULT_LEGACY_FIELDS = array(
		array(
			'type'     => 'text',
			'label'    => 'Name',
			'required' => false,
		),
		array(
			'type'     => 'email',
			'label'    => 'Email',
			'required' => true,
		),
		array(
			'type'     => 'textarea',
			'label'    => 'Message',
			'required' => true,
		),
	);

	/**
	 * How deep reusable blocks are followed when looking for a Form block.
	 */
	private const MAX_BLOCK_DEPTH = 8;

	/**
	 * The refusal for this request's Advanced Form submission, or empty when it was not refused.
	 *
	 * @var string
	 */
	private string $refusal_html = '';

	/**
	 * The recipient of the email to prefix for a neutral message, or empty when there is none.
	 *
	 * @var string
	 */
	private string $neutral_recipient = '';

	/**
	 * Get the module id.
	 *
	 * @return string The id.
	 */
	public function get_id(): string {
		return 'kadence-blocks';
	}

	/**
	 * Get the label.
	 *
	 * @return string The label.
	 */
	public function get_label(): string {
		return 'Kadence Blocks';
	}

	/**
	 * Get the description.
	 *
	 * @return string The description.
	 */
	public function get_description(): string {
		return __( 'Checks messages sent through Kadence\'s Advanced Form and Form blocks, before any email is sent. The visitor is told a refused message was not sent.', 'spamshield-wp' );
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
	 * Check whether Kadence Blocks is loaded.
	 *
	 * @return bool True when it is.
	 */
	public function is_host_available(): bool {
		return defined( 'KADENCE_BLOCKS_VERSION' );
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
			$this->get_direct_email_schema( __( 'Leave empty to use the address in the form\'s email settings, or the site\'s admin address when that is empty.', 'spamshield-wp' ) )
		);
	}

	/**
	 * Get the legacy plugin's options for the import.
	 *
	 * @return array<string,string> Legacy option keys by option name.
	 */
	public function get_legacy_options(): array {
		return array(
			'enabled' => 'spam_shield_enable_kadence_blocks',
		);
	}

	/**
	 * Add the Kadence Blocks hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'kadence_blocks_advanced_form_submission_reject', array( $this, 'filter_advanced_form_reject' ), 20, 4 );
		add_filter( 'kadence_blocks_advanced_form_submission_reject_message', array( $this, 'filter_advanced_form_reject_message' ), 20 );
		add_action( 'wp_ajax_kb_process_ajax_submit', array( $this, 'check_form_submission' ), 9 );
		add_action( 'wp_ajax_nopriv_kb_process_ajax_submit', array( $this, 'check_form_submission' ), 9 );
		add_filter( 'wp_mail', array( $this, 'prefix_neutral_mail' ) );
	}

	/**
	 * Check an Advanced Form submission that passed Kadence's own checks, refusing it when SpamShield says so.
	 *
	 * @param mixed $is_rejected      Whether something has already refused it.
	 * @param mixed $form_args        The form: attributes (email, actions…) and fields (each field block's attributes).
	 * @param mixed $processed_fields The submitted fields: label, type, value, uniqueID, name.
	 * @param mixed $form_post_id     The form's kadence_form post id.
	 * @return mixed True to refuse the submission.
	 */
	public function filter_advanced_form_reject( mixed $is_rejected, mixed $form_args, mixed $processed_fields, mixed $form_post_id ): mixed {
		// Already refused by another check, or not a shape this module knows: left alone.
		if ( true === $is_rejected || ! is_array( $form_args ) || ! is_array( $processed_fields ) || ! is_numeric( $form_post_id ) ) {
			return $is_rejected;
		}

		$this->refusal_html = '';
		$nocheck_ids        = self::get_nocheck_field_ids( is_array( $form_args['fields'] ?? null ) ? $form_args['fields'] : array() );
		$checked_fields     = array();

		foreach ( $processed_fields as $processed_field ) {
			if ( is_array( $processed_field ) && ! in_array( (string) ( $processed_field['uniqueID'] ?? '' ), $nocheck_ids, true ) ) {
				$checked_fields[] = array(
					'type'  => (string) ( $processed_field['type'] ?? '' ),
					'label' => (string) ( $processed_field['label'] ?? '' ),
					'name'  => (string) ( $processed_field['name'] ?? '' ),
					// Kadence reads Advanced Form values from $_POST without wp_unslash().
					'value' => self::flatten_value( wp_unslash( $processed_field['value'] ?? null ) ),
				);
			}
		}

		$email_settings = is_array( $form_args['attributes']['email'] ?? null ) ? $form_args['attributes']['email'] : array();
		$form_actions   = is_array( $form_args['attributes']['actions'] ?? null ) ? $form_args['attributes']['actions'] : array( 'email' );
		$verdict        = $this->check( $this->build_submission( $checked_fields, sprintf( 'kb-adv-%d', (int) $form_post_id ) ) );
		$is_refused     = $this->apply_verdict( $verdict, $checked_fields, $email_settings, $form_actions, array( 'form' => (int) $form_post_id ) );

		return $is_refused;
	}

	/**
	 * Replace Kadence's generic refusal with SpamShield's, when SpamShield refused the submission.
	 *
	 * @param mixed $rejection_message Kadence's message, or one from another check.
	 * @return mixed The message.
	 */
	public function filter_advanced_form_reject_message( mixed $rejection_message ): mixed {
		return '' !== $this->refusal_html ? $this->refusal_html : $rejection_message;
	}

	/**
	 * Check a Form block submission just before Kadence handles it, answering with a refusal when SpamShield says so.
	 *
	 * Skipped when Kadence will refuse the submission itself (missing form, tripped honeypot,
	 * empty required field), so no call is spent on it.
	 */
	public function check_form_submission(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Kadence's own handler, which runs next, decides on the nonce (off by default).
		$form_id      = isset( $_POST['_kb_form_id'] ) ? sanitize_text_field( wp_unslash( $_POST['_kb_form_id'] ) ) : '';
		$form_post_id = isset( $_POST['_kb_form_post_id'] ) ? sanitize_text_field( wp_unslash( $_POST['_kb_form_post_id'] ) ) : '';
		$honeypot     = isset( $_POST['_kb_verify_email'] ) ? sanitize_text_field( wp_unslash( $_POST['_kb_verify_email'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$form_block     = '' !== $form_id && '' !== $form_post_id && class_exists( '\KB_Ajax_Form' ) ? $this->find_legacy_form( $form_post_id, $form_id ) : null;
		$is_honeypot_on = null !== $form_block && ( ! isset( $form_block['honeyPot'] ) || true === $form_block['honeyPot'] );
		$checked_fields = null !== $form_block ? self::read_legacy_fields( is_array( $form_block['fields'] ?? null ) ? $form_block['fields'] : self::DEFAULT_LEGACY_FIELDS ) : null;

		if ( null !== $checked_fields && ! ( $is_honeypot_on && '' !== $honeypot ) && ! self::will_kadence_refuse_first( $form_block ) ) {
			$email_entries  = is_array( $form_block['email'] ?? null ) ? $form_block['email'] : array();
			$email_settings = is_array( $email_entries[0] ?? null ) ? $email_entries[0] : array();
			$form_actions   = is_array( $form_block['actions'] ?? null ) ? $form_block['actions'] : array( 'email' );
			$verdict        = $this->check( $this->build_submission( $checked_fields, sprintf( 'kb-form-%s', sanitize_key( $form_post_id ) ) ) );

			if ( $this->apply_verdict( $verdict, $checked_fields, $email_settings, $form_actions, array( 'form' => $form_id ) ) ) {
				// Kadence's process_bail() sends its error JSON and ends the request; its buffer must be open first.
				$kadence_form = \KB_Ajax_Form::get_instance();
				$kadence_form->start_buffer();
				$kadence_form->process_bail( $this->refusal_html, PLUGIN_NAME );
			}
		}
	}

	/**
	 * Check whether the Form block's own handler will refuse the submission before mailing it.
	 *
	 * Mirrors KB_Ajax_Form::process_ajax()'s cheap checks: the nonce when Kadence's filter turns
	 * it on, and a missing reCAPTCHA token. An expired token still gets through: it can only be
	 * verified once, by Kadence.
	 *
	 * @param array<string,mixed> $form_block The Form block's attributes.
	 * @return bool True when Kadence will refuse it.
	 */
	private static function will_kadence_refuse_first( array $form_block ): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Reads only whether Kadence's own fields are present; Kadence verifies them.
		$is_nonce_refused = (bool) apply_filters( 'kadence_blocks_form_verify_nonce', false ) && false === check_ajax_referer( 'kb_form_nonce', '_kb_form_verify', false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Kadence's own filter, read to match its handler.
		$is_recaptcha_on  = isset( $form_block['recaptcha'] ) && true === $form_block['recaptcha'];
		$token_field      = 'v2' === ( $form_block['recaptchaVersion'] ?? '' ) ? 'g-recaptcha-response' : 'recaptcha_response';
		$has_token        = isset( $_POST[ $token_field ] ) && '' !== sanitize_text_field( wp_unslash( $_POST[ $token_field ] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return $is_nonce_refused || ( $is_recaptcha_on && ! $has_token );
	}

	/**
	 * Prefix the subject of the neutral message's email to the site, matched on the form's recipient, once.
	 *
	 * @param mixed $mail_atts The wp_mail() arguments: to, subject, message, headers, attachments.
	 * @return mixed The arguments.
	 */
	public function prefix_neutral_mail( mixed $mail_atts ): mixed {
		$updated_atts = $mail_atts;

		if ( '' !== $this->neutral_recipient && is_array( $mail_atts ) && is_string( $mail_atts['subject'] ?? null ) ) {
			$mail_recipient = is_array( $mail_atts['to'] ?? null ) ? implode( ',', $mail_atts['to'] ) : (string) ( $mail_atts['to'] ?? '' );
			$subject_prefix = get_neutral_subject_prefix();

			if ( self::normalise_recipients( $mail_recipient ) === self::normalise_recipients( $this->neutral_recipient ) ) {
				$this->neutral_recipient = '';
				$updated_atts['subject'] = str_starts_with( $mail_atts['subject'], $subject_prefix ) ? $mail_atts['subject'] : $subject_prefix . ' ' . $mail_atts['subject'];
			}
		}

		return $updated_atts;
	}

	/**
	 * Act on a verdict: build the refusal, or note the recipient to prefix for a neutral message.
	 *
	 * @param Verdict                                                             $verdict        The verdict.
	 * @param array<int,array{type:string,label:string,name:string,value:string}> $checked_fields The fields that were checked.
	 * @param array<string,mixed>                                                 $email_settings The form's email action settings.
	 * @param array<int,mixed>                                                    $form_actions   The form's actions.
	 * @param array<string,scalar>                                                $log_fields     Extra fields for the block log line.
	 * @return bool True when the submission is refused.
	 */
	private function apply_verdict( Verdict $verdict, array $checked_fields, array $email_settings, array $form_actions, array $log_fields ): bool {
		$is_refused     = $verdict->is_spam() || ( $verdict->is_neutral() && true === $this->get_option( 'reject_neutral' ) );
		$form_recipient = in_array( 'email', $form_actions, true ) ? self::get_form_recipient( $email_settings ) : '';

		if ( $is_refused ) {
			$address            = true === $this->get_option( 'direct_email' ) ? $this->get_direct_email_address( $form_recipient ) : '';
			$this->refusal_html = $this->build_refusal_html( $address, self::collect_messages( $checked_fields ), 'an address in the form\'s email settings' );
			$this->log_block( $verdict, $log_fields );
		} elseif ( $verdict->is_neutral() && '' !== get_neutral_subject_prefix() ) {
			$this->neutral_recipient = $form_recipient;
		} else {
			// Delivered as it is.
		}

		return $is_refused;
	}

	/**
	 * Get the address to offer: the setting, else the first valid address the form emails.
	 *
	 * @param string $form_recipient The form's recipient list, or empty when it sends no email.
	 * @return string The address, or an empty string when there is none.
	 */
	private function get_direct_email_address( string $form_recipient ): string {
		$address = (string) $this->get_option( 'direct_email_address' );

		if ( '' === $address ) {
			$valid_emails = array_values( array_filter( array_map( 'trim', explode( ',', $form_recipient ) ), 'is_email' ) );
			$address      = $valid_emails[0] ?? '';
		}

		return $address;
	}

	/**
	 * Get the recipient list Kadence emails for a form: its To setting, else the site's admin address.
	 *
	 * @param array<string,mixed> $email_settings The form's email action settings.
	 * @return string The recipients, comma-separated.
	 */
	private static function get_form_recipient( array $email_settings ): string {
		$email_to = is_string( $email_settings['emailTo'] ?? null ) ? trim( $email_settings['emailTo'] ) : '';

		return '' !== $email_to ? $email_to : (string) get_option( 'admin_email' );
	}

	/**
	 * Lower-case a recipient list and drop its spaces, for comparing two lists.
	 *
	 * @param string $recipients The list.
	 * @return string The normalised list.
	 */
	private static function normalise_recipients( string $recipients ): string {
		return strtolower( (string) preg_replace( '/\s+/', '', $recipients ) );
	}

	/**
	 * Map checked fields onto a contact-message Submission.
	 *
	 * Textareas make the body; the first email field is the author's email; the first text field
	 * labelled or named like name is the author's name, and like subject the subject; other text,
	 * email, phone and number fields go in fields. With no textarea, those values become the body.
	 *
	 * @param array<int,array{type:string,label:string,name:string,value:string}> $checked_fields The fields.
	 * @param string                                                              $reference_stem The reference's start, such as kb-adv-12.
	 * @return Submission The submission.
	 */
	private function build_submission( array $checked_fields, string $reference_stem ): Submission {
		$author         = array();
		$content        = array();
		$other_fields   = array();
		$fallback_parts = array();

		foreach ( $checked_fields as $field_index => $checked_field ) {
			$field_type  = $checked_field['type'];
			$field_value = $checked_field['value'];
			$field_words = strtolower( $checked_field['label'] . ' ' . $checked_field['name'] );
			$field_key   = '' !== sanitize_key( $checked_field['label'] ) ? sanitize_key( $checked_field['label'] ) : 'field_' . $field_index;

			if ( '' === $field_value ) {
				continue;
			}

			if ( in_array( $field_type, self::FIELD_TYPES, true ) ) {
				$fallback_parts[] = $field_value;
			}

			if ( 'textarea' === $field_type ) {
				// The body is built from collect_messages() below.
			} elseif ( 'email' === $field_type && ! isset( $author['email'] ) ) {
				$author['email'] = $field_value;
			} elseif ( 'text' === $field_type && ! isset( $author['name'] ) && str_contains( $field_words, 'name' ) ) {
				$author['name'] = $field_value;
			} elseif ( 'text' === $field_type && ! isset( $content['subject'] ) && str_contains( $field_words, 'subject' ) ) {
				$content['subject'] = $field_value;
			} elseif ( in_array( $field_type, self::FIELD_TYPES, true ) ) {
				$other_fields[ $field_key ] = $field_value;
			} else {
				// URL, choice, date, hidden, file and consent fields are not sent.
			}
		}

		$content['body'] = implode( "\n\n", self::collect_messages( $checked_fields ) );

		// The API scores an empty body as malformed (content.sanity), so a form with no message
		// field sends its text values as the body instead.
		if ( '' === $content['body'] ) {
			$content['body'] = implode( ' ', $fallback_parts );
			$other_fields    = array();
			$this->log( LOG_LEVEL_DEBUG, sprintf( 'Form %s has no message field; its text values are sent as the body.', $reference_stem ) );
		}

		return new Submission(
			object_type: API_KIND_CONTACT_MESSAGE,
			reference: sprintf( '%s-%s', $reference_stem, strtolower( wp_generate_password( 12, false ) ) ),
			author: $author,
			content: $content,
			fields: $other_fields,
			user_id: get_current_user_id()
		);
	}

	/**
	 * Get the textarea values, in form order, for the body and the direct-email link.
	 *
	 * @param array<int,array{type:string,label:string,name:string,value:string}> $checked_fields The fields.
	 * @return array<int,string> The messages.
	 */
	private static function collect_messages( array $checked_fields ): array {
		$message_fields = array_filter( $checked_fields, fn( $checked_field ) => 'textarea' === $checked_field['type'] && '' !== $checked_field['value'] );

		return array_values( array_map( fn( $checked_field ) => $checked_field['value'], $message_fields ) );
	}

	/**
	 * Get the unique ids of Advanced Form fields whose Additional CSS class includes the no-check class.
	 *
	 * @param array<int,mixed> $form_fields Each field block's attributes.
	 * @return array<int,string> The ids.
	 */
	private static function get_nocheck_field_ids( array $form_fields ): array {
		$nocheck_ids = array();

		foreach ( $form_fields as $form_field ) {
			$class_names = is_array( $form_field ) && is_string( $form_field['className'] ?? null ) ? preg_split( '/\s+/', $form_field['className'], -1, PREG_SPLIT_NO_EMPTY ) : array();

			if ( in_array( self::NOCHECK_CLASS, (array) $class_names, true ) ) {
				$nocheck_ids[] = (string) ( $form_field['uniqueID'] ?? '' );
			}
		}

		return $nocheck_ids;
	}

	/**
	 * Read a Form block submission's values from the request, by the block's field list.
	 *
	 * @param array<int,mixed> $form_fields The block's fields: type, label, required, multiSelect.
	 * @return array<int,array{type:string,label:string,name:string,value:string}>|null The fields, or null when a required one is empty, which Kadence refuses itself.
	 */
	private static function read_legacy_fields( array $form_fields ): ?array {
		$checked_fields = array();

		foreach ( $form_fields as $field_index => $form_field ) {
			$field_name = 'kb_field_' . $field_index;
			$field_type = is_array( $form_field ) && is_string( $form_field['type'] ?? null ) ? $form_field['type'] : 'text';
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Kadence's own handler checks the nonce; the value is sanitised below by its type.
			$raw_value   = isset( $_POST[ $field_name ] ) ? wp_unslash( $_POST[ $field_name ] ) : '';
			$field_value = self::flatten_value( $raw_value );
			$field_value = 'textarea' === $field_type ? sanitize_textarea_field( $field_value ) : ( 'email' === $field_type ? sanitize_email( $field_value ) : sanitize_text_field( $field_value ) );

			if ( is_array( $form_field ) && true === ( $form_field['required'] ?? false ) && '' === $field_value ) {
				$checked_fields = null;
				break;
			}

			$checked_fields[] = array(
				'type'  => $field_type,
				'label' => is_array( $form_field ) && is_string( $form_field['label'] ?? null ) ? wp_strip_all_tags( $form_field['label'] ) : '',
				'name'  => $field_name,
				'value' => $field_value,
			);
		}

		return $checked_fields;
	}

	/**
	 * Find a Form block's attributes by its unique id, in the post or block widget Kadence names.
	 *
	 * @param string $form_post_id A post id, or a block widget id such as block-3 (block-unknown searches every block widget).
	 * @param string $form_id      The block's uniqueID.
	 * @return array<string,mixed>|null The attributes, or null when the form isn't found.
	 */
	private function find_legacy_form( string $form_post_id, string $form_id ): ?array {
		$block_content = '';

		if ( str_starts_with( $form_post_id, 'block' ) ) {
			$block_widgets = get_option( 'widget_block' );
			$widget_number = absint( preg_replace( '/[^0-9]/', '', $form_post_id ) );

			foreach ( is_array( $block_widgets ) ? $block_widgets : array() as $block_number => $block_widget ) {
				$widget_content = is_array( $block_widget ) && is_string( $block_widget['content'] ?? null ) ? $block_widget['content'] : '';
				$is_named       = 'block-unknown' !== $form_post_id && (int) $block_number === $widget_number;
				$holds_form     = 'block-unknown' === $form_post_id && str_contains( $widget_content, '"uniqueID":"' . $form_id . '"' );

				if ( $is_named || $holds_form ) {
					$block_content = $widget_content;
					break;
				}
			}
		} else {
			$form_post     = get_post( absint( $form_post_id ) );
			$block_content = $form_post instanceof \WP_Post ? $form_post->post_content : '';
		}

		$form_block = self::find_form_block( parse_blocks( $block_content ), $form_id, 0 );

		if ( null === $form_block ) {
			$this->log( LOG_LEVEL_DEBUG, sprintf( 'Form block %s not found in %s; left to Kadence.', $form_id, $form_post_id ) );
		}

		return $form_block;
	}

	/**
	 * Search parsed blocks, their inner blocks and reusable blocks for the kadence/form block with a unique id.
	 *
	 * @param array<int,mixed> $blocks  Parsed blocks.
	 * @param string           $form_id The block's uniqueID.
	 * @param int              $depth   How many reusable blocks deep the search is.
	 * @return array<string,mixed>|null The block's attributes, or null.
	 */
	private static function find_form_block( array $blocks, string $form_id, int $depth ): ?array {
		$form_attributes = null;

		foreach ( $blocks as $block ) {
			$block_name       = is_array( $block ) && is_string( $block['blockName'] ?? null ) ? $block['blockName'] : '';
			$block_attributes = is_array( $block ) && is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			$inner_blocks     = is_array( $block ) && is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
			$reusable_post    = 'core/block' === $block_name && $depth < self::MAX_BLOCK_DEPTH && isset( $block_attributes['ref'] ) ? get_post( absint( $block_attributes['ref'] ) ) : null;

			if ( 'kadence/form' === $block_name && ( $block_attributes['uniqueID'] ?? null ) === $form_id ) {
				$form_attributes = $block_attributes;
			} elseif ( ! empty( $inner_blocks ) ) {
				$form_attributes = self::find_form_block( $inner_blocks, $form_id, $depth );
			} elseif ( $reusable_post instanceof \WP_Post && 'wp_block' === $reusable_post->post_type ) {
				$form_attributes = self::find_form_block( parse_blocks( $reusable_post->post_content ), $form_id, $depth + 1 );
			} else {
				// Not this form, and nothing inside it.
			}

			if ( null !== $form_attributes ) {
				break;
			}
		}

		return $form_attributes;
	}

	/**
	 * Turn a submitted value into one trimmed string: arrays (checkboxes, multi-selects) are joined with commas.
	 *
	 * @param mixed $submitted_value The value.
	 * @return string The value.
	 */
	private static function flatten_value( mixed $submitted_value ): string {
		$flat_value = '';

		if ( is_array( $submitted_value ) ) {
			$flat_value = implode( ', ', array_filter( array_map( fn( $value_part ) => is_scalar( $value_part ) ? trim( (string) $value_part ) : '', $submitted_value ) ) );
		} elseif ( is_scalar( $submitted_value ) ) {
			$flat_value = trim( (string) $submitted_value );
		} else {
			// Anything else is not a field value.
		}

		return $flat_value;
	}
}
