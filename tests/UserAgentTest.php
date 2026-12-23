<?php
/**
 * BDL-2205: every request names the plugin, its version and the merchant's
 * site in the User-Agent, so BlinkPay support can find a store's traffic. The
 * header is only a label, so a home URL the SDK refuses must not stop a
 * payment.
 *
 * @package blinkpay-nz-for-woocommerce
 */

use BlinkPay\BlinkDebit\BlinkDebitClient;
use PHPUnit\Framework\TestCase;

class UserAgentTest extends TestCase {

	const QUICK_PAYMENT_ID = '9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d';

	protected function setUp(): void {
		wc_blinkpay_tests_reset();
	}

	/**
	 * Retrieves a quick payment without a cached token and returns the
	 * User-Agents of the token request and the API request it causes.
	 *
	 * @param bool $debug Whether the client writes debug entries.
	 * @return string[]
	 */
	private function sent_user_agents( $debug = false ) {
		$bodies = array(
			array(
				'access_token' => 'tok-1',
				'expires_in'   => 3600,
			),
			array( 'quick_payment_id' => self::QUICK_PAYMENT_ID ),
		);
		foreach ( $bodies as $body ) {
			$GLOBALS['wc_blinkpay_http_responses'][] = array(
				'response' => array( 'code' => 200 ),
				'body'     => json_encode( $body ),
			);
		}

		$client   = new WC_BlinkPay_Test_API_Client( 'client-id', 'client-secret', true, $debug );
		$response = $client->get_quick_payment( self::QUICK_PAYMENT_ID );
		$this->assertSame( self::QUICK_PAYMENT_ID, $response['quick_payment_id'] );

		$requests = $GLOBALS['wc_blinkpay_http_requests'];
		$this->assertCount( 2, $requests );
		$this->assertStringEndsWith( '/oauth2/token', $requests[0]['url'] );

		return array(
			$requests[0]['args']['headers']['User-Agent'],
			$requests[1]['args']['headers']['User-Agent'],
		);
	}

	/**
	 * @return string The User-Agent up to and including the plugin version.
	 */
	private function plugin_user_agent() {
		return 'blink-debit-api-client-php/' . BlinkDebitClient::VERSION . ' php/' . PHP_VERSION
			. ' blinkpay-nz-for-woocommerce/' . WC_BLINKPAY_VERSION;
	}

	/**
	 * @dataProvider accepted_home_urls
	 */
	public function test_every_request_names_the_plugin_version_and_the_site( $home_url ) {
		$GLOBALS['wc_blinkpay_home_url'] = $home_url;

		$expected = $this->plugin_user_agent() . ' (+' . $home_url . '/)';

		$this->assertSame( array( $expected, $expected ), $this->sent_user_agents() );
	}

	public static function accepted_home_urls() {
		return array(
			'domain root'  => array( 'https://shop.example' ),
			'subdirectory' => array( 'https://shop.example/store' ),
			'punycode'     => array( 'https://xn--caf-dma.example' ),
		);
	}

	/**
	 * @dataProvider refused_home_urls
	 */
	public function test_a_refused_home_url_is_noted_in_the_debug_log_without_its_value( $home_url ) {
		$GLOBALS['wc_blinkpay_home_url'] = $home_url;

		$this->sent_user_agents( true );

		$entries = preg_grep( '/^Site URL left out of the User-Agent/', $GLOBALS['wc_blinkpay_debug_log'] );
		$this->assertCount( 1, $entries );
		$this->assertStringNotContainsString( 'example', reset( $entries ) );
	}

	public function test_an_accepted_home_url_is_not_noted_in_the_debug_log() {
		$this->sent_user_agents( true );

		$this->assertSame( array(), preg_grep( '/User-Agent/', $GLOBALS['wc_blinkpay_debug_log'] ) );
	}

	/**
	 * @dataProvider refused_home_urls
	 */
	public function test_a_home_url_the_sdk_refuses_is_left_out_and_the_request_still_succeeds( $home_url ) {
		$GLOBALS['wc_blinkpay_home_url'] = $home_url;

		$expected = $this->plugin_user_agent();

		$this->assertSame( array( $expected, $expected ), $this->sent_user_agents() );
	}

	public static function refused_home_urls() {
		return array(
			'internationalised domain' => array( 'https://café.example' ),
			'underscore in the host'   => array( 'https://my_shop.example' ),
			'credentials in the URL'   => array( 'https://user:password@shop.example' ),
			'no scheme or host'        => array( '' ),
			'header injection'         => array( "https://shop.example\r\nX-Injected: y" ),
			'not a string'             => array( new stdClass() ),
		);
	}
}
