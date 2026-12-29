<?php
/**
 * Module
 *
 * @package SpamShield_WP
 * @since 0.3.0
 */

namespace SpamShield_WP;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * The base of every module: what a module declares, and the services core gives it.
 *
 * An abstract class, not an interface, so core can add a method with a default without
 * breaking bundled modules. Contract: docs/developers/modules.md.
 *
 * @since 0.3.0
 */
abstract class Module {

	/**
	 * The module's own directory, without a trailing slash.
	 *
	 * @var string
	 */
	private string $module_directory;

	/**
	 * Build a module rooted in its own directory, so assets resolve from wherever it ships.
	 *
	 * @param string $module_directory Absolute path to the module's directory.
	 */
	public function __construct( string $module_directory ) {
		$this->module_directory = untrailingslashit( $module_directory );
	}

	/**
	 * Get the stable module id: lower case, hyphenated, never changed after release.
	 *
	 * @return string The id.
	 */
	abstract public function get_id(): string;

	/**
	 * Get the translated name shown on the settings page.
	 *
	 * @return string The label.
	 */
	abstract public function get_label(): string;

	/**
	 * Get a one-line translated description.
	 *
	 * @return string The description.
	 */
	abstract public function get_description(): string;

	/**
	 * Get the module API version the module was written against.
	 *
	 * @return int The version.
	 */
	abstract public function get_api_version(): int;

	/**
	 * Check whether the host plugin is loaded. Called from plugins_loaded on.
	 *
	 * @return bool True when it is.
	 */
	abstract public function is_host_available(): bool;

	/**
	 * Get the API kinds the module submits, verbatim.
	 *
	 * @return array<int,string> The kinds.
	 */
	abstract public function get_object_types(): array;

	/**
	 * Add the module's host hooks. Called only when every registry check passes.
	 */
	abstract public function register_hooks(): void;

	/**
	 * Add the hooks that clean up what the module has stored, such as erasing personal data on request.
	 *
	 * Called whenever the host is available, even while the module is switched off or paused.
	 *
	 * @since 3.1.0
	 */
	public function register_clean_up_hooks(): void {
	}

	/**
	 * Check whether the module is on until the site switches it off.
	 *
	 * @return bool True for message-checking modules; anything that can block a sale says false.
	 */
	public function is_enabled_by_default(): bool {
		return true;
	}

	/**
	 * Get the label of the module's on/off switch on the settings page.
	 *
	 * @since 0.8.0
	 * @return string The label; "Check <label> submissions" unless overridden.
	 */
	public function get_enabled_label(): string {
		/* translators: %s is a host plugin's name, such as Contact Form 7 */
		return sprintf( __( 'Check %s submissions', 'spamshield-wp' ), $this->get_label() );
	}

	/**
	 * Get the module's option schema, keyed by option name (see Option_Schema).
	 *
	 * @return array<string,array<string,mixed>> The schema.
	 */
	public function get_option_schema(): array {
		return array();
	}

	/**
	 * Get the schema entry for refusing neutral messages, for modules that deliver messages by email.
	 *
	 * @since 0.4.0
	 * @return array<string,mixed> The entry, for the name reject_neutral.
	 */
	final protected function get_reject_neutral_schema(): array {
		return array(
			'type'    => Option_Schema::TYPE_BOOL,
			'default' => false,
			/* translators: %s is the plugin name, SpamShield */
			'label'   => sprintf( __( 'Also refuse messages %s is unsure about', 'spamshield-wp' ), PLUGIN_NAME ),
			'help'    => __( 'Off: they are delivered with the subject prefix from the Protection tab. On: they are refused like spam, so some real messages will be lost.', 'spamshield-wp' ),
		);
	}

