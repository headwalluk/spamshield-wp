<?php
/**
 * Contact Message Module
 *
 * @package SpamShield_WP
 * @since 3.1.0
 */

namespace SpamShield_WP;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * What the contact-form modules have in common: their settings, how a form's fields map onto a
 * contact-message, the refusal, and the subject prefix on a message the API is unsure about.
 *
 * A subclass turns its host's submission into a list of fields, each with type (textarea, text,
 * name, email, tel or number; anything else is not sent), label and value, and passes them to
 * check_message(). Internal to core's modules: not part of the module API.
 *
 * @internal
 * @since 3.1.0
 */
abstract class Contact_Message_Module extends Module {

	/**
	 * CSS class, on a field in the form's builder, that keeps the field out of the check.
	 */
	private const NOCHECK_CLASS = 'spamshield-nocheck';

	/**
	 * Field types sent as text. Textareas make the body.
	 */
	private const TEXT_FIELD_TYPES = array( 'text', 'name', 'email', 'tel', 'number' );

	/**
	 * Keys the API keeps for the author and content blocks, and drops from fields.
	 */
	private const RESERVED_FIELD_KEYS = array( 'name', 'email', 'subject', 'url', 'title' );

	/**
	 * The reference stem of the current submission, when it is being delivered with a neutral verdict; else empty.
	 *
	 * @var string
	 */
	private string $neutral_stem = '';

	/**
	 * The email addresses typed into the current submission, in lower case.
	 *
	 * @var array<int,string>
	 */
	private array $typed_addresses = array();

	/**
	 * Recognises the form's own email from its wp_mail() arguments; null when none is waited for.
	 *
	 * @var \Closure|null
	 */
	private ?\Closure $form_mail_matcher = null;

	/**
	 * Get the help for the direct-email address setting: what an empty one falls back to.
	 *
	 * @return string The help; empty for a module that can't show the visitor a direct-email link.
	 */
	abstract protected function get_direct_email_help(): string;

	/**
	 * Get the module API version.
	 *
	 * @return int The version.
	 */
	public function get_api_version(): int {
		return MODULE_API_VERSION;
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
		$address_help = $this->get_direct_email_help();

		return array_merge(
			array( 'reject_neutral' => $this->get_reject_neutral_schema() ),
			'' !== $address_help ? $this->get_direct_email_schema( $address_help ) : array()
		);
	}

	/**
	 * Forget the submission before this one. Called before anything can skip the check, since one request can carry several.
	 */
	final protected function begin_submission(): void {
		$this->neutral_stem      = '';
		$this->typed_addresses   = array();
		$this->form_mail_matcher = null;

		remove_filter( 'wp_mail', array( $this, 'filter_form_mail' ), 1 );
	}

	/**
	 * Check a form's fields, and log the block when the message is refused.
	 *
	 * @param array<int,array{type:string,label:string,value:string}> $checked_fields The fields, in form order.
	 * @param string                                                  $reference_stem The reference's start, such as gf-12.
	 * @param array<string,scalar>                                    $log_fields     Extra fields for the block log line.
	 * @return bool True when the message must be refused.
	 */
	final protected function check_message( array $checked_fields, string $reference_stem, array $log_fields = array() ): bool {
		$this->begin_submission();

		$verdict    = $this->check( $this->build_contact_submission( $checked_fields, $reference_stem ) );
		$is_refused = $verdict->is_spam() || ( $verdict->is_neutral() && true === $this->get_option( 'reject_neutral' ) );

		$email_fields          = array_filter( $checked_fields, fn( $checked_field ) => 'email' === $checked_field['type'] );
		$this->typed_addresses = $this->parse_addresses( array_column( $email_fields, 'value' ) );
		$this->neutral_stem    = $verdict->is_neutral() && ! $is_refused ? $reference_stem : '';

		if ( $is_refused ) {
			$this->log_block( $verdict, $log_fields );
		}

		return $is_refused;
	}

