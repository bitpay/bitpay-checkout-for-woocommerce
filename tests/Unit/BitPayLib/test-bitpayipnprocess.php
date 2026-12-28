<?php

declare(strict_types=1);

namespace Unit\BitPayLib;

use BitPayLib\BitPayCheckoutTransactions;
use BitPayLib\BitPayClientFactory;
use BitPayLib\BitPayCreateOrder;
use BitPayLib\BitPayIpnProcess;
use BitPayLib\BitPayLogger;
use BitPayLib\BitPayPaymentSettings;
use BitPayLib\BitPayWebhookVerifier;
use BitPayLib\BitPayWordpressHelper;
use PHPUnit\Framework\TestCase;


class BitPayIpnProcessTest extends TestCase {
	private const WC_ORDER_ID       = 1;
	private const BITPAY_INVOICE_ID = 'someId';

	/**
	 * @test
	 */
	public function it_should_do_not_allow_to_process_non_bitpay_orders() {
		// given
		$wordpress_helper             = $this->get_wordpress_helper();
		$request                      = $this->getMockBuilder( \WP_REST_Request::class )->getMock();
		$bitpay_invoice               = $this->getMockBuilder( \BitPaySDK\Model\Invoice\Invoice::class )->getMock();
		$bitpay_client                = $this->getMockBuilder( \BitPaySDK\Client::class )
			->disableOriginalConstructor()
			->getMock();
		$logger                       = $this->get_bitpay_logger();
		$bitpay_client_factory        = $this->getMockBuilder( BitPayClientFactory::class )
			->disableOriginalConstructor()->getMock();
		$wc_order                     = $this->getMockBuilder( \WC_Order::class )->getMock();
		$bitpay_checkout_transactions = $this->get_checkout_transactions();

		$wc_order->method( 'get_payment_method' )->willReturn( 'invalidMethod' );
		$wc_order->method( 'get_id' )->willReturn( self::WC_ORDER_ID );
		$wc_order->method( 'get_total' )->willReturn( 100.00 );
		$wc_order->method( 'get_currency' )->willReturn( 'USD' );
		$request->method( 'get_body' )
			->willReturn(
				file_get_contents( __DIR__ . '/json/bitpay_paid_ipn_webhook.json' )
			);
		$request->expects(self::once())->method('get_header')->with('x-signature')->willReturn('x-signature-header-value');
		$bitpay_invoice->method( 'getId' )->willReturn( self::BITPAY_INVOICE_ID );
		$bitpay_invoice->method( 'getOrderId' )->willReturn( self::BITPAY_INVOICE_ID );
		$bitpay_invoice->method( 'getPrice' )->willReturn( 100.00 );
		$bitpay_invoice->method( 'getCurrency' )->willReturn( 'USD' );
		$bitpay_client_factory->method( 'create' )->willReturn( $bitpay_client );
		$bitpay_client->method( 'getInvoice' )->with( self::BITPAY_INVOICE_ID, \BitPaySDK\Model\Facade::POS, false )
			->willReturn( $bitpay_invoice );
		$wordpress_helper->method( 'get_order' )
			->with( self::WC_ORDER_ID )
			->willReturn( $wc_order );

		$testedClass = $this->getTestedClass(
			$wordpress_helper,
			$bitpay_client_factory,
			$bitpay_checkout_transactions,
			$logger,
			$this->get_bitpay_webhook_verifier(),
			$this->get_bitpay_payment_settings()
		);

		// then
		$logger->expects( self::exactly( 2 ) )->method( 'execute' )->with(
			self::callback(
				function ( $msg ) {
					if ( is_array( $msg ) ) {
						return true;
					}

					return $msg === 'Order id = 1, BitPay invoice id = someId. Current payment method = invalidMethod';
				},
			)
		);

		$bitpay_checkout_transactions->expects( self::never() )->method( 'update_transaction_status' );

		// when
		$testedClass->execute( $request );
	}

	/**
	 * @test
	 */
	public function it_should_do_not_allow_to_process_with_wrong_transaction() {
		// given
		$wordpress_helper      = $this->get_wordpress_helper();
		$request               = $this->getMockBuilder( \WP_REST_Request::class )->getMock();
		$transactions          = $this->get_checkout_transactions();
		$bitpay_invoice        = $this->getMockBuilder( \BitPaySDK\Model\Invoice\Invoice::class )->getMock();
		$bitpay_client         = $this->getMockBuilder( \BitPaySDK\Client::class )
			->disableOriginalConstructor()
			->getMock();
		$logger                = $this->get_bitpay_logger();
		$bitpay_client_factory = $this->getMockBuilder( BitPayClientFactory::class )
			->disableOriginalConstructor()->getMock();
		$wc_order              = $this->get_wc_order();

		$transactions->method( 'count_transaction_id' )->willReturn( 0 );
		$request->method( 'get_body' )
			->willReturn(
				file_get_contents( __DIR__ . '/json/bitpay_paid_ipn_webhook.json' )
			);
		$request->expects(self::once())->method('get_header')->with('x-signature')->willReturn('x-signature-header-value');
		$bitpay_invoice->method( 'getId' )->willReturn( self::BITPAY_INVOICE_ID );
		$bitpay_invoice->method( 'getOrderId' )->willReturn( self::BITPAY_INVOICE_ID );
		$bitpay_invoice->method( 'getPrice' )->willReturn( 100.00 );
		$bitpay_invoice->method( 'getCurrency' )->willReturn( 'USD' );
		$bitpay_client_factory->method( 'create' )->willReturn( $bitpay_client );
		$bitpay_client->method( 'getInvoice' )->with( self::BITPAY_INVOICE_ID, \BitPaySDK\Model\Facade::POS, false )
			->willReturn( $bitpay_invoice );
		$wordpress_helper->method( 'get_order' )
			->with( self::WC_ORDER_ID )
			->willReturn( $wc_order );

		$testedClass = $this->getTestedClass(
			$wordpress_helper,
			$bitpay_client_factory,
			$transactions,
			$logger,
			$this->get_bitpay_webhook_verifier(),
			$this->get_bitpay_payment_settings()
		);

		$logger->expects( self::exactly( 2 ) )->method( 'execute' )->with(
			self::callback(
				function ( $msg ) {
					if ( is_array( $msg ) ) {
						return true;
					}

					return $msg === 'Order id = 1, BitPay invoice id = someId. Wrong transaction id someId';
				},
			)
		);
		$transactions->expects( self::never() )->method( 'update_transaction_status' );

		// when
		$testedClass->execute( $request );
	}