	/**
	 * Get the schema entries for the direct-email offer: direct_email, direct_email_address and direct_email_subject.
	 *
	 * @since 0.4.0
	 * @param string $address_help What an empty address falls back to, for the address field's help.
	 * @return array<string,array<string,mixed>> The entries, keyed by option name.
	 */
	final protected function get_direct_email_schema( string $address_help ): array {
		return array(
			'direct_email'         => array(
				'type'    => Option_Schema::TYPE_BOOL,
				'default' => false,
				'label'   => _x( 'Offer a direct email when a message is refused', 'setting switch; show the visitor a button to email the site themselves', 'spamshield-wp' ),
				/* translators: %s is the plugin name, SpamShield */
				'help'    => sprintf( __( 'Shows the visitor a button under the form that opens their own email program, addressed to you, with their message filled in. A real person caught by mistake can still reach you. Only shown when %s refused the message. The address is sent to the visitor\'s browser, so a spammer that runs scripts can read it.', 'spamshield-wp' ), PLUGIN_NAME ),
			),
			'direct_email_address' => array(
				'type'        => Option_Schema::TYPE_EMAIL,
				'default'     => '',
				'label'       => __( 'Direct email address', 'spamshield-wp' ),
				'help'        => $address_help,
				'depends_on'  => 'direct_email',
				'placeholder' => 'hello@example.com',
			),
			'direct_email_subject' => array(
				'type'       => Option_Schema::TYPE_STRING,
				'default'    => '',
				'label'      => __( 'Direct email subject', 'spamshield-wp' ),
				'help'       => __( 'Suggested subject; the visitor can change it. Leave empty for "Website enquiry" and the site\'s address.', 'spamshield-wp' ),
				'depends_on' => 'direct_email',
				'max_length' => DIRECT_EMAIL_SUBJECT_MAX_CHARS,
			),
		);
	}

	/**
	 * Build the refusal a visitor sees, as HTML, ending in a mailto: link when the direct-email offer is on.
	 *
	 * For hosts that show an error message as HTML, so the offer needs no script. With the offer on
	 * but no address, the refusal stands alone and a warning is logged.
	 *
	 * @since 0.8.0
	 * @param string            $address          The address to offer; empty when the offer is off or has none.
	 * @param array<int,string> $messages         The visitor's message fields, in form order, for the email's body.
	 * @param string            $address_fallback Where an empty address setting falls back to, for the warning.
	 * @return string The refusal.
	 */
	final protected function build_refusal_html( string $address, array $messages, string $address_fallback ): string {
		$refusal_html    = esc_html__( 'Sorry, our spam filter stopped your message, so it was not sent.', 'spamshield-wp' );
		$is_offer_on     = true === $this->get_option( 'direct_email' );
		$has_no_address  = '' === $address;
		$message_excerpt = mb_substr( implode( "\n\n", $messages ), 0, DIRECT_EMAIL_BODY_MAX_CHARS );

		if ( $is_offer_on && $has_no_address ) {
			$this->log( LOG_LEVEL_WARNING, sprintf( 'Direct email is on, but there is no address to offer: set one, or %s.', $address_fallback ) );
		} elseif ( $is_offer_on ) {
			$direct_email  = build_direct_email_offer( $address, (string) $this->get_option( 'direct_email_subject' ) );
			$mailto_url    = 'mailto:' . rawurlencode( $direct_email['address'] ) . '?subject=' . rawurlencode( $direct_email['subject'] ) . ( '' !== $message_excerpt ? '&body=' . rawurlencode( $message_excerpt ) : '' );
			$refusal_html .= sprintf( ' <a class="spamshield-direct-email" href="%s">%s</a>', esc_url( $mailto_url, array( 'mailto' ) ), esc_html( $direct_email['label'] ) );
		} else {
			// The offer is off.
		}

		return $refusal_html;
	}

	/**
	 * Get the legacy spam-shield plugin's options this module's options take over, read once by Legacy_Import.
	 *
	 * @since 0.4.0
	 * @return array<string,string> Legacy option keys, keyed by this module's option name ('enabled' or a schema name).
	 */
	public function get_legacy_options(): array {
		return array();
	}

	/**
	 * Convert a legacy option's value to this module's form before Legacy_Import sanitises it.
	 *
	 * @since 0.8.0
	 * @param string $option_name  The option name, as in get_legacy_options().
	 * @param mixed  $legacy_value The legacy plugin's stored value.
	 * @return mixed The value; unchanged unless overridden.
	 */
	public function convert_legacy_value( string $option_name, mixed $legacy_value ): mixed {
		return $legacy_value;
	}

	/**
	 * Get the module's version, for asset cache-busting.
	 *
	 * @return string The version.
	 */
	public function get_version(): string {
		return SPAMSHIELD_WP_VERSION;
	}

