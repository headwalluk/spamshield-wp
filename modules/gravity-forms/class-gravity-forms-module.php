<?php
/**
 * Gravity Forms Module
 *
 * @package SpamShield_WP
 * @since 3.1.0
 */

namespace SpamShield_WP\Modules;

use SpamShield_WP\Contact_Message_Module;

use const SpamShield_WP\META_GRAVITY_FORMS_VERDICT;
use const SpamShield_WP\VERDICT_NEUTRAL;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * Checks Gravity Forms submissions as contact-message.
 *
 * Hooked late on gform_validation, once the fields are valid on the form's last page and before
 * the entry is stored or sent. A refusal is shown through gform_validation_message, as HTML.
 * Gravity Forms can send notifications in a later request (the default on new installs since
 * 2.10), so a neutral verdict is kept as entry meta for the subject prefix to read.
 *
 * @since 3.1.0
 */
class Gravity_Forms_Module extends Contact_Message_Module {

	/**
	 * Gravity Forms input types that are sent, and the type each is checked as.
	 */
	private const FIELD_TYPES = array(
		'name'         => 'name',
		'email'        => 'email',
		'text'         => 'text',
		'post_title'   => 'text',
		'phone'        => 'tel',
		'number'       => 'number',
		'textarea'     => 'textarea',
		'post_content' => 'textarea',
		'post_excerpt' => 'textarea',
	);

	/**
	 * The validation context of a form checked ahead of its submission, which is checked when it is submitted.
	 */
	private const CONTEXT_VALIDATE_ONLY = 'api-validate';

	/**
	 * Refusals in this request, by form id.
	 *
	 * @var array<int,string>
	 */
	private array $refusals = array();

	/**
	 * Get the module id.
	 *
	 * @return string The id.
	 */
	public function get_id(): string {
		return 'gravity-forms';
	}

	/**
	 * Get the label.
	 *
	 * @return string The label.
	 */
	public function get_label(): string {
		return 'Gravity Forms';
	}

	/**
	 * Get the description.
	 *
	 * @return string The description.
	 */
	public function get_description(): string {
		return __( 'Checks every Gravity Forms message before it is stored or sent. The visitor is told a refused message was not sent. Forms with product fields are not checked.', 'spamshield-wp' );
	}

	/**
	 * Check whether Gravity Forms is loaded.
	 *
	 * @return bool True when it is.
	 */
	public function is_host_available(): bool {
		return class_exists( '\GFForms' ) && class_exists( '\GFCommon' );
	}

	/**
	 * Get the legacy plugin's options for the import.
	 *
	 * @return array<string,string> Legacy option keys by option name.
	 */
	public function get_legacy_options(): array {
		return array(
			'enabled' => 'spam_shield_enable_gravityforms',
		);
	}

	/**
	 * Add the Gravity Forms hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'gform_validation', array( $this, 'filter_validation' ), 50, 2 );
		add_filter( 'gform_validation_message', array( $this, 'filter_validation_message' ), 20, 2 );
		add_action( 'gform_entry_created', array( $this, 'record_neutral_verdict' ), 5 );
		add_filter( 'gform_notification', array( $this, 'filter_notification' ), 20, 3 );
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
	 * Check a submission that passed Gravity Forms' own validation, making it invalid when SpamShield refuses it.
	 *
	 * @param mixed $validation_result The result: is_valid, form, failed_validation_page.
	 * @param mixed $context           What asked for the validation: form-submit, api-submit or api-validate.
	 * @return mixed The result.
	 */
	public function filter_validation( mixed $validation_result, mixed $context = '' ): mixed {
		$form    = is_array( $validation_result ) && is_array( $validation_result['form'] ?? null ) ? $validation_result['form'] : array();
		$form_id = (int) ( $form['id'] ?? 0 );

		if ( self::CONTEXT_VALIDATE_ONLY !== $context ) {
			$this->begin_submission();
			unset( $this->refusals[ $form_id ] );
		}

		if ( empty( $form['id'] ) || empty( $validation_result['is_valid'] ) || self::CONTEXT_VALIDATE_ONLY === $context || ! \GFFormDisplay::is_last_page( $form ) || ! empty( \GFCommon::get_fields_by_type( $form, array( 'product' ) ) ) ) {
			return $validation_result;
		}

		$checked_fields = $this->read_fields( $form );
		$updated_result = $validation_result;

		if ( $this->check_message( $checked_fields, sprintf( 'gf-%d', $form_id ), array( 'form' => $form_id ) ) ) {
			$recipients                 = array_map( fn( $notification ) => is_array( $notification ) ? $this->get_recipient_setting( $notification ) : '', is_array( $form['notifications'] ?? null ) ? $form['notifications'] : array() );
			$this->refusals[ $form_id ] = $this->build_message_refusal( $checked_fields, implode( ',', $recipients ) );
			$updated_result['is_valid'] = false;
		}

		return $updated_result;
	}