	/**
	 * @test
	 */
	public function it_should_not_process_failed_verification_ipn_request() {
		// given
		$webhook_verifier = $this->get_bitpay_webhook_verifier();
		$webhook_verifier->expects(self::never())->method('verify');
		$wordpress_helper = $this->get_wordpress_helper();
		$request = $this->getMockBuilder(\WP_REST_Request::class)->getMock();
		$transactions = $this->get_checkout_transactions();
		$bitpay_invoice = $this->getMockBuilder(\BitPaySDK\Model\Invoice\Invoice::class)->getMock();
		$bitpay_client = $this->getMockBuilder(\BitPaySDK\Client::class)
			->disableOriginalConstructor()
			->getMock();
		$logger = $this->get_bitpay_logger();
		$bitpay_client_factory = $this->getMockBuilder(BitPayClientFactory::class)
			->disableOriginalConstructor()->getMock();
		
		// Create custom mocks for this test instead of using helpers
		$wc_order = $this->getMockBuilder(\WC_Order::class)->getMock();
		$wc_order->method('get_payment_method')->willReturn('bitpay_checkout_gateway');
		$wc_order->method('get_id')->willReturn(self::WC_ORDER_ID);
		$wc_order->method('get_order_number')->willReturn(self::BITPAY_INVOICE_ID);
		$wc_order->method('get_total')->willReturn('100.00');
		$wc_order->method('get_currency')->willReturn('USD');
		$wc_order->method('get_meta')->with(BitPayCreateOrder::BITPAY_TOKEN_ORDER_METADATA_KEY)->willReturn('secret_token');
		
		$bitpay_payment_settings = $this->getMockBuilder(BitPayPaymentSettings::class)->disableOriginalConstructor()->getMock();
		$bitpay_payment_settings->method('get_bitpay_token')->willReturn('different_token');

		$transactions->method('count_transaction_id')->willReturn(1);
		$bitpay_invoice->method('getStatus')->willReturn('paid');
		$bitpay_invoice->method('getId')->willReturn(self::BITPAY_INVOICE_ID);
		$bitpay_invoice->method('getPrice')->willReturn(100.00);
		$bitpay_invoice->method('getCurrency')->willReturn('USD');
		$request->method('get_body')
			->willReturn(
				file_get_contents(__DIR__ . '/json/bitpay_paid_ipn_webhook.json')
			);
		$request->expects(self::once())->method('get_header')->with('x-signature')->willReturn('x-signature-header-value');
		$bitpay_invoice->method('getOrderId')->willReturn( self::BITPAY_INVOICE_ID );
		$bitpay_client_factory->method('create')->willReturn( $bitpay_client );
		$bitpay_client->method('getInvoice')->with( self::BITPAY_INVOICE_ID, \BitPaySDK\Model\Facade::POS, false )
			->willReturn($bitpay_invoice);
		$wordpress_helper->method('get_order')
			->with(self::WC_ORDER_ID)
			->willReturn($wc_order);

		$testedClass = $this->getTestedClass(
			$wordpress_helper,
			$bitpay_client_factory,
			$transactions,
			$logger,
			$webhook_verifier,
			$bitpay_payment_settings
		);

		// then
		$wc_order
			->expects(self::never())
			->method('add_order_note');
		$transactions->expects(self::never())->method('update_transaction_status');

		// when
		$testedClass->execute($request);
	}

	/**
	 * @test
	 */
	public function it_should_verify_order_with_saved_token_ipn_request_and_process_correctly_verified_ipn() {
		// given
		$wordpress_helper      = $this->get_wordpress_helper();
		$request               = $this->getMockBuilder( \WP_REST_Request::class )->getMock();
		$transactions          = $this->get_checkout_transactions();
		$webhook_verifier = $this->get_bitpay_webhook_verifier();
		$webhook_verifier->method('verify')->willReturn(true);
		$bitpay_invoice        = $this->getMockBuilder( \BitPaySDK\Model\Invoice\Invoice::class )->getMock();
		$bitpay_client         = $this->getMockBuilder( \BitPaySDK\Client::class )
			->disableOriginalConstructor()
			->getMock();
		$logger                = $this->get_bitpay_logger();
		$bitpay_client_factory = $this->getMockBuilder( BitPayClientFactory::class )
			->disableOriginalConstructor()->getMock();
		$wc_order              = $this->get_wc_order();
		$wc_order->method('get_meta')->with(BitPayCreateOrder::BITPAY_TOKEN_ORDER_METADATA_KEY)->willReturn('secret_token');
		$bitpay_payment_settings = $this->get_bitpay_payment_settings();
		$bitpay_payment_settings->method('get_bitpay_token')->willReturn('secret_token');

		$transactions->method( 'count_transaction_id' )->willReturn( 1 );
		$bitpay_invoice->method( 'getStatus' )->willReturn( 'paid' );
		$bitpay_invoice->method( 'getId' )->willReturn( self::BITPAY_INVOICE_ID );
		$bitpay_invoice->method( 'getPrice' )->willReturn( 100.00 );
		$bitpay_invoice->method( 'getCurrency' )->willReturn( 'USD' );
		$request->method( 'get_body' )
			->willReturn(
				file_get_contents( __DIR__ . '/json/bitpay_paid_ipn_webhook.json' )
			);
		$request->expects(self::once())->method('get_header')->with('x-signature')->willReturn('x-signature-header-value');
		$bitpay_invoice->method( 'getOrderId' )->willReturn( self::BITPAY_INVOICE_ID );
		$bitpay_client_factory->method( 'create' )->willReturn( $bitpay_client );
		$bitpay_client->method( 'getInvoice' )->with( self::BITPAY_INVOICE_ID, \BitPaySDK\Model\Facade::POS, false )
			->willReturn( $bitpay_invoice );
		$wordpress_helper->method( 'get_order' )
			->with( self::WC_ORDER_ID )
			->willReturn( $wc_order );

		$testedClass = $this->getTestedClass(
			$wordpress_helper,
			$bitpay_client_factory,
			$transactions,
			$logger,
			$webhook_verifier,
			$bitpay_payment_settings
		);

		// then
		$wc_order
			->expects( self::once() )
			->method( 'add_order_note' )
			->with( 'BitPay Invoice ID: <a target = "_blank" href = "//test.bitpay.com/dashboard/payments/someId">someId</a> is paid and awaiting confirmation.' );
		$transactions->expects( self::once() )->method( 'update_transaction_status' );

		// when
		$testedClass->execute( $request );
	}

