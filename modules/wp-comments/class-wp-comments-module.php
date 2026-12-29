<?php
/**
 * WordPress Comments Module
 *
 * @package SpamShield_WP
 * @since 0.8.0
 */

namespace SpamShield_WP\Modules;

use SpamShield_WP\Module;
use SpamShield_WP\Option_Schema;
use SpamShield_WP\Plugin;
use SpamShield_WP\Submission;
use SpamShield_WP\Verdict;


use const SpamShield_WP\API_KIND_COMMENT;
use const SpamShield_WP\META_COMMENT_ACTIVITY_ID;
use const SpamShield_WP\META_COMMENT_CLASSIFICATION_ID;
use const SpamShield_WP\MODULE_API_VERSION;
use const SpamShield_WP\PLUGIN_NAME;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * Checks comments from visitors as comment, including WooCommerce product reviews.
 *
 * Spam goes to the Spam queue and an uncertain comment is held for moderation; a comment is
 * never refused outright. Comments by logged-in users, pingbacks and trackbacks are not checked.
 *
 * WordPress applies pre_comment_approved twice per comment, the first time before
 * pre_comment_user_ip, so the IP is resolved here and the second pass reuses the verdict.
 *
 * @since 0.8.0
 */
class Wp_Comments_Module extends Module {

	/**
	 * Comment types that are checked: ordinary comments ('' before WordPress 5.5) and product reviews.
	 */
	private const CHECKED_COMMENT_TYPES = array( '', 'comment', 'review' );

	/**
	 * The verdict for the comment being saved, until wp_insert_comment stores it.
	 *
	 * @var Verdict|null
	 */
	private ?Verdict $pending_verdict = null;

	/**
	 * The fingerprint of the comment the pending verdict belongs to.
	 *
	 * @var string
	 */
	private string $pending_fingerprint = '';

	/**
	 * Get the module id.
	 *
	 * @return string The id.
	 */
	public function get_id(): string {
		return 'wp-comments';
	}

	/**
	 * Get the label.
	 *
	 * @return string The label.
	 */
	public function get_label(): string {
		return _x( 'Comments', 'settings section heading; readers\' comments under blog posts', 'spamshield-wp' );
	}

	/**
	 * Get the switch's label.
	 *
	 * @return string The label.
	 */
	public function get_enabled_label(): string {
		return _x( 'Check comments from visitors', 'setting switch; scan them for spam', 'spamshield-wp' );
	}

