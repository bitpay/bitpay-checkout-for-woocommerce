<?php

declare(strict_types=1);

namespace BitPayLib;

use BitPayLib\Exception\BitPayInvalidOrder;
use BitPaySDK\Model\Facade;
use BitPaySDK\Model\Invoice\Invoice;
use WC_Order;
use WP_REST_Request;

/**
 * Plugin Name: BitPay Checkout for WooCommerce
 * Plugin URI: https://www.bitpay.com
 * Description: BitPay Checkout Plugin
 * Version: 7.1.7
 * Author: BitPay
 * Author URI: mailto:integrations@bitpay.com?subject=BitPay Checkout for WooCommerce
 */
class BitPayIpnProcess {

	private BitPayCheckoutTransactions $bitpay_checkout_transactions;
	private BitPayLogger $logger;
	private BitPayClientFactory $factory;
	private BitPayWordpressHelper $bitpay_wordpress_helper;
	private BitPayWebhookVerifier $bitpay_webhook_verifier;
	private BitPayPaymentSettings $bitpay_payment_settings;

	public function __construct(
		BitPayCheckoutTransactions $bitpay_checkout_transactions,
		BitPayClientFactory $factory,
		BitPayWordpressHelper $bitpay_wordpress_helper,
		BitPayLogger $logger,
		BitPayWebhookVerifier $bitpay_webhook_verifier,
		BitPayPaymentSettings $bitpay_payment_settings,
	) {
		$this->bitpay_checkout_transactions = $bitpay_checkout_transactions;
		$this->logger                       = $logger;
		$this->factory                      = $factory;
		$this->bitpay_wordpress_helper      = $bitpay_wordpress_helper;
		$this->bitpay_webhook_verifier      = $bitpay_webhook_verifier;
		$this->bitpay_payment_settings      = $bitpay_payment_settings;
	}

	public function execute( WP_REST_Request $request ): void {
		$data                = $request->get_body();
		$data                = json_decode( $data, true, 512, JSON_THROW_ON_ERROR );
		$event               = $data['event'] ?? null;
		$data                = $data['data'] ?? null;
		$data['event']       = $event;
		$data['requestDate'] = date( 'Y-m-d H:i:s' );
		$invoice_id          = $data['id'] ?? null;
		$x_signature         = $request->get_header( 'x-signature' );

		$this->logger->execute( $data, 'INCOMING IPN', true );

		if ( ! $event || ! $data || ! $invoice_id || ! $x_signature ) {
			$this->logger->execute( 'Wrong IPN request', 'INCOMING IPN ERROR', false, true );
			return;
		}

		try {
			$order_id = $this->bitpay_checkout_transactions->get_order_id_by_invoice_id( $invoice_id );
			if ( ! $order_id ) {
				$message = 'Wrong invoice id in IPN request. Invoice id: ' . $invoice_id;
				$this->logger->execute( $message, 'INCOMING IPN ERROR', false, true );
				throw new BitPayInvalidOrder();
			}

			$bitpay_invoice = $this->factory->create()->getInvoice( $invoice_id, Facade::POS, false );
			do_action( 'bitpay_checkout_woocoomerce_after_get_invoice', $bitpay_invoice );
			$order = $this->bitpay_wordpress_helper->get_order( $order_id );
			$this->validate_order( $order, $bitpay_invoice );
			$this->validate_webhook( $x_signature, $request->get_body(), $order );

			$this->process( $bitpay_invoice, $order, $event['name'] );
		} catch ( BitPayInvalidOrder $e ) { // phpcs:ignore
			// do nothing.
		} catch ( \Exception $e ) {
			$this->logger->execute( $e->getMessage(), 'INCOMING IPN ERROR', false, true );
		}
	}