	/**
	 * @test
	 */
	public function it_should_confirm_order(): void {
		// given
		$wordpress_helper      = $this->get_wordpress_helper();
		$request               = $this->getMockBuilder( \WP_REST_Request::class )->getMock();
		$transactions          = $this->get_checkout_transactions();
		$bitpay_invoice        = $this->getMockBuilder( \BitPaySDK\Model\Invoice\Invoice::class )->getMock();
		$bitpay_client         = $this->getMockBuilder( \BitPaySDK\Client::class )
			->disableOriginalConstructor()
			->getMock();
		$logger                = $this->get_bitpay_logger();
		$bitpay_client_factory = $this->getMockBuilder( BitPayClientFactory::class )
			->disableOriginalConstructor()->getMock();
		$wc_order              = $this->get_wc_order();

		$transactions->method( 'count_transaction_id' )->willReturn( 1 );
		$bitpay_invoice->method( 'getStatus' )->willReturn( 'confirmed' );
		$bitpay_invoice->method( 'getId' )->willReturn( self::BITPAY_INVOICE_ID );
		$bitpay_invoice->method( 'getPrice' )->willReturn( 100.00 );
		$bitpay_invoice->method( 'getCurrency' )->willReturn( 'USD' );
		$request->method( 'get_body' )
			->willReturn(
				file_get_contents( __DIR__ . '/json/bitpay_confirmed_ipn_webhook.json' )
			);
		$request->expects(self::once())->method('get_header')->with('x-signature')->willReturn('x-signature-header-value');
		$bitpay_invoice->method( 'getOrderId' )->willReturn( self::BITPAY_INVOICE_ID );
		$bitpay_client_factory->method( 'create' )->willReturn( $bitpay_client );
		$bitpay_client->method( 'getInvoice' )->with( self::BITPAY_INVOICE_ID, \BitPaySDK\Model\Facade::POS, false )
			->willReturn( $bitpay_invoice );
		$wordpress_helper->expects( self::once() )->method( 'get_order' )
			->with( self::WC_ORDER_ID )
			->willReturn( $wc_order );

		$webhook_verifier = $this->get_bitpay_webhook_verifier();
		$webhook_verifier->method('verify')->willReturn(true);

		$testedClass = $this->getTestedClass(
			$wordpress_helper,
			$bitpay_client_factory,
			$transactions,
			$logger,
			$webhook_verifier,
			$this->get_bitpay_payment_settings()
		);

		$wc_order
			->expects( self::exactly( 2 ) )
			->method( 'add_order_note' )
			->withConsecutive(
				array( 'BitPay Invoice ID: <a target = "_blank" href = "//test.bitpay.com/dashboard/payments/someId">someId</a> has changed to Completed.' ),
				array( 'Payment Completed' ),
			);
		$wc_order->expects( self::once() )->method( 'payment_complete' );
		$transactions->expects( self::once() )->method( 'update_transaction_status' );

		// when
		$testedClass->execute( $request );
	}

	/**
	 * @test
	 */
	public function it_should_complete_order(): void {
		// given
		$wordpress_helper      = $this->get_wordpress_helper();
		$request               = $this->getMockBuilder( \WP_REST_Request::class )->getMock();
		$transactions          = $this->get_checkout_transactions();
		$bitpay_invoice        = $this->getMockBuilder( \BitPaySDK\Model\Invoice\Invoice::class )->getMock();
		$bitpay_client         = $this->getMockBuilder( \BitPaySDK\Client::class )
			->disableOriginalConstructor()
			->getMock();
		$logger                = $this->get_bitpay_logger();
		$bitpay_client_factory = $this->getMockBuilder( BitPayClientFactory::class )
			->disableOriginalConstructor()->getMock();
		$wc_order              = $this->get_wc_order();

		$transactions->method( 'count_transaction_id' )->willReturn( 1 );
		$bitpay_invoice->method( 'getStatus' )->willReturn( 'complete' );
		$bitpay_invoice->method( 'getId' )->willReturn( self::BITPAY_INVOICE_ID );
		$bitpay_invoice->method( 'getPrice' )->willReturn( 100.00 );
		$bitpay_invoice->method( 'getCurrency' )->willReturn( 'USD' );
		$wc_order->method( 'get_status' )->willReturn( 'wc-pending' );
		$request->method( 'get_body' )
			->willReturn(
				file_get_contents( __DIR__ . '/json/bitpay_completed_ipn_webhook.json' )
			);
		$request->expects(self::once())->method('get_header')->with('x-signature')->willReturn('x-signature-header-value');
		$bitpay_invoice->method( 'getOrderId' )->willReturn( self::BITPAY_INVOICE_ID );
		$bitpay_client_factory->method( 'create' )->willReturn( $bitpay_client );
		$bitpay_client->method( 'getInvoice' )->with( self::BITPAY_INVOICE_ID, \BitPaySDK\Model\Facade::POS, false )
			->willReturn( $bitpay_invoice );
		$wordpress_helper->expects( self::once() )->method( 'get_order' )
			->with( self::WC_ORDER_ID )
			->willReturn( $wc_order );

		$webhook_verifier = $this->get_bitpay_webhook_verifier();
		$webhook_verifier->method('verify')->willReturn(true);

		$testedClass = $this->getTestedClass(
			$wordpress_helper,
			$bitpay_client_factory,
			$transactions,
			$logger,
			$webhook_verifier,
			$this->get_bitpay_payment_settings()
		);

		$wc_order
			->expects( self::exactly( 2 ) )
			->method( 'add_order_note' )
			->withConsecutive(
				array( 'BitPay Invoice ID: <a target = "_blank" href = "//test.bitpay.com/dashboard/payments/someId">someId</a> has changed to Completed.' ),
				array( 'Payment Completed' ),
			);
		$wc_order->expects( self::once() )->method( 'payment_complete' );
		$transactions->expects( self::once() )->method( 'update_transaction_status' );

		// when
		$testedClass->execute( $request );
	}

	/**
	 * @test
	 */
	public function it_should_decline_order(): void {
		// given
		$wordpress_helper      = $this->get_wordpress_helper();
		$request               = $this->getMockBuilder( \WP_REST_Request::class )->getMock();
		$transactions          = $this->get_checkout_transactions();
		$bitpay_invoice        = $this->getMockBuilder( \BitPaySDK\Model\Invoice\Invoice::class )->getMock();
		$bitpay_client         = $this->getMockBuilder( \BitPaySDK\Client::class )
			->disableOriginalConstructor()
			->getMock();
		$logger                = $this->get_bitpay_logger();
		$bitpay_client_factory = $this->getMockBuilder( BitPayClientFactory::class )
			->disableOriginalConstructor()->getMock();
		$wc_order              = $this->get_wc_order();

		$transactions->method( 'count_transaction_id' )->willReturn( 1 );
		$bitpay_invoice->method( 'getStatus' )->willReturn( 'declined' );
		$bitpay_invoice->method( 'getId' )->willReturn( self::BITPAY_INVOICE_ID );
		$bitpay_invoice->method( 'getPrice' )->willReturn( 100.00 );
		$bitpay_invoice->method( 'getCurrency' )->willReturn( 'USD' );
		$request->method( 'get_body' )
			->willReturn(
				file_get_contents( __DIR__ . '/json/bitpay_declined_ipn_webhook.json' )
			);
		$request->expects(self::once())->method('get_header')->with('x-signature')->willReturn('x-signature-header-value');
		$bitpay_invoice->method( 'getOrderId' )->willReturn( self::BITPAY_INVOICE_ID );
		$bitpay_client_factory->method( 'create' )->willReturn( $bitpay_client );
		$bitpay_client->method( 'getInvoice' )->with( self::BITPAY_INVOICE_ID, \BitPaySDK\Model\Facade::POS, false )
			->willReturn( $bitpay_invoice );
		$wordpress_helper->expects( self::once() )->method( 'get_order' )
			->with( self::WC_ORDER_ID )
			->willReturn( $wc_order );

		$webhook_verifier = $this->get_bitpay_webhook_verifier();
		$webhook_verifier->method('verify')->willReturn(true);

		$testedClass = $this->getTestedClass(
			$wordpress_helper,
			$bitpay_client_factory,
			$transactions,
			$logger,
			$webhook_verifier,
			$this->get_bitpay_payment_settings()
		);

		$wc_order
			->expects( self::once() )
			->method( 'add_order_note' )
			->with( 'BitPay Invoice ID: <a target = "_blank" href = "//test.bitpay.com/dashboard/payments/someId">someId</a> has been declined.' );
		$wc_order->expects( self::once() )->method( 'update_status' )->with( 'failed' );
		$transactions->expects( self::once() )->method( 'update_transaction_status' );

		// when
		$testedClass->execute( $request );
	}

