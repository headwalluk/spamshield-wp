<?php
/**
 * Fluent Forms Module
 *
 * @package SpamShield_WP
 * @since 0.8.0
 */

namespace SpamShield_WP\Modules;

use SpamShield_WP\Module;
use SpamShield_WP\Plugin;
use SpamShield_WP\Submission;
use SpamShield_WP\Verdict;

use function SpamShield_WP\get_activity_entry_url;
use function SpamShield_WP\get_neutral_subject_prefix;

use const SpamShield_WP\API_KIND_CONTACT_MESSAGE;
use const SpamShield_WP\LOG_LEVEL_DEBUG;
use const SpamShield_WP\MODULE_API_VERSION;
use const SpamShield_WP\PLUGIN_NAME;
use const SpamShield_WP\VERDICT_HAM;
use const SpamShield_WP\VERDICT_NEUTRAL;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * Checks Fluent Forms submissions as contact-message.
 *
 * Hooked on fluentform/validation_errors, the last step of Fluent's own validation, which runs
 * before the entry is stored or any notification is sent. An error added there is returned to
 * the visitor's form, and one whose key matches no field shows in the form's error list, as
 * HTML. Neutral messages are delivered with a subject prefix (or refused, if the site says so).
 * A refused message can carry a mailto: link in the error itself, so no script is needed.
 *
 * @since 0.8.0
 */
class Fluent_Forms_Module extends Module {

	/**
	 * The key of the error SpamShield adds. It matches no field, so Fluent lists it under the form.
	 */
	private const ERROR_KEY = '_spamshield';

	/**
	 * CSS class, in a field's Container Class setting, that keeps the field out of the check.
	 */
	private const NOCHECK_CLASS = 'spamshield-nocheck';

	/**
	 * Elements sent as fields. URL fields are left out, as in the GenerateBlocks module; choice,
	 * hidden, file and payment fields carry no free text.
	 */
	private const FIELD_ELEMENTS = array( 'input_text', 'input_email', 'phone', 'input_number' );

	/**
	 * The verdict for this request's submission, or null before one is checked.
	 *
	 * @var Verdict|null
	 */
	private ?Verdict $current_verdict = null;

	/**
	 * The form the current verdict belongs to.
	 *
	 * @var int
	 */
	private int $checked_form_id = 0;

	/**
	 * Get the module id.
	 *
	 * @return string The id.
	 */
	public function get_id(): string {
		return 'fluent-forms';
	}

	/**
	 * Get the label.
	 *
	 * @return string The label.
	 */
	public function get_label(): string {
		return 'Fluent Forms';
	}

	/**
	 * Get the description.
	 *
	 * @return string The description.
	 */
	public function get_description(): string {
		return __( 'Checks every Fluent Forms message before it is stored or sent. The visitor is told a refused message was not sent. Payment forms are not checked.', 'spamshield-wp' );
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
	 * Check whether Fluent Forms is loaded.
	 *
	 * @return bool True when it is.
	 */
	public function is_host_available(): bool {
		return defined( 'FLUENTFORM' ) && class_exists( '\FluentForm\App\Services\Form\SubmissionHandlerService' );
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
			$this->get_direct_email_schema( __( 'Leave empty to use the first fixed address in the form\'s email notifications.', 'spamshield-wp' ) )
		);
	}

	/**
	 * Get the legacy plugin's options for the import.
	 *
	 * @return array<string,string> Legacy option keys by option name.
	 */
	public function get_legacy_options(): array {
		return array(
			'enabled' => 'spam_shield_enable_fluentforms',
		);
	}

