<?php
/**
 * The order received page must not read as a successful payment while a
 * BlinkPay order is on hold waiting for the bank.
 *
 * @package blinkpay-nz-for-woocommerce
 */

use PHPUnit\Framework\TestCase;

class OrderReceivedTextTest extends TestCase {

	const DEFAULT_TEXT = 'Thank you. Your order has been received.';

	const AWAITING_TEXT = 'Thank you. Your payment is awaiting confirmation from your bank. Your order will update automatically once the bank confirms it.';

	/** @var WC_BlinkPay_Test_Gateway */
	private $gateway;

	protected function setUp(): void {
		wc_blinkpay_tests_reset();
		$this->gateway = new WC_BlinkPay_Test_Gateway( new WC_BlinkPay_Fake_API_Client() );
	}

	/**
	 * @param string $status         The order status.
	 * @param string $payment_method The order's payment method.
	 * @return WC_BlinkPay_Test_Order
	 */
	private function order( $status, $payment_method = 'blinkpay' ) {
		$order = new WC_BlinkPay_Test_Order( 401 );
		$order->set_payment_method( $payment_method );
		$order->update_status( $status );

		return $order;
	}

	public function test_an_on_hold_blinkpay_order_says_the_payment_awaits_the_bank() {
		$text = $this->gateway->order_received_text( self::DEFAULT_TEXT, $this->order( 'on-hold' ) );

		$this->assertSame( self::AWAITING_TEXT, $text );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function other_statuses() {
		return array(
			'processing' => array( 'processing' ),
			'completed'  => array( 'completed' ),
			'pending'    => array( 'pending' ),
			'failed'     => array( 'failed' ),
			'cancelled'  => array( 'cancelled' ),
		);
	}

	/**
	 * @dataProvider other_statuses
	 *
	 * @param string $status The order status.
	 */
	public function test_a_blinkpay_order_not_on_hold_keeps_the_default_text( $status ) {
		$text = $this->gateway->order_received_text( self::DEFAULT_TEXT, $this->order( $status ) );

		$this->assertSame( self::DEFAULT_TEXT, $text );
	}

	public function test_an_on_hold_order_paid_by_another_method_keeps_the_default_text() {
		$text = $this->gateway->order_received_text( self::DEFAULT_TEXT, $this->order( 'on-hold', 'bacs' ) );

		$this->assertSame( self::DEFAULT_TEXT, $text );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function review_flags() {
		return array(
			'amount mismatch'          => array( '_blinkpay_amount_mismatch_flagged' ),
			'settled after cancelling' => array( '_blinkpay_settled_after_cancellation' ),
		);
	}

	/**
	 * Money has already moved on an order held for the merchant's review,
	 * so "awaiting your bank" would be false there.
	 *
	 * @dataProvider review_flags
	 *
	 * @param string $flag The review flag meta key.
	 */
	public function test_an_order_held_for_merchant_review_keeps_the_default_text( $flag ) {
		$order = $this->order( 'on-hold' );
		$order->update_meta_data( $flag, 'yes' );

		$this->assertSame( self::DEFAULT_TEXT, $this->gateway->order_received_text( self::DEFAULT_TEXT, $order ) );
	}

	public function test_a_paid_order_the_merchant_put_on_hold_keeps_the_default_text() {
		$order = $this->order( 'on-hold' );
		$order->set_date_paid( new DateTimeImmutable() );

		$this->assertSame( self::DEFAULT_TEXT, $this->gateway->order_received_text( self::DEFAULT_TEXT, $order ) );
	}

	public function test_no_order_keeps_the_text_it_was_given() {
		$this->assertSame( self::DEFAULT_TEXT, $this->gateway->order_received_text( self::DEFAULT_TEXT, false ) );
	}
}