	/**
	 * @test
	 */
	public function it_should_fail_order(): void {
		// given
		$wordpress_helper      = $this->get_wordpress_helper();
		$request               = $this->getMockBuilder( \WP_REST_Request::class )->getMock();
		$transactions          = $this->get_checkout_transactions();
		$bitpay_invoice        = $this->getMockBuilder( \BitPaySDK\Model\Invoice\Invoice::class )->getMock();
		$bitpay_client         = $this->getMockBuilder( \BitPaySDK\Client::class )
			->disableOriginalConstructor()
			->getMock();
		$logger                = $this->get_bitpay_logger();
		$bitpay_client_factory = $this->getMockBuilder( BitPayClientFactory::class )
			->disableOriginalConstructor()->getMock();
		$wc_order              = $this->get_wc_order();

		$transactions->method( 'count_transaction_id' )->willReturn( 1 );
		$bitpay_invoice->method( 'getStatus' )->willReturn( 'invalid' );
		$bitpay_invoice->method( 'getId' )->willReturn( self::BITPAY_INVOICE_ID );
		$bitpay_invoice->method( 'getPrice' )->willReturn( 100.00 );
		$bitpay_invoice->method( 'getCurrency' )->willReturn( 'USD' );
		$request->method( 'get_body' )
			->willReturn(
				file_get_contents( __DIR__ . '/json/bitpay_invalid_ipn_webhook.json' )
			);
		$request->expects(self::once())->method('get_header')->with('x-signature')->willReturn('x-signature-header-value');
		$bitpay_invoice->method( 'getOrderId' )->willReturn( self::BITPAY_INVOICE_ID );
		$bitpay_client_factory->method( 'create' )->willReturn( $bitpay_client );
		$bitpay_client->method( 'getInvoice' )->with( self::BITPAY_INVOICE_ID, \BitPaySDK\Model\Facade::POS, false )
			->willReturn( $bitpay_invoice );
		$wordpress_helper->expects( self::once() )->method( 'get_order' )
			->with( self::WC_ORDER_ID )
			->willReturn( $wc_order );

		$webhook_verifier = $this->get_bitpay_webhook_verifier();
		$webhook_verifier->method('verify')->willReturn(true);

		$testedClass = $this->getTestedClass(
			$wordpress_helper,
			$bitpay_client_factory,
			$transactions,
			$logger,
			$webhook_verifier,
			$this->get_bitpay_payment_settings()
		);

		$wc_order
			->expects( self::once() )
			->method( 'add_order_note' )
			->with( 'BitPay Invoice ID: <a target = "_blank" href = "//test.bitpay.com/dashboard/payments/someId">someId</a> has become invalid because of network congestion. Order will automatically update when the status changes.' );
		$wc_order->expects( self::once() )->method( 'update_status' )->with( 'failed' );
		$transactions->expects( self::once() )->method( 'update_transaction_status' );

		// when
		$testedClass->execute( $request );
	}

	/**
	 * @test
	 */
	public function it_should_expire_order(): void {
		// given
		$wordpress_helper      = $this->get_wordpress_helper();
		$request               = $this->getMockBuilder( \WP_REST_Request::class )->getMock();
		$transactions          = $this->get_checkout_transactions();
		$bitpay_invoice        = $this->getMockBuilder( \BitPaySDK\Model\Invoice\Invoice::class )->getMock();
		$bitpay_client         = $this->getMockBuilder( \BitPaySDK\Client::class )
			->disableOriginalConstructor()
			->getMock();
		$logger                = $this->get_bitpay_logger();
		$bitpay_client_factory = $this->getMockBuilder( BitPayClientFactory::class )
			->disableOriginalConstructor()->getMock();
		$wc_order              = $this->get_wc_order();

		$transactions->method( 'count_transaction_id' )->willReturn( 1 );
		$bitpay_invoice->method( 'getStatus' )->willReturn( 'expired' );
		$bitpay_invoice->method( 'getId' )->willReturn( self::BITPAY_INVOICE_ID );
		$bitpay_invoice->method( 'getPrice' )->willReturn( 100.00 );
		$bitpay_invoice->method( 'getCurrency' )->willReturn( 'USD' );
		$request->method( 'get_body' )
			->willReturn(
				file_get_contents( __DIR__ . '/json/bitpay_expired_ipn_webhook.json' )
			);
		$request->expects(self::once())->method('get_header')->with('x-signature')->willReturn('x-signature-header-value');
		$bitpay_invoice->method( 'getOrderId' )->willReturn( self::BITPAY_INVOICE_ID );
		$bitpay_client_factory->method( 'create' )->willReturn( $bitpay_client );
		$bitpay_client->method( 'getInvoice' )->with( self::BITPAY_INVOICE_ID, \BitPaySDK\Model\Facade::POS, false )
			->willReturn( $bitpay_invoice );
		$wordpress_helper->expects( self::once() )->method( 'get_order' )
			->with( self::WC_ORDER_ID )
			->willReturn( $wc_order );

		$webhook_verifier = $this->get_bitpay_webhook_verifier();
		$webhook_verifier->method('verify')->willReturn(true);

		$testedClass = $this->getTestedClass(
			$wordpress_helper,
			$bitpay_client_factory,
			$transactions,
			$logger,
			$webhook_verifier,
			$this->get_bitpay_payment_settings()
		);

		$wc_order
			->expects( self::once() )
			->method( 'add_order_note' )
			->with( 'BitPay Invoice ID: <a target = "_blank" href = "//test.bitpay.com/dashboard/payments/someId">someId</a> has expired.' );
		$wc_order->expects( self::once() )->method( 'update_status' )->with( 'cancelled' );
		$transactions->expects( self::once() )->method( 'update_transaction_status' );

		// when
		$testedClass->execute( $request );
	}