	/**
	 * Add the Fluent Forms hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'fluentform/validation_errors', array( $this, 'filter_validation_errors' ), 20, 4 );
		add_filter( 'fluentform/email_subject', array( $this, 'filter_email_subject' ), 20, 4 );
		add_filter( 'fluentform/filter_insert_data', array( $this, 'filter_insert_data' ) );
		add_action( 'fluentform/submission_inserted', array( $this, 'record_verdict' ), 5, 3 );
	}

	/**
	 * Check a submission that passed Fluent's own validation, refusing it when SpamShield says so.
	 *
	 * @param mixed $errors    Validation errors so far, keyed by field name.
	 * @param mixed $form_data The submitted values, keyed by field name.
	 * @param mixed $form      The Fluent form model.
	 * @param mixed $fields    The form's inputs, keyed by field name: element, raw, rules.
	 * @return mixed The errors, with SpamShield's added when it refuses the message.
	 */
	public function filter_validation_errors( mixed $errors, mixed $form_data, mixed $form, mixed $fields ): mixed {
		// A submission Fluent already refuses, or a payment form, is not checked.
		if ( ! is_array( $errors ) || ! empty( $errors ) || ! is_array( $form_data ) || ! is_array( $fields ) || ! is_object( $form ) || ! empty( $form->has_payment ) ) {
			return $errors;
		}

		$form_id               = (int) ( $form->id ?? 0 );
		$this->current_verdict = $this->check( $this->build_submission( $form_data, $fields, $form_id ) );
		$this->checked_form_id = $form_id;
		$is_refused            = $this->current_verdict->is_spam() || ( $this->current_verdict->is_neutral() && true === $this->get_option( 'reject_neutral' ) );
		$checked_errors        = $errors;

		if ( $is_refused ) {
			$checked_errors[ self::ERROR_KEY ] = $this->build_form_refusal( $form_id, $form_data, $fields );
			$this->log_block( $this->current_verdict, array( 'form' => $form_id ) );
		}

		return $checked_errors;
	}

	/**
	 * Prefix the subject of a neutral message's notification to the site, not one to the visitor.
	 *
	 * @param mixed $subject        The subject.
	 * @param mixed $notification   The notification's settings.
	 * @param mixed $submitted_data The submitted values.
	 * @param mixed $form           The Fluent form model.
	 * @return mixed The subject.
	 */
	public function filter_email_subject( mixed $subject, mixed $notification, mixed $submitted_data, mixed $form ): mixed {
		$subject_prefix  = get_neutral_subject_prefix();
		$is_neutral      = $this->current_verdict instanceof Verdict && VERDICT_NEUTRAL === $this->current_verdict->get_verdict();
		$is_checked_form = is_object( $form ) && (int) ( $form->id ?? 0 ) === $this->checked_form_id;
		$is_to_visitor   = is_array( $notification ) && 'field' === ( $notification['sendTo']['type'] ?? '' );
		$prefixed        = $subject;

		if ( $is_neutral && $is_checked_form && ! $is_to_visitor && '' !== $subject_prefix && is_string( $subject ) && ! str_starts_with( $subject, $subject_prefix ) ) {
			$prefixed = $subject_prefix . ' ' . $subject;
		}

		return $prefixed;
	}

	/**
	 * Record the resolved visitor IP on the entry, in place of the address Fluent found.
	 *
	 * @param mixed $insert_data The entry's columns: form_id, response, ip and so on.
	 * @return mixed The columns.
	 */
	public function filter_insert_data( mixed $insert_data ): mixed {
		$visitor_ip   = Plugin::instance()->get_visitor_ip()->get_ip();
		$updated_data = $insert_data;

		// Fluent sets ip to false when the site turns its IP logging off.
		if ( is_array( $insert_data ) && null !== $visitor_ip && is_string( $insert_data['ip'] ?? null ) && '' !== $insert_data['ip'] ) {
			$updated_data['ip'] = $visitor_ip;
		}

		return $updated_data;
	}

	/**
	 * Add SpamShield's verdict to the stored entry's activity log in Fluent Forms.
	 *
	 * @param mixed $entry_id  The new entry's id.
	 * @param mixed $form_data The submitted values.
	 * @param mixed $form      The Fluent form model.
	 */
	public function record_verdict( mixed $entry_id, mixed $form_data, mixed $form ): void {
		$verdict = $this->current_verdict;

		if ( ! $verdict instanceof Verdict || ! is_numeric( $entry_id ) || ! is_object( $form ) || (int) ( $form->id ?? 0 ) !== $this->checked_form_id ) {
			return;
		}

		do_action(
			'fluentform/log_data', // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Fluent Forms' own action, which writes to its entry log.
			array(
				'parent_source_id' => $this->checked_form_id,
				'source_type'      => 'submission_item',
				'source_id'        => (int) $entry_id,
				'component'        => PLUGIN_NAME,
				'status'           => $verdict->is_neutral() ? 'warning' : 'info',
				'title'            => PLUGIN_NAME,
				'description'      => $this->describe_verdict( $verdict ),
			)
		);
	}

