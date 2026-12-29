<?php
/**
 * Ninja Forms Module
 *
 * @package SpamShield_WP
 * @since 0.8.0
 */

namespace SpamShield_WP\Modules;

use SpamShield_WP\Module;
use SpamShield_WP\Submission;
use SpamShield_WP\Verdict;

use function SpamShield_WP\get_activity_entry_url;
use function SpamShield_WP\get_neutral_subject_prefix;

use const SpamShield_WP\API_KIND_CONTACT_MESSAGE;
use const SpamShield_WP\LOG_LEVEL_DEBUG;
use const SpamShield_WP\META_NINJA_FORMS_CHECK;
use const SpamShield_WP\MODULE_API_VERSION;
use const SpamShield_WP\PLUGIN_NAME;
use const SpamShield_WP\VERDICT_HAM;
use const SpamShield_WP\VERDICT_NEUTRAL;
use const SpamShield_WP\VERDICT_NONE;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

require_once __DIR__ . '/class-ninja-forms-check-action.php';

/**
 * Checks Ninja Forms submissions as contact-message.
 *
 * Ninja validates every field, then runs the form's actions in timing order, stopping as soon
 * as an action leaves errors in the submission's data. The module adds its own check to that
 * run, after the early actions (reCAPTCHA, Akismet) and before Save and Email, so only a
 * submission Ninja found valid is checked and a refused one is neither stored nor emailed.
 * The refusal is a form error, which Ninja shows under the form as HTML. Neutral messages are
 * delivered with a subject prefix on emails to the site (or refused, if the site says so).
 *
 * @since 0.8.0
 */
class Ninja_Forms_Module extends Module {

	/**
	 * The check's action type and id in Ninja's action run, and its key in Ninja_Forms()->actions.
	 */
	private const ACTION_TYPE = 'spamshield';

	/**
	 * The key of SpamShield's error in the submission's form errors.
	 */
	private const ERROR_KEY = 'spamshield';

	/**
	 * CSS class, in a field's Container class setting, that keeps the field out of the check.
	 */
	private const NOCHECK_CLASS = 'spamshield-nocheck';

	/**
	 * Field types sent as fields. Choice, hidden, file, payment and layout fields carry no free text.
	 */
	private const FIELD_TYPES = array( 'textbox', 'email', 'phone', 'number', 'address', 'city', 'zip' );

	/**
	 * Field types joined, in form order, as the author's name.
	 */
	private const NAME_TYPES = array( 'firstname', 'lastname' );

	/**
	 * Merge-tag prefixes in an email's To that address the visitor rather than the site.
	 */
	private const VISITOR_MERGE_TAGS = array( '{field:', '{user:' );