	/**
	 * A spurious invoice generated for an order that was already paid must not
	 * cancel that order when it expires. See issue #153.
	 *
	 * @test
	 */
	public function it_should_not_cancel_an_already_paid_order_when_an_invoice_expires(): void {
		// given
		$wordpress_helper      = $this->get_wordpress_helper();
		$request               = $this->getMockBuilder( \WP_REST_Request::class )->getMock();
		$transactions          = $this->get_checkout_transactions();
		$bitpay_invoice        = $this->getMockBuilder( \BitPaySDK\Model\Invoice\Invoice::class )->getMock();
		$bitpay_client         = $this->getMockBuilder( \BitPaySDK\Client::class )
			->disableOriginalConstructor()
			->getMock();
		$logger                = $this->get_bitpay_logger();
		$bitpay_client_factory = $this->getMockBuilder( BitPayClientFactory::class )
			->disableOriginalConstructor()->getMock();
		$wc_order              = $this->get_wc_order();

		// the order has already been paid.
		$wc_order->method( 'is_paid' )->willReturn( true );

		$transactions->method( 'count_transaction_id' )->willReturn( 1 );
		$bitpay_invoice->method( 'getStatus' )->willReturn( 'expired' );
		$bitpay_invoice->method( 'getId' )->willReturn( self::BITPAY_INVOICE_ID );
		$bitpay_invoice->method( 'getPrice' )->willReturn( 100.00 );
		$bitpay_invoice->method( 'getCurrency' )->willReturn( 'USD' );
		$bitpay_invoice->method( 'getOrderId' )->willReturn( self::BITPAY_INVOICE_ID );
		$request->method( 'get_body' )
			->willReturn(
				file_get_contents( __DIR__ . '/json/bitpay_expired_ipn_webhook.json' )
			);
		$request->expects( self::once() )->method( 'get_header' )->with( 'x-signature' )
			->willReturn( 'x-signature-header-value' );
		$bitpay_client_factory->method( 'create' )->willReturn( $bitpay_client );
		$bitpay_client->method( 'getInvoice' )->with( self::BITPAY_INVOICE_ID, \BitPaySDK\Model\Facade::POS, false )
			->willReturn( $bitpay_invoice );
		$wordpress_helper->expects( self::once() )->method( 'get_order' )
			->with( self::WC_ORDER_ID )
			->willReturn( $wc_order );

		$webhook_verifier = $this->get_bitpay_webhook_verifier();
		$webhook_verifier->method( 'verify' )->willReturn( true );

		$testedClass = $this->getTestedClass(
			$wordpress_helper,
			$bitpay_client_factory,
			$transactions,
			$logger,
			$webhook_verifier,
			$this->get_bitpay_payment_settings()
		);

		// then
		$wc_order->expects( self::never() )->method( 'update_status' );
		$wc_order
			->expects( self::once() )
			->method( 'add_order_note' )
			->with(
				'BitPay Invoice ID: <a target = "_blank" href = "//test.bitpay.com/dashboard/payments/someId">someId</a>'
				. ' has expired. The order status has not been updated because the order is already paid.'
			);

		// when
		$testedClass->execute( $request );
	}

	/**
	 * @test
	 */
	public function it_should_refund_order(): void {
		$wordpress_helper      = $this->get_wordpress_helper();
		$request               = $this->getMockBuilder( \WP_REST_Request::class )->getMock();
		$transactions          = $this->get_checkout_transactions();
		$bitpay_invoice        = $this->getMockBuilder( \BitPaySDK\Model\Invoice\Invoice::class )->getMock();
		$bitpay_client         = $this->getMockBuilder( \BitPaySDK\Client::class )
			->disableOriginalConstructor()
			->getMock();
		$logger                = $this->get_bitpay_logger();
		$bitpay_client_factory = $this->getMockBuilder( BitPayClientFactory::class )
			->disableOriginalConstructor()->getMock();
		$wc_order              = $this->get_wc_order();

		$transactions->method( 'count_transaction_id' )->willReturn( 1 );
		$bitpay_invoice->method( 'getStatus' )->willReturn( 'invalid' );
		$bitpay_invoice->method( 'getId' )->willReturn( self::BITPAY_INVOICE_ID );
		$bitpay_invoice->method( 'getPrice' )->willReturn( 100.00 );
		$bitpay_invoice->method( 'getCurrency' )->willReturn( 'USD' );
		$request->method( 'get_body' )
			->willReturn(
				file_get_contents( __DIR__ . '/json/bitpay_refunded_ipn_webhook.json' )
			);
		$request->expects(self::once())->method('get_header')->with('x-signature')->willReturn('x-signature-header-value');
		$bitpay_invoice->method( 'getOrderId' )->willReturn( self::BITPAY_INVOICE_ID );
		$bitpay_client_factory->method( 'create' )->willReturn( $bitpay_client );
		$bitpay_client->method( 'getInvoice' )->with( self::BITPAY_INVOICE_ID, \BitPaySDK\Model\Facade::POS, false )
			->willReturn( $bitpay_invoice );
		$wordpress_helper->expects( self::once() )->method( 'get_order' )
			->with( self::WC_ORDER_ID )
			->willReturn( $wc_order );

		$webhook_verifier = $this->get_bitpay_webhook_verifier();
		$webhook_verifier->method('verify')->willReturn(true);

		$testedClass = $this->getTestedClass(
			$wordpress_helper,
			$bitpay_client_factory,
			$transactions,
			$logger,
			$webhook_verifier,
			$this->get_bitpay_payment_settings()
		);

		$wc_order
			->expects( self::once() )
			->method( 'add_order_note' )
			->with( 'BitPay Invoice ID: <a target = "_blank" href = "//test.bitpay.com/dashboard/payments/someId">someId</a> has been refunded.' );
		$wc_order->expects( self::once() )->method( 'update_status' )->with( 'refunded' );
		$transactions->expects( self::once() )->method( 'update_transaction_status' );

		// when
		$testedClass->execute( $request );
	}

	/**
	 * @test
	 */
	public function it_should_complete_for_wcorder_wccomplete_status_and_wccompleted_for_complete_action_in_admin() {
		// given
		$wordpress_helper      = $this->get_wordpress_helper();
		$request               = $this->getMockBuilder( \WP_REST_Request::class )->getMock();
		$transactions          = $this->get_checkout_transactions();
		$bitpay_invoice        = $this->getMockBuilder( \BitPaySDK\Model\Invoice\Invoice::class )->getMock();
		$bitpay_client         = $this->getMockBuilder( \BitPaySDK\Client::class )
			->disableOriginalConstructor()
			->getMock();
		$logger                = $this->get_bitpay_logger();
		$bitpay_client_factory = $this->getMockBuilder( BitPayClientFactory::class )
			->disableOriginalConstructor()->getMock();
		$wc_order              = $this->get_wc_order();

		$transactions->method( 'count_transaction_id' )->willReturn( 1 );
		$bitpay_invoice->method( 'getStatus' )->willReturn( 'complete' );
		$bitpay_invoice->method( 'getId' )->willReturn( self::BITPAY_INVOICE_ID );
		$bitpay_invoice->method( 'getPrice' )->willReturn( 100.00 );
		$bitpay_invoice->method( 'getCurrency' )->willReturn( 'USD' );
		$wc_order->method( 'get_status' )->willReturn( 'wc-completed' );
		$request->method( 'get_body' )
			->willReturn(
				file_get_contents( __DIR__ . '/json/bitpay_completed_ipn_webhook.json' )
			);
		$request->expects(self::once())->method('get_header')->with('x-signature')->willReturn('x-signature-header-value');
		$bitpay_invoice->method( 'getOrderId' )->willReturn( self::BITPAY_INVOICE_ID );
		$bitpay_client_factory->method( 'create' )->willReturn( $bitpay_client );
		$bitpay_client->method( 'getInvoice' )->with( self::BITPAY_INVOICE_ID, \BitPaySDK\Model\Facade::POS, false )
			->willReturn( $bitpay_invoice );
		$wordpress_helper->expects( self::once() )->method( 'get_order' )
			->with( self::WC_ORDER_ID )
			->willReturn( $wc_order );

		$webhook_verifier = $this->get_bitpay_webhook_verifier();
		$webhook_verifier->method('verify')->willReturn(true);

		$testedClass = $this->getTestedClass(
			$wordpress_helper,
			$bitpay_client_factory,
			$transactions,
			$logger,
			$webhook_verifier,
			$this->get_bitpay_payment_settings()
		);

		$wc_order
			->expects( self::exactly( 2 ) )
			->method( 'add_order_note' )
			->withConsecutive(
				array( 'BitPay Invoice ID: <a target = "_blank" href = "//test.bitpay.com/dashboard/payments/someId">someId</a> has changed to Completed.' ),
				array( 'Payment Completed' ),
			);
		$wc_order->expects( self::once() )->method( 'payment_complete' );
		$transactions->expects( self::once() )->method( 'update_transaction_status' );

		// when
		$testedClass->execute( $request );
	}