	/**
	 * Describe a verdict for the entry's log: the result, and a link to its Activity entry.
	 *
	 * @param Verdict $verdict The verdict.
	 * @return string The description, as HTML.
	 */
	private function describe_verdict( Verdict $verdict ): string {
		$verdict_labels = array(
			VERDICT_HAM     => _x( 'not spam', 'SpamShield verdict', 'spamshield-wp' ),
			VERDICT_NEUTRAL => _x( 'uncertain', 'SpamShield verdict', 'spamshield-wp' ),
		);
		/* translators: 1: SpamShield's verdict, such as "not spam" or "uncertain", 2: the plugin name, SpamShield */
		$description = esc_html( sprintf( __( 'Checked by %2$s: %1$s.', 'spamshield-wp' ), $verdict_labels[ $verdict->get_verdict() ] ?? $verdict->get_verdict(), PLUGIN_NAME ) );

		if ( $verdict->get_activity_id() > 0 ) {
			$description .= sprintf( ' <a href="%s">%s</a>', esc_url( get_activity_entry_url( $verdict->get_activity_id() ) ), esc_html_x( 'See the check', 'link; view the details of this spam check', 'spamshield-wp' ) );
		}

		return $description;
	}

	/**
	 * Build the refusal shown in the form's error list, with a mailto: link when the offer is on.
	 *
	 * @param int                 $form_id   The form.
	 * @param array<string,mixed> $form_data The submitted values.
	 * @param array<string,mixed> $fields    The form's inputs.
	 * @return string The message, as HTML.
	 */
	private function build_form_refusal( int $form_id, array $form_data, array $fields ): string {
		$address = true === $this->get_option( 'direct_email' ) ? $this->get_direct_email_address( $form_id ) : '';

		return $this->build_refusal_html( $address, $this->collect_messages( $form_data, $fields ), 'a fixed address in one of the form\'s email notifications' );
	}

	/**
	 * Get the address to offer: the setting, else the first fixed address in the form's enabled notifications.
	 *
	 * @param int $form_id The form.
	 * @return string The address, or an empty string when there is none.
	 */
	private function get_direct_email_address( int $form_id ): string {
		$address = (string) $this->get_option( 'direct_email_address' );

		if ( '' === $address && class_exists( '\FluentForm\App\Models\FormMeta' ) ) {
			$notification_rows = \FluentForm\App\Models\FormMeta::where( 'form_id', $form_id )->where( 'meta_key', 'notifications' )->get();

			foreach ( $notification_rows as $notification_row ) {
				$notification = json_decode( (string) $notification_row->value, true );
				$is_fixed     = is_array( $notification ) && true === ( $notification['enabled'] ?? false ) && 'email' === ( $notification['sendTo']['type'] ?? '' );
				$recipients   = $is_fixed ? str_replace( '{wp.admin_email}', (string) get_option( 'admin_email' ), (string) ( $notification['sendTo']['email'] ?? '' ) ) : '';
				$valid_emails = array_values( array_filter( array_map( 'trim', explode( ',', $recipients ) ), 'is_email' ) );
				$address      = $valid_emails[0] ?? '';

				if ( '' !== $address ) {
					break;
				}
			}
		}

		return $address;
	}

	/**
	 * Map Fluent's submitted values onto a contact-message Submission.
	 *
	 * Textareas make the body; the first email field is the author's email; the first name
	 * field, or text field named like name, is the author's name; the first text field named
	 * like subject is the subject; other text, email, phone and number fields go in fields.
	 * With no textarea, those values become the body.
	 *
	 * @param array<string,mixed> $form_data The submitted values.
	 * @param array<string,mixed> $fields    The form's inputs.
	 * @param int                 $form_id   The form.
	 * @return Submission The submission.
	 */
	private function build_submission( array $form_data, array $fields, int $form_id ): Submission {
		$author         = array();
		$content        = array();
		$other_fields   = array();
		$fallback_parts = array();

		foreach ( $this->get_checked_inputs( $form_data, $fields ) as $field_name => $checked_input ) {
			$element     = $checked_input['element'];
			$field_value = $checked_input['value'];

			if ( in_array( $element, self::FIELD_ELEMENTS, true ) || 'input_name' === $element ) {
				$fallback_parts[] = $field_value;
			}

			if ( 'textarea' === $element ) {
				// The body is built from collect_messages() below.
			} elseif ( 'input_email' === $element && ! isset( $author['email'] ) ) {
				$author['email'] = $field_value;
			} elseif ( 'input_name' === $element && ! isset( $author['name'] ) ) {
				$author['name'] = $field_value;
			} elseif ( 'input_text' === $element && ! isset( $author['name'] ) && str_contains( $field_name, 'name' ) ) {
				$author['name'] = $field_value;
			} elseif ( 'input_text' === $element && ! isset( $content['subject'] ) && str_contains( $field_name, 'subject' ) ) {
				$content['subject'] = $field_value;
			} elseif ( in_array( $element, self::FIELD_ELEMENTS, true ) ) {
				$other_fields[ $field_name ] = $field_value;
			} else {
				// URL, choice, hidden, file and payment fields are not sent.
			}
		}

		$content['body'] = implode( "\n\n", $this->collect_messages( $form_data, $fields ) );

		// The API scores an empty body as malformed (content.sanity), so a form with no message
		// field sends its text values as the body instead.
		if ( '' === $content['body'] ) {
			$content['body'] = implode( ' ', $fallback_parts );
			$other_fields    = array();
			$this->log( LOG_LEVEL_DEBUG, sprintf( 'Form %d has no message field; its text values are sent as the body.', $form_id ) );
		}

		return new Submission(
			object_type: API_KIND_CONTACT_MESSAGE,
			reference: sprintf( 'ff-%d-%s', $form_id, strtolower( wp_generate_password( 12, false ) ) ),
			author: $author,
			content: $content,
			fields: $other_fields,
			user_id: get_current_user_id()
		);
	}

