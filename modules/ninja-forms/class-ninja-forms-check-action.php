<?php
/**
 * Ninja Forms Check Action
 *
 * @package SpamShield_WP
 * @since 0.8.0
 */

namespace SpamShield_WP\Modules;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * The object Ninja Forms runs for SpamShield's check in its action loop.
 *
 * Ninja calls process() on whatever sits in Ninja_Forms()->actions under the action's type,
 * so this needs no Ninja base class. It is put there only for the request being checked, and
 * never saved to a form, so the form builder never lists it.
 *
 * @since 0.8.0
 */
class Ninja_Forms_Check_Action {

	/**
	 * Runs the check: (array $data, int $form_id) in, $data out.
	 *
	 * @var callable
	 */
	private $check_callback;

	/**
	 * Keep the callback that runs the check.
	 *
	 * @param callable $check_callback The module's check.
	 */
	public function __construct( callable $check_callback ) {
		$this->check_callback = $check_callback;
	}

	/**
	 * Run the check on the submission's data, as Ninja runs any action.
	 *
	 * @param mixed $action_settings The action's settings (unused: the check has none).
	 * @param mixed $form_id         The form.
	 * @param mixed $data            The submission's data: fields, settings, extra.
	 * @return mixed The data, with errors set when the message is refused.
	 */
	public function process( mixed $action_settings, mixed $form_id, mixed $data ): mixed {
		return is_array( $data ) ? call_user_func( $this->check_callback, $data, (int) $form_id ) : $data;
	}
}
