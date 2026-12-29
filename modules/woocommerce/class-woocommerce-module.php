<?php
/**
 * WooCommerce Module
 *
 * @package SpamShield_WP
 * @since 0.11.0
 */

namespace SpamShield_WP\Modules;

use SpamShield_WP\Flood;
use SpamShield_WP\Module;
use SpamShield_WP\Option_Schema;
use SpamShield_WP\Plugin;
use SpamShield_WP\Submission;
use SpamShield_WP\Verdict;

use const SpamShield_WP\API_KIND_IP;
use const SpamShield_WP\CHECKOUT_API_TIMEOUT_SECONDS;
use const SpamShield_WP\LOG_LEVEL_ERROR;
use const SpamShield_WP\META_ORDER_IP;
use const SpamShield_WP\MODULE_API_VERSION;
use const SpamShield_WP\PLUGIN_NAME;
use const SpamShield_WP\SITE_RULE_DATA_CENTRE;
use const SpamShield_WP\VERDICT_REASON_DATA_CENTRE;
use const SpamShield_WP\VERDICT_REASON_FAILED_ORDERS;
use const SpamShield_WP\VERDICT_SPAM;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * Protects the WooCommerce checkout: a failed-order limit per address, and data-centre blocks.
 *
 * Each checkout path is stopped where its caller understands a refusal: the classic checkout's
 * validation errors, a Store API error, a JSON error on the PayPal Payments and gateway calls.
 * Everything fails open, and shop managers are never refused. Only refusals are recorded in
 * Activity. Its filters: docs/developers/hooks-and-filters.md.
 *
 * @since 0.11.0
 */
class Woocommerce_Module extends Module {

	/**
	 * Checkout paths, recorded in Activity and the block log line.
	 */
	private const PATH_CLASSIC        = 'classic';
	private const PATH_STORE_API      = 'store-api';
	private const PATH_PAYPAL         = 'paypal';
	private const PATH_PAYMENT_METHOD = 'payment-method';

	/**
	 * The rule that refused, recorded with the path.
	 */
	private const RULE_DATA_CENTRE   = 'data-centre';
	private const RULE_FAILED_ORDERS = 'failed-orders';

	/**
	 * PayPal Payments' wc-ajax endpoints that create and approve a PayPal order, card payments included.
	 */
	private const PAYPAL_CHECKOUT_ACTIONS = array( 'ppc-create-order', 'ppc-approve-order' );

	/**
	 * Gateway calls that check a card or PayPal account while saving it, before the form is posted.
	 */
	private const PAYMENT_METHOD_ACTIONS = array(
		'wc_stripe_create_setup_intent',
		'wc_stripe_create_and_confirm_setup_intent',
		'ppc-create-setup-token',
		'ppc-create-payment-token',
	);

	/**
	 * The Store API checkout routes, under wc/store and wc/store/v1; /checkout/{id} pays an existing order.
	 */
	private const STORE_API_CHECKOUT_ROUTE = '#^/wc/store(?:/v[0-9]+)?/checkout(?:/[0-9]+)?$#';

	/**
	 * The error code of a refusal.
	 */
	private const ERROR_CODE = 'spamshield_woocommerce';

	/**
	 * Get the module id.
	 *
	 * @return string The id.
	 */
	public function get_id(): string {
		return 'woocommerce';
	}

	/**
	 * Get the label.
	 *
	 * @return string The label.
	 */
	public function get_label(): string {
		return 'WooCommerce';
	}

	/**
	 * Get the switch's label.
	 *
	 * @return string The label.
	 */
	public function get_enabled_label(): string {
		return __( 'Protect the WooCommerce checkout', 'spamshield-wp' );
	}

