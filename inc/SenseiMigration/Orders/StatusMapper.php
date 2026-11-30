<?php
/**
 * Sensei Order Status Mapper.
 *
 * @package TutorLMSMigrationTool
 * @author Themeum <support@themeum.com>
 * @link https://themeum.com
 * @since 2.3.0
 */

namespace Themeum\TutorLMSMigrationTool\SenseiMigration\Orders;

use Tutor\Models\OrderModel;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Maps WooCommerce order statuses to Tutor LMS order_status + payment_status pairs.
 */
class StatusMapper {

	/**
	 * Map a WooCommerce post_status to Tutor order_status + payment_status.
	 *
	 * WooCommerce only changes the order status to `wc-refunded` for a full
	 * refund.  When an admin issues a *partial* refund the order status stays
	 * `wc-completed`.  Pass the refund amount and order total so this method
	 * can detect that edge case and return PAYMENT_PARTIALLY_REFUNDED.
	 *
	 * @param string $wc_status     WooCommerce post status (e.g. wc-completed).
	 * @param float  $refund_amount Total amount already refunded on this order.
	 * @param float  $total_price   Original order total (pre-refund).
	 * @return array{order_status: string, payment_status: string}
	 */
	public static function map( string $wc_status, float $refund_amount = 0.0, float $total_price = 0.0 ): array {
		$clean = strtolower( trim( str_replace( 'wc-', '', $wc_status ) ) );

		switch ( $clean ) {
			case 'completed':
				// A completed order that has been partially or fully refunded needs
				// payment_status to reflect the refund, even though WooCommerce keeps
				// the order status as 'completed' for partial refunds.
				if ( $refund_amount > 0.0 && $total_price > 0.0 ) {
					$payment_status = ( $refund_amount >= $total_price )
						? OrderModel::PAYMENT_REFUNDED
						: OrderModel::PAYMENT_PARTIALLY_REFUNDED;
					return array(
						'order_status'   => OrderModel::ORDER_COMPLETED,
						'payment_status' => $payment_status,
					);
				}
				return array(
					'order_status'   => OrderModel::ORDER_COMPLETED,
					'payment_status' => OrderModel::PAYMENT_PAID,
				);

			case 'processing':
			case 'on-hold':
				return array(
					'order_status'   => OrderModel::ORDER_INCOMPLETE,
					'payment_status' => OrderModel::PAYMENT_PAID,
				);

			case 'pending':
				return array(
					'order_status'   => OrderModel::ORDER_PENDING,
					'payment_status' => OrderModel::PAYMENT_UNPAID,
				);

			case 'refunded':
				// WooCommerce sets this status only for full refunds.
				return array(
					'order_status'   => OrderModel::ORDER_COMPLETED,
					'payment_status' => OrderModel::PAYMENT_REFUNDED,
				);

			case 'cancelled':
			case 'failed':
				return array(
					'order_status'   => OrderModel::ORDER_CANCELLED,
					'payment_status' => OrderModel::PAYMENT_FAILED,
				);

			default:
				return array(
					'order_status'   => OrderModel::ORDER_COMPLETED,
					'payment_status' => OrderModel::PAYMENT_PAID,
				);
		}
	}
}
