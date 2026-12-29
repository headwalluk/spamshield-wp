<?php
/**
 * Spectra Module
 *
 * @package SpamShield_WP
 * @since 3.1.0
 */

namespace SpamShield_WP\Modules;

use SpamShield_WP\Contact_Message_Module;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * Checks messages sent through Spectra's Form block (Ultimate Addons for Gutenberg) as contact-message.
 *
 * Spectra has no hook between receiving a form and emailing it, so the module runs on
 * check_ajax_referer, which WordPress fires as Spectra's handler verifies the nonce, its first
 * step. A refusal ends the request with Spectra's own error answer. The block's script then shows
 * the form's error message and nothing else, so there is no direct-email link to offer. The form
 * is submitted as labels and values with no field types, so types are worked out from both.
 *
 * @since 3.1.0
 */
class Spectra_Module extends Contact_Message_Module {

	/**
	 * The nonce action Spectra's form handler verifies.
	 */
	private const NONCE_ACTION = 'uagb_forms_ajax_nonce';

	/**
	 * What Spectra answers when a form can't be sent.
	 */
	private const ERROR_ANSWER = 400;

	/**
	 * Text of at least this many characters is taken as the message, whatever its label.
	 */
	private const MESSAGE_MIN_CHARS = 80;

	/**
	 * Get the module id.
	 *
	 * @return string The id.
	 */
	public function get_id(): string {
		return 'spectra';
	}

	/**
	 * Get the label.
	 *
	 * @return string The label.
	 */
	public function get_label(): string {
		return 'Spectra';
	}

	/**
	 * Get the description.
	 *
	 * @return string The description.
	 */
	public function get_description(): string {
		return __( 'Checks messages sent through Spectra\'s Form block, before any email is sent. The visitor sees the form\'s own error message when a message is refused.', 'spamshield-wp' );
	}

	/**
	 * Check whether Spectra is loaded.
	 *
	 * @return bool True when it is.
	 */
	public function is_host_available(): bool {
		return defined( 'UAGB_VER' );
	}

	/**
	 * Get the legacy plugin's options for the import.
	 *
	 * @return array<string,string> Legacy option keys by option name.
	 */
	public function get_legacy_options(): array {
		return array(
			'enabled' => 'spam_shield_enable_uagb',
		);
	}

	/**
	 * Add the Spectra hooks.
	 */
	public function register_hooks(): void {
		add_action( 'check_ajax_referer', array( $this, 'check_submission' ), 10, 2 );
	}

	/**
	 * Get the help for the direct-email address setting: none, as Spectra can't show the link.
	 *
	 * @return string Empty.
	 */
	protected function get_direct_email_help(): string {
		return '';
	}

	/**
	 * Check a form as Spectra verifies its nonce, answering with Spectra's error when it is refused.
	 *
	 * @param mixed $nonce_action The nonce action being verified, anywhere in WordPress.
	 * @param mixed $nonce_result 1 or 2 when the nonce is valid, false when it isn't.
	 */
	public function check_submission( mixed $nonce_action, mixed $nonce_result ): void {
		if ( self::NONCE_ACTION !== $nonce_action || false === $nonce_result ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Runs only once WordPress has verified Spectra's nonce.
		$block_id   = isset( $_POST['block_id'] ) ? sanitize_text_field( wp_unslash( $_POST['block_id'] ) ) : '';
		$post_id    = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		$form_json  = isset( $_POST['form_data'] ) && is_string( $_POST['form_data'] ) ? wp_unslash( $_POST['form_data'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON; each value is sanitised in read_fields().
		$form_items = json_decode( $form_json, true );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$reference_stem = sprintf( 'spectra-%s', sanitize_key( $block_id ) );

		// Spectra refuses a form without a post and block itself.
		if ( '' !== $block_id && $post_id > 0 && is_array( $form_items ) && ! empty( $form_items ) ) {
			if ( $this->check_message( $this->read_fields( $form_items ), $reference_stem, array( 'form' => $block_id ) ) ) {
				wp_send_json_error( self::ERROR_ANSWER );
			} elseif ( $this->is_neutral_delivery( $reference_stem ) ) {
				$this->prefix_form_mail( fn( $mail_atts ) => $this->is_form_mail( $mail_atts, $form_items ) );
			} else {
				// Delivered as it is.
			}
		}
	}

	/**
	 * Check whether an email is the form's: Spectra lists every value in it, escaped.
	 *
	 * @param array<string,mixed>     $mail_atts  The wp_mail() arguments.
	 * @param array<int|string,mixed> $form_items The form's values, by label.
	 * @return bool True when the email holds them all.
	 */
	private function is_form_mail( array $mail_atts, array $form_items ): bool {
		$mail_message   = is_string( $mail_atts['message'] ?? null ) ? $mail_atts['message'] : '';
		$text_values    = array_filter( $form_items, fn( $form_item ) => is_scalar( $form_item ) && '' !== trim( (string) $form_item ) );
		$missing_values = array_filter( $text_values, fn( $text_value ) => ! str_contains( $mail_message, esc_html( (string) $text_value ) ) );

		return ! empty( $text_values ) && empty( $missing_values );
	}

	/**
	 * Get the fields to check from the labels and values Spectra's script sends.
	 *
	 * @param array<int|string,mixed> $form_items Values by label, and the block's id under "id".
	 * @return array<int,array{type:string,label:string,value:string}> The fields.
	 */
	private function read_fields( array $form_items ): array {
		$checked_fields = array();

		foreach ( $form_items as $field_label => $field_value ) {
			// "id" is the block's own, and an array holds ticked choices.
			if ( 'id' === $field_label || ! is_scalar( $field_value ) ) {
				continue;
			}

			$label_text = trim( wp_strip_all_tags( (string) $field_label ) );
			$value_text = trim( sanitize_textarea_field( (string) $field_value ) );

			$checked_fields[] = array(
				'type'  => $this->guess_field_type( strtolower( $label_text ), $value_text ),
				'label' => $label_text,
				'value' => $value_text,
			);
		}

		return $checked_fields;
	}

	/**
	 * Work out a field's type from its label and value.
	 *
	 * @param string $field_label The label, in lower case.
	 * @param string $field_value The value.
	 * @return string The type.
	 */
	private function guess_field_type( string $field_label, string $field_value ): string {
		$field_type = 'text';

		if ( str_contains( $field_label, 'message' ) ) {
			$field_type = 'textarea';
		} elseif ( is_email( $field_value ) ) {
			$field_type = 'email';
		} elseif ( 1 === preg_match( '#^https?://\S+$#i', $field_value ) && 1 === preg_match( '/web|url|site|link/', $field_label ) ) {
			$field_type = 'url';
		} elseif ( str_contains( $field_value, "\n" ) || mb_strlen( $field_value ) >= self::MESSAGE_MIN_CHARS ) {
			$field_type = 'textarea';
		} elseif ( str_contains( $field_label, 'phone' ) ) {
			$field_type = 'tel';
		} else {
			// Left as text.
		}

		return $field_type;
	}
}
