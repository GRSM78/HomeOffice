<?php
/**
 * Plugin Name: WooCommerce Manual Order Approval
 * Plugin URI: https://woocommerce.com/
 * Description: Requires manual approval before WooCommerce orders can move to processing.
 * Version: 1.0.0
 * Author: Automattic
 * Author URI: https://woocommerce.com/
 * Text Domain: woocommerce-manual-order-approval
 * Requires at least: 5.3
 * Requires PHP: 7.0
 *
 * @package WooCommerceManualOrderApproval
 */

defined( 'ABSPATH' ) || exit;

add_action( 'woocommerce_loaded', 'wcmoa_load_manual_order_approval', 20 );
add_action( 'plugins_loaded', 'wcmoa_maybe_show_woocommerce_missing_notice', 20 );

/**
 * Load the manual approval plugin once WooCommerce is available.
 */
function wcmoa_load_manual_order_approval() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'wcmoa_woocommerce_missing_notice' );
		return;
	}

	WC_Manual_Order_Approval::init();
}

/**
 * Show the dependency notice if WooCommerce never loaded.
 */
function wcmoa_maybe_show_woocommerce_missing_notice() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'wcmoa_woocommerce_missing_notice' );
	}
}

/**
 * Show a dependency notice when WooCommerce is inactive.
 */
function wcmoa_woocommerce_missing_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	?>
	<div class="notice notice-error">
		<p><?php esc_html_e( 'WooCommerce Manual Order Approval requires WooCommerce to be installed and active.', 'woocommerce-manual-order-approval' ); ?></p>
	</div>
	<?php
}

/**
 * Adds the manual order approval workflow.
 */
class WC_Manual_Order_Approval {
	const STATUS        = 'awaiting-approval';
	const META_REQUIRED = '_wc_manual_order_approval_required';
	const META_APPROVED = '_wc_manual_order_approved';
	const ACTION        = 'wcmoa_approve_order';
	const NONCE_ACTION  = 'wcmoa_approve_order';