	/**
	 * @test
	 */
	public function it_should_complete_for_wcorder_wcprocessing_status_and_wccompleted_for_complete_action_in_admin() {
		// given
		$wordpress_helper      = $this->get_wordpress_helper();
		$request               = $this->getMockBuilder( \WP_REST_Request::class )->getMock();
		$transactions          = $this->get_checkout_transactions();
		$bitpay_invoice        = $this->getMockBuilder( \BitPaySDK\Model\Invoice\Invoice::class )->getMock();
		$bitpay_client         = $this->getMockBuilder( \BitPaySDK\Client::class )
			->disableOriginalConstructor()
			->getMock();
		$logger                = $this->get_bitpay_logger();
		$bitpay_client_factory = $this->getMockBuilder( BitPayClientFactory::class )
			->disableOriginalConstructor()->getMock();

		$transactions->method( 'count_transaction_id' )->willReturn( 1 );
		$bitpay_invoice->method( 'getStatus' )->willReturn( 'complete' );
		$bitpay_invoice->method( 'getId' )->willReturn( self::BITPAY_INVOICE_ID );
		$bitpay_invoice->method( 'getPrice' )->willReturn( 100.00 );
		$bitpay_invoice->method( 'getCurrency' )->willReturn( 'USD' );
		$wc_order = $this->get_wc_order();
		$wc_order->method( 'get_status' )->willReturn( 'wc-processing' );
		$request->method( 'get_body' )
			->willReturn(
				file_get_contents( __DIR__ . '/json/bitpay_completed_ipn_webhook.json' )
			);
		$request->expects(self::once())->method('get_header')->with('x-signature')->willReturn('x-signature-header-value');
		$bitpay_invoice->method( 'getOrderId' )->willReturn( self::BITPAY_INVOICE_ID );
		$bitpay_client_factory->method( 'create' )->willReturn( $bitpay_client );
		$bitpay_client->method( 'getInvoice' )->with( self::BITPAY_INVOICE_ID, \BitPaySDK\Model\Facade::POS, false )
			->willReturn( $bitpay_invoice );
		$wordpress_helper->expects( self::once() )->method( 'get_order' )
			->with( self::WC_ORDER_ID )
			->willReturn( $wc_order );

		$webhook_verifier = $this->get_bitpay_webhook_verifier();
		$webhook_verifier->method('verify')->willReturn(true);

		$testedClass = $this->getTestedClass(
			$wordpress_helper,
			$bitpay_client_factory,
			$transactions,
			$logger,
			$webhook_verifier,
			$this->get_bitpay_payment_settings()
		);

		$wc_order
			->expects( self::exactly( 2 ) )
			->method( 'add_order_note' )
			->withConsecutive(
				array( 'BitPay Invoice ID: <a target = "_blank" href = "//test.bitpay.com/dashboard/payments/someId">someId</a> has changed to Completed.' ),
				array( 'Payment Completed' ),
			);
		$wc_order->expects( self::once() )->method( 'payment_complete' );
		$transactions->expects( self::once() )->method( 'update_transaction_status' );

		// when
		$testedClass->execute( $request );
	}

	/**
	 * A late "invalid" event must not move a paid order to failed.
	 *
	 * @test
	 */
	public function it_should_not_fail_an_already_paid_order(): void {
		// given
		$wc_order = $this->get_wc_order();
		$wc_order->method( 'is_paid' )->willReturn( true );
		$tested_class = $this->get_tested_class_for_ipn( 'invalid', 'bitpay_invalid_ipn_webhook.json', $wc_order, $request );

		// then
		$wc_order->expects( self::never() )->method( 'update_status' );
		$wc_order
			->expects( self::once() )
			->method( 'add_order_note' )
			->with(
				'BitPay Invoice ID: <a target = "_blank" href = "//test.bitpay.com/dashboard/payments/someId">someId</a>'
				. ' has become invalid. The order status has not been updated because the order is already paid.'
			);

		// when
		$tested_class->execute( $request );
	}

	/**
	 * A late "declined" event must not move a paid order to failed.
	 *
	 * @test
	 */
	public function it_should_not_decline_an_already_paid_order(): void {
		// given
		$wc_order = $this->get_wc_order();
		$wc_order->method( 'is_paid' )->willReturn( true );
		$tested_class = $this->get_tested_class_for_ipn( 'declined', 'bitpay_declined_ipn_webhook.json', $wc_order, $request );

		// then
		$wc_order->expects( self::never() )->method( 'update_status' );
		$wc_order
			->expects( self::once() )
			->method( 'add_order_note' )
			->with(
				'BitPay Invoice ID: <a target = "_blank" href = "//test.bitpay.com/dashboard/payments/someId">someId</a>'
				. ' has been declined. The order status has not been updated because the order is already paid.'
			);

		// when
		$tested_class->execute( $request );
	}

	/**
	 * An event from an older invoice must not lower the status of the order.
	 *
	 * @test
	 */
	public function it_should_not_decline_an_order_for_an_invoice_that_is_not_current(): void {
		// given
		$wc_order     = $this->get_wc_order( 'pending', 'newerInvoiceId' );
		$tested_class = $this->get_tested_class_for_ipn( 'declined', 'bitpay_declined_ipn_webhook.json', $wc_order, $request );

		// then
		$wc_order->expects( self::never() )->method( 'update_status' );
		$wc_order
			->expects( self::once() )
			->method( 'add_order_note' )
			->with(
				'BitPay Invoice ID: <a target = "_blank" href = "//test.bitpay.com/dashboard/payments/someId">someId</a>'
				. ' has been declined. The order status has not been updated because this is not the current invoice for the order.'
			);

		// when
		$tested_class->execute( $request );
	}