	private function validate_order( WC_Order $order, Invoice $bitpay_invoice ): void {
		$invoice_id = $bitpay_invoice->getId();
		do_action( 'bitpay_checkout_woocoomerce_validate_wc_order', $order, $invoice_id );
		if ( $order->get_payment_method() !== 'bitpay_checkout_gateway' ) {
			$message = 'Order id = ' . $order->get_id() . ', BitPay invoice id = ' . $invoice_id
				. '. Current payment method = ' . $order->get_payment_method();
			$this->logger->execute( $message, 'Ignore IPN', true );
			throw new BitPayInvalidOrder();
		}

		if ( $this->bitpay_checkout_transactions->count_transaction_id( $invoice_id ) !== 1 ) {
			$message = 'Order id = ' . $order->get_id() . ', BitPay invoice id = ' . $invoice_id
				. '. Wrong transaction id ' . $invoice_id;
			$this->logger->execute( $message, 'Ignore IPN', true );
			throw new BitPayInvalidOrder();
		}

		if ( $bitpay_invoice->getOrderId() !== $order->get_order_number() ) {
			$message = 'Order id = ' . $order->get_id() . ', BitPay invoice id = ' . $invoice_id
				. '. Invoice order id ' . $bitpay_invoice->getOrderId() . ' does not match WooCommerce order id.';
			$this->logger->execute( $message, 'Ignore IPN', true );
			throw new BitPayInvalidOrder();
		}

		$invoice_price = $bitpay_invoice->getPrice();
		$order_total   = (float) $order->get_total();
		if ( $invoice_price !== $order_total ) {
			$message = 'Order id = ' . $order->get_id() . ', BitPay invoice id = ' . $invoice_id
				. '. Invoice price ' . $invoice_price . ' does not match order total ' . $order_total;
			$this->logger->execute( $message, 'Ignore IPN', true );
			throw new BitPayInvalidOrder();
		}

		$invoice_currency = $bitpay_invoice->getCurrency();
		$order_currency   = $order->get_currency();
		if ( $invoice_currency !== $order_currency ) {
			$message = 'Order id = ' . $order->get_id() . ', BitPay invoice id = ' . $invoice_id
				. '. Invoice currency ' . $invoice_currency . ' does not match order currency ' . $order_currency;
			$this->logger->execute( $message, 'Ignore IPN', true );
			throw new BitPayInvalidOrder();
		}
	}

	private function process( Invoice $bitpay_invoice, WC_Order $order, string $event_name ): void {
		do_action( 'bitpay_checkout_woocoomerce_before_process', $bitpay_invoice, $order, $event_name );

		switch ( $event_name ) {
			case 'invoice_completed':
				$this->process_completed( $bitpay_invoice, $order );
				break;
			case 'invoice_confirmed':
				$this->process_confirmed( $bitpay_invoice, $order );
				break;
			case 'invoice_paidInFull':
				$this->process_processing( $bitpay_invoice, $order );
				break;
			case 'invoice_declined':
				$this->process_declined( $bitpay_invoice, $order );
				break;
			case 'invoice_failedToConfirm':
				$this->process_failed( $bitpay_invoice, $order );
				break;
			case 'invoice_expired':
				$this->process_abandoned( $bitpay_invoice, $order );
				break;
			case 'invoice_refundComplete':
				$this->process_refund_complete( $bitpay_invoice, $order );
				break;
		}

		do_action( 'bitpay_checkout_woocoomerce_after_process', $bitpay_invoice, $order, $event_name );

		$this->bitpay_checkout_transactions->update_transaction_status( $bitpay_invoice );

		http_response_code( 200 );
	}

	private function validate_bitpay_status_in_available_statuses( Invoice $bitpay_invoice, array $available_statuses ): void {
		$status = $bitpay_invoice->getStatus();
		if ( ! in_array( $status, $available_statuses, true ) ) {
			$message = 'Wrong BitPay status. Status: ' . $status . ' available statuses: '
				. print_r( $available_statuses, true ); // phpcs:ignore
			throw new \RuntimeException( esc_html( $message ) );
		}
	}

	private function get_wc_order_statuses(): array {
		return wc_get_order_statuses();
	}

	private function get_bitpay_dashboard_link( string $invoice_id ): string {
		$env = $this->bitpay_wordpress_helper->get_bitpay_gateway_option( 'bitpay_checkout_endpoint' );
		if ( 'production' === $env ) {
			return '//bitpay.com/dashboard/payments/' . $invoice_id;
		}

		if ( 'test' === $env ) {
			return '//test.bitpay.com/dashboard/payments/' . $invoice_id;
		}

		throw new \RuntimeException( 'Wrong BitPay Environment ' . esc_html( $env ) );
	}

