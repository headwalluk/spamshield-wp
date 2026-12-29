<?php
/**
 * Forminator Module
 *
 * @package SpamShield_WP
 * @since 3.1.0
 */

namespace SpamShield_WP\Modules;

use SpamShield_WP\Contact_Message_Module;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * Checks Forminator form submissions as contact-message. Polls and quizzes are not checked.
 *
 * Hooked on forminator_spam_protection, Forminator's own spam check, which runs after its field,
 * CAPTCHA and honeypot checks and before the entry is stored or sent. What happens to spam is the
 * form's own choice: refused, which is the default, or stored as spam and not sent. A refusal's
 * message is replaced through forminator_submission_error, since Forminator escapes the one it
 * throws; it shows the replacement as HTML.
 *
 * @since 3.1.0
 */
class Forminator_Module extends Contact_Message_Module {

	/**
	 * Forminator field types that are sent, and the type each is checked as.
	 */
	private const FIELD_TYPES = array(
		'name'     => 'name',
		'email'    => 'email',
		'text'     => 'text',
		'phone'    => 'tel',
		'number'   => 'number',
		'textarea' => 'textarea',
	);

	/**
	 * The refusal for this request's submission, or empty when it was not refused.
	 *
	 * @var string
	 */
	private string $refusal_html = '';

	/**
	 * Whether the notification being built goes to a fixed address.
	 *
	 * @var bool
	 */
	private bool $is_site_notification = false;

	/**
	 * Get the module id.
	 *
	 * @return string The id.
	 */
	public function get_id(): string {
		return 'forminator';
	}

	/**
	 * Get the label.
	 *
	 * @return string The label.
	 */
	public function get_label(): string {
		return 'Forminator';
	}

	/**
	 * Get the description.
	 *
	 * @return string The description.
	 */
	public function get_description(): string {
		return __( 'Checks every message sent through a Forminator form before it is stored or sent. The visitor is told a refused message was not sent. Payment forms, polls and quizzes are not checked.', 'spamshield-wp' );
	}

	/**
	 * Check whether Forminator is loaded.
	 *
	 * @return bool True when it is.
	 */
	public function is_host_available(): bool {
		return defined( 'FORMINATOR_VERSION' );
	}

	/**
	 * Get the legacy plugin's options for the import.
	 *
	 * @return array<string,string> Legacy option keys by option name.
	 */
	public function get_legacy_options(): array {
		return array(
			'enabled' => 'spam_shield_enable_forminator',
		);
	}

	/**
	 * Add the Forminator hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'forminator_spam_protection', array( $this, 'filter_spam_protection' ), 20, 4 );
		add_filter( 'forminator_submission_error', array( $this, 'filter_submission_error' ), 20 );
		add_filter( 'forminator_form_get_admin_email_recipients', array( $this, 'note_notification_recipients' ), 20, 2 );
		add_filter( 'forminator_custom_form_mail_admin_subject', array( $this, 'filter_mail_subject' ), 20 );
	}

	/**
	 * Get the help for the direct-email address setting.
	 *
	 * @return string The help.
	 */
	protected function get_direct_email_help(): string {
		return __( 'Leave empty to use the first fixed address in the form\'s email notifications.', 'spamshield-wp' );
	}

	/**
	 * Check a submission that passed Forminator's own checks.
	 *
	 * @param mixed $is_spam     Whether another check has already called it spam.
	 * @param mixed $entry_items The submitted fields: name (the field's slug), value, field_type, field_array.
	 * @param mixed $form_id     The form.
	 * @param mixed $form_type   What was submitted: form, poll or quiz.
	 * @return mixed True when it is spam.
	 */
	public function filter_spam_protection( mixed $is_spam, mixed $entry_items, mixed $form_id, mixed $form_type ): mixed {
		// Forminator fires these just before saving a draft or an abandoned form; neither is sent to the site.
		$is_unfinished = did_action( 'forminator_form_draft_before_save_entry' ) > 0 || did_action( 'forminator_form_abandoned_before_save_entry' ) > 0;

		if ( true === $is_spam || 'form' !== $form_type || ! is_array( $entry_items ) || ! is_numeric( $form_id ) || $is_unfinished || $this->is_payment_form() ) {
			return $is_spam;
		}

		$checked_fields     = $this->read_fields( $entry_items );
		$is_refused         = $this->check_message( $checked_fields, sprintf( 'fmt-%d', (int) $form_id ), array( 'form' => (int) $form_id ) );
		$this->refusal_html = $is_refused ? $this->build_message_refusal( $checked_fields, $this->get_form_recipients( (int) $form_id ) ) : '';

		return $is_refused ? true : $is_spam;
	}