	/**
	 * Get the description.
	 *
	 * @return string The description.
	 */
	public function get_description(): string {
		/* translators: %s is the plugin name, SpamShield */
		return sprintf( __( 'Checks comments, and WooCommerce product reviews, from visitors who are not logged in. Spam goes to the Spam list under Comments, and comments %s is unsure about wait for your approval.', 'spamshield-wp' ), PLUGIN_NAME );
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
	 * Comments are part of WordPress, so they are always available.
	 *
	 * @return bool True.
	 */
	public function is_host_available(): bool {
		return true;
	}

	/**
	 * Get the API kinds.
	 *
	 * @return array<int,string> The kinds.
	 */
	public function get_object_types(): array {
		return array( API_KIND_COMMENT );
	}

	/**
	 * Get the option schema.
	 *
	 * @return array<string,array<string,mixed>> The schema.
	 */
	public function get_option_schema(): array {
		return array(
			'block_url_field' => array(
				'type'    => Option_Schema::TYPE_BOOL,
				'default' => false,
				'label'   => _x( 'Treat comments that fill in the website field as spam', 'setting switch; comments whose author entered a website address', 'spamshield-wp' ),
				/* translators: %s is the plugin name, SpamShield */
				'help'    => sprintf( __( 'Real commenters rarely give a website, and spammers nearly always do. A comment with one goes straight to the Spam list, and its sender\'s address is reported to %s as a spammer.', 'spamshield-wp' ), PLUGIN_NAME ),
			),
		);
	}

	/**
	 * Get the legacy plugin's options for the import.
	 *
	 * @return array<string,string> Legacy option keys by option name.
	 */
	public function get_legacy_options(): array {
		return array(
			'enabled'         => 'spam_shield_check_comments',
			'block_url_field' => 'spam_shield_block_comment_urls',
		);
	}

	/**
	 * Add the comment hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'pre_comment_user_ip', array( $this, 'filter_comment_user_ip' ) );
		add_filter( 'pre_comment_approved', array( $this, 'filter_comment_approved' ), 20, 2 );
		add_action( 'wp_insert_comment', array( $this, 'store_verdict' ), 10, 1 );
	}

	/**
	 * Record the resolved visitor IP on a comment, in place of a proxy's REMOTE_ADDR.
	 *
	 * Only a value equal to REMOTE_ADDR is replaced, so an IP set by the caller is kept.
	 *
	 * @param mixed $comment_ip The IP WordPress is about to record.
	 * @return mixed The visitor IP when known, otherwise the incoming value.
	 */
	public function filter_comment_user_ip( mixed $comment_ip ): mixed {
		$visitor_ip  = Plugin::instance()->get_visitor_ip()->get_ip();
		$remote_addr = Plugin::instance()->get_visitor_ip()->get_remote_addr();

		return null !== $visitor_ip && null !== $remote_addr && $comment_ip === $remote_addr ? $visitor_ip : $comment_ip;
	}

	/**
	 * Check a visitor's comment, sending spam to the Spam queue and holding an uncertain one.
	 *
	 * @param mixed $approved     1, 0, 'spam', 'trash' or a WP_Error, from WordPress and earlier callbacks.
	 * @param mixed $comment_data The comment's data, as wp_new_comment() prepared it: still slashed.
	 * @return mixed The approval status.
	 */
	public function filter_comment_approved( mixed $approved, mixed $comment_data ): mixed {
		if ( ! is_int( $approved ) || ! is_array( $comment_data ) ) {
			return $approved;
		}

		// wp_new_comment() takes slashed data (wp_handle_comment_submission() wp_slash()es it) and passes it on so.
		$comment_data = wp_unslash( $comment_data );

		if ( ! $this->is_checked_comment( $comment_data ) ) {
			return $approved;
		}

		$fingerprint  = $this->get_fingerprint( $comment_data );
		$is_rechecked = $this->pending_verdict instanceof Verdict && $fingerprint === $this->pending_fingerprint;
		$verdict      = $is_rechecked ? $this->pending_verdict : $this->check( $this->build_submission( $comment_data ) );

		if ( $verdict->is_spam() ) {
			if ( ! $is_rechecked ) {
				$this->log_block( $verdict, array( 'post' => (int) ( $comment_data['comment_post_ID'] ?? 0 ) ) );
			}

			$approved = 'spam';
		} elseif ( $verdict->is_neutral() && 1 === $approved ) {
			$approved = 0;
		} else {
			// Ham, unchecked, or already held: WordPress's own decision stands.
		}

		$this->pending_verdict     = $verdict;
		$this->pending_fingerprint = $fingerprint;

		return $approved;
	}

	/**
	 * Store the checked verdict's classification id and activity entry on the new comment.
	 *
	 * @param mixed $comment_id The new comment's id.
	 */
	public function store_verdict( mixed $comment_id ): void {
		$verdict                   = $this->pending_verdict;
		$this->pending_verdict     = null;
		$this->pending_fingerprint = '';

		if ( ! $verdict instanceof Verdict || ! is_numeric( $comment_id ) ) {
			return;
		}

		if ( null !== $verdict->get_classification_id() ) {
			add_comment_meta( (int) $comment_id, META_COMMENT_CLASSIFICATION_ID, $verdict->get_classification_id(), true );
		}

		if ( $verdict->get_activity_id() > 0 ) {
			add_comment_meta( (int) $comment_id, META_COMMENT_ACTIVITY_ID, $verdict->get_activity_id(), true );
		}
	}

	/**
	 * Check whether a comment is one this module checks: a visitor's, of a checked type, with a body.
	 *
	 * @param array<string,mixed> $comment_data The comment's data.
	 * @return bool True when it is checked.
	 */
	private function is_checked_comment( array $comment_data ): bool {
		$comment_type = is_string( $comment_data['comment_type'] ?? null ) ? $comment_data['comment_type'] : '';
		$user_id      = (int) ( $comment_data['user_id'] ?? $comment_data['user_ID'] ?? 0 );
		$body         = is_string( $comment_data['comment_content'] ?? null ) ? trim( $comment_data['comment_content'] ) : '';

		return 0 === $user_id && in_array( $comment_type, self::CHECKED_COMMENT_TYPES, true ) && '' !== $body;
	}

	/**
	 * Fingerprint a comment by what wp_filter_comment() leaves alone, so both approval passes match.
	 *
	 * @param array<string,mixed> $comment_data The comment's data.
	 * @return string The fingerprint.
	 */
	private function get_fingerprint( array $comment_data ): string {
		$fingerprint_parts = array();

		foreach ( array( 'comment_post_ID', 'comment_parent', 'comment_type', 'comment_author_email' ) as $data_key ) {
			$fingerprint_parts[] = $this->as_text( $comment_data[ $data_key ] ?? null );
		}

		return md5( implode( "\n", $fingerprint_parts ) );
	}

	/**
	 * Map a comment onto a comment Submission.
	 *
	 * @param array<string,mixed> $comment_data The comment's data.
	 * @return Submission The submission.
	 */
	private function build_submission( array $comment_data ): Submission {
		$post_id      = (int) ( $comment_data['comment_post_ID'] ?? 0 );
		$parent_id    = (int) ( $comment_data['comment_parent'] ?? 0 );
		$author_email = $this->as_text( $comment_data['comment_author_email'] ?? null );
		$author_url   = $this->as_text( $comment_data['comment_author_url'] ?? null );
		$comment_ip   = (string) $this->filter_comment_user_ip( $this->as_text( $comment_data['comment_author_IP'] ?? null ) );
		$signals      = array( 'isLoggedIn' => false );

		if ( '' !== $author_email ) {
			$signals['priorApprovedCount'] = (int) get_comments(
				array(
					'author_email' => $author_email,
					'status'       => 'approve',
					'count'        => true,
				)
			);
		}

		if ( '' !== $author_url && true === $this->get_option( 'block_url_field' ) ) {
			$signals['forceSpam'] = true;
		}

		return new Submission(
			object_type: API_KIND_COMMENT,
			reference: sprintf( 'comment-%d-%s', $post_id, strtolower( wp_generate_password( 12, false ) ) ),
			author: array(
				'name'  => $this->as_text( $comment_data['comment_author'] ?? null ),
				'email' => $author_email,
				'url'   => $author_url,
			),
			content: array(
				'body'   => $this->as_text( $comment_data['comment_content'] ?? null ),
				'format' => 'html',
			),
			context: array(
				'postUrl'   => $post_id > 0 ? (string) get_permalink( $post_id ) : '',
				'postTitle' => $post_id > 0 ? get_the_title( $post_id ) : '',
				'parentId'  => $parent_id > 0 ? $parent_id : null,
			),
			signals: $signals,
			ip: '' !== $comment_ip ? $comment_ip : null
		);
	}

	/**
	 * Read a comment data value as a trimmed string.
	 *
	 * @param mixed $raw_value The value.
	 * @return string The string, or empty for a non-scalar.
	 */
	private function as_text( mixed $raw_value ): string {
		return is_scalar( $raw_value ) ? trim( (string) $raw_value ) : '';
	}
}