	private function process_confirmed( Invoice $bitpay_invoice, WC_Order $order ): void {
		$this->validate_bitpay_status_in_available_statuses( $bitpay_invoice, array( 'confirmed', 'complete' ) );

		$invoice_id             = $bitpay_invoice->getId();
		$wordpress_order_status = $this->bitpay_wordpress_helper
			->get_bitpay_gateway_option( 'bitpay_checkout_order_process_confirmed_status' );
		if ( WcGatewayBitpay::IGNORE_STATUS_VALUE === $wordpress_order_status ) {
			$order->add_order_note(
				$this->get_start_order_note( $invoice_id ) . 'has changed to Confirmed. The order status has not been updated due to your settings.'
			);
			return;
		}

		if ( ! $this->should_process_completed_action( $order->get_status(), $wordpress_order_status ) ) {
			return;
		}

		$new_status = $this->get_wc_order_statuses()[ $wordpress_order_status ] ?? null;
		if ( ! $new_status ) {
			$new_status             = 'Processing';
			$wordpress_order_status = 'pending';
		}

		$order->add_order_note(
			$this->get_start_order_note( $invoice_id ) . 'has changed to ' . $new_status . '.'
		);
		if ( 'wc-completed' === $wordpress_order_status ) { // statuses with 'wc' prefix.
			$order->payment_complete();
			$order->add_order_note( 'Payment Completed' );
		} else {
			$order->update_status( $wordpress_order_status, __( 'BitPay payment ', 'woocommerce' ) );
		}
		$this->clear_cart();
	}

	private function process_completed( Invoice $bitpay_invoice, WC_Order $order ): void {
		$this->validate_bitpay_status_in_available_statuses( $bitpay_invoice, array( 'complete' ) );
		$wc_order_status = $order->get_status();

		$invoice_id             = $bitpay_invoice->getId();
		$wordpress_order_status = $this->bitpay_wordpress_helper
			->get_bitpay_gateway_option( 'bitpay_checkout_order_process_complete_status' );
		if ( WcGatewayBitpay::IGNORE_STATUS_VALUE === $wordpress_order_status ) {
			$order->add_order_note(
				$this->get_start_order_note( $invoice_id )
				. 'has changed to Complete. The order status has not been updated due to your settings.'
			);
			return;
		}

		if ( ! $this->should_process_completed_action( $wc_order_status, $wordpress_order_status ) ) {
			return;
		}

		$new_status = $this->get_wc_order_statuses()[ $wordpress_order_status ] ?? null;
		$new_status = apply_filters( 'bitpay_checkout_order_process_complete_status', $new_status, $wordpress_order_status );
		if ( ! $new_status ) {
			$new_status             = 'Processing';
			$wordpress_order_status = 'pending';
		}

		$order->add_order_note( $this->get_start_order_note( $invoice_id ) . 'has changed to ' . $new_status . '.' );
		if ( 'wc-completed' === $wordpress_order_status ) { // statuses with 'wc' prefix.
			$order->payment_complete();
			$order->add_order_note( 'Payment Completed' );
		} else {
			$order->update_status( $wordpress_order_status, __( 'BitPay payment ', 'woocommerce' ) );
		}

		$this->clear_cart();
		wc_reduce_stock_levels( $order->get_id() );
	}

	private function clear_cart(): void {
		$cart = WC()->cart;
		if ( ! $cart ) {
			return;
		}
		$cart->empty_cart();
	}

	private function process_failed( Invoice $bitpay_invoice, WC_Order $order ): void {
		$this->validate_bitpay_status_in_available_statuses( $bitpay_invoice, array( 'invalid' ) );

		if ( ! $this->can_downgrade_order( $order, $bitpay_invoice, 'has become invalid.' ) ) {
			return;
		}

		$invoice_id = $bitpay_invoice->getId();
		$order->add_order_note(
			$this->get_start_order_note( $invoice_id )
			. 'has become invalid because of network congestion. Order will automatically update when the status changes.'
		);
		$order->update_status( 'failed', __( 'BitPay payment invalid', 'woocommerce' ) );
	}