	/**
	 * Merge tags in an email's To that stand for the site's admin address.
	 */
	private const ADMIN_EMAIL_MERGE_TAGS = array( '{wp:admin_email}', '{system:admin_email}' );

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
		return 'ninja-forms';
	}

	/**
	 * Get the label.
	 *
	 * @return string The label.
	 */
	public function get_label(): string {
		return 'Ninja Forms';
	}

	/**
	 * Get the description.
	 *
	 * @return string The description.
	 */
	public function get_description(): string {
		return __( 'Checks every Ninja Forms message after the form\'s own checks, before it is saved or emailed. The visitor is told a refused message was not sent. Payment forms are not checked.', 'spamshield-wp' );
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
	 * Check whether Ninja Forms is loaded.
	 *
	 * @return bool True when it is.
	 */
	public function is_host_available(): bool {
		return function_exists( 'Ninja_Forms' ) && class_exists( '\NF_AJAX_Controllers_Submission' );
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
			$this->get_direct_email_schema( __( 'Leave empty to use the first fixed address in the form\'s email actions.', 'spamshield-wp' ) )
		);
	}

	/**
	 * Get the legacy plugin's options for the import.
	 *
	 * @return array<string,string> Legacy option keys by option name.
	 */
	public function get_legacy_options(): array {
		return array(
			'enabled' => 'spam_shield_enable_ninja_forms',
		);
	}

	/**
	 * Add the Ninja Forms hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'ninja_forms_submission_actions', array( $this, 'add_check_action' ), 20, 3 );

		// Before Ninja's merge tags (priority 10), so an email's To still shows who it is for.
		add_filter( 'ninja_forms_run_action_settings', array( $this, 'filter_action_settings' ), 5, 2 );
		add_action( 'nf_sub_edit_after_status', array( $this, 'render_submission_check' ) );
	}

	/**
	 * Add SpamShield's check to the submission's action run, after the early actions.
	 *
	 * @param mixed $actions    The actions to run, sorted by timing then priority.
	 * @param mixed $form_cache The form's settings, fields and actions.
	 * @param mixed $form_data  The submitted data.
	 * @return mixed The actions, with the check added unless the submission isn't checked.
	 */
	public function add_check_action( mixed $actions, mixed $form_cache, mixed $form_data ): mixed {
		// Builder previews and payment forms are not checked.
		if ( ! is_array( $actions ) || ( is_array( $form_data ) && ! empty( $form_data['settings']['is_preview'] ) ) ) {
			return $actions;
		}

		if ( $this->has_payment_action( $actions ) ) {
			$this->log( LOG_LEVEL_DEBUG, 'Form takes a payment; not checked.' );
			return $actions;
		}

		Ninja_Forms()->actions[ self::ACTION_TYPE ] = new Ninja_Forms_Check_Action( array( $this, 'check_submission' ) );

		$ordered_actions = array_values( $actions );
		$check_position  = count( $ordered_actions );

		foreach ( $ordered_actions as $action_position => $action_entry ) {
			if ( $this->get_action_timing( $action_entry ) >= 0 ) {
				$check_position = $action_position;
				break;
			}
		}

		$check_entry = array(
			'id'       => self::ACTION_TYPE,
			'settings' => array(
				'type'   => self::ACTION_TYPE,
				'active' => 1,
				'label'  => PLUGIN_NAME,
			),
		);

		array_splice( $ordered_actions, $check_position, 0, array( $check_entry ) );

		return $ordered_actions;
	}

	/**
	 * Check a submission Ninja found valid, refusing it when SpamShield says so.
	 *
	 * @param array<string,mixed> $data    The submission's data: fields keyed by id, settings, extra.
	 * @param int                 $form_id The form.
	 * @return array<string,mixed> The data, with a form error when refused, or the verdict in extra for the Save action.
	 */
	public function check_submission( array $data, int $form_id ): array {
		$fields                = is_array( $data['fields'] ?? null ) ? $data['fields'] : array();
		$this->current_verdict = $this->check( $this->build_submission( $fields, $form_id ) );
		$this->checked_form_id = $form_id;
		$is_refused            = $this->current_verdict->is_spam() || ( $this->current_verdict->is_neutral() && true === $this->get_option( 'reject_neutral' ) );
		$checked_data          = $data;

		if ( $is_refused ) {
			$checked_data['errors']['form'][ self::ERROR_KEY ] = $this->build_form_refusal( $form_id, $fields );
			$this->log_block( $this->current_verdict, array( 'form' => $form_id ) );
		} else {
			// Ninja's Save action stores extra values as the submission's post meta.
			$checked_data['extra'][ META_NINJA_FORMS_CHECK ] = array(
				'verdict'     => $this->current_verdict->get_verdict(),
				'activity_id' => $this->current_verdict->get_activity_id(),
			);
		}

		return $checked_data;
	}

	/**
	 * Prefix the subject of a neutral message's email to the site, not one to the visitor.
	 *
	 * @param mixed $action_settings The action's settings, before merge tags are replaced.
	 * @param mixed $form_id         The form.
	 * @return mixed The settings.
	 */
	public function filter_action_settings( mixed $action_settings, mixed $form_id ): mixed {
		$subject_prefix  = get_neutral_subject_prefix();
		$is_neutral      = $this->current_verdict instanceof Verdict && VERDICT_NEUTRAL === $this->current_verdict->get_verdict();
		$is_checked_form = is_numeric( $form_id ) && (int) $form_id === $this->checked_form_id;
		$is_email        = is_array( $action_settings ) && 'email' === ( $action_settings['type'] ?? '' ) && is_string( $action_settings['email_subject'] ?? null );
		$updated         = $action_settings;

		if ( $is_neutral && $is_checked_form && $is_email && '' !== $subject_prefix && ! $this->is_to_visitor( (string) ( $action_settings['to'] ?? '' ) ) && ! str_starts_with( $action_settings['email_subject'], $subject_prefix ) ) {
			$updated['email_subject'] = $subject_prefix . ' ' . $action_settings['email_subject'];
		}

		return $updated;
	}

	/**
	 * Show SpamShield's verdict beside a stored submission's status, with a link to its check.
	 *
	 * @param mixed $post The submission's post.
	 */
	public function render_submission_check( mixed $post ): void {
		$stored_check = $post instanceof \WP_Post ? get_post_meta( $post->ID, META_NINJA_FORMS_CHECK, true ) : null;

		if ( ! is_array( $stored_check ) ) {
			return;
		}

		$verdict_labels = array(
			VERDICT_HAM     => _x( 'not spam', 'SpamShield verdict', 'spamshield-wp' ),
			VERDICT_NEUTRAL => _x( 'uncertain', 'SpamShield verdict', 'spamshield-wp' ),
			VERDICT_NONE    => _x( 'not checked', 'SpamShield verdict; the check could not be made', 'spamshield-wp' ),
		);
		$stored_verdict = (string) ( $stored_check['verdict'] ?? '' );
		$activity_id    = (int) ( $stored_check['activity_id'] ?? 0 );

		/* translators: 1: SpamShield's verdict, such as "not spam" or "uncertain", 2: the plugin name, SpamShield */
		printf( '<br><span class="spamshield-ninja-forms-check">%s', esc_html( sprintf( __( '%2$s: %1$s', 'spamshield-wp' ), $verdict_labels[ $stored_verdict ] ?? $stored_verdict, PLUGIN_NAME ) ) );

		if ( $activity_id > 0 ) {
			printf( ' <a href="%s">%s</a>', esc_url( get_activity_entry_url( $activity_id ) ), esc_html_x( 'See the check', 'link; view the details of this spam check', 'spamshield-wp' ) );
		}

		echo '</span>';
	}

	/**
	 * Check whether an active action in the run takes a payment.
	 *
	 * @param array<int|string,mixed> $actions The actions.
	 * @return bool True when one does.
	 */
	private function has_payment_action( array $actions ): bool {
		$takes_payment = false;

		foreach ( $actions as $action_entry ) {
			$action_type       = is_array( $action_entry ) && is_string( $action_entry['settings']['type'] ?? null ) ? $action_entry['settings']['type'] : '';
			$registered_action = '' !== $action_type ? ( Ninja_Forms()->actions[ $action_type ] ?? null ) : null;
			$is_active         = is_array( $action_entry ) && ! empty( $action_entry['settings']['active'] );
			$is_payment_type   = $registered_action instanceof \NF_Actions_CollectPayment || 1 === preg_match( '/payment|paypal|stripe/i', $action_type );

			if ( $is_active && $is_payment_type ) {
				$takes_payment = true;
				break;
			}
		}

		return $takes_payment;
	}

	/**
	 * Get an action's timing from its registered class: -1 early, 0 normal, 1 late.
	 *
	 * @param mixed $action_entry The action, with its settings.
	 * @return int The timing; 0 when the class is unknown.
	 */
	private function get_action_timing( mixed $action_entry ): int {
		$action_type       = is_array( $action_entry ) && is_string( $action_entry['settings']['type'] ?? null ) ? $action_entry['settings']['type'] : '';
		$registered_action = '' !== $action_type ? ( Ninja_Forms()->actions[ $action_type ] ?? null ) : null;

		return is_object( $registered_action ) && method_exists( $registered_action, 'get_timing' ) ? (int) $registered_action->get_timing() : 0;
	}

	/**
	 * Check whether an email's To addresses the visitor, through a field or user merge tag.
	 *
	 * @param string $email_to The To setting.
	 * @return bool True when it does.
	 */
	private function is_to_visitor( string $email_to ): bool {
		return ! empty( array_filter( self::VISITOR_MERGE_TAGS, fn( $merge_tag_prefix ) => str_contains( $email_to, $merge_tag_prefix ) ) );
	}

	/**
	 * Build the refusal shown under the form, with a mailto: link when the offer is on.
	 *
	 * @param int                     $form_id The form.
	 * @param array<int|string,mixed> $fields  The submitted fields.
	 * @return string The message, as HTML.
	 */
	private function build_form_refusal( int $form_id, array $fields ): string {
		$address = true === $this->get_option( 'direct_email' ) ? $this->get_direct_email_address( $form_id ) : '';

		return $this->build_refusal_html( $address, $this->collect_messages( $fields ), 'a fixed address in one of the form\'s email actions' );
	}

	/**
	 * Get the address to offer: the setting, else the first fixed address in the form's active email actions.
	 *
	 * @param int $form_id The form.
	 * @return string The address, or an empty string when there is none.
	 */
	private function get_direct_email_address( int $form_id ): string {
		$address = (string) $this->get_option( 'direct_email_address' );

		if ( '' === $address ) {
			foreach ( Ninja_Forms()->form( $form_id )->get_actions() as $form_action ) {
				$is_active_email = is_object( $form_action ) && 'email' === $form_action->get_setting( 'type' ) && ! empty( $form_action->get_setting( 'active' ) );
				$email_to        = $is_active_email ? str_replace( self::ADMIN_EMAIL_MERGE_TAGS, (string) get_option( 'admin_email' ), (string) $form_action->get_setting( 'to' ) ) : '';
				$valid_emails    = array_values( array_filter( array_map( 'trim', explode( ',', $email_to ) ), 'is_email' ) );
				$address         = $valid_emails[0] ?? '';

				if ( '' !== $address ) {
					break;
				}
			}
		}

		return $address;
	}

	/**
	 * Map Ninja's submitted fields onto a contact-message Submission.
	 *
	 * Textareas make the body; the first email field is the author's email; first and last
	 * name fields, or else a textbox keyed like name, are the author's name; the first textbox
	 * keyed like subject is the subject; other text, email, phone, number and address fields go
	 * in fields. With no textarea, those values become the body.
	 *
	 * @param array<int|string,mixed> $fields  The submitted fields, keyed by id.
	 * @param int                     $form_id The form.
	 * @return Submission The submission.
	 */
	private function build_submission( array $fields, int $form_id ): Submission {
		$author         = array();
		$content        = array();
		$other_fields   = array();
		$name_parts     = array();
		$fallback_parts = array();

		foreach ( $this->get_checked_inputs( $fields ) as $checked_input ) {
			$field_type  = $checked_input['type'];
			$field_key   = $checked_input['key'];
			$field_value = $checked_input['value'];

			if ( in_array( $field_type, self::FIELD_TYPES, true ) || in_array( $field_type, self::NAME_TYPES, true ) ) {
				$fallback_parts[] = $field_value;
			}

			if ( 'textarea' === $field_type ) {
				// The body is built from collect_messages() below.
			} elseif ( 'email' === $field_type && ! isset( $author['email'] ) ) {
				$author['email'] = $field_value;
			} elseif ( in_array( $field_type, self::NAME_TYPES, true ) ) {
				$name_parts[] = $field_value;
			} elseif ( 'textbox' === $field_type && ! isset( $author['name'] ) && str_contains( $field_key, 'name' ) ) {
				$author['name'] = $field_value;
			} elseif ( 'textbox' === $field_type && ! isset( $content['subject'] ) && str_contains( $field_key, 'subject' ) ) {
				$content['subject'] = $field_value;
			} elseif ( in_array( $field_type, self::FIELD_TYPES, true ) ) {
				$other_fields[ $field_key ] = $field_value;
			} else {
				// Choice, hidden, file, payment and layout fields are not sent.
			}
		}

		if ( ! empty( $name_parts ) ) {
			$author['name'] = implode( ' ', $name_parts );
		}

		$content['body'] = implode( "\n\n", $this->collect_messages( $fields ) );

		// The API scores an empty body as malformed (content.sanity), so a form with no message
		// field sends its text values as the body instead.
		if ( '' === $content['body'] ) {
			$content['body'] = implode( ' ', $fallback_parts );
			$other_fields    = array();
			$this->log( LOG_LEVEL_DEBUG, sprintf( 'Form %d has no message field; its text values are sent as the body.', $form_id ) );
		}

		return new Submission(
			object_type: API_KIND_CONTACT_MESSAGE,
			reference: sprintf( 'nf-%d-%s', $form_id, strtolower( wp_generate_password( 12, false ) ) ),
			author: $author,
			content: $content,
			fields: $other_fields,
			user_id: get_current_user_id()
		);
	}

	/**
	 * Get the textarea values, in form order, for the body and the direct-email link.
	 *
	 * @param array<int|string,mixed> $fields The submitted fields.
	 * @return array<int,string> The messages.
	 */
	private function collect_messages( array $fields ): array {
		$message_inputs = array_filter( $this->get_checked_inputs( $fields ), fn( $checked_input ) => 'textarea' === $checked_input['type'] );

		return array_values( array_map( fn( $checked_input ) => $checked_input['value'], $message_inputs ) );
	}

	/**
	 * Get the fields that hold a value and aren't marked no-check, with their type, key and flattened value.
	 *
	 * @param array<int|string,mixed> $fields The submitted fields.
	 * @return array<int,array{type:string,key:string,value:string}> The fields, in form order.
	 */
	private function get_checked_inputs( array $fields ): array {
		$checked_inputs = array();

		foreach ( $fields as $field_entry ) {
			$field_type  = is_array( $field_entry ) && is_string( $field_entry['type'] ?? null ) ? $field_entry['type'] : '';
			$field_value = is_array( $field_entry ) ? $this->flatten_value( $field_entry['value'] ?? null ) : '';

			if ( '' === $field_value || '' === $field_type || $this->is_nocheck_marked( $field_entry ) ) {
				continue;
			}

			$checked_inputs[] = array(
				'type'  => $field_type,
				'key'   => is_scalar( $field_entry['key'] ?? null ) ? (string) $field_entry['key'] : '',
				'value' => $field_value,
			);
		}

		return $checked_inputs;
	}

	/**
	 * Check a field's Container class setting for the no-check class.
	 *
	 * @param mixed $field_entry The field, with its settings flattened in.
	 * @return bool True when marked.
	 */
	private function is_nocheck_marked( mixed $field_entry ): bool {
		$container_class = is_array( $field_entry ) && is_string( $field_entry['container_class'] ?? null ) ? $field_entry['container_class'] : '';

		return in_array( self::NOCHECK_CLASS, preg_split( '/\s+/', $container_class, -1, PREG_SPLIT_NO_EMPTY ), true );
	}

	/**
	 * Turn a submitted value into one trimmed string: arrays (checkbox lists) are joined with spaces.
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
