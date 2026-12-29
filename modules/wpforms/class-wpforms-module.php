<?php
/**
 * WPForms Module
 *
 * @package SpamShield_WP
 * @since 3.1.0
 */

namespace SpamShield_WP\Modules;

use SpamShield_WP\Contact_Message_Module;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * Checks WPForms submissions (Lite and Pro) as contact-message.
 *
 * Hooked on wpforms_process, which runs once WPForms has validated the fields and run its own spam
 * checks, and before the entry is stored or any notification is sent. An error added to the form
 * there stops the submission and is shown above the submit button, as HTML.
 *
 * @since 3.1.0
 */
class Wpforms_Module extends Contact_Message_Module {

	/**
	 * WPForms field types that are sent, and the type each is checked as.
	 */
	private const FIELD_TYPES = array(
		'name'     => 'name',
		'email'    => 'email',
		'text'     => 'text',
		'phone'    => 'tel',
		'number'   => 'number',
		'textarea' => 'textarea',
		'richtext' => 'textarea',
	);

	/**
	 * Get the module id.
	 *
	 * @return string The id.
	 */
	public function get_id(): string {
		return 'wpforms';
	}

	/**
	 * Get the label.
	 *
	 * @return string The label.
	 */
	public function get_label(): string {
		return 'WPForms';
	}

	/**
	 * Get the description.
	 *
	 * @return string The description.
	 */
	public function get_description(): string {
		return __( 'Checks every WPForms message before it is stored or sent. The visitor is told a refused message was not sent. Payment forms are not checked.', 'spamshield-wp' );
	}

	/**
	 * Check whether WPForms is loaded, in a version with the obj() accessor.
	 *
	 * @return bool True when it is.
	 */
	public function is_host_available(): bool {
		return function_exists( 'wpforms' ) && method_exists( '\WPForms\WPForms', 'obj' );
	}

	/**
	 * Get the legacy plugin's options for the import.
	 *
	 * @return array<string,string> Legacy option keys by option name.
	 */
	public function get_legacy_options(): array {
		return array(
			'enabled' => 'spam_shield_enable_wpforms',
		);
	}

	/**
	 * Add the WPForms hooks.
	 */
	public function register_hooks(): void {
		add_action( 'wpforms_process', array( $this, 'check_submission' ), 20, 3 );
		add_filter( 'wpforms_entry_email_atts', array( $this, 'filter_email_atts' ), 20, 5 );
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
	 * Check a submission that passed WPForms' own checks, refusing it when SpamShield says so.
	 *
	 * @param mixed $entry_fields The formatted fields, by field id: name (the label), value, type.
	 * @param mixed $raw_entry    The submitted values.
	 * @param mixed $form_data    The form: id, fields, settings.
	 */
	public function check_submission( mixed $entry_fields, mixed $raw_entry, mixed $form_data ): void {
		$this->begin_submission();

		$form_process = wpforms()->obj( 'process' );

		if ( ! is_array( $entry_fields ) || ! is_array( $form_data ) || ! is_object( $form_process ) || ! isset( $form_data['id'] ) ) {
			return;
		}

		// WPForms refuses a submission with an error itself, and files one with a spam reason as spam.
		$form_id    = (int) $form_data['id'];
		$is_settled = ! empty( $form_process->errors[ $form_id ] ) || ! empty( $form_process->spam_reason );
		$is_payment = wpforms_has_payment( 'form', $form_data ) || wpforms_has_payment_gateway( $form_data );

		if ( ! $is_settled && ! $is_payment ) {
			$checked_fields = $this->read_fields( $entry_fields, is_array( $form_data['fields'] ?? null ) ? $form_data['fields'] : array() );

			if ( $this->check_message( $checked_fields, sprintf( 'wpf-%d', $form_id ), array( 'form' => $form_id ) ) ) {
				$form_process->errors[ $form_id ]['footer'] = $this->build_message_refusal( $checked_fields, implode( ',', $this->get_notification_recipients( $form_data ) ) );
			}
		}
	}

	/**
	 * Prefix the subject of a neutral message's notification to the site, not one to the visitor.
	 *
	 * @param mixed $email_atts      The notification: subject, address and so on.
	 * @param mixed $entry_fields    The formatted fields.
	 * @param mixed $raw_entry       The submitted values.
	 * @param mixed $form_data       The form.
	 * @param mixed $notification_id The notification's key in the form's settings.
	 * @return mixed The notification.
	 */
	public function filter_email_atts( mixed $email_atts, mixed $entry_fields, mixed $raw_entry, mixed $form_data, mixed $notification_id ): mixed {
		$updated_atts = $email_atts;

		if ( is_array( $email_atts ) && is_string( $email_atts['subject'] ?? null ) && is_array( $form_data ) && is_scalar( $notification_id ) && $this->is_neutral_delivery( sprintf( 'wpf-%d', (int) ( $form_data['id'] ?? 0 ) ) ) ) {
			$recipients  = $this->get_notification_recipients( $form_data );
			$copies      = $form_data['settings']['notifications'][ $notification_id ]['carboncopy'] ?? '';
			$copies      = isset( $email_atts['carboncopy'] ) && is_string( $copies ) ? $copies : '';
			$resolved_to = array_merge( $this->parse_addresses( $email_atts['address'] ?? '' ), $this->parse_addresses( $email_atts['carboncopy'] ?? '' ) );

			if ( $this->is_site_only( ( $recipients[ $notification_id ] ?? '' ) . ',' . $copies, $resolved_to ) ) {
				$updated_atts['subject'] = $this->add_neutral_prefix( $email_atts['subject'] );
			}
		}

		return $updated_atts;
	}

	/**
	 * Get each notification's Send To setting, as the form holds it.
	 *
	 * @param array<string,mixed> $form_data The form.
	 * @return array<int|string,string> The settings, by notification key.
	 */
	private function get_notification_recipients( array $form_data ): array {
		$notifications = is_array( $form_data['settings']['notifications'] ?? null ) ? $form_data['settings']['notifications'] : array();

		return array_map( fn( $notification ) => is_array( $notification ) && is_string( $notification['email'] ?? null ) ? $notification['email'] : '', $notifications );
	}

	/**
	 * Get the fields to check, without those marked no-check.
	 *
	 * @param array<int|string,mixed> $entry_fields   The formatted fields, by field id.
	 * @param array<int|string,mixed> $field_settings The form's field settings, by field id.
	 * @return array<int,array{type:string,label:string,value:string}> The fields.
	 */
	private function read_fields( array $entry_fields, array $field_settings ): array {
		$checked_fields = array();

		foreach ( $entry_fields as $field_id => $entry_field ) {
			if ( ! is_array( $entry_field ) || $this->has_nocheck_class( $field_settings[ $field_id ]['css'] ?? '' ) ) {
				continue;
			}

			$checked_fields[] = array(
				'type'  => self::FIELD_TYPES[ (string) ( $entry_field['type'] ?? '' ) ] ?? 'other',
				'label' => (string) ( $entry_field['name'] ?? '' ),
				'value' => $this->flatten_field_value( $entry_field['value'] ?? '' ),
			);
		}

		return $checked_fields;
	}
}
