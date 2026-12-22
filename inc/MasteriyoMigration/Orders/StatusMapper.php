<?php
/**
 * Masteriyo order status to Tutor order and payment status.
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
 * StatusMapper class.
 */
class StatusMapper {

	/**
	 * Tutor order and payment status for a Masteriyo order status.
	 *
	 * @param string $status Masteriyo order status (with or without a `masteriyo-` prefix).
	 *
	 * @return array{order_status:string, payment_status:string}
	 */
	public static function map( string $status ): array {
		$status = strtolower( trim( $status ) );
		$status = 0 === strpos( $status, 'masteriyo-' ) ? substr( $status, 10 ) : $status;

		switch ( $status ) {
			case 'completed':
			case 'processing':
				return self::pair( OrderModel::ORDER_COMPLETED, OrderModel::PAYMENT_PAID );
			case 'on-hold':
				return self::pair( OrderModel::ORDER_INCOMPLETE, OrderModel::PAYMENT_PENDING );
			case 'cancelled':
				return self::pair( OrderModel::ORDER_CANCELLED, OrderModel::PAYMENT_UNPAID );
			case 'failed':
				return self::pair( OrderModel::ORDER_CANCELLED, OrderModel::PAYMENT_FAILED );
			case 'refunded':
				return self::pair( OrderModel::ORDER_CANCELLED, OrderModel::PAYMENT_REFUNDED );
			case 'pending':
			default:
				return self::pair( OrderModel::ORDER_INCOMPLETE, OrderModel::PAYMENT_UNPAID );
		}
	}

	/**
	 * Whether the order was paid and not refunded.
	 *
	 * @param array $statuses Result of map().
	 *
	 * @return bool
	 */
	public static function is_paid( array $statuses ): bool {
		return OrderModel::PAYMENT_PAID === $statuses['payment_status'];
	}

	/**
	 * Whether the order links the buyer's enrollments (paid or refunded).
	 *
	 * @param array $statuses Result of map().
	 *
	 * @return bool
	 */
	public static function links_enrollments( array $statuses ): bool {
		return in_array( $statuses['payment_status'], array( OrderModel::PAYMENT_PAID, OrderModel::PAYMENT_REFUNDED ), true );
	}

	/**
	 * Status pair.
	 *
	 * @param string $order_status   Order status.
	 * @param string $payment_status Payment status.
	 *
	 * @return array
	 */
	private static function pair( string $order_status, string $payment_status ): array {
		return array(
			'order_status'   => $order_status,
			'payment_status' => $payment_status,
		);
	}
}
