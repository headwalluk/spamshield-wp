<?php
/**
 * Elementor Pro Module
 *
 * @package SpamShield_WP
 * @since 3.1.0
 */

namespace SpamShield_WP\Modules;

use SpamShield_WP\Contact_Message_Module;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * Checks Elementor Pro form submissions as contact-message: the Form widget and version 4's atomic form.
 *
 * Form widget: checked on elementor_pro/forms/validation, after Elementor's field, CAPTCHA and
 * honeypot checks and before any action runs. A refusal is sent as Elementor's own error answer,
 * which it shows as HTML. Atomic form: checked on elementor_pro/atomic_forms/spam_check, which
 * answers with Elementor's own "flagged as spam" message, so there is no direct-email link.
 *
 * @since 3.1.0
 */
class Elementor_Pro_Module extends Contact_Message_Module {

	/**
	 * Elementor field types that are sent, and the type each is checked as.
	 */
	private const FIELD_TYPES = array(
		'text'     => 'text',
		'email'    => 'email',
		'tel'      => 'tel',
		'number'   => 'number',
		'textarea' => 'textarea',
	);

	/**
	 * Suffixes on the settings of the Form widget's two email actions, Email and Email 2.
	 */
	private const EMAIL_ACTION_SUFFIXES = array( '', '_2' );

	/**
	 * The reference stem of the atomic form last checked. Its email filter isn't told the form.
	 *
	 * @var string
	 */
	private string $atomic_stem = '';

	/**
	 * Get the module id.
	 *
	 * @return string The id.
	 */
	public function get_id(): string {
		return 'elementor-pro';
	}

	/**
	 * Get the label.
	 *
	 * @return string The label.
	 */
	public function get_label(): string {
		return 'Elementor Pro';
	}

	/**
	 * Get the description.
	 *
	 * @return string The description.
	 */
	public function get_description(): string {
		return __( 'Checks every message sent through an Elementor Pro form before it is stored or sent. The visitor is told a refused message was not sent.', 'spamshield-wp' );
	}

	/**
	 * Check whether Elementor Pro is loaded.
	 *
	 * @return bool True when it is.
	 */
	public function is_host_available(): bool {
		return defined( 'ELEMENTOR_PRO_VERSION' );
	}

	/**
	 * Get the legacy plugin's options for the import.
	 *
	 * @return array<string,string> Legacy option keys by option name.
	 */
	public function get_legacy_options(): array {
		return array(
			'enabled' => 'spam_shield_enable_elementor',
		);
	}

	/**
	 * Add the Elementor Pro hooks.
	 */
	public function register_hooks(): void {
		// Elementor's names. The first two are the Form widget's, the others the atomic form's.
		add_action( 'elementor_pro/forms/validation', array( $this, 'check_form_submission' ), 20, 2 );
		add_filter( 'elementor_pro/forms/record/actions_before', array( $this, 'prefix_email_actions' ), 20 );
		add_filter( 'elementor_pro/atomic_forms/spam_check', array( $this, 'filter_atomic_spam_check' ), 20, 4 );
		add_filter( 'elementor_pro/atomic_forms/email_headers', array( $this, 'prefix_atomic_email' ), PHP_INT_MAX );
	}

	/**
	 * Get the help for the direct-email address setting.
	 *
	 * @return string The help.
	 */
	protected function get_direct_email_help(): string {
		return __( 'Leave empty to use the address in the form\'s Email action. Elementor 4\'s new form element shows its own message, without this link.', 'spamshield-wp' );
	}

	/**
	 * Check a Form widget submission that passed Elementor's own checks, answering with a refusal when SpamShield says so.
	 *
	 * @param mixed $form_record  The Form_Record.
	 * @param mixed $ajax_handler The Ajax_Handler; its errors are the ones found so far.
	 */
	public function check_form_submission( mixed $form_record, mixed $ajax_handler ): void {
		$this->begin_submission();

		if ( ! is_object( $form_record ) || ! is_object( $ajax_handler ) || ! empty( $ajax_handler->errors ) ) {
			return;
		}

		$form_id        = sanitize_key( (string) $form_record->get_form_settings( 'id' ) );
		$checked_fields = $this->read_form_fields( (array) $form_record->get( 'fields' ), (array) $form_record->get_form_settings( 'form_fields' ) );

		if ( $this->check_message( $checked_fields, sprintf( 'el-%s', $form_id ), array( 'form' => $form_id ) ) ) {
			// send() ends the request. Returning instead would add Elementor's generic error to the refusal.
			$ajax_handler->add_error_message( $this->build_message_refusal( $checked_fields, $this->get_email_recipients( $form_record, '' ) ) );
			$ajax_handler->send();
		}
	}