	/**
	 * Replace Forminator's generic refusal with SpamShield's, when SpamShield refused the submission.
	 *
	 * @param mixed $error_response The response: message, success, errors and so on.
	 * @return mixed The response.
	 */
	public function filter_submission_error( mixed $error_response ): mixed {
		$updated_response = $error_response;

		if ( '' !== $this->refusal_html && is_array( $error_response ) ) {
			$updated_response['message'] = $this->refusal_html;
		}

		return $updated_response;
	}

	/**
	 * Note whether the notification Forminator is building goes to the site. Its subject filter isn't told.
	 *
	 * @param mixed $recipients   The resolved addresses.
	 * @param mixed $notification The notification's settings.
	 * @return mixed The addresses, unchanged.
	 */
	public function note_notification_recipients( mixed $recipients, mixed $notification ): mixed {
		$this->is_site_notification = is_array( $notification ) && '' !== $this->get_first_valid_email( $this->get_recipient_setting( $notification ) );

		return $recipients;
	}

	/**
	 * Prefix the subject of a neutral message's notification to the site, not one to the visitor.
	 *
	 * @param mixed $subject The subject.
	 * @return mixed The subject.
	 */
	public function filter_mail_subject( mixed $subject ): mixed {
		return $this->is_neutral_delivery() && $this->is_site_notification && is_string( $subject ) ? $this->add_neutral_prefix( $subject ) : $subject;
	}

	/**
	 * Check whether the form being submitted takes a payment.
	 *
	 * @return bool True when it has a Stripe or PayPal field.
	 */
	private function is_payment_form(): bool {
		$form_info = class_exists( '\Forminator_CForm_Front_Action' ) ? \Forminator_CForm_Front_Action::$info : array();

		return ! empty( $form_info['stripe_field'] ) || ! empty( $form_info['paypal_field'] );
	}

	/**
	 * Get the recipients of all a form's notifications, as its settings hold them.
	 *
	 * @param int $form_id The form.
	 * @return string The recipients, comma-separated.
	 */
	private function get_form_recipients( int $form_id ): string {
		$form_model    = \Forminator_Base_Form_Model::get_model( $form_id );
		$notifications = is_object( $form_model ) && is_array( $form_model->notifications ?? null ) ? $form_model->notifications : array();

		return implode( ',', array_map( fn( $notification ) => is_array( $notification ) ? $this->get_recipient_setting( $notification ) : '', $notifications ) );
	}

	/**
	 * Get one notification's recipients setting: its list, or every address its routing rules name.
	 *
	 * @param array<string,mixed> $notification The notification's settings.
	 * @return string The recipients, comma-separated.
	 */
	private function get_recipient_setting( array $notification ): string {
		$is_routed     = 'routing' === ( $notification['email-recipients'] ?? '' );
		$routing_rules = $is_routed && is_array( $notification['routing'] ?? null ) ? $notification['routing'] : array();

		return $is_routed ? implode( ',', array_column( $routing_rules, 'email' ) ) : (string) ( $notification['recipients'] ?? '' );
	}

	/**
	 * Get the fields to check, without those marked no-check.
	 *
	 * @param array<int|string,mixed> $entry_items The submitted fields.
	 * @return array<int,array{type:string,label:string,value:string}> The fields.
	 */
	private function read_fields( array $entry_items ): array {
		$checked_fields = array();

		foreach ( $entry_items as $entry_item ) {
			$field_settings = is_array( $entry_item ) && is_array( $entry_item['field_array'] ?? null ) ? $entry_item['field_array'] : array();

			if ( empty( $field_settings ) || $this->has_nocheck_class( $field_settings['custom-class'] ?? '' ) ) {
				continue;
			}

			$checked_fields[] = array(
				'type'  => self::FIELD_TYPES[ (string) ( $entry_item['field_type'] ?? '' ) ] ?? 'other',
				'label' => (string) ( $field_settings['field_label'] ?? '' ),
				// Forminator hands textareas over with & and < as HTML entities.
				'value' => wp_specialchars_decode( $this->flatten_field_value( $entry_item['value'] ?? '' ), ENT_QUOTES ),
			);
		}

		return $checked_fields;
	}
}