	/**
	 * Show SpamShield's refusal in place of "Please review the fields below", in the same markup.
	 *
	 * @param mixed $message_markup The message, as HTML.
	 * @param mixed $form           The form.
	 * @return mixed The message.
	 */
	public function filter_validation_message( mixed $message_markup, mixed $form ): mixed {
		$refusal_html = is_array( $form ) ? ( $this->refusals[ (int) ( $form['id'] ?? 0 ) ] ?? '' ) : '';

		return '' !== $refusal_html ? sprintf( '<h2 class="gform_submission_error hide_summary"><span class="gform-icon gform-icon--circle-error"></span>%s</h2>', $refusal_html ) : $message_markup;
	}

	/**
	 * Keep a neutral verdict on the new entry, for the notifications to read.
	 *
	 * @param mixed $entry The entry.
	 */
	public function record_neutral_verdict( mixed $entry ): void {
		if ( is_array( $entry ) && ! empty( $entry['id'] ) && $this->is_neutral_delivery( sprintf( 'gf-%d', (int) ( $entry['form_id'] ?? 0 ) ) ) ) {
			gform_update_meta( (int) $entry['id'], META_GRAVITY_FORMS_VERDICT, VERDICT_NEUTRAL, (int) $entry['form_id'] );

			// Used once: another entry for the form needs its own check.
			$this->begin_submission();
		}
	}

	/**
	 * Prefix the subject of a neutral message's notification to the site, not one to the visitor.
	 *
	 * @param mixed $notification The notification's settings.
	 * @param mixed $form         The form.
	 * @param mixed $entry        The entry.
	 * @return mixed The settings.
	 */
	public function filter_notification( mixed $notification, mixed $form, mixed $entry ): mixed {
		$updated_notification = $notification;

		if ( is_array( $notification ) && is_string( $notification['subject'] ?? null ) && is_array( $form ) && is_array( $entry ) && ! empty( $entry['id'] ) && VERDICT_NEUTRAL === gform_get_meta( (int) $entry['id'], META_GRAVITY_FORMS_VERDICT ) ) {
			$recipients = implode( ',', array_filter( array( $this->get_recipient_setting( $notification ), (string) ( $notification['cc'] ?? '' ), (string) ( $notification['bcc'] ?? '' ) ) ) );

			// A notification to an email field names the field; the rest may hold merge tags.
			$to_field = 'field' === ( $notification['toType'] ?? '' ) ? (string) ( ! empty( $notification['toField'] ) ? $notification['toField'] : ( $notification['to'] ?? '' ) ) : '';
			$resolved = \GFCommon::replace_variables( $recipients, $form, $entry, false, false, false, 'text' ) . ',' . ( '' !== $to_field ? (string) rgar( $entry, $to_field ) : '' );

			if ( $this->is_site_only( $recipients, $resolved, $this->get_entry_addresses( $form, $entry ) ) ) {
				$updated_notification['subject'] = $this->add_neutral_prefix( $notification['subject'] );
			}
		}

		return $updated_notification;
	}

	/**
	 * Get the addresses the visitor typed, from the entry: the notification may be sent in a later request.
	 *
	 * @param array<string,mixed>     $form  The form.
	 * @param array<int|string,mixed> $entry The entry.
	 * @return array<int,string> The addresses.
	 */
	private function get_entry_addresses( array $form, array $entry ): array {
		$email_fields = \GFCommon::get_fields_by_type( $form, array( 'email' ) );

		return $this->parse_addresses( array_map( fn( $email_field ) => (string) rgar( $entry, (string) $email_field->id ), $email_fields ) );
	}

	/**
	 * Get one notification's recipients setting: its address list, or every address its routing rules name.
	 *
	 * @param array<string,mixed> $notification The notification's settings.
	 * @return string The recipients, comma-separated; a field id when it goes to an address the visitor typed.
	 */
	private function get_recipient_setting( array $notification ): string {
		$is_routed     = 'routing' === ( $notification['toType'] ?? '' );
		$routing_rules = $is_routed && is_array( $notification['routing'] ?? null ) ? $notification['routing'] : array();

		return $is_routed ? implode( ',', array_column( $routing_rules, 'email' ) ) : (string) ( $notification['to'] ?? '' );
	}

	/**
	 * Get the submitted fields to check, without hidden ones and those marked no-check.
	 *
	 * @param array<string,mixed> $form The form.
	 * @return array<int,array{type:string,label:string,value:string}> The fields.
	 */
	private function read_fields( array $form ): array {
		$checked_fields = array();

		foreach ( is_array( $form['fields'] ?? null ) ? $form['fields'] : array() as $form_field ) {
			$field_type = $form_field instanceof \GF_Field ? ( self::FIELD_TYPES[ $form_field->get_input_type() ] ?? 'other' ) : 'other';

			if ( 'other' === $field_type || $this->has_nocheck_class( $form_field->cssClass ) || \GFFormsModel::is_field_hidden( $form, $form_field, array() ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Gravity Forms' own property.
				continue;
			}

			$field_value = \GFFormsModel::get_field_value( $form_field );

			// An email field that asks for the address twice holds both.
			$field_value = 'email' === $field_type && is_array( $field_value ) ? reset( $field_value ) : $field_value;

			$checked_fields[] = array(
				'type'  => $field_type,
				'label' => (string) $form_field->label,
				'value' => $this->flatten_field_value( $field_value ),
			);
		}

		return $checked_fields;
	}
}
