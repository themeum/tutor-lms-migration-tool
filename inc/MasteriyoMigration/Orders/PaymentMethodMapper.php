<?php
/**
 * Masteriyo payment method key to the method name shown on Tutor orders.
 *
 * @package TutorLMSMigrationTool\MasteriyoMigration\Orders
 * @author Themeum <support@themeum.com>
 * @link https://themeum.com
 * @since 2.8.0
 */

namespace Themeum\TutorLMSMigrationTool\MasteriyoMigration\Orders;

use Tutor\Models\OrderModel;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * PaymentMethodMapper class.
 */
class PaymentMethodMapper {

	/**
	 * Masteriyo free gateways.
	 */
	const KNOWN = array(
		'paypal'        => 'PayPal',
		'stripe'        => 'Stripe',
		'mollie'        => 'Mollie',
		'lemon-squeezy' => 'Lemon Squeezy',
		'lemon_squeezy' => 'Lemon Squeezy',
	);

	/**
	 * Tutor payment method for a Masteriyo method key.
	 *
	 * @param string $key   Masteriyo `_payment_method`.
	 * @param string $title Masteriyo `_payment_method_title`.
	 *
	 * @return string
	 */
	public static function map( string $key, string $title = '' ): string {
		$clean = strtolower( trim( $key ) );

		if ( 'offline' === $clean ) {
			return OrderModel::PAYMENT_METHOD_MANUAL;
		}
		if ( isset( self::KNOWN[ $clean ] ) ) {
			return self::KNOWN[ $clean ];
		}
		if ( '' !== trim( $title ) ) {
			return sanitize_text_field( $title );
		}
		if ( '' === $clean ) {
			return OrderModel::PAYMENT_METHOD_MANUAL;
		}
		return ucwords( str_replace( array( '_', '-' ), ' ', $clean ) );
	}
}