	/**
	 * Check whether the current submission is this form's, and is being delivered with a neutral verdict.
	 *
	 * @param string $reference_stem The stem the form is checked under, such as wpf-12.
	 * @return bool True when it is.
	 */
	final protected function is_neutral_delivery( string $reference_stem ): bool {
		return '' !== $reference_stem && $reference_stem === $this->neutral_stem;
	}

	/**
	 * Check whether an email goes to the site and not to the visitor, so its subject can carry the prefix.
	 *
	 * Recipients that are all fixed addresses are the site's. When any comes from the form, the
	 * resolved addresses decide: one the visitor typed keeps the subject clean for everyone.
	 *
	 * @param string                 $recipients_setting  The recipients as the form's settings hold them, comma-separated.
	 * @param mixed                  $resolved_recipients The addresses the email goes to: a list, or comma-separated.
	 * @param array<int,string>|null $typed_addresses     The visitor's addresses; null for the current submission's.
	 * @return bool True when it goes only to the site.
	 */
	final protected function is_site_only( string $recipients_setting, mixed $resolved_recipients, ?array $typed_addresses = null ): bool {
		$setting_entries    = array_filter( array_map( 'trim', explode( ',', $this->fill_admin_email( $recipients_setting ) ) ) );
		$is_all_fixed       = ! empty( $setting_entries ) && count( $setting_entries ) === count( $this->parse_addresses( $setting_entries ) );
		$resolved_addresses = $this->parse_addresses( $resolved_recipients );

		return $is_all_fixed || ( ! empty( $resolved_addresses ) && empty( array_intersect( $resolved_addresses, $typed_addresses ?? $this->typed_addresses ) ) );
	}

	/**
	 * Get the bare addresses in a recipient list, in lower case. "Ann <ann@example.org>" gives ann@example.org.
	 *
	 * @param mixed $recipients A list, or a comma-separated string.
	 * @return array<int,string> The valid addresses.
	 */
	final protected function parse_addresses( mixed $recipients ): array {
		$recipient_list = is_array( $recipients ) ? implode( ',', array_filter( $recipients, 'is_scalar' ) ) : ( is_scalar( $recipients ) ? (string) $recipients : '' );
		$bare_addresses = array_map( fn( $recipient ) => strtolower( trim( (string) preg_replace( '/^.*<([^<>]*)>\s*$/s', '$1', $recipient ) ) ), explode( ',', $recipient_list ) );

		return array_values( array_filter( $bare_addresses, 'is_email' ) );
	}

	/**
	 * Build the refusal the visitor sees, as HTML, with the direct-email link when the offer is on.
	 *
	 * @param array<int,array{type:string,label:string,value:string}> $checked_fields  The fields that were checked.
	 * @param string                                                  $form_recipients The form's own recipients, comma-separated, for an empty address setting.
	 * @return string The refusal.
	 */
	final protected function build_message_refusal( array $checked_fields, string $form_recipients ): string {
		$set_address = (string) $this->get_option( 'direct_email_address' );
		$is_offer_on = true === $this->get_option( 'direct_email' );
		$address     = '' !== $set_address ? $set_address : $this->get_first_valid_email( $form_recipients );

		return $this->build_refusal_html( $is_offer_on ? $address : '', $this->collect_message_values( $checked_fields ), 'a fixed address in the form\'s email settings' );
	}

	/**
	 * Get the first valid address in a recipient list, with the {admin_email} tag filled in.
	 *
	 * Form plugins write a recipient taken from a field as a tag, so a list with no valid
	 * address goes to the visitor, not the site.
	 *
	 * @param string $recipients The list, comma-separated, as the form's settings hold it.
	 * @return string The address, or an empty string when there is none.
	 */
	final protected function get_first_valid_email( string $recipients ): string {
		$valid_emails = array_values( array_filter( array_map( 'trim', explode( ',', $this->fill_admin_email( $recipients ) ) ), 'is_email' ) );

		return $valid_emails[0] ?? '';
	}