	/**
	 * Prefix the subject of a neutral message's email actions, except one to the visitor.
	 *
	 * @param mixed $form_record The Form_Record, just before its actions run.
	 * @return mixed The record.
	 */
	public function prefix_email_actions( mixed $form_record ): mixed {
		if ( is_object( $form_record ) && $this->is_neutral_delivery( sprintf( 'el-%s', sanitize_key( (string) $form_record->get_form_settings( 'id' ) ) ) ) ) {
			$form_settings = (array) $form_record->get( 'form_settings' );

			foreach ( self::EMAIL_ACTION_SUFFIXES as $action_suffix ) {
				$subject_key = 'email_subject' . $action_suffix;

				$copies     = array_filter( array( $form_settings[ 'email_to_cc' . $action_suffix ] ?? '', $form_settings[ 'email_to_bcc' . $action_suffix ] ?? '' ), 'is_string' );
				$recipients = $this->get_email_recipients( $form_record, $action_suffix ) . ',' . implode( ',', $copies );

				if ( is_string( $form_settings[ $subject_key ] ?? null ) && $this->is_site_only( $recipients, $form_record->replace_setting_shortcodes( $recipients ) ) ) {
					$form_settings[ $subject_key ] = $this->add_neutral_prefix( $form_settings[ $subject_key ] );
				}
			}

			$form_record->set( 'form_settings', $form_settings );
		}

		return $form_record;
	}

	/**
	 * Check an atomic form's submission that passed Elementor's own checks.
	 *
	 * @param mixed $is_spam         Whether another check has already called it spam.
	 * @param mixed $form_fields     The submitted fields, unslashed: id, label, type, value.
	 * @param mixed $widget_settings The form's settings.
	 * @param mixed $post_id         The post the form is in.
	 * @return mixed True to refuse it.
	 */
	public function filter_atomic_spam_check( mixed $is_spam, mixed $form_fields, mixed $widget_settings, mixed $post_id ): mixed {
		$this->begin_submission();

		if ( true === $is_spam || ! is_array( $form_fields ) || ! is_numeric( $post_id ) ) {
			return $is_spam;
		}

		$checked_fields = array();

		foreach ( array_filter( $form_fields, 'is_array' ) as $form_field ) {
			$checked_fields[] = array(
				'type'  => self::FIELD_TYPES[ $this->flatten_field_value( $form_field['type'] ?? 'text' ) ] ?? 'other',
				'label' => sanitize_text_field( $this->flatten_field_value( $form_field['label'] ?? '' ) ),
				'value' => sanitize_textarea_field( $this->flatten_field_value( $form_field['value'] ?? '' ) ),
			);
		}

		$this->atomic_stem = sprintf( 'el-atomic-%d', (int) $post_id );

		return $this->check_message( $checked_fields, $this->atomic_stem, array( 'post' => (int) $post_id ) );
	}

	/**
	 * Prefix the atomic form's email about to be sent, for a neutral message. Elementor has no filter on its subject.
	 *
	 * @param mixed $email_headers The email's headers.
	 * @return mixed The headers, unchanged.
	 */
	public function prefix_atomic_email( mixed $email_headers ): mixed {
		if ( $this->is_neutral_delivery( $this->atomic_stem ) ) {
			// Elementor passes these headers straight to wp_mail().
			$this->prefix_form_mail( fn( $mail_atts ) => ( $mail_atts['headers'] ?? null ) === $email_headers );
		}

		return $email_headers;
	}

	/**
	 * Get an email action's To setting, which Elementor falls back to the site's admin address.
	 *
	 * @param object $form_record   The Form_Record.
	 * @param string $action_suffix One of EMAIL_ACTION_SUFFIXES.
	 * @return string The recipients, comma-separated.
	 */
	private function get_email_recipients( object $form_record, string $action_suffix ): string {
		$email_to = trim( (string) $form_record->get_form_settings( 'email_to' . $action_suffix ) );

		return '' !== $email_to ? $email_to : (string) get_option( 'admin_email' );
	}

	/**
	 * Get the Form widget's fields to check, without those marked no-check.
	 *
	 * @param array<string,mixed> $record_fields  The submitted fields, by field id: type, title, value.
	 * @param array<int,mixed>    $field_settings The widget's field settings.
	 * @return array<int,array{type:string,label:string,value:string}> The fields.
	 */
	private function read_form_fields( array $record_fields, array $field_settings ): array {
		$nocheck_fields = array_filter( $field_settings, fn( $field_setting ) => is_array( $field_setting ) && $this->has_nocheck_class( $field_setting['css_classes'] ?? '' ) );
		$nocheck_ids    = array_column( $nocheck_fields, 'custom_id' );
		$checked_fields = array();

		foreach ( $record_fields as $field_id => $record_field ) {
			if ( ! is_array( $record_field ) || in_array( (string) $field_id, $nocheck_ids, true ) ) {
				continue;
			}

			$field_title = trim( (string) ( $record_field['title'] ?? '' ) );

			$checked_fields[] = array(
				'type'  => self::FIELD_TYPES[ (string) ( $record_field['type'] ?? '' ) ] ?? 'other',
				'label' => '' !== $field_title ? $field_title : (string) $field_id,
				'value' => wp_unslash( $this->flatten_field_value( $record_field['value'] ?? '' ) ),
			);
		}

		return $checked_fields;
	}
}
