<?php
/**
 * Beaver Builder Module
 *
 * @package SpamShield_WP
 * @since 3.1.0
 */

namespace SpamShield_WP\Modules;

use SpamShield_WP\Contact_Message_Module;

use const SpamShield_WP\PLUGIN_NAME;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * Checks messages sent through two Beaver Builder contact forms as contact-message: its own Contact
 * Form module, and the one in Ultimate Addons for Beaver Builder (UABB).
 *
 * Both run at the last step before the host emails the message, after its nonce, terms and
 * reCAPTCHA checks. Beaver Builder: fl_module_contact_form_before_send. UABB has no such action, so
 * the module uses the uabb_from_email filter, applied once per message as the email is built. A
 * refusal ends the request with the host's own error answer. Beaver Builder shows its message as
 * HTML; UABB's script shows the module's fixed error text, without a direct-email link.
 *
 * @since 3.1.0
 */
class Beaver_Builder_Module extends Contact_Message_Module {

	/**
	 * The fields both contact forms post, and the type each is checked as.
	 */
	private const FIELD_TYPES = array(
		'name'    => 'name',
		'email'   => 'email',
		'subject' => 'text',
		'phone'   => 'tel',
		'message' => 'textarea',
	);

	/**
	 * Get the module id.
	 *
	 * @return string The id.
	 */
	public function get_id(): string {
		return 'beaver-builder';
	}

	/**
	 * Get the label.
	 *
	 * @return string The label.
	 */
	public function get_label(): string {
		return 'Beaver Builder';
	}

	/**
	 * Get the description.
	 *
	 * @return string The description.
	 */
	public function get_description(): string {
		return __( 'Checks messages sent through the Contact Form modules in Beaver Builder and Ultimate Addons for Beaver Builder, before any email is sent. The visitor is told a refused message was not sent.', 'spamshield-wp' );
	}

	/**
	 * Check whether Beaver Builder is loaded.
	 *
	 * @return bool True when it is.
	 */
	public function is_host_available(): bool {
		return defined( 'FL_BUILDER_VERSION' );
	}

	/**
	 * Get the legacy plugin's options for the import.
	 *
	 * @return array<string,string> Legacy option keys by option name.
	 */
	public function get_legacy_options(): array {
		return array(
			'enabled' => 'spam_shield_enable_beaver_builder',
		);
	}

	/**
	 * Add the Beaver Builder hooks.
	 */
	public function register_hooks(): void {
		add_action( 'fl_module_contact_form_before_send', array( $this, 'check_contact_form' ), PHP_INT_MAX, 3 );
		add_filter( 'uabb_from_email', array( $this, 'check_uabb_contact_form' ) );
	}

	/**
	 * Get the help for the direct-email address setting.
	 *
	 * @return string The help.
	 */
	protected function get_direct_email_help(): string {
		return __( 'Leave empty to use the address the form sends to. The Ultimate Addons form shows its own message, without this link.', 'spamshield-wp' );
	}

	/**
	 * Check Beaver Builder's contact form as it is about to be emailed.
	 *
	 * @param mixed $mail_recipient The address the form sends to.
	 * @param mixed $mail_subject   The email's subject.
	 * @param mixed $mail_message   The email's text.
	 */
	public function check_contact_form( mixed $mail_recipient, mixed $mail_subject = '', mixed $mail_message = '' ): void {
		$checked_fields = $this->read_fields();
		$reference_stem = 'bb-' . $this->get_node_id();

		if ( $this->check_message( $checked_fields, $reference_stem, array( 'form' => $this->get_node_id() ) ) ) {
			wp_send_json_error(
				array(
					'error'   => true,
					'message' => $this->build_message_refusal( $checked_fields, (string) $mail_recipient ),
				)
			);
		} elseif ( $this->is_neutral_delivery( $reference_stem ) ) {
			// Beaver Builder passes these straight to wp_mail().
			$this->prefix_form_mail( fn( $mail_atts ) => array( $mail_recipient, $mail_subject, $mail_message ) === array( $mail_atts['to'] ?? null, $mail_atts['subject'] ?? null, $mail_atts['message'] ?? null ) );
		} else {
			// Delivered as it is.
		}
	}

	/**
	 * Check UABB's contact form as its email is built.
	 *
	 * @param mixed $from_email The visitor's address.
	 * @return mixed The address, unchanged.
	 */
	public function check_uabb_contact_form( mixed $from_email ): mixed {
		$reference_stem = 'uabb-' . $this->get_node_id();

		if ( $this->check_message( $this->read_fields(), $reference_stem, array( 'form' => $this->get_node_id() ) ) ) {
			wp_send_json(
				array(
					'error'   => true,
					/* translators: %s is the plugin name, SpamShield */
					'message' => sprintf( __( 'Refused by %s.', 'spamshield-wp' ), PLUGIN_NAME ),
				)
			);
		} elseif ( $this->is_neutral_delivery( $reference_stem ) ) {
			$reply_to = $this->get_uabb_reply_to();
			$this->prefix_form_mail( fn( $mail_atts ) => is_array( $mail_atts['headers'] ?? null ) && in_array( $reply_to, $mail_atts['headers'], true ) );
		} else {
			// Delivered as it is.
		}

		return $from_email;
	}

	/**
	 * Get the Reply-To header UABB is about to put on the form's email, written as UABB writes it.
	 *
	 * @return string The header.
	 */
	private function get_uabb_reply_to(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- The host verified its nonce, and doesn't unslash these.
		$sender_name  = isset( $_POST['name'] ) ? sanitize_text_field( $_POST['name'] ) : '';
		$sender_email = isset( $_POST['email'] ) ? sanitize_text_field( $_POST['email'] ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.MissingUnslash

		return 'Reply-To:' . $sender_name . ' <' . $sender_email . '>';
	}

	/**
	 * Get the id of the module that was submitted.
	 *
	 * @return string The node id.
	 */
	private function get_node_id(): string {
		return isset( $_POST['node_id'] ) ? sanitize_key( wp_unslash( $_POST['node_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The host verified its nonce before the hooks this runs on.
	}

	/**
	 * Get the submitted fields to check.
	 *
	 * @return array<int,array{type:string,label:string,value:string}> The fields.
	 */
	private function read_fields(): array {
		$checked_fields = array();

		foreach ( self::FIELD_TYPES as $field_name => $field_type ) {
			$checked_fields[] = array(
				'type'  => $field_type,
				'label' => $field_name,
				'value' => isset( $_POST[ $field_name ] ) && is_string( $_POST[ $field_name ] ) ? trim( sanitize_textarea_field( wp_unslash( $_POST[ $field_name ] ) ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The host verified its nonce before the hooks this runs on.
			);
		}

		return $checked_fields;
	}
}