	/**
	 * Add the neutral prefix to an email subject, once.
	 *
	 * @param string $subject The subject.
	 * @return string The subject; unchanged when the prefix is empty.
	 */
	final protected function add_neutral_prefix( string $subject ): string {
		$subject_prefix = get_neutral_subject_prefix();

		return '' === $subject_prefix || str_starts_with( $subject, $subject_prefix ) ? $subject : $subject_prefix . ' ' . $subject;
	}

	/**
	 * Prefix the form's own email when WordPress sends it, for hosts with no filter on the subject.
	 *
	 * @param \Closure $is_form_mail Takes the wp_mail() arguments, and returns true for the form's email.
	 */
	final protected function prefix_form_mail( \Closure $is_form_mail ): void {
		$this->form_mail_matcher = $is_form_mail;

		// Before other wp_mail callbacks, which may change what the match reads.
		add_filter( 'wp_mail', array( $this, 'filter_form_mail' ), 1 );
	}

	/**
	 * Prefix the form's email, once, unless it goes to the visitor. Any other email is left alone.
	 *
	 * @param mixed $mail_atts The wp_mail() arguments: to, subject, message, headers, attachments.
	 * @return mixed The arguments.
	 */
	final public function filter_form_mail( mixed $mail_atts ): mixed {
		$updated_atts = $mail_atts;

		if ( null !== $this->form_mail_matcher && is_array( $mail_atts ) && is_string( $mail_atts['subject'] ?? null ) && ( $this->form_mail_matcher )( $mail_atts ) ) {
			$this->form_mail_matcher = null;
			remove_filter( 'wp_mail', array( $this, 'filter_form_mail' ), 1 );

			if ( $this->is_site_only( '', array_merge( $this->parse_addresses( $mail_atts['to'] ?? '' ), $this->get_copy_addresses( $mail_atts['headers'] ?? '' ) ) ) ) {
				$updated_atts['subject'] = $this->add_neutral_prefix( $mail_atts['subject'] );
			}
		}

		return $updated_atts;
	}

	/**
	 * Get the Cc and Bcc addresses from an email's headers.
	 *
	 * @param mixed $mail_headers The headers: a list, or one string with line breaks.
	 * @return array<int,string> The addresses.
	 */
	private function get_copy_addresses( mixed $mail_headers ): array {
		$header_lines   = is_array( $mail_headers ) ? $mail_headers : preg_split( '/\r?\n/', is_string( $mail_headers ) ? $mail_headers : '' );
		$copy_addresses = array();

		foreach ( (array) $header_lines as $header_line ) {
			if ( is_string( $header_line ) && 1 === preg_match( '/^\s*b?cc\s*:(.*)$/i', $header_line, $header_match ) ) {
				$copy_addresses = array_merge( $copy_addresses, $this->parse_addresses( $header_match[1] ) );
			}
		}

		return $copy_addresses;
	}

	/**
	 * Fill in the {admin_email} tag in a recipient list.
	 *
	 * @param string $recipients The list.
	 * @return string The list, with the site's admin address in place of the tag.
	 */
	private function fill_admin_email( string $recipients ): string {
		return str_replace( '{admin_email}', (string) get_option( 'admin_email' ), $recipients );
	}

	/**
	 * Check a field's CSS class setting for the no-check class.
	 *
	 * @param mixed $class_list The setting: class names separated by spaces.
	 * @return bool True when the field is marked.
	 */
	final protected function has_nocheck_class( mixed $class_list ): bool {
		return is_string( $class_list ) && in_array( self::NOCHECK_CLASS, (array) preg_split( '/\s+/', $class_list, -1, PREG_SPLIT_NO_EMPTY ), true );
	}