	/**
	 * Get the description, naming the checkout this site's checkout page uses.
	 *
	 * @return string The description.
	 */
	public function get_description(): string {
		$description = __( 'Refuses checkouts from addresses with too many recent failed orders, and, when switched on below, checkouts and saved payment methods from data centres (VPNs, proxies and hosting providers), where card-testing bots run. Shop managers are never refused. If an address can\'t be checked, the order goes through.', 'spamshield-wp' );

		if ( $this->is_block_checkout() ) {
			$description .= ' ' . __( 'This site\'s checkout page uses the block checkout, so the Store API switch is the one that applies to it.', 'spamshield-wp' );
		} elseif ( function_exists( 'wc_get_page_id' ) && wc_get_page_id( 'checkout' ) > 0 ) {
			$description .= ' ' . __( 'This site\'s checkout page uses the classic checkout, so the classic checkout switch is the one that applies to it.', 'spamshield-wp' );
		} else {
			// No checkout page set; nothing to say about it.
		}

		return $description;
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
	 * Check that WooCommerce is loaded.
	 *
	 * @return bool True when it is.
	 */
	public function is_host_available(): bool {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * Off until the site switches it on: it can refuse a sale.
	 *
	 * @return bool False.
	 */
	public function is_enabled_by_default(): bool {
		return false;
	}

	/**
	 * Get the API kinds: the address alone.
	 *
	 * @return array<int,string> The kinds.
	 */
	public function get_object_types(): array {
		return array( API_KIND_IP );
	}

	/**
	 * Get the option schema.
	 *
	 * @return array<string,array<string,mixed>> The schema.
	 */
	public function get_option_schema(): array {
		return array(
			'failed_orders_limit'                => array(
				'type'    => Option_Schema::TYPE_INT,
				'default' => 5,
				'min'     => 0,
				'max'     => 100,
				'label'   => __( 'Refuse checkout after this many failed orders from one address', 'spamshield-wp' ),
				'help'    => __( 'Recommended: 5. Counts orders whose payment failed, from the same address, within the time below. 0 switches the limit off.', 'spamshield-wp' ),
			),
			'failed_orders_window'               => array(
				'type'    => Option_Schema::TYPE_INT,
				'default' => 20,
				'min'     => 0,
				'max'     => 1440,
				'label'   => __( 'Within (minutes)', 'spamshield-wp' ),
				'help'    => __( 'The recommended time is 20 minutes. To switch the limit off, enter 0.', 'spamshield-wp' ),
			),
			'failed_orders_message'              => array(
				'type'       => Option_Schema::TYPE_STRING,
				'default'    => '',
				'label'      => _x( 'Message for a refused checkout', 'setting; the text shown to a shopper whose order was refused', 'spamshield-wp' ),
				'help'       => __( 'Shown at the checkout when the failed-order limit refuses it. Leave empty for the standard message.', 'spamshield-wp' ),
				'max_length' => 255,
			),
			'block_data_centres_classic'         => array(
				'type'    => Option_Schema::TYPE_BOOL,
				'default' => false,
				'label'   => _x( 'Refuse the classic checkout and PayPal payments from data centres', 'setting switch; block orders from shoppers who connect from a data centre', 'spamshield-wp' ),
				'help'    => __( 'Covers the classic (shortcode) checkout, whatever the payment method, and PayPal Payments\' own order requests, which card-testing bots use. A real shopper using a VPN is asked to switch it off.', 'spamshield-wp' ),
			),
			'block_data_centres_store_api'       => array(
				'type'    => Option_Schema::TYPE_BOOL,
				'default' => false,
				'label'   => _x( 'Refuse the block checkout (Store API) from data centres', 'setting switch; refuse orders placed with the WooCommerce Checkout block by shoppers who connect from a data centre', 'spamshield-wp' ),
				'help'    => __( 'Covers the Checkout block and anything else that places orders through the Store API. A real shopper using a VPN is asked to switch it off.', 'spamshield-wp' ),
			),
			'block_data_centres_payment_methods' => array(
				'type'    => Option_Schema::TYPE_BOOL,
				'default' => false,
				'label'   => _x( 'Refuse saving payment methods from data centres', 'setting switch; block shoppers who connect from a data centre from saving a payment card', 'spamshield-wp' ),
				'help'    => __( 'Covers My Account\'s Add payment method page, and the Stripe and PayPal Payments requests that check a card while saving it, which card-testing bots use without placing an order. To refuse new accounts from data centres too, use the Account registration module\'s switch.', 'spamshield-wp' ),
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
			'enabled'                            => 'spam_shield_enable_woo',
			// The legacy keys carry a typo ("fialed"); they are the stored names.
			'failed_orders_limit'                => 'spam_shield_woo_repeated_fialed_orders_count',
			'failed_orders_window'               => 'spam_shield_woo_repeated_fialed_orders_window',
			'failed_orders_message'              => 'spam_shield_woo_repeated_fialed_message',
			'block_data_centres_classic'         => 'spam_shield_woo_block_dc_classic',
			'block_data_centres_store_api'       => 'spam_shield_woo_block_dc_rest',
			'block_data_centres_payment_methods' => 'spam_shield_woo_block_dc_add_payment_method',
		);
	}

	/**
	 * Convert the legacy window from seconds to minutes.
	 *
	 * @param string $option_name  The option name.
	 * @param mixed  $legacy_value The legacy plugin's stored value.
	 * @return mixed The value.
	 */
	public function convert_legacy_value( string $option_name, mixed $legacy_value ): mixed {
		$converted_value = $legacy_value;

		if ( 'failed_orders_window' === $option_name && is_numeric( $legacy_value ) ) {
			$converted_value = (int) round( (int) $legacy_value / MINUTE_IN_SECONDS );
		}

		return $converted_value;
	}

	/**
	 * Count nothing in core's flood counter: the module doesn't go through the pipeline.
	 *
	 * @param Submission $submission The submission.
	 * @return Flood|null Null.
	 */
	public function get_flood( Submission $submission ): ?Flood {
		return null;
	}

	/**
	 * Add the checkout, order and payment-method hooks.
	 */
	public function register_hooks(): void {
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'check_classic_checkout' ), 20, 2 );
		add_filter( 'rest_request_before_callbacks', array( $this, 'check_store_api_checkout' ), 10, 3 );

		// Priority 1: PayPal Payments answers these at 10.
		foreach ( self::PAYPAL_CHECKOUT_ACTIONS as $paypal_action ) {
			add_action( 'wc_ajax_' . $paypal_action, array( $this, 'check_paypal_request' ), 1 );
		}

		add_action( 'woocommerce_checkout_create_order', array( $this, 'record_order_ip' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( $this, 'record_order_ip' ) );

		add_action( 'template_redirect', array( $this, 'check_payment_method_page' ) );
		add_filter( 'woocommerce_add_payment_method_form_is_valid', array( $this, 'filter_payment_method_form' ), 20 );

		// On init, so a theme's spamshield_woocommerce_payment_method_actions callback is in place.
		add_action( 'init', array( $this, 'add_payment_method_action_hooks' ), 20 );
	}

	/**
	 * Erase the address kept on an order with the order's personal data, whether or not the module is on.
	 *
	 * @since 3.1.0
	 */
	public function register_clean_up_hooks(): void {
		add_action( 'woocommerce_privacy_remove_order_personal_data', array( $this, 'erase_order_ip' ) );
	}

	/**
	 * Refuse a classic checkout, adding the refusal to WooCommerce's validation errors so no order is created.
	 *
	 * @param mixed $posted_data The posted checkout fields.
	 * @param mixed $errors      WooCommerce's validation errors.
	 */
	public function check_classic_checkout( mixed $posted_data, mixed $errors ): void {
		// Already refused by WooCommerce or another check: nothing to add.
		if ( ! $errors instanceof \WP_Error || $errors->has_errors() ) {
			return;
		}

		$billing_name  = is_array( $posted_data ) ? trim( $this->as_text( $posted_data['billing_first_name'] ?? null ) . ' ' . $this->as_text( $posted_data['billing_last_name'] ?? null ) ) : '';
		$billing_email = is_array( $posted_data ) ? $this->as_text( $posted_data['billing_email'] ?? null ) : '';
		$refusal       = $this->get_checkout_refusal( self::PATH_CLASSIC, $billing_name, $billing_email );

		if ( '' !== $refusal ) {
			$errors->add( self::ERROR_CODE, $refusal );
		}
	}

	/**
	 * Refuse a Store API checkout before WooCommerce handles it, with an error the block checkout shows.
	 *
	 * @param mixed $response The response so far; null until something answers.
	 * @param mixed $handler  The route's handler.
	 * @param mixed $request  The request.
	 * @return mixed The response, or a refusal.
	 */
	public function check_store_api_checkout( mixed $response, mixed $handler, mixed $request ): mixed {
		$updated_response = $response;

		if ( null === $response && $request instanceof \WP_REST_Request && 'POST' === $request->get_method() && 1 === preg_match( self::STORE_API_CHECKOUT_ROUTE, $request->get_route() ) ) {
			$billing_address = $request->get_param( 'billing_address' );
			$billing_address = is_array( $billing_address ) ? $billing_address : array();
			$billing_name    = trim( $this->as_text( $billing_address['first_name'] ?? null ) . ' ' . $this->as_text( $billing_address['last_name'] ?? null ) );
			$refusal         = $this->get_checkout_refusal( self::PATH_STORE_API, $billing_name, $this->as_text( $billing_address['email'] ?? null ) );

			if ( '' !== $refusal ) {
				$updated_response = new \WP_Error( self::ERROR_CODE, $refusal, array( 'status' => 403 ) );
			}
		}

		return $updated_response;
	}

	/**
	 * Refuse a PayPal Payments create or approve request from a data centre, before PayPal is called.
	 */
	public function check_paypal_request(): void {
		$refusal = '';

		if ( true === $this->get_option( 'block_data_centres_classic' ) && ! $this->is_shop_manager() ) {
			$refusal = $this->get_data_centre_refusal( self::PATH_PAYPAL );
		}

		if ( '' !== $refusal ) {
			wp_send_json_error( array( 'message' => $refusal ), 403 );
		}
	}

	/**
	 * Store the visitor's address, as core resolved it, on an order being created at checkout.
	 *
	 * @param mixed $order The order.
	 */
	public function record_order_ip( mixed $order ): void {
		$visitor_ip = Plugin::instance()->get_visitor_ip()->get_ip();

		if ( $order instanceof \WC_Order && null !== $visitor_ip ) {
			$order->update_meta_data( META_ORDER_IP, $visitor_ip );

			// The classic checkout saves the new order next; a Store API draft order already exists.
			if ( $order->get_id() > 0 ) {
				$order->save_meta_data();
			}
		}
	}

	/**
	 * Remove the stored address when WooCommerce erases an order's personal data.
	 *
	 * @param mixed $order The order.
	 */
	public function erase_order_ip( mixed $order ): void {
		if ( $order instanceof \WC_Order && '' !== (string) $order->get_meta( META_ORDER_IP ) ) {
			$order->delete_meta_data( META_ORDER_IP );
			// WooCommerce saved the order before this action.
			$order->save_meta_data();
		}
	}

	/**
	 * Send a data-centre visitor from the Add payment method page back to their payment methods.
	 */
	public function check_payment_method_page(): void {
		$request_method  = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$is_page_request = 'GET' === $request_method && function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'add-payment-method' );
		$refusal         = $is_page_request && $this->is_payment_method_gate_on() ? $this->get_data_centre_refusal( self::PATH_PAYMENT_METHOD ) : '';

		if ( '' !== $refusal ) {
			wc_add_notice( $refusal, 'error' );
			wp_safe_redirect( wc_get_account_endpoint_url( 'payment-methods' ) );
			exit;
		}
	}

	/**
	 * Refuse the Add payment method form from a data centre.
	 *
	 * @param mixed $is_valid Whether the form may be processed.
	 * @return mixed False when refused.
	 */
	public function filter_payment_method_form( mixed $is_valid ): mixed {
		$updated_is_valid = $is_valid;
		$refusal          = true === $is_valid && $this->is_payment_method_gate_on() ? $this->get_data_centre_refusal( self::PATH_PAYMENT_METHOD ) : '';

		if ( '' !== $refusal ) {
			wc_add_notice( $refusal, 'error' );
			$updated_is_valid = false;
		}

		return $updated_is_valid;
	}

	/**
	 * Hook the gateway calls that check a card while saving it, at priority 1, as wc-ajax and admin-ajax actions.
	 */
	public function add_payment_method_action_hooks(): void {
		/**
		 * Filter the gateway calls refused from a data centre when saving payment methods is guarded.
		 *
		 * Each name is hooked as a wc-ajax endpoint and as an admin-ajax action.
		 *
		 * @since 0.11.0
		 *
		 * @param array<int,string> $action_names Stripe's setup-intent calls and PayPal Payments' token calls.
		 */
		$action_names = apply_filters( 'spamshield_woocommerce_payment_method_actions', self::PAYMENT_METHOD_ACTIONS );

		foreach ( is_array( $action_names ) ? $action_names : array() as $action_name ) {
			if ( is_string( $action_name ) && '' !== $action_name ) {
				add_action( 'wc_ajax_' . $action_name, array( $this, 'check_payment_method_request' ), 1 );
				add_action( 'wp_ajax_' . $action_name, array( $this, 'check_payment_method_request' ), 1 );
				add_action( 'wp_ajax_nopriv_' . $action_name, array( $this, 'check_payment_method_request' ), 1 );
			}
		}
	}

	/**
	 * Refuse a gateway's card-saving call from a data centre, before the gateway checks the card.
	 */
	public function check_payment_method_request(): void {
		$refusal = $this->is_payment_method_gate_on() ? $this->get_data_centre_refusal( self::PATH_PAYMENT_METHOD ) : '';

		if ( '' !== $refusal ) {
			wp_send_json_error( array( 'message' => $refusal ), 403 );
		}
	}

	/**
	 * Decide whether to refuse a checkout: the failed-order limit, then the path's data-centre switch.
	 *
	 * @param string $checkout_path PATH_CLASSIC or PATH_STORE_API.
	 * @param string $billing_name  The billing name, for Activity.
	 * @param string $billing_email The billing email, for Activity.
	 * @return string The refusal message; empty to let the checkout through.
	 */
	private function get_checkout_refusal( string $checkout_path, string $billing_name, string $billing_email ): string {
		$visitor_ip  = Plugin::instance()->get_visitor_ip()->get_ip();
		$switch_name = self::PATH_CLASSIC === $checkout_path ? 'block_data_centres_classic' : 'block_data_centres_store_api';
		$refusal     = '';

		if ( null === $visitor_ip || $this->is_shop_manager() ) {
			// No address to judge, or a shop manager: always let through.
		} elseif ( $this->has_too_many_failed_orders( $visitor_ip ) ) {
			$refusal = $this->get_failed_orders_message( $checkout_path );
			$this->record_refusal( $checkout_path, self::RULE_FAILED_ORDERS, new Verdict( VERDICT_SPAM, VERDICT_REASON_FAILED_ORDERS ), $visitor_ip, $billing_name, $billing_email );
		} elseif ( true === $this->get_option( $switch_name ) ) {
			$refusal = $this->get_data_centre_refusal( $checkout_path, $billing_name, $billing_email );
		} else {
			// Under the limit, and the path's data-centre switch is off.
		}

		return $refusal;
	}

	/**
	 * Look the visitor's address up and refuse it when it is a data centre. Fails open.
	 *
	 * @param string $checkout_path One of the PATH_* values.
	 * @param string $billing_name  The billing name, when the path has one.
	 * @param string $billing_email The billing email, when the path has one.
	 * @return string The refusal message; empty to let the request through.
	 */
	private function get_data_centre_refusal( string $checkout_path, string $billing_name = '', string $billing_email = '' ): string {
		$visitor_ip = Plugin::instance()->get_visitor_ip()->get_ip();
		$refusal    = '';

		try {
			$reputation_entry = null === $visitor_ip ? null : Plugin::instance()->get_ip_reputation()->lookup( $visitor_ip, false, CHECKOUT_API_TIMEOUT_SECONDS );
			$ip_profile       = is_array( $reputation_entry['profile'] ?? null ) ? $reputation_entry['profile'] : array();
			$is_data_centre   = true === ( $ip_profile['isDataCenter'] ?? null ) && true !== ( $ip_profile['isAlwaysAllowed'] ?? null );

			/**
			 * Filter whether a WooCommerce request comes from a data centre, for a path whose switch is on.
			 *
			 * @since 0.11.0
			 *
			 * @param bool                $is_data_centre isDataCenter, unless the address is always allowed.
			 * @param string|null         $visitor_ip     The visitor's address; null when unknown.
			 * @param string              $checkout_path  classic, store-api, paypal or payment-method.
			 * @param array<string,mixed> $ip_profile     The address's profile; empty when the lookup failed.
			 */
			$is_data_centre = null !== $visitor_ip && true === apply_filters( 'spamshield_woocommerce_is_data_centre', $is_data_centre, $visitor_ip, $checkout_path, $ip_profile );

			if ( $is_data_centre ) {
				$verdict = null === $reputation_entry ? new Verdict( VERDICT_SPAM, VERDICT_REASON_DATA_CENTRE ) : Plugin::instance()->get_ip_reputation()->build_verdict( $reputation_entry );
				$verdict = $verdict->with_site_rule( SITE_RULE_DATA_CENTRE )->with_verdict( VERDICT_SPAM, VERDICT_REASON_DATA_CENTRE );
				$refusal = $this->get_refusal_message( $checkout_path, self::RULE_DATA_CENTRE );
				$this->record_refusal( $checkout_path, self::RULE_DATA_CENTRE, $verdict, $visitor_ip, $billing_name, $billing_email );
			}
		} catch ( \Throwable $error ) {
			// Fail open: an error here must never stop a sale.
			$refusal = '';
			$this->log( LOG_LEVEL_ERROR, sprintf( 'Data-centre check failed on path=%s, so the request was let through: %s', $checkout_path, $error->getMessage() ) );
		}

		return $refusal;
	}

	/**
	 * Count recent failed orders from an address, by the address this module stored on them.
	 *
	 * @param string $visitor_ip The address.
	 * @return bool True at or over the limit; false when the limit is off or the count fails.
	 */
	private function has_too_many_failed_orders( string $visitor_ip ): bool {
		$order_limit    = (int) $this->get_option( 'failed_orders_limit' );
		$window_minutes = (int) $this->get_option( 'failed_orders_window' );
		$is_over_limit  = false;

		// A limit or window of 0 is "off", never "refuse everything" (legacy fix, 2026-09-07).
		if ( $order_limit > 0 && $window_minutes > 0 ) {
			try {
				$failed_order_ids = wc_get_orders(
					array(
						'type'         => 'shop_order',
						'status'       => array( 'wc-failed' ),
						'date_created' => '>' . ( time() - $window_minutes * MINUTE_IN_SECONDS ),
						'limit'        => $order_limit,
						'return'       => 'ids',
						'meta_query'   => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Keyed on our own meta; WooCommerce's address can be forged.
							array(
								'key'   => META_ORDER_IP,
								'value' => $visitor_ip,
							),
						),
					)
				);
				$is_over_limit    = is_array( $failed_order_ids ) && count( $failed_order_ids ) >= $order_limit;
			} catch ( \Throwable $error ) {
				// Fail open: an error here must never stop a sale.
				$this->log( LOG_LEVEL_ERROR, sprintf( 'Failed-order count for ip=%s failed, so the checkout was let through: %s', $visitor_ip, $error->getMessage() ) );
			}
		}

		return $is_over_limit;
	}

