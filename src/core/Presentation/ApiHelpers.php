<?php
/**
 * Api helper public static functions.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Carbon\Carbon;
use Exception;
use PagBank_WooCommerce\Gateways\BoletoPaymentGateway;
use PagBank_WooCommerce\Gateways\CheckoutPaymentGateway;
use PagBank_WooCommerce\Gateways\CreditCardPaymentGateway;
use PagBank_WooCommerce\Gateways\GooglePayPaymentGateway;
use PagBank_WooCommerce\Gateways\ApplePayPaymentGateway;
use PagBank_WooCommerce\Gateways\PayWithPagBankGateway;
use PagBank_WooCommerce\Gateways\PixPaymentGateway;
use WC_Order;
use WC_Payment_Tokens;
use WP_Error;
use Automattic\WooCommerce\Blocks\Package;
use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;

/**
 * Api helper class.
 *
 * @package PagBank_WooCommerce\Presentation
 */
class ApiHelpers {

	/**
	 * Read a Blocks additional checkout field from an order, if available.
	 *
	 * Returns an empty string when the Blocks runtime is unavailable or the
	 * field is not registered/filled (e.g. classic checkout, or a third-party
	 * plugin providing its own Blocks fields).
	 *
	 * @param WC_Order $order The order.
	 * @param string   $key   The additional checkout field key (e.g. pagbank/tax-id).
	 * @param string   $group The field group (billing or shipping).
	 */
	private static function get_order_additional_field( WC_Order $order, string $key, string $group ): string {
		if ( ! class_exists( Package::class ) ) {
			return '';
		}

		try {
			$checkout_fields = Package::container()->get( CheckoutFields::class );

			return (string) $checkout_fields->get_field_from_object( $key, $order, $group );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * Get the first non-empty value from a list.
	 *
	 * @param array $values The values.
	 */
	private static function first_not_empty( array $values ): string {
		foreach ( $values as $value ) {
			if ( ! empty( $value ) ) {
				return (string) $value;
			}
		}

		return '';
	}

	/**
	 * Get order person type.
	 *
	 * Reads the Blocks additional checkout field first, then falls back to
	 * the legacy meta contract shared with the external checkout fields
	 * plugins, so every checkout combination (Blocks or classic, native or
	 * third-party fields) and non-checkout contexts (subscription renewals,
	 * admin-created orders) resolve the same way.
	 *
	 * @param WC_Order $order The order.
	 * @return array{type: string, tax_id: string}  The data.
	 */
	private static function get_order_person_type( WC_Order $order ): array {
		// Prefer the Blocks additional checkout fields (Store API checkouts).
		$blocks_persontype = self::get_not_empty(
			self::get_order_additional_field( $order, 'pagbank/persontype', 'billing' ),
			self::get_order_additional_field( $order, 'pagbank/persontype', 'shipping' )
		);
		$blocks_cpf        = self::get_not_empty(
			self::get_order_additional_field( $order, 'pagbank/cpf', 'billing' ),
			self::get_order_additional_field( $order, 'pagbank/cpf', 'shipping' )
		);
		$blocks_cnpj       = self::get_not_empty(
			self::get_order_additional_field( $order, 'pagbank/cnpj', 'billing' ),
			self::get_order_additional_field( $order, 'pagbank/cnpj', 'shipping' )
		);

		$tax_id = '2' === $blocks_persontype ? $blocks_cnpj : self::get_not_empty( $blocks_cpf, $blocks_cnpj );

		if ( ! $tax_id ) {
			// Orders placed before the person type split used a unified field.
			$tax_id = self::get_not_empty(
				self::get_order_additional_field( $order, 'pagbank/tax-id', 'billing' ),
				self::get_order_additional_field( $order, 'pagbank/tax-id', 'shipping' )
			);
		}

		if ( $tax_id ) {
			$parsed_tax_id = Helpers::parse_cpf_or_cnpj( $tax_id );

			if ( $parsed_tax_id['is_valid'] ) {
				return array(
					'type'   => $parsed_tax_id['type'],
					'tax_id' => $parsed_tax_id['value'],
				);
			}
		}

		// `_billing_persontype` is the key written by this plugin and the
		// external plugins; `_billing_person_type` is kept as a secondary
		// read for orders created before this convention was aligned.
		$person_type = self::get_not_empty( (string) $order->get_meta( '_billing_persontype' ), (string) $order->get_meta( '_billing_person_type' ) );
		$cpf         = Helpers::filter_only_numbers( (string) $order->get_meta( '_billing_cpf' ) );
		$cnpj        = Helpers::sanitize_cnpj( (string) $order->get_meta( '_billing_cnpj' ) );

		switch ( $person_type ) {
			case '2':
			case 'cnpj':
				return array(
					'type'   => 'cnpj',
					'tax_id' => $cnpj,
				);
			case '1':
			case 'cpf':
				return array(
					'type'   => 'cpf',
					'tax_id' => $cpf,
				);
			default:
				return array(
					'type'   => $cnpj ? 'cnpj' : 'cpf',
					'tax_id' => $cnpj ? $cnpj : $cpf,
				);
		}
	}

	/**
	 * Get order tax id.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function get_order_tax_id_api_data( WC_Order $order ): string {
		$data = self::get_order_person_type( $order );

		return $data['tax_id'];
	}

	/**
	 * Get order items.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function get_order_items_api_data( WC_Order $order ): array {
		$items = array();

		if ( 0 < count( $order->get_items() ) ) {
			foreach ( $order->get_items() as $order_item ) {
				if ( $order_item['qty'] ) {
					$item_total = $order->get_item_subtotal( $order_item, false );

					if ( 0 >= (float) $item_total ) {
						continue;
					}

					$item_name = $order_item['name'];

					$items[] = array(
						'name'        => str_replace( '&ndash;', '-', $item_name ),
						'unit_amount' => Helpers::format_money_cents( $item_total ),
						'quantity'    => $order_item['qty'],
					);
				}
			}
		}

		return $items;
	}

	/**
	 * Get order customer.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function get_order_customer_api_data( WC_Order $order ): array {
		$person_type = self::get_order_person_type( $order );
		$is_cnpj     = $person_type['type'] === 'cnpj';

		$company_name = $is_cnpj ? $order->get_billing_company() : null;
		$name         = $company_name ? $company_name : $order->get_formatted_billing_full_name();

		return array(
			'name'   => self::sanitize_pagbank_name( $name ),
			'email'  => self::normalize_pagbank_email( $order->get_billing_email() ),
			'tax_id' => self::get_order_tax_id_api_data( $order ),
		);
	}

	/**
	 * Compute an idempotency key for a create-order request.
	 *
	 * Scoped to a single WC order and a single 3DS authentication: two
	 * parallel processings of the same order (e.g. a network glitch causing
	 * a double-submit) collide and PagBank dedupes them, but a legitimate
	 * retry — which produces a new WC order, or at least a fresh 3DS ID —
	 * gets a new key and is accepted.
	 *
	 * Previously the key was a hash of cart shape (email + tax_id + amount
	 * + type + items) so two distinct WC orders for the same cart shared a
	 * key, and PagBank rejected the second attempt with
	 * IDEMPOTENCY_CONFLICT whenever the request body shifted (different
	 * 3DS ID, different shipping locality, new encrypted blob, etc).
	 *
	 * The card encrypted blob is still intentionally excluded because
	 * RSA-OAEP produces a different ciphertext on every call.
	 *
	 * @param array    $data     The create-order payload.
	 * @param int|null $order_id Owning WC order ID.
	 */
	public static function get_create_order_idempotency_key( array $data, ?int $order_id = null ): string {
		$parts = array(
			(string) ( $order_id ?? '' ),
			$data['customer']['email'] ?? '',
			$data['customer']['tax_id']['value'] ?? '',
			(string) ( $data['charges'][0]['amount']['value'] ?? '' ),
			$data['charges'][0]['payment_method']['type'] ?? '',
			$data['charges'][0]['payment_method']['authentication_method']['id'] ?? '',
			(string) wp_json_encode( $data['items'] ?? array() ),
		);

		return md5( implode( '|', $parts ) );
	}

	/**
	 * Compute an idempotency key for a refund request.
	 */
	public static function get_refund_idempotency_key( string $charge_id, float $amount ): string {
		return md5( $charge_id . '|' . Helpers::format_money_cents( $amount ) );
	}

	/**
	 * Strip characters rejected by the PagBank API from a person/company name.
	 *
	 * The PagBank API rejects names containing special characters with error
	 * 40002, while WooCommerce accepts them in billing names and company
	 * fields. Keep only Unicode letters, digits and whitespace before
	 * sending the payload.
	 */
	public static function sanitize_pagbank_name( string $name ): string {
		$cleaned = preg_replace( '/[^\p{L}\p{N}\s]+/u', ' ', $name );
		$cleaned = is_string( $cleaned ) ? preg_replace( '/\s+/', ' ', $cleaned ) : $name;

		return trim( is_string( $cleaned ) ? $cleaned : $name );
	}

	/**
	 * Normalize an e-mail address for the PagBank API.
	 *
	 * The PagBank API rejects boleto payloads whose holder e-mail contains
	 * uppercase letters with a 400 error, while WooCommerce stores the
	 * billing e-mail exactly as the customer typed it. Lowercase (and trim)
	 * every e-mail sent in the payload so `customer.email` and the boleto
	 * `holder.email` stay consistent.
	 */
	public static function normalize_pagbank_email( ?string $email ): string {
		return strtolower( trim( (string) $email ) );
	}

	/**
	 * Get the value that is not empty.
	 *
	 * @param string $value1 Value 1.
	 * @param string $value2 Value 2.
	 */
	private static function get_not_empty( string $value1, string $value2 ): string {
		return ! empty( $value1 ) ? $value1 : $value2;
	}

	/**
	 * Get order shipping address.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $address Address.
	 */
	private static function get_order_shipping_address_api_data( WC_Order $order, array $address = array() ): array {
		$number = self::first_not_empty(
			array(
				self::get_order_additional_field( $order, 'pagbank/address-number', 'shipping' ),
				$order->get_meta( '_shipping_number' ),
				self::get_order_additional_field( $order, 'pagbank/address-number', 'billing' ),
				$order->get_meta( '_billing_number' ),
			)
		);

		$locality = self::first_not_empty(
			array(
				self::get_order_additional_field( $order, 'pagbank/neighborhood', 'shipping' ),
				$order->get_meta( '_shipping_neighborhood' ),
				self::get_order_additional_field( $order, 'pagbank/neighborhood', 'billing' ),
				$order->get_meta( '_billing_neighborhood' ),
			)
		);

		$defaults = array(
			'street'      => substr( self::get_not_empty( $order->get_shipping_address_1(), $order->get_billing_address_1() ), 0, 160 ),
			'number'      => substr( $number, 0, 20 ),
			'locality'    => substr( $locality, 0, 60 ),
			'city'        => substr( self::get_not_empty( $order->get_shipping_city(), $order->get_billing_city() ), 0, 90 ),
			'region_code' => substr( self::get_not_empty( $order->get_shipping_state(), $order->get_billing_state() ), 0, 2 ),
			'country'     => 'BRA',
			'postal_code' => preg_replace( '/[^0-9]/', '', self::get_not_empty( $order->get_shipping_postcode(), $order->get_billing_postcode() ) ),
		);

		if ( $order->get_shipping_address_2() ) {
			$defaults['complement'] = substr( self::get_not_empty( $order->get_shipping_address_2(), $order->get_billing_address_2() ), 0, 40 );
		}

		$data = wp_parse_args( $address, $defaults );

		if ( empty( $data['locality'] ) ) {
			$data['locality'] = 'N/A';
		}

		return $data;
	}

	/**
	 * Get order billing address.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $address Address.
	 */
	private static function get_order_billing_address_api_data( WC_Order $order, array $address = array() ): array {
		$number = self::first_not_empty(
			array(
				self::get_order_additional_field( $order, 'pagbank/address-number', 'billing' ),
				$order->get_meta( '_billing_number' ),
			)
		);

		$locality = self::first_not_empty(
			array(
				self::get_order_additional_field( $order, 'pagbank/neighborhood', 'billing' ),
				$order->get_meta( '_billing_neighborhood' ),
			)
		);

		$defaults = array(
			'street'      => substr( $order->get_billing_address_1(), 0, 160 ),
			'number'      => substr( $number, 0, 20 ),
			'locality'    => substr( $locality, 0, 60 ),
			'city'        => substr( $order->get_billing_city(), 0, 90 ),
			'region'      => substr( $order->get_billing_state(), 0, 2 ),
			'region_code' => substr( $order->get_billing_state(), 0, 2 ),
			'country'     => 'BRA',
			'postal_code' => preg_replace( '/[^0-9]/', '', $order->get_billing_postcode() ),
		);

		if ( $order->get_shipping_address_2() ) {
			$defaults['complement'] = substr( $order->get_billing_address_2(), 0, 40 );
		}

		$data = wp_parse_args( $address, $defaults );

		if ( empty( $data['locality'] ) ) {
			$data['locality'] = 'N/A';
		}

		return $data;
	}

	/**
	 * Get pix payment api data.
	 *
	 * @param PixPaymentGateway $gateway Gateway.
	 * @param WC_Order          $order Order.
	 * @param int               $expiration_in_minutes Expiration in minutes.
	 */
	public static function get_pix_payment_api_data( PixPaymentGateway $gateway, WC_Order $order, int $expiration_in_minutes ): array {
		$data = array(
			'reference_id'      => self::get_order_reference_id_data( $order ),
			'items'             => self::get_order_items_api_data( $order ),
			'customer'          => self::get_order_customer_api_data( $order ),
			'shipping'          => array(
				'address' => self::get_order_shipping_address_api_data( $order ),
			),
			'qr_codes'          => array(
				array(
					'amount'          => array(
						'value' => Helpers::format_money_cents( $order->get_total() ),
					),
					'expiration_date' => Carbon::now()->addMinutes( $expiration_in_minutes )->toAtomString(),
				),
			),
			'notification_urls' => array(
				WebhookHandler::get_webhook_url(),
			),
		);

		return apply_filters( 'pagbank_pix_payment_data', $data, $order, $gateway );
	}

	/**
	 * Get Pay with PagBank payment api data.
	 *
	 * @param PayWithPagBankGateway $gateway Gateway.
	 * @param WC_Order              $order Order.
	 * @param bool                  $is_mobile Whether the request is from a mobile device.
	 * @param string|null           $redirect_url Redirect URL for deeplink (mobile only).
	 */
	public static function get_pay_with_pagbank_api_data( PayWithPagBankGateway $gateway, WC_Order $order, bool $is_mobile = false, ?string $redirect_url = null ): array {
		$data = array(
			'reference_id'      => self::get_order_reference_id_data( $order ),
			'items'             => self::get_order_items_api_data( $order ),
			'customer'          => self::get_order_customer_api_data( $order ),
			'shipping'          => array(
				'address' => self::get_order_shipping_address_api_data( $order ),
			),
			'notification_urls' => array(
				WebhookHandler::get_webhook_url(),
			),
		);

		$amount_value = Helpers::format_money_cents( $order->get_total() );

		if ( $is_mobile && $redirect_url ) {
			// Deeplink for mobile.
			$data['deep_links'] = array(
				array(
					'amount'       => array(
						'value' => $amount_value,
					),
					'redirect_url' => $redirect_url,
				),
			);
		} else {
			// QR Code for desktop.
			$data['qr_codes'] = array(
				array(
					'amount'       => array(
						'value' => $amount_value,
					),
					'arrangements' => array( 'PAGBANK' ),
				),
			);
		}

		return apply_filters( 'pagbank_pay_with_pagbank_payment_data', $data, $order, $gateway );
	}

	/**
	 * Get Checkout PagBank api data.
	 *
	 * @param CheckoutPaymentGateway $gateway Gateway.
	 * @param WC_Order               $order Order.
	 * @param int                    $expiration_in_minutes Expiration in minutes.
	 * @param string                 $return_url Return URL after payment.
	 */
	public static function get_checkout_api_data( CheckoutPaymentGateway $gateway, WC_Order $order, int $expiration_in_minutes, string $return_url ): array {
		$items = self::get_order_items_api_data( $order );

		$data = array(
			'reference_id'              => self::get_order_reference_id_data( $order ),
			'items'                     => $items,
			'customer'                  => self::get_order_customer_api_data( $order ),
			'expiration_date'           => Carbon::now()->addMinutes( $expiration_in_minutes )->toAtomString(),
			'redirect_url'              => $return_url,
			'return_url'                => $return_url,
			'notification_urls'         => array(
				WebhookHandler::get_webhook_url(),
			),
			'payment_notification_urls' => array(
				WebhookHandler::get_webhook_url(),
			),
		);

		// Add shipping data if order needs shipping.
		$shipping_data = self::get_checkout_shipping_api_data( $order );
		if ( $shipping_data ) {
			$data['shipping'] = $shipping_data;
		}

		// The Checkout API has no explicit total field: PagBank computes it as
		// sum(items) + shipping.amount + additional_amount - discount_amount.
		// The items use the pre-discount subtotal (excluding tax) and shipping
		// carries only the shipping cost, so coupons, fees and taxes would
		// otherwise make the charged amount diverge from the order total.
		// Reconcile the breakdown against the authoritative order total and push
		// the remainder into additional_amount (charge more) or discount_amount
		// (charge less). This also absorbs any per-item rounding drift.
		$items_total = 0;
		foreach ( $items as $item ) {
			$items_total += $item['unit_amount'] * $item['quantity'];
		}

		$shipping_total = isset( $data['shipping']['amount'] ) ? $data['shipping']['amount'] : 0;

		$order_total = Helpers::format_money_cents( $order->get_total() );
		$difference  = $order_total - $items_total - $shipping_total;

		if ( $difference > 0 ) {
			$data['additional_amount'] = $difference;
		} elseif ( $difference < 0 ) {
			$data['discount_amount'] = abs( $difference );
		}

		return apply_filters( 'pagbank_checkout_data', $data, $order, $gateway );
	}

	/**
	 * Get shipping data for Checkout PagBank API.
	 *
	 * @param WC_Order $order Order.
	 *
	 * @return array|null Shipping data or null if no shipping needed.
	 */
	private static function get_checkout_shipping_api_data( WC_Order $order ): ?array {
		// Check if order needs shipping.
		$needs_shipping = false;
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			if ( $product && $product->needs_shipping() ) {
				$needs_shipping = true;
				break;
			}
		}

		// If no shipping needed (virtual products), return null.
		if ( ! $needs_shipping ) {
			return null;
		}

		$shipping_total = (float) $order->get_shipping_total();

		// Determine shipping type based on shipping total.
		if ( $shipping_total > 0 ) {
			// Fixed shipping with value.
			return array(
				'type'               => 'FIXED',
				'amount'             => Helpers::format_money_cents( $shipping_total ),
				'address_modifiable' => false,
				'address'            => self::get_order_shipping_address_api_data( $order ),
			);
		}

		// Free shipping.
		return array(
			'type'               => 'FREE',
			'address_modifiable' => false,
			'address'            => self::get_order_shipping_address_api_data( $order ),
		);
	}

	/**
	 * Get order amount.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function get_order_amount_api_data( WC_Order $order ): array {
		return array(
			'value'    => Helpers::format_money_cents( $order->get_total() ),
			'currency' => $order->get_currency(),
		);
	}

	/**
	 * Get Boleto payment api data.
	 *
	 * @param BoletoPaymentGateway $gateway Gateway.
	 * @param WC_Order             $order Order.
	 * @param int                  $expiration_in_days Expiration in days.
	 */
	public static function get_boleto_payment_api_data( BoletoPaymentGateway $gateway, WC_Order $order, int $expiration_in_days ): array {
		$data = array(
			'reference_id'      => self::get_order_reference_id_data( $order ),
			'items'             => self::get_order_items_api_data( $order ),
			'customer'          => self::get_order_customer_api_data( $order ),
			'shipping'          => array(
				'address' => self::get_order_shipping_address_api_data( $order ),
			),
			'charges'           => array(
				array(
					'reference_id'   => self::get_order_reference_id_data( $order ),
					// translators: %1$s: order id, %2$s: blog name.
					'description'    => sprintf( __( 'Pedido %1$s - %2$s', 'pagbank-for-woocommerce' ), $order->get_id(), get_bloginfo( 'name' ) ),
					'amount'         => self::get_order_amount_api_data( $order ),
					'payment_method' => array(
						'type'   => 'BOLETO',
						'boleto' => array(
							'due_date'          => Carbon::now()->addDays( $expiration_in_days )->toDateString(),
							'instruction_lines' => array(
								// translators: %s: blog name.
								'line_1' => sprintf( __( 'Pagamento para %s', 'pagbank-for-woocommerce' ), get_bloginfo( 'name' ) ),
								'line_2' => __( 'PagBank', 'pagbank-for-woocommerce' ),
							),
							'holder'            => array(
								'name'    => self::sanitize_pagbank_name( $order->get_formatted_billing_full_name() ),
								'tax_id'  => self::get_order_tax_id_api_data( $order ),
								'email'   => self::normalize_pagbank_email( $order->get_billing_email() ),
								'address' => self::get_order_billing_address_api_data( $order ),
							),
						),
					),
				),
			),
			'notification_urls' => array(
				WebhookHandler::get_webhook_url(),
			),
		);

		return apply_filters( 'pagbank_boleto_payment_data', $data, $order, $gateway );
	}

	/**
	 * Get Google Pay payment api data.
	 *
	 * @param GooglePayPaymentGateway $gateway Gateway.
	 * @param WC_Order                $order Order.
	 * @param string                  $google_pay_token Google Pay payment token (JSON string from Google Pay API).
	 */
	public static function get_google_pay_payment_api_data( GooglePayPaymentGateway $gateway, WC_Order $order, string $google_pay_token ): array {
		$data = array(
			'reference_id'      => self::get_order_reference_id_data( $order ),
			'items'             => self::get_order_items_api_data( $order ),
			'customer'          => self::get_order_customer_api_data( $order ),
			'shipping'          => array(
				'address' => self::get_order_shipping_address_api_data( $order ),
			),
			'charges'           => array(
				array(
					'reference_id'   => self::get_order_reference_id_data( $order ),
					// translators: %1$s: order id, %2$s: blog name.
					'description'    => sprintf( __( 'Pedido %1$s - %2$s', 'pagbank-for-woocommerce' ), $order->get_id(), get_bloginfo( 'name' ) ),
					'amount'         => self::get_order_amount_api_data( $order ),
					'payment_method' => array(
						'type'         => 'CREDIT_CARD',
						'installments' => 1,
						'capture'      => true,
						'card'         => array(
							'wallet' => array(
								'type' => 'GOOGLE_PAY',
								'key'  => $google_pay_token,
							),
						),
					),
				),
			),
			'notification_urls' => array(
				WebhookHandler::get_webhook_url(),
			),
		);

		return apply_filters( 'pagbank_google_pay_payment_data', $data, $order, $gateway );
	}

	/**
	 * Get Apple Pay payment api data.
	 *
	 * @param ApplePayPaymentGateway $gateway Gateway.
	 * @param WC_Order               $order Order.
	 * @param string                 $apple_pay_token Apple Pay payment token (JSON string from Apple Pay API).
	 */
	public static function get_apple_pay_payment_api_data( ApplePayPaymentGateway $gateway, WC_Order $order, string $apple_pay_token ): array {
		$data = array(
			'reference_id'      => self::get_order_reference_id_data( $order ),
			'items'             => self::get_order_items_api_data( $order ),
			'customer'          => self::get_order_customer_api_data( $order ),
			'shipping'          => array(
				'address' => self::get_order_shipping_address_api_data( $order ),
			),
			'charges'           => array(
				array(
					'reference_id'   => self::get_order_reference_id_data( $order ),
					// translators: %1$s: order id, %2$s: blog name.
					'description'    => sprintf( __( 'Pedido %1$s - %2$s', 'pagbank-for-woocommerce' ), $order->get_id(), get_bloginfo( 'name' ) ),
					'amount'         => self::get_order_amount_api_data( $order ),
					'payment_method' => array(
						'type'         => 'CREDIT_CARD',
						'installments' => 1,
						'capture'      => true,
						'card'         => array(
							'wallet' => array(
								'type' => 'APPLE_PAY',
								'key'  => $apple_pay_token,
							),
						),
					),
				),
			),
			'notification_urls' => array(
				WebhookHandler::get_webhook_url(),
			),
		);

		return apply_filters( 'pagbank_apple_pay_payment_data', $data, $order, $gateway );
	}

	/**
	 * Reference ID data.
	 *
	 * Returns `{order_id}:{signature}`. The order id lets the webhook handler
	 * load the WC order by primary key; the 32-char hex signature (128 bits of
	 * entropy) is persisted as `_pagbank_reference_signature` meta and checked
	 * with hash_equals so a forged reference_id cannot bind to someone else's
	 * order. The PagBank API remains the source of truth for status.
	 *
	 * Idempotent: subsequent calls (retries, renewals) return the same value.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function get_order_reference_id_data( WC_Order $order ): string {
		$signature = (string) $order->get_meta( '_pagbank_reference_signature' );

		if ( '' === $signature ) {
			$signature = bin2hex( random_bytes( 16 ) );
			$order->update_meta_data( '_pagbank_reference_signature', $signature );
			$order->save_meta_data();
		}

		return $order->get_id() . ':' . $signature;
	}

	/**
	 * Get Credit Card payment data.
	 *
	 * @param CreditCardPaymentGateway $gateway Gateway.
	 * @param WC_Order                 $order Order.
	 * @param string|null              $payment_token Payment token.
	 * @param string|null              $encrypted_card Encrypted card.
	 * @param string|null              $card_holder Card holder.
	 * @param bool                     $save_card Save card.
	 * @param string|null              $cvv CVV.
	 * @param bool                     $is_subscription Is subscription.
	 * @param int                      $installments Installments.
	 * @param array|null               $transfer_of_interest_fee Transfer of interest fee.
	 * @param string|null              $threeds_id 3DS authentication ID.
	 *
	 * @throws Exception Throws exception when card is not valid.
	 */
	public static function get_card_payment_data( // phpcs:ignore Generic.Files.LineLength
		CreditCardPaymentGateway $gateway,
		WC_Order $order,
		?string $payment_token = null,
		?string $encrypted_card = null,
		?string $card_holder = null,
		bool $save_card = false,
		?string $cvv = null,
		bool $is_subscription = false,
		int $installments = 1,
		?array $transfer_of_interest_fee = null,
		?string $threeds_id = null
	): array {
		$data = array(
			'reference_id'      => self::get_order_reference_id_data( $order ),
			'items'             => self::get_order_items_api_data( $order ),
			'customer'          => self::get_order_customer_api_data( $order ),
			'shipping'          => array(
				'address' => self::get_order_shipping_address_api_data( $order ),
			),
			'charges'           => array(
				array(
					'reference_id'   => self::get_order_reference_id_data( $order ),
					// translators: %1$s: order id, %2$s: blog name.
					'description'    => sprintf( esc_html__( 'Pedido %1$s - %2$s', 'pagbank-for-woocommerce' ), $order->get_id(), get_bloginfo( 'name' ) ),
					'amount'         => self::get_order_amount_api_data( $order ),
					'payment_method' => array(
						'type'         => $gateway->card_type,
						'installments' => $installments,
						'capture'      => true,
						'holder'       => array(
							'tax_id' => self::get_order_tax_id_api_data( $order ),
						),
					),
				),
			),
			'notification_urls' => array(
				WebhookHandler::get_webhook_url(),
			),
		);

		if ( $card_holder ) {
			$data['charges'][0]['payment_method']['holder']['name'] = self::sanitize_pagbank_name( $card_holder );
		}

		if ( null !== $transfer_of_interest_fee ) {
			$data['charges'][0]['amount'] = $transfer_of_interest_fee;
		}

		$is_new_card = null === $payment_token || 'new' === $payment_token;

		if ( $is_new_card ) {
			$is_missing_new_card = null === $encrypted_card || empty( $encrypted_card );

			if ( $is_missing_new_card ) {
				throw new Exception( esc_html__( 'O cartão criptografado é inválido. Por favor, contate o suporte.', 'pagbank-for-woocommerce' ) );
			}

			$data['charges'][0]['payment_method']['card'] = array(
				'encrypted' => $encrypted_card,
			);

			if ( $save_card ) {
				$data['charges'][0]['payment_method']['card']['store'] = true;
			}
		} else {
			/**
			 * The payment token.
			 *
			 * @var PaymentToken
			 */
			$token = WC_Payment_Tokens::get( $payment_token );

			if ( null === $token || $token->get_user_id() !== get_current_user_id() ) {
				throw new Exception( esc_html__( 'O token de pagamento não foi encontrado.', 'pagbank-for-woocommerce' ) );
			}

			$card_id                                      = $token->get_token();
			$data['charges'][0]['payment_method']['card'] = array(
				'id' => $card_id,
			);
			$data['charges'][0]['payment_method']['holder']['name'] = self::sanitize_pagbank_name( $token->get_holder() );
		}

		if ( $cvv ) {
			$data['charges'][0]['payment_method']['card']['cvv'] = $cvv;
		}

		if ( $is_subscription ) {
			$data['charges'][0]['recurring'] = array(
				'type' => 'INITIAL',
			);
		}

		if ( $threeds_id ) {
			$data['charges'][0]['payment_method']['authentication_method'] = array(
				'type' => 'THREEDS',
				'id'   => $threeds_id,
			);
		}

		return apply_filters( 'pagbank_card_payment_data', $data, $order, $gateway );
	}

	/**
	 * Get Credit Card payment data when order has a empty value subscription.
	 *
	 * @param CreditCardPaymentGateway $gateway Gateway.
	 * @param WC_Order                 $order Order.
	 * @param string|null              $payment_token Payment token.
	 * @param string|null              $encrypted_card Encrypted card.
	 * @param string|null              $card_holder Card holder.
	 * @param bool                     $save_card Save card.
	 * @param string|null              $cvv CVV.
	 * @param bool                     $is_subscription Is subscription.
	 * @param int                      $installments Installments.
	 * @param array|null               $transfer_of_interest_fee Transfer of interest fee.
	 * @param string|null              $threeds_id 3DS authentication ID.
	 *
	 * @throws Exception Throws exception when card is not valid.
	 */
	public static function get_card_payment_data_for_empty_value_subscription(
		CreditCardPaymentGateway $gateway,
		WC_Order $order,
		?string $payment_token = null,
		?string $encrypted_card = null,
		?string $card_holder = null,
		bool $save_card = false,
		?string $cvv = null,
		bool $is_subscription = false,
		int $installments = 1,
		?array $transfer_of_interest_fee = null,
		?string $threeds_id = null
	): array {
		$data = self::get_card_payment_data(
			$gateway,
			$order,
			$payment_token,
			$encrypted_card,
			$card_holder,
			$save_card,
			$cvv,
			$is_subscription,
			$installments,
			$transfer_of_interest_fee,
			$threeds_id
		);

		$data['items'] = array(
			array(
				'name'        => __( 'Assinatura', 'pagbank-for-woocommerce' ),
				'unit_amount' => Helpers::format_money_cents( 1 ),
				'quantity'    => 1,
			),
		);

		$data['charges'][0]['amount']['value'] = Helpers::format_money_cents( 1 );

		return $data;
	}

	/**
	 * Get Credit Card renewal payment data.
	 *
	 * @param CreditCardPaymentGateway $gateway Gateway.
	 * @param WC_Order                 $renewal_order Renewal order.
	 * @param PaymentToken             $payment_token Payment token.
	 * @param float                    $amount Amount.
	 */
	public static function get_card_renewal_payment_data( CreditCardPaymentGateway $gateway, WC_Order $renewal_order, PaymentToken $payment_token, float $amount ): array {
		$data = array(
			'reference_id'      => self::get_order_reference_id_data( $renewal_order ),
			'items'             => self::get_order_items_api_data( $renewal_order ),
			'customer'          => self::get_order_customer_api_data( $renewal_order ),
			'shipping'          => array(
				'address' => self::get_order_shipping_address_api_data( $renewal_order ),
			),
			'charges'           => array(
				array(
					'reference_id'   => self::get_order_reference_id_data( $renewal_order ),
					// translators: %1$s: order id, %2$s: blog name.
					'description'    => sprintf( __( 'Pedido %1$s - %2$s', 'pagbank-for-woocommerce' ), $renewal_order->get_id(), get_bloginfo( 'name' ) ),
					'amount'         => array(
						'value'    => Helpers::format_money_cents( $amount ),
						'currency' => $renewal_order->get_currency(),
					),
					'payment_method' => array(
						'type'         => $gateway->card_type,
						'installments' => 1,
						'capture'      => true,
						'card'         => array(
							'id' => $payment_token->get_token(),
						),
						'holder'       => array(
							'name'   => self::sanitize_pagbank_name( $payment_token->get_holder() ),
							'tax_id' => self::get_order_tax_id_api_data( $renewal_order ),
						),
					),
					'recurring'      => array(
						'type' => 'SUBSEQUENT',
					),
				),
			),
			'notification_urls' => array(
				WebhookHandler::get_webhook_url(),
			),
		);

		return apply_filters( 'pagbank_card_payment_data', $data, $renewal_order, $gateway );
	}

	/**
	 * Get installments plan without interest.
	 *
	 * @param int $value Value in cents.
	 * @param int $installments Installments.
	 * @param int $minimum_installment_value Minimum installment value in cents.
	 */
	public static function get_installments_plan_no_interest( int $value, int $installments = 1, int $minimum_installment_value = 500 ): array {
		$installments_plan = array();
		$installment_value = $value / $installments;

		if ( $installment_value < $minimum_installment_value ) {
			$installments = max( 1, floor( $value / $minimum_installment_value ) );
		}

		for ( $i = 1; $i <= $installments; $i++ ) {
			$i_value             = floor( $value / $i );
			$installments_plan[] = array(
				'installments'      => $i,
				'installment_value' => $i_value,
				'interest_free'     => true,
				// translators: %1$d: number of installments, %2$s: installment value.
				'title'             => sprintf( __( '%1$dx de %2$s sem juros', 'pagbank-for-woocommerce' ), $i, Helpers::format_money( $i_value / 100 ) ),
				'amount'            => $value,
			);
		}

		return $installments_plan;
	}

	/**
	 * Process order refund.
	 *
	 * @param Api        $api    PagBank API.
	 * @param WC_Order   $order  Order.
	 * @param float|null $amount Amount to refund.
	 * @param string     $reason Reason for refund (not used by PagBank API).
	 *
	 * @return bool|WP_Error
	 */
	public static function process_order_refund( Api $api, WC_Order $order, ?float $amount = null, string $reason = '' ) {
		$amount = floatval( $amount );

		if ( $amount <= 0 ) {
			return new WP_Error( 'error', __( 'O valor para reembolso deve ser maior que zero', 'pagbank-for-woocommerce' ) );
		}

		$pagbank_charge_id = $order->get_meta( '_pagbank_charge_id' );

		try {
			$refund = $api->refund( $pagbank_charge_id, $amount, self::get_refund_idempotency_key( $pagbank_charge_id, $amount ) );

			if ( is_wp_error( $refund ) ) {
				return $refund;
			}

			if ( $refund['status'] === 'CANCELED' ) {
				return true;
			}

			return new WP_Error( 'error', __( 'Houve um erro ao tentar realizar o reembolso.', 'pagbank-for-woocommerce' ) );
		} catch ( Exception $ex ) {
			return new WP_Error( 'error', __( 'Houve um erro ao tentar realizar o reembolso.', 'pagbank-for-woocommerce' ) );
		}
	}
}
