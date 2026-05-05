<?php
/**
 * Class WC_Manual_Order_Approval_Test file.
 *
 * @package WooCommerceManualOrderApproval\Tests
 */

/**
 * Tests for manual order approval plugin behavior.
 */
class WC_Manual_Order_Approval_Test extends \WC_Unit_Test_Case {

	/**
	 * Load the manual approval plugin for these tests.
	 */
	public static function setUpBeforeClass() {
		parent::setUpBeforeClass();

		if ( ! class_exists( 'WC_Manual_Order_Approval' ) ) {
			require_once dirname( __DIR__, 2 ) . '/woocommerce-manual-order-approval.php';
		}

		WC_Manual_Order_Approval::init();
		foreach ( WC_Manual_Order_Approval::register_order_status( array() ) as $status => $args ) {
			register_post_status( $status, $args );
		}
	}

	/**
	 * Paid orders should wait for approval instead of moving straight to processing.
	 */
	public function test_payment_complete_moves_order_to_awaiting_approval() {
		$order = WC_Helper_Order::create_order();

		$order->payment_complete( 'txn-manual-approval' );

		$this->assertTrue( $order->has_status( 'awaiting-approval' ) );
		$this->assertEquals( 'yes', $order->get_meta( '_wc_manual_order_approval_required', true ) );
	}

	/**
	 * Manual approval should move an awaiting order to processing.
	 */
	public function test_approval_moves_order_to_processing() {
		$order = WC_Helper_Order::create_order();
		$order->payment_complete( 'txn-manual-approval' );

		$approved = WC_Manual_Order_Approval::approve_order_for_processing( $order );

		$this->assertTrue( $approved );
		$this->assertTrue( $order->has_status( 'processing' ) );
		$this->assertEquals( 'yes', $order->get_meta( '_wc_manual_order_approved', true ) );
	}

	/**
	 * Direct processing status changes should be held until approval.
	 */
	public function test_unapproved_processing_status_is_blocked() {
		$order = WC_Helper_Order::create_order();

		$order->update_status( 'processing' );

		$this->assertTrue( $order->has_status( 'awaiting-approval' ) );
	}

	/**
	 * Orders created directly as processing should still wait for manual approval.
	 */
	public function test_initial_processing_status_is_blocked() {
		$order = wc_create_order(
			array(
				'status' => 'processing',
			)
		);

		$this->assertTrue( $order->has_status( 'awaiting-approval' ) );
	}
}