	/**
	 * An "expired" event from an older invoice must not cancel the order.
	 *
	 * @test
	 */
	public function it_should_not_expire_an_order_for_an_invoice_that_is_not_current(): void {
		// given
		$wc_order     = $this->get_wc_order( 'pending', 'newerInvoiceId' );
		$tested_class = $this->get_tested_class_for_ipn( 'expired', 'bitpay_expired_ipn_webhook.json', $wc_order, $request );

		// then
		$wc_order->expects( self::never() )->method( 'update_status' );
		$wc_order
			->expects( self::once() )
			->method( 'add_order_note' )
			->with(
				'BitPay Invoice ID: <a target = "_blank" href = "//test.bitpay.com/dashboard/payments/someId">someId</a>'
				. ' has expired. The order status has not been updated because this is not the current invoice for the order.'
			);

		// when
		$tested_class->execute( $request );
	}

	/**
	 * Orders created before the invoice id was saved on the order are still updated.
	 *
	 * @test
	 */
	public function it_should_decline_an_order_without_a_saved_invoice_id(): void {
		// given
		$wc_order     = $this->get_wc_order( 'pending', '' );
		$tested_class = $this->get_tested_class_for_ipn( 'declined', 'bitpay_declined_ipn_webhook.json', $wc_order, $request );

		// then
		$wc_order->expects( self::once() )->method( 'update_status' )->with( 'failed' );

		// when
		$tested_class->execute( $request );
	}

	/**
	 * A late "confirmed" event must not move a completed order back to processing.
	 *
	 * @test
	 */
	public function it_should_not_move_a_completed_order_back_on_a_late_confirmed_event(): void {
		// given
		$wc_order     = $this->get_wc_order( 'completed' );
		$tested_class = $this->get_tested_class_for_ipn(
			'confirmed',
			'bitpay_confirmed_ipn_webhook.json',
			$wc_order,
			$request,
			array( 'bitpay_checkout_order_process_confirmed_status' => 'wc-processing' )
		);

		// then
		$wc_order->expects( self::never() )->method( 'update_status' );
		$wc_order->expects( self::never() )->method( 'payment_complete' );

		// when
		$tested_class->execute( $request );
	}

	/**
	 * A late "paid" event must not move a completed order back to processing.
	 *
	 * @test
	 */
	public function it_should_not_move_a_completed_order_back_on_a_late_paid_event(): void {
		// given
		$wc_order     = $this->get_wc_order( 'completed' );
		$tested_class = $this->get_tested_class_for_ipn( 'paid', 'bitpay_paid_ipn_webhook.json', $wc_order, $request );

		// then
		$wc_order->expects( self::never() )->method( 'update_status' );

		// when
		$tested_class->execute( $request );
	}

	/**
	 * A "paid" event must send the status key from the settings to WooCommerce,
	 * not its label. WooCommerce changes an unknown status to "pending".
	 *
	 * @test
	 * @dataProvider paid_status_settings
	 */
	public function it_should_use_the_status_key_on_a_paid_event( string $setting, string $expected_status ): void {
		// given
		$wc_order     = $this->get_wc_order( 'pending' );
		$tested_class = $this->get_tested_class_for_ipn(
			'paid',
			'bitpay_paid_ipn_webhook.json',
			$wc_order,
			$request,
			array( 'bitpay_checkout_order_process_paid_status' => $setting )
		);

		// then
		$wc_order->expects( self::once() )->method( 'update_status' )->with( $expected_status );

		// when
		$tested_class->execute( $request );
	}

	public function paid_status_settings(): array {
		return array(
			'default setting'             => array( 'wc-processing', 'wc-processing' ),
			'label with more than a word' => array( 'wc-on-hold', 'wc-on-hold' ),
			'unknown setting'             => array( 'wc-does-not-exist', 'processing' ),
		);
	}

	/**
	 * A late "complete" event with "processing" in the settings must not move a
	 * completed order back. The saved setting has the "wc-" prefix.
	 *
	 * @test
	 */
	public function it_should_not_move_a_completed_order_back_when_complete_is_mapped_to_processing(): void {
		// given
		$wc_order     = $this->get_wc_order( 'completed' );
		$tested_class = $this->get_tested_class_for_ipn(
			'complete',
			'bitpay_completed_ipn_webhook.json',
			$wc_order,
			$request,
			array( 'bitpay_checkout_order_process_complete_status' => 'wc-processing' )
		);

		// then
		$wc_order->expects( self::never() )->method( 'update_status' );
		$wc_order->expects( self::never() )->method( 'payment_complete' );

		// when
		$tested_class->execute( $request );
	}

	/**
	 * A refund for an older invoice must not mark the order as refunded.
	 *
	 * @test
	 */
	public function it_should_not_refund_an_order_for_an_invoice_that_is_not_current(): void {
		// given
		$wc_order     = $this->get_wc_order( 'processing', 'newerInvoiceId' );
		$tested_class = $this->get_tested_class_for_ipn( 'expired', 'bitpay_refunded_ipn_webhook.json', $wc_order, $request );

		// then
		$wc_order->expects( self::never() )->method( 'update_status' );
		$wc_order
			->expects( self::once() )
			->method( 'add_order_note' )
			->with(
				'BitPay Invoice ID: <a target = "_blank" href = "//test.bitpay.com/dashboard/payments/someId">someId</a>'
				. ' has been refunded. The order status has not been updated because this is not the current invoice for the order.'
			);

		// when
		$tested_class->execute( $request );
	}

	/**
	 * A refund for the current invoice still marks the order as refunded.
	 *
	 * @test
	 */
	public function it_should_refund_an_order_for_the_current_invoice(): void {
		// given
		$wc_order     = $this->get_wc_order( 'processing' );
		$tested_class = $this->get_tested_class_for_ipn( 'complete', 'bitpay_refunded_ipn_webhook.json', $wc_order, $request );

		// then
		$wc_order->expects( self::once() )->method( 'update_status' )->with( 'refunded' );

		// when
		$tested_class->execute( $request );
	}

	/**
	 * Orders created before the invoice id was saved on the order are still refunded.
	 *
	 * @test
	 */
	public function it_should_refund_an_order_without_a_saved_invoice_id(): void {
		// given
		$wc_order     = $this->get_wc_order( 'processing', '' );
		$tested_class = $this->get_tested_class_for_ipn( 'complete', 'bitpay_refunded_ipn_webhook.json', $wc_order, $request );

		// then
		$wc_order->expects( self::once() )->method( 'update_status' )->with( 'refunded' );

		// when
		$tested_class->execute( $request );
	}

	/**
	 * The "BitPay Process Refund Status" setting set to "No" must be respected.
	 *
	 * @test
	 */
	public function it_should_not_refund_an_order_when_the_refund_setting_is_off(): void {
		// given
		$wc_order     = $this->get_wc_order( 'processing' );
		$tested_class = $this->get_tested_class_for_ipn(
			'complete',
			'bitpay_refunded_ipn_webhook.json',
			$wc_order,
			$request,
			array( 'bitpay_checkout_order_process_refund' => '0' )
		);

		// then
		$wc_order->expects( self::never() )->method( 'update_status' );
		$wc_order
			->expects( self::once() )
			->method( 'add_order_note' )
			->with(
				'BitPay Invoice ID: <a target = "_blank" href = "//test.bitpay.com/dashboard/payments/someId">someId</a>'
				. ' has changed to Refunded. The order status has not been updated due to your settings.'
			);

		// when
		$tested_class->execute( $request );
	}