	/**
	 * Order currently being approved.
	 *
	 * @var int
	 */
	private static $approving_order_id = 0;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'mark_checkout_order_requires_approval' ) );
		add_action( 'woocommerce_new_order', array( __CLASS__, 'mark_new_order_requires_approval' ), 10, 2 );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'approve_order' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_styles' ) );
		add_action( 'admin_notices', array( __CLASS__, 'show_admin_notice' ) );

		add_action( 'woocommerce_before_order_object_save', array( __CLASS__, 'prevent_unapproved_status' ), 1 );

		add_filter( 'woocommerce_register_shop_order_post_statuses', array( __CLASS__, 'register_order_status' ) );
		add_filter( 'wc_order_statuses', array( __CLASS__, 'add_order_status' ) );
		add_filter( 'woocommerce_payment_complete_order_status', array( __CLASS__, 'hold_order_for_approval' ), PHP_INT_MAX, 3 );
		add_filter( 'woocommerce_cod_process_payment_order_status', array( __CLASS__, 'hold_cod_order_for_approval' ), PHP_INT_MAX, 2 );
		add_filter( 'woocommerce_valid_order_statuses_for_payment_complete', array( __CLASS__, 'add_valid_payment_complete_status' ), 10, 2 );
		add_filter( 'woocommerce_order_is_paid_statuses', array( __CLASS__, 'add_paid_order_status' ) );
		add_filter( 'woocommerce_admin_order_actions', array( __CLASS__, 'add_order_list_action' ), 20, 2 );
		add_filter( 'woocommerce_admin_order_preview_actions', array( __CLASS__, 'add_order_preview_action' ), 20, 2 );
	}

	/**
	 * Register the Awaiting approval post status.
	 *
	 * @param array $statuses Order post statuses.
	 * @return array
	 */
	public static function register_order_status( $statuses ) {
		$statuses[ 'wc-' . self::STATUS ] = array(
			'label'                     => _x( 'Awaiting approval', 'Order status', 'woocommerce-manual-order-approval' ),
			'public'                    => false,
			'exclude_from_search'       => false,
			'show_in_admin_all_list'    => true,
			'show_in_admin_status_list' => true,
			/* translators: %s: number of orders */
			'label_count'               => _n_noop( 'Awaiting approval <span class="count">(%s)</span>', 'Awaiting approval <span class="count">(%s)</span>', 'woocommerce-manual-order-approval' ),
		);

		return $statuses;
	}

	/**
	 * Add the Awaiting approval status to WooCommerce status labels.
	 *
	 * @param array $statuses Order statuses.
	 * @return array
	 */
	public static function add_order_status( $statuses ) {
		$approval_status = array(
			'wc-' . self::STATUS => _x( 'Awaiting approval', 'Order status', 'woocommerce-manual-order-approval' ),
		);

		if ( ! isset( $statuses['wc-pending'] ) ) {
			return $statuses + $approval_status;
		}

		$ordered_statuses = array();

		foreach ( $statuses as $status => $label ) {
			$ordered_statuses[ $status ] = $label;

			if ( 'wc-pending' === $status ) {
				$ordered_statuses += $approval_status;
			}
		}

		return $ordered_statuses;
	}

	/**
	 * Mark checkout-created orders as requiring approval before the first save.
	 *
	 * @param WC_Order $order Order object.
	 */
	public static function mark_checkout_order_requires_approval( $order ) {
		if ( $order instanceof WC_Order ) {
			$order->update_meta_data( self::META_REQUIRED, 'yes' );
		}
	}

	/**
	 * Mark any newly-created order as requiring manual approval.
	 *
	 * @param int           $order_id Order ID.
	 * @param WC_Order|bool $order    Order object.
	 */
	public static function mark_new_order_requires_approval( $order_id, $order = false ) {
		if ( $order instanceof WC_Order ) {
			$order->update_meta_data( self::META_REQUIRED, 'yes' );
			$order->save_meta_data();
			return;
		}

		add_post_meta( $order_id, self::META_REQUIRED, 'yes', true );
	}

	/**
	 * Send paid orders to Awaiting approval instead of Processing/Completed.
	 *
	 * @param string        $status   Original payment-complete status.
	 * @param int           $order_id Order ID.
	 * @param WC_Order|bool $order    Order object.
	 * @return string
	 */
	public static function hold_order_for_approval( $status, $order_id, $order = false ) {
		if ( ! $order instanceof WC_Order && $order_id ) {
			$order = wc_get_order( $order_id );
		}

		if ( ! $order instanceof WC_Order || self::is_approved( $order ) ) {
			return $status;
		}

		$order->update_meta_data( self::META_REQUIRED, 'yes' );

		return self::STATUS;
	}

	/**
	 * Send COD orders to Awaiting approval instead of Processing.
	 *
	 * @param string   $status Original COD status.
	 * @param WC_Order $order  Order object.
	 * @return string
	 */
	public static function hold_cod_order_for_approval( $status, $order ) {
		if ( $order instanceof WC_Order && ! self::is_approved( $order ) ) {
			$order->update_meta_data( self::META_REQUIRED, 'yes' );
			return self::STATUS;
		}

		return $status;
	}

	/**
	 * Allow payment_complete() to run for orders already waiting approval.
	 *
	 * @param array    $statuses Valid statuses.
	 * @param WC_Order $order    Order object.
	 * @return array
	 */
	public static function add_valid_payment_complete_status( $statuses, $order ) {
		if ( $order instanceof WC_Order && self::requires_approval( $order ) && ! in_array( self::STATUS, $statuses, true ) ) {
			$statuses[] = self::STATUS;
		}

		return $statuses;
	}

	/**
	 * Treat awaiting-approval orders as paid once payment_complete() has run.
	 *
	 * @param array $statuses Paid statuses.
	 * @return array
	 */
	public static function add_paid_order_status( $statuses ) {
		if ( ! in_array( self::STATUS, $statuses, true ) ) {
			$statuses[] = self::STATUS;
		}

		return $statuses;
	}

	/**
	 * Add the approval tick button to the order list and hide direct bypass actions.
	 *
	 * @param array    $actions Order actions.
	 * @param WC_Order $order   Order object.
	 * @return array
	 */
	public static function add_order_list_action( $actions, $order ) {
		if ( ! $order instanceof WC_Order || ! self::requires_approval( $order ) || self::is_approved( $order ) ) {
			return $actions;
		}

		unset( $actions['processing'], $actions['complete'] );

		if ( self::can_approve_order( $order ) ) {
			$actions['approve'] = self::get_approve_action( $order );
		}

		return $actions;
	}

	/**
	 * Add the approval tick button to order previews and hide direct bypass actions.
	 *
	 * @param array    $actions Preview action groups.
	 * @param WC_Order $order   Order object.
	 * @return array
	 */
	public static function add_order_preview_action( $actions, $order ) {
		if ( ! $order instanceof WC_Order || ! self::requires_approval( $order ) || self::is_approved( $order ) ) {
			return $actions;
		}

		if ( isset( $actions['status']['actions'] ) ) {
			unset( $actions['status']['actions']['processing'], $actions['status']['actions']['complete'] );
		}

		if ( self::can_approve_order( $order ) ) {
			if ( ! isset( $actions['status'] ) ) {
				$actions['status'] = array(
					'group'   => __( 'Change status: ', 'woocommerce' ),
					'actions' => array(),
				);
			}

			$actions['status']['actions']['approve'] = self::get_approve_action( $order );
		}

		return $actions;
	}

	/**
	 * Approve an order and move it to Processing.
	 */
	public static function approve_order() {
		$order_id = isset( $_GET['order_id'] ) ? absint( wp_unslash( $_GET['order_id'] ) ) : 0;

		if ( ! $order_id || ! current_user_can( 'edit_shop_order', $order_id ) ) {
			wp_die( esc_html__( 'You are not allowed to approve this order.', 'woocommerce-manual-order-approval' ), 403 );
		}

		check_admin_referer( self::NONCE_ACTION . '_' . $order_id );

		$order = wc_get_order( $order_id );

		if ( ! $order || ! self::can_approve_order( $order ) ) {
			self::redirect_with_notice( $order_id, 'not-approved' );
		}

		self::redirect_with_notice( $order_id, self::approve_order_for_processing( $order ) ? 'approved' : 'not-approved' );
	}

	/**
	 * Approve an order and transition it to Processing.
	 *
	 * @param WC_Order $order Order object.
	 * @return bool
	 */
	public static function approve_order_for_processing( $order ) {
		if ( ! $order instanceof WC_Order || ! self::can_approve_order( $order ) ) {
			return false;
		}

		$order->update_meta_data( self::META_REQUIRED, 'yes' );
		$order->update_meta_data( self::META_APPROVED, 'yes' );
		$order->add_order_note( __( 'Order manually approved.', 'woocommerce-manual-order-approval' ) );

		self::$approving_order_id = $order->get_id();
		$approved                 = $order->update_status( 'processing', __( 'Order manually approved and moved to processing.', 'woocommerce-manual-order-approval' ), true );
		self::$approving_order_id = 0;

		return $approved;
	}

	/**
	 * Stop Processing/Completed transitions for orders that still need approval.
	 *
	 * @param WC_Order $order Order object.
	 */
	public static function prevent_unapproved_status( $order ) {
		if ( ! $order instanceof WC_Order || self::$approving_order_id === $order->get_id() ) {
			return;
		}

		if ( ! $order->get_id() ) {
			$order->update_meta_data( self::META_REQUIRED, 'yes' );
		}

		if ( self::is_approved( $order ) ) {
			return;
		}

		if ( ! $order->has_status( array( 'processing', 'completed' ) ) ) {
			return;
		}

		if ( $order->has_status( 'completed' ) ) {
			$order->set_date_completed( null );
		}

		$order->set_status( self::STATUS, __( 'Manual approval is required before this order can be processed.', 'woocommerce-manual-order-approval' ), true );
	}

	/**
	 * Add icon styling for the custom order action.
	 *
	 * @param string $hook_suffix Current admin hook suffix.
	 */
	public static function enqueue_admin_styles( $hook_suffix ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( $screen && ! in_array( $screen->id, array( 'edit-shop_order', 'woocommerce_page_wc-orders' ), true ) ) {
			return;
		}

		if ( ! $screen && 'edit.php' !== $hook_suffix ) {
			return;
		}

		wp_register_style( 'wcmoa-admin', false, array(), '1.0.0' );
		wp_enqueue_style( 'wcmoa-admin' );
		wp_add_inline_style( 'wcmoa-admin', '.widefat .column-wc_actions a.wc-action-button-approve::after{font-family:Dashicons;content:"\\f147";}' );
	}

	/**
	 * Show result notices after an approval attempt.
	 */
	public static function show_admin_notice() {
		if ( empty( $_GET['wcmoa_notice'] ) ) {
			return;
		}

		$notice = sanitize_key( wp_unslash( $_GET['wcmoa_notice'] ) );

		if ( 'approved' === $notice ) {
			?>
			<div class="notice notice-success is-dismissible">
				<p><?php esc_html_e( 'Order approved and moved to processing.', 'woocommerce-manual-order-approval' ); ?></p>
			</div>
			<?php
		} elseif ( 'not-approved' === $notice ) {
			?>
			<div class="notice notice-error is-dismissible">
				<p><?php esc_html_e( 'Order could not be approved. It may already be approved or no longer require approval.', 'woocommerce-manual-order-approval' ); ?></p>
			</div>
			<?php
		}
	}

	/**
	 * Build the approval action definition.
	 *
	 * @param WC_Order $order Order object.
	 * @return array
	 */
	private static function get_approve_action( $order ) {
		return array(
			'url'    => wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION . '&order_id=' . $order->get_id() ), self::NONCE_ACTION . '_' . $order->get_id() ),
			'name'   => __( 'Approve', 'woocommerce-manual-order-approval' ),
			'title'  => __( 'Approve order and move to processing', 'woocommerce-manual-order-approval' ),
			'action' => 'approve',
		);
	}

	/**
	 * Determine whether an order can currently be approved.
	 *
	 * @param WC_Order $order Order object.
	 * @return bool
	 */
	private static function can_approve_order( $order ) {
		return self::requires_approval( $order )
			&& ! self::is_approved( $order )
			&& $order->has_status( array( 'pending', 'on-hold', self::STATUS ) );
	}

	/**
	 * Determine whether an order is part of the manual approval workflow.
	 *
	 * @param WC_Order $order Order object.
	 * @return bool
	 */
	private static function requires_approval( $order ) {
		return 'yes' === $order->get_meta( self::META_REQUIRED, true ) || $order->has_status( self::STATUS );
	}

	/**
	 * Determine whether an order has been manually approved.
	 *
	 * @param WC_Order $order Order object.
	 * @return bool
	 */
	private static function is_approved( $order ) {
		return 'yes' === $order->get_meta( self::META_APPROVED, true );
	}

	/**
	 * Redirect back to the order list with an approval notice.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $notice   Notice key.
	 */
	private static function redirect_with_notice( $order_id, $notice ) {
		$redirect = wp_get_referer() ? wp_get_referer() : admin_url( 'edit.php?post_type=shop_order' );
		$redirect = remove_query_arg( array( 'wcmoa_notice', 'order_id', '_wpnonce' ), $redirect );
		$redirect = add_query_arg(
			array(
				'wcmoa_notice' => $notice,
				'wcmoa_order'  => $order_id,
			),
			$redirect
		);

		wp_safe_redirect( $redirect );
		exit;
	}
}
