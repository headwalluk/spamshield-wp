<?php
/**
 * Asgaros Forum Module
 *
 * @package SpamShield_WP
 * @since 0.8.0
 */

namespace SpamShield_WP\Modules;

use SpamShield_WP\Flood;
use SpamShield_WP\Module;
use SpamShield_WP\Option_Schema;
use SpamShield_WP\Plugin;
use SpamShield_WP\Submission;
use SpamShield_WP\Verdict;

use function SpamShield_WP\write_log;

use const SpamShield_WP\API_KIND_FORUM_POST;
use const SpamShield_WP\BLOCK_LOG_MARKER;
use const SpamShield_WP\LOG_LEVEL_WARNING;
use const SpamShield_WP\MODULE_API_VERSION;
use const SpamShield_WP\PLUGIN_NAME;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * Checks Asgaros Forum topics, replies and edits as forum-post, before Asgaros saves them.
 *
 * A refused submission is cancelled through the filter's add_topic, add_post or edit_post flag,
 * with the reason in its warning, so nothing is saved and no notification is sent. Forum
 * moderators and administrators are not checked. The optional topic limit counts saved topics
 * per member (per address for a guest) with a Flood counter, and refuses without an API call.
 *
 * @since 0.8.0
 */
class Asgaros_Forum_Module extends Module {

	/**
	 * The Flood bucket the topic limit counts under.
	 */
	private const TOPIC_LIMIT_BUCKET = 'asgaros-forum-topics';

	/**
	 * Get the module id.
	 *
	 * @return string The id.
	 */
	public function get_id(): string {
		return 'asgaros-forum';
	}

	/**
	 * Get the label.
	 *
	 * @return string The label; a product name.
	 */
	public function get_label(): string {
		return 'Asgaros Forum';
	}

	/**
	 * Get the switch's label.
	 *
	 * @return string The label.
	 */
	public function get_enabled_label(): string {
		return _x( 'Check new topics, replies and edits', 'setting switch; scan them for spam', 'spamshield-wp' );
	}