	/**
	 * Get the flood counter for a submission. Override to count under another bucket or limit.
	 *
	 * @since 0.6.0
	 * @param Submission $submission The submission.
	 * @return Flood|null The counter; null to count nothing. The API kind's default unless overridden.
	 */
	public function get_flood( Submission $submission ): ?Flood {
		return Plugin::instance()->get_checker()->get_default_flood( $submission->get_object_type() );
	}

	/**
	 * Check a submission through core's pipeline.
	 *
	 * @param Submission $submission The submission.
	 * @return Verdict The verdict.
	 */
	final public function check( Submission $submission ): Verdict {
		$submission->set_module_id( $this->get_id() );

		return Plugin::instance()->get_checker()->check( $submission, $this->get_flood( $submission ) );
	}

	/**
	 * Read one of the module's declared options, typed and defaulted.
	 *
	 * @param string $option_name A name from get_option_schema().
	 * @return mixed The value, or null for an undeclared name.
	 */
	final public function get_option( string $option_name ): mixed {
		$option_schema = $this->get_option_schema();
		$option_value  = null;

		if ( isset( $option_schema[ $option_name ] ) ) {
			$option_value = Plugin::instance()->get_settings()->read_option( $this->get_option_key( $option_name ), $option_schema[ $option_name ] );
		} else {
			$this->log( LOG_LEVEL_ERROR, sprintf( 'get_option( %s ): not in the option schema.', $option_name ) );
		}

		return $option_value;
	}

	/**
	 * Get the stored key for a module option: spamshield_, the id with underscores, then the name.
	 *
	 * @param string $option_name The option name.
	 * @return string The option key.
	 */
	final public function get_option_key( string $option_name ): string {
		return OPTION_PREFIX . str_replace( '-', '_', $this->get_id() ) . '_' . $option_name;
	}

	/**
	 * Get an absolute path inside the module's directory.
	 *
	 * @param string $relative_path Path relative to the module directory.
	 * @return string The path.
	 */
	final public function get_path( string $relative_path = '' ): string {
		return $this->module_directory . '/' . ltrim( $relative_path, '/' );
	}

	/**
	 * Get a URL inside the module's directory.
	 *
	 * @param string $relative_path Path relative to the module directory.
	 * @return string The URL.
	 */
	final public function get_url( string $relative_path = '' ): string {
		return plugins_url( ltrim( $relative_path, '/' ), $this->module_directory . '/index.php' );
	}

	/**
	 * Write a log line tagged with the module id.
	 *
	 * @param string $level   One of the LOG_LEVEL_* values.
	 * @param string $message The message.
	 */
	final public function log( string $level, string $message ): void {
		write_log( $level, sprintf( '[%s] %s', $this->get_id(), $message ) );
	}

	/**
	 * Record a block: the standard machine-readable log line, and the activity entry's outcome.
	 *
	 * @param Verdict              $verdict      The verdict that blocked.
	 * @param array<string,scalar> $extra_fields More key=value pairs, e.g. form id.
	 */
	final public function log_block( Verdict $verdict, array $extra_fields = array() ): void {
		$fields = array_merge(
			array(
				'module'  => $this->get_id(),
				'object'  => implode( ',', $this->get_object_types() ),
				'verdict' => $verdict->get_verdict(),
				'reason'  => $verdict->get_reason(),
				'rules'   => empty( $verdict->get_site_rules() ) ? '-' : implode( ',', $verdict->get_site_rules() ),
				'ip'      => '' !== $verdict->get_client_field( 'ip' ) ? $verdict->get_client_field( 'ip' ) : ( Plugin::instance()->get_visitor_ip()->get_ip() ?? '-' ),
				'id'      => $verdict->get_classification_id() ?? '-',
			),
			$extra_fields
		);

		$field_pairs = array();

		foreach ( $fields as $field_name => $field_value ) {
			$field_pairs[] = $field_name . '=' . preg_replace( '/\s+/', '_', (string) $field_value );
		}

		write_log( LOG_LEVEL_WARNING, BLOCK_LOG_MARKER . ' ' . implode( ' ', $field_pairs ) );
		Plugin::instance()->get_activity_log()->mark_blocked( $verdict->get_activity_id() );
	}
}