	/**
	 * Get the textarea values, in form order, for the body and the direct-email link.
	 *
	 * @param array<string,mixed> $form_data The submitted values.
	 * @param array<string,mixed> $fields    The form's inputs.
	 * @return array<int,string> The messages.
	 */
	private function collect_messages( array $form_data, array $fields ): array {
		$checked_inputs = $this->get_checked_inputs( $form_data, $fields );

		return array_values( array_map( fn( $checked_input ) => $checked_input['value'], array_filter( $checked_inputs, fn( $checked_input ) => 'textarea' === $checked_input['element'] ) ) );
	}

	/**
	 * Get the top-level inputs that hold a value and aren't marked no-check, with their element and flattened value.
	 *
	 * The parts of a name field (names[first_name]) are skipped: the name field joins them.
	 *
	 * @param array<string,mixed> $form_data The submitted values.
	 * @param array<string,mixed> $fields    The form's inputs.
	 * @return array<string,array{element:string,value:string}> Inputs keyed by field name.
	 */
	private function get_checked_inputs( array $form_data, array $fields ): array {
		$checked_inputs = array();

		foreach ( $fields as $field_name => $field_entry ) {
			$field_name  = (string) $field_name;
			$element     = is_array( $field_entry ) && is_string( $field_entry['element'] ?? null ) ? $field_entry['element'] : '';
			$field_value = str_contains( $field_name, '[' ) ? '' : $this->flatten_value( $form_data[ $field_name ] ?? null );

			if ( '' === $field_value || '' === $element || $this->is_nocheck_marked( $field_entry ) ) {
				continue;
			}

			$checked_inputs[ $field_name ] = array(
				'element' => $element,
				'value'   => $field_value,
			);
		}

		return $checked_inputs;
	}

	/**
	 * Check a field's Container Class setting for the no-check class.
	 *
	 * @param mixed $field_entry The field, with its raw settings.
	 * @return bool True when marked.
	 */
	private function is_nocheck_marked( mixed $field_entry ): bool {
		$container_class = is_array( $field_entry ) && is_string( $field_entry['raw']['settings']['container_class'] ?? null ) ? $field_entry['raw']['settings']['container_class'] : '';

		return in_array( self::NOCHECK_CLASS, preg_split( '/\s+/', $container_class, -1, PREG_SPLIT_NO_EMPTY ), true );
	}

	/**
	 * Turn a submitted value into one trimmed string: arrays (name parts, checkboxes) are joined with spaces.
	 *
	 * @param mixed $submitted_value The value.
	 * @return string The value.
	 */
	private function flatten_value( mixed $submitted_value ): string {
		$flat_value = '';

		if ( is_array( $submitted_value ) ) {
			$flat_value = implode( ' ', array_filter( array_map( fn( $value_part ) => is_scalar( $value_part ) ? trim( (string) $value_part ) : '', $submitted_value ) ) );
		} elseif ( is_scalar( $submitted_value ) ) {
			$flat_value = trim( (string) $submitted_value );
		} else {
			// Anything else is not a field value.
		}

		return $flat_value;
	}
}