	/**
	 * Write the refusal to Activity and the block log line.
	 *
	 * @param string  $checkout_path One of the PATH_* values.
	 * @param string  $rule_name     One of the RULE_* values.
	 * @param Verdict $verdict       The refusing verdict.
	 * @param string  $visitor_ip    The visitor's address.
	 * @param string  $billing_name  The billing name, or empty.
	 * @param string  $billing_email The billing email, or empty.
	 */
	private function record_refusal( string $checkout_path, string $rule_name, Verdict $verdict, string $visitor_ip, string $billing_name, string $billing_email ): void {
		$submission = new Submission(
			object_type: API_KIND_IP,
			reference: sprintf( 'woocommerce-%s-%s', $checkout_path, strtolower( wp_generate_password( 12, false ) ) ),
			author: array_filter(
				array(
					'name'  => $billing_name,
					'email' => is_email( $billing_email ) ? $billing_email : '',
				)
			),
			context: array(
				'path' => $checkout_path,
				'rule' => $rule_name,
			),
			ip: $visitor_ip,
			user_id: get_current_user_id()
		);
		$submission->set_module_id( $this->get_id() );

		$client_block = array( 'ip' => $visitor_ip );
		$user_agent   = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';

		if ( '' !== $user_agent ) {
			$client_block['userAgent'] = $user_agent;
		}

		$activity_id = Plugin::instance()->get_activity_log()->record( $submission, $verdict, $client_block );
		$this->log_block(
			$verdict->with_activity_id( $activity_id ),
			array(
				'path' => $checkout_path,
				'rule' => $rule_name,
			)
		);
	}