	private function process_declined( Invoice $bitpay_invoice, WC_Order $order ): void {
		$this->validate_bitpay_status_in_available_statuses( $bitpay_invoice, array( 'declined' ) );

		if ( ! $this->can_downgrade_order( $order, $bitpay_invoice, 'has been declined.' ) ) {
			return;
		}

		$invoice_id = $bitpay_invoice->getId();
		$order->add_order_note( $this->get_start_order_note( $invoice_id ) . 'has been declined.' );
		$order->update_status( 'failed', __( 'BitPay payment invalid', 'woocommerce' ) );
	}

	private function get_start_order_note( string $invoice_id ): string {
		return 'BitPay Invoice ID: <a target = "_blank" href = "'
			. $this->get_bitpay_dashboard_link( $invoice_id ) . '">' . $invoice_id . '</a> ';
	}

	private function process_abandoned( Invoice $bitpay_invoice, WC_Order $order ): void {
		$this->validate_bitpay_status_in_available_statuses( $bitpay_invoice, array( 'expired' ) );

		if ( ! $this->can_downgrade_order( $order, $bitpay_invoice, 'has expired.' ) ) {
			return;
		}

		$underpaid_amount       = $bitpay_invoice->getUnderpaidAmount();
		$wordpress_order_status = $this->bitpay_wordpress_helper
			->get_bitpay_gateway_option( 'bitpay_checkout_order_expired_status' );

		$invoice_id = $bitpay_invoice->getId();
		if ( $underpaid_amount ) {
			$this->process_refunded( $bitpay_invoice, $order );
			return;
		}

		$order_status = 'cancelled';
		$order->add_order_note( $this->get_start_order_note( $invoice_id ) . 'has expired.' );

		if ( 1 === (int) $wordpress_order_status ) {
			$order->update_status( $order_status, __( 'BitPay payment invalid', 'woocommerce' ) );
		}
	}

	/**
	 * Handles the invoice_refundComplete event.
	 *
	 * A refund for an older invoice of the order (for example, an automatic
	 * refund of an underpaid invoice that arrives after the customer paid the
	 * order with a new invoice) must not mark the order as refunded.
	 *
	 * @param Invoice  $bitpay_invoice BitPay invoice.
	 * @param WC_Order $order WC order.
	 */
	private function process_refund_complete( Invoice $bitpay_invoice, WC_Order $order ): void {
		if ( ! $this->is_current_invoice( $order, $bitpay_invoice ) ) {
			$order->add_order_note(
				$this->get_start_order_note( $bitpay_invoice->getId() )
				. 'has been refunded. The order status has not been updated because this is not the current invoice for the order.'
			);
			return;
		}

		$this->process_refunded( $bitpay_invoice, $order );
	}

	private function process_refunded( Invoice $bitpay_invoice, WC_Order $order ): void {
		if ( ! $this->should_process_refund() ) {
			$order->add_order_note(
				$this->get_start_order_note( $bitpay_invoice->getId() )
				. 'has changed to Refunded. The order status has not been updated due to your settings.'
			);
			return;
		}

		$order->add_order_note( $this->get_start_order_note( $bitpay_invoice->getId() ) . 'has been refunded.' );
		$order->update_status( 'refunded', __( 'BitPay payment refunded', 'woocommerce' ) );
	}

	private function process_processing( Invoice $bitpay_invoice, WC_Order $order ): void {
		$this->validate_bitpay_status_in_available_statuses( $bitpay_invoice, array( 'paid', 'confirmed', 'complete' ) );
		$invoice_id = $bitpay_invoice->getId();
		$order->add_order_note( $this->get_start_order_note( $invoice_id ) . 'is paid and awaiting confirmation.' );

		$wordpress_order_status = $this->bitpay_wordpress_helper
			->get_bitpay_gateway_option( 'bitpay_checkout_order_process_paid_status' );
		if ( WcGatewayBitpay::IGNORE_STATUS_VALUE === $wordpress_order_status ) {
			$order->add_order_note(
				$this->get_start_order_note( $invoice_id )
				. 'is paid and awaiting confirmation. The order status has not been updated due to your settings.'
			);
			return;
		}

		if ( ! $this->should_process_completed_action( $order->get_status(), $wordpress_order_status ) ) {
			return;
		}

		// update_status() needs the status key (e.g. "wc-processing"), not its label ("Processing").
		// WooCommerce changes any status it does not know to "pending".
		$new_status = array_key_exists( (string) $wordpress_order_status, $this->get_wc_order_statuses() )
			? $wordpress_order_status
			: 'processing';
		$order->update_status( $new_status, __( 'BitPay payment processing', 'woocommerce' ) );
	}

