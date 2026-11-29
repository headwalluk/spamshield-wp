<?php
/**
 * Submission
 *
 * @package SpamShield_WP
 * @since 0.3.0
 */

namespace SpamShield_WP;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * What a module hands core to check: one object of an API kind, in the API's own shape.
 *
 * Module contract: docs/developers/modules.md.
 *
 * @since 0.3.0
 */
class Submission {

	/**
	 * The API kind, verbatim (contact-message, comment, forum-post).
	 *
	 * @var string
	 */
	private string $object_type;

	/**
	 * The module's own id for the object, echoed back by the API.
	 *
	 * @var string
	 */
	private string $reference;

	/**
	 * Author block: name, email, url.
	 *
	 * @var array<string,mixed>
	 */
	private array $author;

	/**
	 * Content block: body, subject, title, format.
	 *
	 * @var array<string,mixed>
	 */
	private array $content;

	/**
	 * The form's other fields.
	 *
	 * @var array<string,mixed>
	 */
	private array $fields;

	/**
	 * Context block: postUrl, postTitle, parentId and so on.
	 *
	 * @var array<string,mixed>
	 */
	private array $context;

	/**
	 * Signals the module measured; anything it can't measure is left out.
	 *
	 * @var array<string,mixed>
	 */
	private array $signals;

	/**
	 * An IP the host recorded, or null for core's resolved visitor IP.
	 *
	 * @var string|null
	 */
	private ?string $ip;

	/**
	 * The submitting user's id, or 0 for a visitor.
	 *
	 * @var int
	 */
	private int $user_id;

	/**
	 * The id of the module that submitted it, stamped by Module::check().
	 *
	 * @var string
	 */
	private string $module_id = '';

	/**
	 * Build a submission. Use named arguments.
	 *
	 * @param string              $object_type An API kind.
	 * @param string              $reference   Unique, traceable id, at most 128 characters.
	 * @param array<string,mixed> $author      Author block.
	 * @param array<string,mixed> $content     Content block; content.body is required by the API.
	 * @param array<string,mixed> $fields      Other fields; never name, email, subject, url or title.
	 * @param array<string,mixed> $context     Context block.
	 * @param array<string,mixed> $signals     Signals block.
	 * @param string|null         $ip          The host's recorded IP, or null.
	 * @param int                 $user_id     The submitting user, or 0.
	 */
	public function __construct(
		string $object_type,
		string $reference = '',
		array $author = array(),
		array $content = array(),
		array $fields = array(),
		array $context = array(),
		array $signals = array(),
		?string $ip = null,
		int $user_id = 0
	) {
		$this->object_type = $object_type;
		$this->reference   = substr( $reference, 0, REFERENCE_MAX_LENGTH );
		$this->author      = $author;
		$this->content     = $content;
		$this->fields      = $fields;
		$this->context     = $context;
		$this->signals     = $signals;
		$this->ip          = $ip;
		$this->user_id     = $user_id;
	}

	/**
	 * Get the API kind.
	 *
	 * @return string The kind.
	 */
	public function get_object_type(): string {
		return $this->object_type;
	}

	/**
	 * Get the reference.
	 *
	 * @return string The reference; empty when none was given.
	 */
	public function get_reference(): string {
		return $this->reference;
	}

	/**
	 * Get the author block: name, email, url.
	 *
	 * @since 0.6.0
	 * @return array<string,mixed> The block.
	 */
	public function get_author(): array {
		return $this->author;
	}

	/**
	 * Get the content block: body, subject, title, format.
	 *
	 * @since 0.6.0
	 * @return array<string,mixed> The block.
	 */
	public function get_content(): array {
		return $this->content;
	}

	/**
	 * Get the form's other fields.
	 *
	 * @since 0.6.0
	 * @return array<string,mixed> The fields.
	 */
	public function get_fields(): array {
		return $this->fields;
	}

	/**
	 * Get the context block.
	 *
	 * @since 0.6.0
	 * @return array<string,mixed> The block.
	 */
	public function get_context(): array {
		return $this->context;
	}

	/**
	 * Get the IP the host recorded.
	 *
	 * @return string|null The IP, or null for core's resolved visitor IP.
	 */
	public function get_ip(): ?string {
		return $this->ip;
	}

	/**
	 * Get the submitting user's id.
	 *
	 * @return int The id, or 0 for a visitor.
	 */
	public function get_user_id(): int {
		return $this->user_id;
	}

	/**
	 * Get the submitting module's id.
	 *
	 * @return string The id; empty for a submission checked through the public function.
	 */
	public function get_module_id(): string {
		return $this->module_id;
	}

	/**
	 * Record which module submitted it. Called by Module::check().
	 *
	 * @param string $module_id The module id.
	 */
	public function set_module_id( string $module_id ): void {
		$this->module_id = $module_id;
	}

	/**
	 * Build the classify request body, with empty values and blocks left out.
	 *
	 * @param array<string,string> $client_block ip, userAgent, acceptLanguage, as known.
	 * @param array<string,mixed>  $policy_block The site-wide rules the kind takes; empty for none.
	 * @return array<string,mixed> The body, ready for wp_json_encode().
	 */
	public function to_request_body( array $client_block, array $policy_block = array() ): array {
		$content = $this->content;

		// The body is required, so an absent one is sent empty rather than left out.
		$content['body'] = mb_strcut( is_scalar( $content['body'] ?? null ) ? (string) $content['body'] : '', 0, CONTENT_BODY_MAX_BYTES, 'UTF-8' );

		$request_body = array(
			'reference' => $this->reference,
			'client'    => self::without_empty_values( $client_block ),
			'author'    => self::without_empty_values( $this->author ),
			'content'   => $content,
			'fields'    => self::without_empty_values( $this->fields ),
			'context'   => self::without_empty_values( $this->context ),
			'signals'   => $this->signals,
			'policy'    => $policy_block,
		);

		return array_filter( $request_body, fn( $block_value ) => array() !== $block_value && '' !== $block_value );
	}

	/**
	 * Drop null, empty-string and empty-array values from a block.
	 *
	 * @param array<string,mixed> $block_values The block.
	 * @return array<string,mixed> The block without them.
	 */
	private static function without_empty_values( array $block_values ): array {
		return array_filter( $block_values, fn( $block_value ) => null !== $block_value && '' !== $block_value && array() !== $block_value );
	}
}