	/**
	 * Turn a submitted value into one trimmed string: arrays (name parts) are joined with spaces.
	 *
	 * @param mixed $submitted_value The value.
	 * @return string The value.
	 */
	final protected function flatten_field_value( mixed $submitted_value ): string {
		$value_parts = is_array( $submitted_value ) ? $submitted_value : array( $submitted_value );
		$text_parts  = array_map( fn( $value_part ) => is_scalar( $value_part ) ? trim( (string) $value_part ) : '', $value_parts );

		return implode( ' ', array_filter( $text_parts, fn( $text_part ) => '' !== $text_part ) );
	}

	/**
	 * Map a form's fields onto a contact-message Submission.
	 *
	 * Textareas make the body; the first email field is the author's email; the first name field,
	 * or text field labelled like name, is the author's name; the first text field labelled like
	 * subject is the subject; other text goes in fields. With no textarea, the text values become
	 * the body.
	 *
	 * @param array<int,array{type:string,label:string,value:string}> $checked_fields The fields.
	 * @param string                                                  $reference_stem The reference's start.
	 * @return Submission The submission.
	 */
	private function build_contact_submission( array $checked_fields, string $reference_stem ): Submission {
		$author       = array();
		$content      = array();
		$other_fields = array();
		$text_fields  = array_filter( $checked_fields, fn( $checked_field ) => '' !== $checked_field['value'] && in_array( $checked_field['type'], self::TEXT_FIELD_TYPES, true ) );

		foreach ( $text_fields as $field_index => $text_field ) {
			$field_type  = $text_field['type'];
			$field_label = strtolower( $text_field['label'] );
			$is_name     = 'name' === $field_type || ( 'text' === $field_type && str_contains( $field_label, 'name' ) );

			if ( 'email' === $field_type && ! isset( $author['email'] ) ) {
				$author['email'] = $text_field['value'];
			} elseif ( $is_name && ! isset( $author['name'] ) ) {
				$author['name'] = $text_field['value'];
			} elseif ( 'text' === $field_type && ! isset( $content['subject'] ) && str_contains( $field_label, 'subject' ) ) {
				$content['subject'] = $text_field['value'];
			} else {
				$other_fields[ $this->build_field_key( $field_label, $field_index, $other_fields ) ] = $text_field['value'];
			}
		}

		$content['body'] = implode( "\n\n", $this->collect_message_values( $checked_fields ) );

		// The API scores an empty body as malformed (content.sanity), so a form with no message
		// field sends its text values as the body instead. With none, the checker sends nothing.
		if ( '' === $content['body'] ) {
			$content['body'] = implode( ' ', array_column( $text_fields, 'value' ) );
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
	 * Build a key for the fields block from a label: never empty, reserved or already used.
	 *
	 * @param string              $field_label The field's label.
	 * @param int                 $field_index The field's position in the form.
	 * @param array<string,mixed> $used_fields The fields added so far.
	 * @return string The key.
	 */
	private function build_field_key( string $field_label, int $field_index, array $used_fields ): string {
		$field_key = trim( sanitize_key( str_replace( ' ', '_', $field_label ) ), '_' );

		if ( '' === $field_key || in_array( $field_key, self::RESERVED_FIELD_KEYS, true ) || isset( $used_fields[ $field_key ] ) ) {
			$field_key = rtrim( sprintf( 'field_%d_%s', $field_index, $field_key ), '_' );
		}

		return $field_key;
	}

	/**
	 * Get the textarea values, in form order, for the body and the direct-email link.
	 *
	 * @param array<int,array{type:string,label:string,value:string}> $checked_fields The fields.
	 * @return array<int,string> The messages.
	 */
	private function collect_message_values( array $checked_fields ): array {
		$message_fields = array_filter( $checked_fields, fn( $checked_field ) => 'textarea' === $checked_field['type'] && '' !== $checked_field['value'] );

		return array_column( $message_fields, 'value' );
	}
}