	/**
	 * We don't want to change complete order to process.
	 *
	 * @param string      $wc_order_status WC order status.
	 * @param string|null $wordpress_order_status_from_settings status to event from BitPay settings.
	 * @return bool
	 */
	private function should_process_completed_action( string $wc_order_status, ?string $wordpress_order_status_from_settings ): bool {
		if ( 'completed' !== $wc_order_status ) {
			return true;
		}

		// Values saved in the settings carry the "wc-" prefix (e.g. "wc-processing").
		$status_from_settings = (string) $wordpress_order_status_from_settings;
		if ( str_starts_with( $status_from_settings, 'wc-' ) ) {
			$status_from_settings = substr( $status_from_settings, 3 );
		}

		if ( 'pending' === $status_from_settings || 'processing' === $status_from_settings ) {
			return false;
		}

		return true;
	}

	/**
	 * We don't want to downgrade an order that has already been paid.
	 *
	 * A spurious or late invoice event must never move a paid order back to a
	 * non-paid status. Same intent as should_process_completed_action(), applied
	 * to the handlers that lower the order status.
	 *
	 * @param WC_Order $order WC order.
	 * @return bool
	 */
	private function should_downgrade_order( WC_Order $order ): bool {
		return ! $order->is_paid();
	}

	/**
	 * Checks whether the invoice is the one currently linked to the order.
	 *
	 * An order can have more than one invoice. Only the latest one is saved as
	 * the order transaction id. Orders created before that id was saved have it
	 * empty, so they are treated as current.
	 *
	 * @param WC_Order $order WC order.
	 * @param Invoice  $bitpay_invoice BitPay invoice.
	 * @return bool
	 */
	private function is_current_invoice( WC_Order $order, Invoice $bitpay_invoice ): bool {
		$current_invoice_id = (string) $order->get_transaction_id();
		if ( '' === $current_invoice_id ) {
			return true;
		}

		return $current_invoice_id === $bitpay_invoice->getId();
	}

	/**
	 * Checks whether an event that lowers the order status may change the order.
	 *
	 * It may not when the invoice is not the current one for the order, or when
	 * the order is already paid. In both cases an order note is added.
	 *
	 * @param WC_Order $order WC order.
	 * @param Invoice  $bitpay_invoice BitPay invoice.
	 * @param string   $event_note What happened to the invoice, e.g. "has been declined.".
	 * @return bool
	 */
	private function can_downgrade_order( WC_Order $order, Invoice $bitpay_invoice, string $event_note ): bool {
		$start_note = $this->get_start_order_note( $bitpay_invoice->getId() ) . $event_note;

		if ( ! $this->is_current_invoice( $order, $bitpay_invoice ) ) {
			$order->add_order_note(
				$start_note . ' The order status has not been updated because this is not the current invoice for the order.'
			);
			return false;
		}

		if ( ! $this->should_downgrade_order( $order ) ) {
			$order->add_order_note(
				$start_note . ' The order status has not been updated because the order is already paid.'
			);
			return false;
		}

		return true;
	}

	private function should_process_refund(): bool {
		$should_process_refund_status = $this->bitpay_wordpress_helper
			->get_bitpay_gateway_option( 'bitpay_checkout_order_process_refund', '1' );
		return '1' === $should_process_refund_status;
	}

	private function validate_webhook( string $x_signature, string $webhook_body, WC_Order $order ): void {
		$order_bitpay_token = $order->get_meta( BitPayCreateOrder::BITPAY_TOKEN_ORDER_METADATA_KEY );
		$bitpay_token       = $this->bitpay_payment_settings->get_bitpay_token();

		if ( ! $order_bitpay_token || $order_bitpay_token !== $bitpay_token ||
			! $this->bitpay_webhook_verifier->verify(
				$bitpay_token,
				$x_signature,
				$webhook_body
			)
		) {
			throw new \Exception( 'IPN Request failed HMAC validation' );
		}
	}
}