	/**
	 * Get the message shown to a refused shopper.
	 *
	 * @param string $checkout_path One of the PATH_* values.
	 * @param string $rule_name     One of the RULE_* values.
	 * @return string The message, plain text.
	 */
	private function get_refusal_message( string $checkout_path, string $rule_name ): string {
		$refusal_message = self::PATH_PAYMENT_METHOD === $checkout_path
			? __( 'We could not add a payment method from your current network. If you are using a VPN or proxy, please switch it off and try again.', 'spamshield-wp' )
			: __( 'We could not take your order from your current network. If you are using a VPN or proxy, please switch it off and try again.', 'spamshield-wp' );

		/**
		 * Filter the message shown when SpamShield refuses a WooCommerce checkout or payment method.
		 *
		 * @since 0.11.0
		 *
		 * @param string $refusal_message The message, plain text.
		 * @param string $checkout_path   classic, store-api, paypal or payment-method.
		 * @param string $rule_name       data-centre or failed-orders.
		 */
		$filtered_message = apply_filters( 'spamshield_woocommerce_refusal_message', $refusal_message, $checkout_path, $rule_name );

		return is_string( $filtered_message ) && '' !== $filtered_message ? $filtered_message : $refusal_message;
	}

	/**
	 * Get the failed-order refusal: the site's message, else the standard one, through the message filter.
	 *
	 * @param string $checkout_path PATH_CLASSIC or PATH_STORE_API.
	 * @return string The message, plain text.
	 */
	private function get_failed_orders_message( string $checkout_path ): string {
		$site_message    = trim( (string) $this->get_option( 'failed_orders_message' ) );
		$refusal_message = '' !== $site_message ? $site_message : __( 'Sorry, we could not take your order: there have been too many failed payments from your connection. Please try again later, or contact us.', 'spamshield-wp' );

		/** This filter is documented in modules/woocommerce/class-woocommerce-module.php */
		$filtered_message = apply_filters( 'spamshield_woocommerce_refusal_message', $refusal_message, $checkout_path, self::RULE_FAILED_ORDERS );

		return is_string( $filtered_message ) && '' !== $filtered_message ? $filtered_message : $refusal_message;
	}

	/**
	 * Check whether saving payment methods is guarded for the current user.
	 *
	 * @return bool True when the switch is on and the user isn't a shop manager.
	 */
	private function is_payment_method_gate_on(): bool {
		return true === $this->get_option( 'block_data_centres_payment_methods' ) && ! $this->is_shop_manager();
	}

	/**
	 * Check whether the current user manages the shop, and so is never refused.
	 *
	 * @return bool True for a shop manager or administrator.
	 */
	private function is_shop_manager(): bool {
		return current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Check whether the checkout page holds the Checkout block.
	 *
	 * @return bool True for the block checkout.
	 */
	private function is_block_checkout(): bool {
		$checkout_page_id = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'checkout' ) : 0;

		// has_block() accepts a post id. The classic-shortcode block is the classic checkout.
		return $checkout_page_id > 0 && has_block( 'woocommerce/checkout', $checkout_page_id );
	}

	/**
	 * Read a hook argument as a trimmed string.
	 *
	 * @param mixed $raw_value The value.
	 * @return string The string, or empty for a non-scalar.
	 */
	private function as_text( mixed $raw_value ): string {
		return is_scalar( $raw_value ) ? trim( (string) $raw_value ) : '';
	}
}