	/**
	 * Get the description.
	 *
	 * @return string The description.
	 */
	public function get_description(): string {
		return __( 'Checks every member\'s new topics, replies and edits before they are saved, so a refused post is never published and sends no notifications. Forum moderators and administrators are not checked.', 'spamshield-wp' );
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
	 * Check whether Asgaros Forum is loaded. It defines no version constant.
	 *
	 * @return bool True when its main class exists.
	 */
	public function is_host_available(): bool {
		return class_exists( 'AsgarosForum' );
	}

	/**
	 * Get the API kinds.
	 *
	 * @return array<int,string> The kinds.
	 */
	public function get_object_types(): array {
		return array( API_KIND_FORUM_POST );
	}

	/**
	 * Get the option schema.
	 *
	 * @return array<string,array<string,mixed>> The schema.
	 */
	public function get_option_schema(): array {
		return array(
			'reject_neutral'      => array(
				'type'    => Option_Schema::TYPE_BOOL,
				'default' => false,
				/* translators: %s is the plugin name, SpamShield */
				'label'   => sprintf( __( 'Also refuse posts %s is unsure about', 'spamshield-wp' ), PLUGIN_NAME ),
				'help'    => __( 'Off: they are published, and listed as uncertain under Activity. On: they are refused like spam, so some real posts will be lost.', 'spamshield-wp' ),
			),
			'topic_limit'         => array(
				'type'    => Option_Schema::TYPE_BOOL,
				'default' => false,
				'label'   => __( 'Limit how many topics one member can start in a short time', 'spamshield-wp' ),
				/* translators: %s is the plugin name, SpamShield */
				'help'    => sprintf( __( 'The limit applies even to topics that %s would allow, and uses none of your quota. Replies are not counted, and moderators are never limited. If the forum allows guests, they are counted by IP address.', 'spamshield-wp' ), PLUGIN_NAME ),
			),
			'topic_limit_count'   => array(
				'type'       => Option_Schema::TYPE_INT,
				'default'    => 5,
				'min'        => 0,
				'max'        => 100,
				'label'      => _x( 'Most new topics per member', 'setting; the maximum number of topics allowed', 'spamshield-wp' ),
				'help'       => __( 'The recommended limit is 5. To switch the limit off, enter 0.', 'spamshield-wp' ),
				'depends_on' => 'topic_limit',
			),
			'topic_limit_minutes' => array(
				'type'       => Option_Schema::TYPE_INT,
				'default'    => 60,
				'min'        => 0,
				'max'        => 1440,
				'label'      => __( 'Within (minutes)', 'spamshield-wp' ),
				'help'       => __( 'Recommended: 60. A member who reaches the limit can start topics again this many minutes later. 0 switches the limit off.', 'spamshield-wp' ),
				'depends_on' => 'topic_limit',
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
			'enabled'             => 'spam_shield_enable_asgaros_forum',
			'topic_limit'         => 'spam_shield_asgaros_topic_velocity',
			'topic_limit_count'   => 'spam_shield_asgaros_topic_velocity_count',
			'topic_limit_minutes' => 'spam_shield_asgaros_topic_velocity_window',
		);
	}

	/**
	 * Convert the legacy topic window from seconds to minutes; pass every other value through.
	 *
	 * @param string $option_name  The option name.
	 * @param mixed  $legacy_value The legacy value.
	 * @return mixed The value for this module's option.
	 */
	public function convert_legacy_value( string $option_name, mixed $legacy_value ): mixed {
		$converted_value = $legacy_value;

		if ( 'topic_limit_minutes' === $option_name && is_numeric( $legacy_value ) ) {
			$converted_value = (int) round( (int) $legacy_value / MINUTE_IN_SECONDS );
		}

		return $converted_value;
	}

	/**
	 * Add the Asgaros Forum hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'asgarosforum_filter_before_topic_submit', array( $this, 'filter_new_topic' ), 20 );
		add_filter( 'asgarosforum_filter_before_post_submit', array( $this, 'filter_new_post' ), 20 );
		add_filter( 'asgarosforum_filter_before_edit_post_submit', array( $this, 'filter_edited_post' ), 20 );
		add_action( 'asgarosforum_after_add_topic_submit', array( $this, 'count_saved_topic' ), 10, 6 );
	}

	/**
	 * Refuse a new topic over the member's topic limit, or one SpamShield refuses.
	 *
	 * @param mixed $add_topic Asgaros's topic: forum, subject, content, author, warning, add_topic and more.
	 * @return mixed The topic, with add_topic false and a warning when refused.
	 */
	public function filter_new_topic( mixed $add_topic ): mixed {
		if ( ! is_array( $add_topic ) || empty( $add_topic['add_topic'] ) ) {
			return $add_topic;
		}

		$author_id = (int) ( $add_topic['author'] ?? 0 );

		if ( ! $this->is_checked_user( $author_id ) ) {
			// Moderators and trusted members are not checked.
		} elseif ( $this->is_over_topic_limit( $author_id ) ) {
			$add_topic['add_topic'] = false;
			$add_topic['warning']   = __( 'You have started too many topics in a short time. Please wait a while before starting another.', 'spamshield-wp' );
		} else {
			$forum_id = (int) ( $add_topic['forum'] ?? 0 );
			$verdict  = $this->check(
				$this->build_submission(
					$author_id,
					sprintf( 'asgaros-topic-%d', $forum_id ),
					array(
						'title' => $this->as_unslashed_text( $add_topic['subject'] ?? null ),
						'body'  => $this->as_unslashed_text( $add_topic['content'] ?? null ),
					),
					array(
						'forum'       => $this->get_forum_name( $forum_id ),
						'isNewThread' => true,
					)
				)
			);

			if ( $this->is_refused( $verdict, array( 'forum' => $forum_id ) ) ) {
				$add_topic['add_topic'] = false;
				$add_topic['warning']   = $this->get_refusal_message();
			}
		}

		return $add_topic;
	}

	/**
	 * Refuse a new reply SpamShield refuses. Replies have no limit of their own.
	 *
	 * @param mixed $add_post Asgaros's reply: topic, forum, content, author, warning, add_post and more.
	 * @return mixed The reply, with add_post false and a warning when refused.
	 */
	public function filter_new_post( mixed $add_post ): mixed {
		if ( ! is_array( $add_post ) || empty( $add_post['add_post'] ) ) {
			return $add_post;
		}

		$author_id = (int) ( $add_post['author'] ?? 0 );
		$topic_id  = (int) ( $add_post['topic'] ?? 0 );

		if ( $this->is_checked_user( $author_id ) ) {
			$verdict = $this->check(
				$this->build_submission(
					$author_id,
					sprintf( 'asgaros-reply-%d', $topic_id ),
					array( 'body' => $this->as_unslashed_text( $add_post['content'] ?? null ) ),
					array(
						'forum'       => $this->get_forum_name( (int) ( $add_post['forum'] ?? 0 ) ),
						'threadId'    => $topic_id > 0 ? $topic_id : null,
						'isNewThread' => false,
						'postUrl'     => $this->get_topic_url( $topic_id ),
					)
				)
			);

			if ( $this->is_refused( $verdict, array( 'topic' => $topic_id ) ) ) {
				$add_post['add_post'] = false;
				$add_post['warning']  = $this->get_refusal_message();
			}
		}

		return $add_post;
	}

	/**
	 * Refuse an edit SpamShield refuses, so spam can't be added to a post that passed.
	 *
	 * @param mixed $edit_post Asgaros's edit: subject, content, editor, warning, edit_post and more.
	 * @return mixed The edit, with edit_post false and a warning when refused.
	 */
	public function filter_edited_post( mixed $edit_post ): mixed {
		if ( ! is_array( $edit_post ) || empty( $edit_post['edit_post'] ) ) {
			return $edit_post;
		}

		$editor_id = (int) ( $edit_post['editor'] ?? 0 );

		if ( $this->is_checked_user( $editor_id ) ) {
			$edited_ids = $this->get_edited_ids();
			$content    = array( 'body' => $this->as_unslashed_text( $edit_post['content'] ?? null ) );

			// Asgaros fills the subject with the topic's title for every post; only a first post owns it.
			if ( $edited_ids['is_first_post'] ) {
				$content['title'] = $this->as_unslashed_text( $edit_post['subject'] ?? null );
			}

			$verdict = $this->check(
				$this->build_submission(
					$editor_id,
					sprintf( 'asgaros-edit-%d', $edited_ids['post_id'] ),
					$content,
					array(
						'threadId'    => $edited_ids['topic_id'] > 0 ? $edited_ids['topic_id'] : null,
						'isNewThread' => false,
						'postUrl'     => $this->get_topic_url( $edited_ids['topic_id'] ),
					)
				)
			);

			if ( $this->is_refused( $verdict, array( 'post' => $edited_ids['post_id'] ) ) ) {
				$edit_post['edit_post'] = false;
				$edit_post['warning']   = $this->get_refusal_message();
			}
		}

		return $edit_post;
	}

	/**
	 * Count a saved topic towards its author's topic limit.
	 *
	 * @param mixed $post_id   The topic's first post.
	 * @param mixed $topic_id  The topic.
	 * @param mixed $subject   Its subject.
	 * @param mixed $content   Its content.
	 * @param mixed $topic_url Its link.
	 * @param mixed $author_id Its author, or 0 for a guest.
	 */
	public function count_saved_topic( mixed $post_id, mixed $topic_id, mixed $subject, mixed $content, mixed $topic_url, mixed $author_id ): void {
		$author_id   = is_numeric( $author_id ) ? (int) $author_id : 0;
		$topic_limit = $this->get_topic_limit();
		$poster_key  = $this->get_poster_key( $author_id );

		if ( $topic_limit instanceof Flood && '' !== $poster_key && $this->is_checked_user( $author_id ) ) {
			$topic_limit->record( $poster_key );
		}
	}

	/**
	 * Check whether a user's submissions are checked: everyone but forum moderators, unless a filter says otherwise.
	 *
	 * @param int $user_id The user, or 0 for a guest.
	 * @return bool True when checked.
	 */
	private function is_checked_user( int $user_id ): bool {
		/**
		 * Filter whether an Asgaros Forum user's topics, replies and edits are checked.
		 *
		 * Return false to trust a member, for example by role or post count. Forum
		 * moderators and administrators arrive as false.
		 *
		 * @since 0.8.0
		 * @param bool $is_checked True to check this user.
		 * @param int  $user_id    The user, or 0 for a guest.
		 */
		return (bool) apply_filters( 'spamshield_asgaros_forum_check_user', ! $this->is_forum_moderator( $user_id ), $user_id );
	}

	/**
	 * Check whether a poster has reached the topic limit, logging the refusal when so.
	 *
	 * @param int $author_id The author, or 0 for a guest.
	 * @return bool True when the topic is refused.
	 */
	private function is_over_topic_limit( int $author_id ): bool {
		$topic_limit = $this->get_topic_limit();
		$poster_key  = $this->get_poster_key( $author_id );
		$is_over     = $topic_limit instanceof Flood && '' !== $poster_key && $topic_limit->is_flooding( $poster_key );

		if ( $is_over ) {
			write_log(
				LOG_LEVEL_WARNING,
				sprintf( '%s module=%s object=%s reason=topic-limit poster=%s limit=%d window=%d', BLOCK_LOG_MARKER, $this->get_id(), API_KIND_FORUM_POST, $poster_key, $topic_limit->get_limit(), $topic_limit->get_window_secs() )
			);
		}

		return $is_over;
	}

	/**
	 * Get the topic limit's counter, when the limit is on and both its numbers are above 0.
	 *
	 * @return Flood|null The counter, or null when the limit is off or not configured.
	 */
	private function get_topic_limit(): ?Flood {
		$topic_count   = (int) $this->get_option( 'topic_limit_count' );
		$topic_minutes = (int) $this->get_option( 'topic_limit_minutes' );
		$topic_limit   = null;

		if ( true === $this->get_option( 'topic_limit' ) && $topic_count > 0 && $topic_minutes > 0 ) {
			$topic_limit = new Flood( self::TOPIC_LIMIT_BUCKET, $topic_count, $topic_minutes * MINUTE_IN_SECONDS );
		}

		return $topic_limit;
	}

	/**
	 * Decide whether a verdict refuses the submission, recording the block when it does.
	 *
	 * @param Verdict              $verdict      The verdict.
	 * @param array<string,scalar> $extra_fields Fields for the block log line.
	 * @return bool True for spam, and for neutral when the module refuses it.
	 */
	private function is_refused( Verdict $verdict, array $extra_fields ): bool {
		$is_refused = $verdict->is_spam() || ( $verdict->is_neutral() && true === $this->get_option( 'reject_neutral' ) );

		if ( $is_refused ) {
			$this->log_block( $verdict, $extra_fields );
		}

		return $is_refused;
	}

	/**
	 * Map a forum submission onto a forum-post Submission.
	 *
	 * @param int                 $user_id   The posting or editing user, or 0 for a guest.
	 * @param string              $reference The reference's prefix; a random suffix makes it unique.
	 * @param array<string,mixed> $content   title and body; the body is Asgaros's HTML.
	 * @param array<string,mixed> $context   forum, threadId, isNewThread, postUrl, as known.
	 * @return Submission The submission.
	 */
	private function build_submission( int $user_id, string $reference, array $content, array $context ): Submission {
		$forum_user = $user_id > 0 ? get_userdata( $user_id ) : false;
		$author     = array();
		$signals    = array( 'isLoggedIn' => $user_id > 0 );

		if ( $forum_user instanceof \WP_User ) {
			$author = array(
				'name'  => $forum_user->display_name,
				'email' => $forum_user->user_email,
			);

			$signals['accountAgeDays'] = max( 0, (int) floor( ( time() - (int) strtotime( $forum_user->user_registered . ' UTC' ) ) / DAY_IN_SECONDS ) );
		}

		return new Submission(
			object_type: API_KIND_FORUM_POST,
			reference: $reference . '-' . strtolower( wp_generate_password( 12, false ) ),
			author: $author,
			content: array_merge( $content, array( 'format' => 'html' ) ),
			context: $context,
			signals: $signals,
			user_id: $user_id
		);
	}

	/**
	 * Get the message shown to a poster whose submission is refused.
	 *
	 * @return string The message.
	 */
	private function get_refusal_message(): string {
		return __( 'Sorry, your post was refused by our spam filter.', 'spamshield-wp' );
	}

	/**
	 * Get the key a poster's topics are counted under: user-<id>, or the address for a guest.
	 *
	 * @param int $author_id The author, or 0 for a guest.
	 * @return string The key, or empty when a guest has no known address.
	 */
	private function get_poster_key( int $author_id ): string {
		return $author_id > 0 ? 'user-' . $author_id : (string) Plugin::instance()->get_visitor_ip()->get_ip();
	}

	/**
	 * Check whether a user is an Asgaros moderator or administrator.
	 *
	 * Uses Asgaros's own check when its instance is reachable; otherwise mirrors it, since the
	 * $asgarosforum global is not set under WP-CLI.
	 *
	 * @param int $user_id The user, or 0 for a guest.
	 * @return bool True for forum staff.
	 */
	private function is_forum_moderator( int $user_id ): bool {
		$forum_instance = $this->get_forum_instance();
		$is_moderator   = false;

		if ( $user_id < 1 ) {
			// A guest is never staff.
		} elseif ( null !== $forum_instance && is_object( $forum_instance->permissions ?? null ) && method_exists( $forum_instance->permissions, 'isModerator' ) ) {
			$is_moderator = (bool) $forum_instance->permissions->isModerator( $user_id );
		} else {
			$is_moderator = is_super_admin( $user_id )
				|| user_can( $user_id, 'administrator' ) // phpcs:ignore WordPress.WP.Capabilities.RoleFound -- Mirrors Asgaros's own isSiteAdministrator().
				|| in_array( get_user_meta( $user_id, 'asgarosforum_role', true ), array( 'administrator', 'moderator' ), true );
		}

		return $is_moderator;
	}

	/**
	 * Get the post and topic being edited, and whether the post opens its topic, from Asgaros's instance.
	 *
	 * @return array{post_id:int,topic_id:int,is_first_post:bool} The ids, 0 when unknown; an unknown post counts as first.
	 */
	private function get_edited_ids(): array {
		$forum_instance = $this->get_forum_instance();
		$post_id        = null !== $forum_instance && is_numeric( $forum_instance->current_post ?? null ) ? (int) $forum_instance->current_post : 0;
		$is_first_post  = true;

		if ( $post_id > 0 && method_exists( $forum_instance, 'is_first_post' ) ) {
			$is_first_post = (bool) $forum_instance->is_first_post( $post_id );
		}

		return array(
			'post_id'       => $post_id,
			'topic_id'      => null !== $forum_instance && is_numeric( $forum_instance->current_topic ?? null ) ? (int) $forum_instance->current_topic : 0,
			'is_first_post' => $is_first_post,
		);
	}

	/**
	 * Get a forum's name from Asgaros's instance.
	 *
	 * @param int $forum_id The forum.
	 * @return string The name, or empty when unknown.
	 */
	private function get_forum_name( int $forum_id ): string {
		$forum_instance = $this->get_forum_instance();
		$forum_row      = null;

		if ( $forum_id > 0 && null !== $forum_instance && is_object( $forum_instance->content ?? null ) && method_exists( $forum_instance->content, 'get_forum' ) ) {
			$forum_row = $forum_instance->content->get_forum( $forum_id );
		}

		return is_object( $forum_row ) ? $this->as_text( $forum_row->name ?? null ) : '';
	}

	/**
	 * Get a topic's link from Asgaros's instance.
	 *
	 * @param int $topic_id The topic.
	 * @return string The URL, or empty when unknown.
	 */
	private function get_topic_url( int $topic_id ): string {
		$forum_instance = $this->get_forum_instance();
		$topic_url      = '';

		if ( $topic_id > 0 && null !== $forum_instance && is_object( $forum_instance->rewrite ?? null ) && method_exists( $forum_instance->rewrite, 'get_link' ) ) {
			$topic_url = html_entity_decode( (string) $forum_instance->rewrite->get_link( 'topic', $topic_id ) );
		}

		return $topic_url;
	}

	/**
	 * Get Asgaros's main instance.
	 *
	 * @return \AsgarosForum|null The instance, or null when the global isn't set.
	 */
	private function get_forum_instance(): ?object {
		global $asgarosforum;

		return $asgarosforum instanceof \AsgarosForum ? $asgarosforum : null;
	}

	/**
	 * Read a value as a trimmed string.
	 *
	 * @param mixed $raw_value The value.
	 * @return string The string, or empty for a non-scalar.
	 */
	private function as_text( mixed $raw_value ): string {
		return is_scalar( $raw_value ) ? trim( (string) $raw_value ) : '';
	}

	/**
	 * Read one of Asgaros's posted values as a trimmed, unslashed string.
	 *
	 * Asgaros takes the subject and message from $_POST without wp_unslash(), so they arrive
	 * with WordPress's added slashes.
	 *
	 * @param mixed $raw_value The value.
	 * @return string The string, or empty for a non-scalar.
	 */
	private function as_unslashed_text( mixed $raw_value ): string {
		return is_scalar( $raw_value ) ? trim( wp_unslash( (string) $raw_value ) ) : '';
	}
}