	/**
	 * Builds the class under test for a verified IPN of the given invoice status.
	 *
	 * @param string    $invoice_status BitPay invoice status returned by the API.
	 * @param string    $webhook_file   JSON file in the json folder.
	 * @param \WC_Order $wc_order       Order mock.
	 * @param mixed     $request        Set to the request mock.
	 * @param array     $options        Gateway options to override.
	 * @return BitPayIpnProcess
	 */
	private function get_tested_class_for_ipn(
		string $invoice_status,
		string $webhook_file,
		\WC_Order $wc_order,
		&$request,
		array $options = array()
	): BitPayIpnProcess {
		$wordpress_helper      = $this->get_wordpress_helper( $options );
		$request               = $this->getMockBuilder( \WP_REST_Request::class )->getMock();
		$transactions          = $this->get_checkout_transactions();
		$bitpay_invoice        = $this->getMockBuilder( \BitPaySDK\Model\Invoice\Invoice::class )->getMock();
		$bitpay_client         = $this->getMockBuilder( \BitPaySDK\Client::class )
			->disableOriginalConstructor()
			->getMock();
		$bitpay_client_factory = $this->getMockBuilder( BitPayClientFactory::class )
			->disableOriginalConstructor()->getMock();

		$transactions->method( 'count_transaction_id' )->willReturn( 1 );
		$bitpay_invoice->method( 'getStatus' )->willReturn( $invoice_status );
		$bitpay_invoice->method( 'getId' )->willReturn( self::BITPAY_INVOICE_ID );
		$bitpay_invoice->method( 'getPrice' )->willReturn( 100.00 );
		$bitpay_invoice->method( 'getCurrency' )->willReturn( 'USD' );
		$bitpay_invoice->method( 'getOrderId' )->willReturn( self::BITPAY_INVOICE_ID );
		$request->method( 'get_body' )->willReturn( file_get_contents( __DIR__ . '/json/' . $webhook_file ) );
		$request->method( 'get_header' )->with( 'x-signature' )->willReturn( 'x-signature-header-value' );
		$bitpay_client_factory->method( 'create' )->willReturn( $bitpay_client );
		$bitpay_client->method( 'getInvoice' )->willReturn( $bitpay_invoice );
		$wordpress_helper->method( 'get_order' )->willReturn( $wc_order );

		$webhook_verifier = $this->get_bitpay_webhook_verifier();
		$webhook_verifier->method( 'verify' )->willReturn( true );

		return $this->getTestedClass(
			$wordpress_helper,
			$bitpay_client_factory,
			$transactions,
			$this->get_bitpay_logger(),
			$webhook_verifier,
			$this->get_bitpay_payment_settings()
		);
	}

	/**
	 * @return (BitPayLogger|\PHPUnit\Framework\MockObject\MockObject)
	 */
	private function get_bitpay_logger() {
		return $this->getMockBuilder( BitPayLogger::class )->disableOriginalConstructor()->getMock();
	}

	/**
	 * @return (BitPayWebhookVerifier|\PHPUnit\Framework\MockObject\MockObject)
	 */
	private function get_bitpay_webhook_verifier() {
		return $this->getMockBuilder(BitPayWebhookVerifier::class)->disableOriginalConstructor()->getMock();
	}

	/**
	 * @return (BitPayPaymentSettings|\PHPUnit\Framework\MockObject\MockObject)
	 */
	private function get_bitpay_payment_settings() {
		$settings = $this->getMockBuilder(BitPayPaymentSettings::class)->disableOriginalConstructor()->getMock();
		$settings->method( 'get_bitpay_token' )->willReturn( 'test_token' );
		return $settings;
	}

	/**
	 * @return (BitPayCheckoutTransactions&\PHPUnit\Framework\MockObject\MockObject)
	 */
	private function get_checkout_transactions(): BitPayCheckoutTransactions|\PHPUnit\Framework\MockObject\MockObject {
		$transactions = $this->getMockBuilder( BitPayCheckoutTransactions::class )
			->disableOriginalConstructor()->getMock();
		$transactions->method( 'get_order_id_by_invoice_id' )->willReturn( self::WC_ORDER_ID );
		return $transactions;
	}

	/**
	 * @return \PHPUnit\Framework\MockObject\MockObject|(\WC_Order&\PHPUnit\Framework\MockObject\MockObject)
	 */
	private function get_wc_order(
		string $status = 'pending',
		string $transaction_id = self::BITPAY_INVOICE_ID
	): \PHPUnit\Framework\MockObject\MockObject|\WC_Order {
		$wc_order = $this->getMockBuilder( \WC_Order::class )->getMock();
		$wc_order->method( 'get_transaction_id' )->willReturn( $transaction_id );
		$wc_order->method( 'get_payment_method' )->willReturn( 'bitpay_checkout_gateway' );
		$wc_order->method( 'get_id' )->willReturn( self::WC_ORDER_ID );
		$wc_order->method( 'get_order_number' )->willReturn( self::BITPAY_INVOICE_ID );
		$wc_order->method( 'get_total' )->willReturn( '100.00' );
		$wc_order->method( 'get_currency' )->willReturn( 'USD' );
		$wc_order->method( 'get_status' )->willReturn( $status );
		$wc_order->method( 'update_status' )->willReturn( true );
		$wc_order->method( 'payment_complete' )->willReturn( true );
		$wc_order->method( 'add_order_note' )->willReturn( null );
		$wc_order->method( 'get_meta' )->willReturn( 'test_token' );

		return $wc_order;
	}

	/**
	 * @return (BitPayWordpressHelper&\PHPUnit\Framework\MockObject\MockObject)
	 */
	private function get_wordpress_helper( array $options = array() ): BitPayWordpressHelper|\PHPUnit\Framework\MockObject\MockObject {
		$helper = $this->getMockBuilder( BitPayWordpressHelper::class )->getMock();
		$helper->method( 'get_bitpay_gateway_option' )
			->willReturnCallback(
				function ( $name ) use ( $options ) {
					if ( array_key_exists( $name, $options ) ) {
						return $options[ $name ];
					}
					return match ( $name ) {
						'bitpay_checkout_endpoint' => 'test',
						'bitpay_checkout_order_process_complete_status', 'bitpay_checkout_order_process_confirmed_status' => 'wc-completed',
						'bitpay_checkout_order_process_paid_status' => 'wc-processing',
						'bitpay_checkout_order_expired_status' => '1',
						'bitpay_checkout_order_process_refund' => '1',
						default => throw new RuntimeException( 'Wrong option' ),
					};
				}
			);

		return $helper;
	}

	private function getTestedClass(
		BitPayWordpressHelper $wordpress_helper,
		BitPayClientFactory $bitpay_client_factory,
		BitPayCheckoutTransactions $bitpay_checkout_transactions,
		BitPayLogger $logger,
		BitPayWebhookVerifier $webhook_verifier,
		BitPayPaymentSettings $payment_settings
	): BitPayIpnProcess {
		return new BitPayIpnProcess( $bitpay_checkout_transactions, $bitpay_client_factory, $wordpress_helper, $logger , $webhook_verifier, $payment_settings);
	}
}
