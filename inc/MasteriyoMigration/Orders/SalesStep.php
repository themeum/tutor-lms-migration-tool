<?php
/**
 * The Masteriyo orders step: orders, customer records, earnings, withdrawals, payout methods.
 *
 * Each part pages its own pending query (map table as marker); one batch fills its size from
 * the parts in order, so earnings always run after their orders and withdrawals after earnings.
 *
 * @package TutorLMSMigrationTool\MasteriyoMigration\Orders
 * @author Themeum <support@themeum.com>
 * @link https://themeum.com
 * @since 2.8.0
 */

namespace Themeum\TutorLMSMigrationTool\MasteriyoMigration\Orders;

use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Earnings\EarningCopier;
use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Earnings\WithdrawMigrator;
use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Helper;
use Themeum\TutorLMSMigrationTool\MigrationMap;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SalesStep class.
 */
class SalesStep {

	/**
	 * Option: the end-of-step report was written in this run.
	 */
	const REPORTED_OPT = 'tlmt_masteriyo_sales_reported';

	/**
	 * Parts in run order.
	 *
	 * @return array List of {entity, label, pending, total, migrate}.
	 */
	private static function parts(): array {
		return array(
			array(
				'entity'  => OrderMigrator::ENTITY,
				/* translators: %d: record ID */
				'label'   => __( 'Order #%d', 'tutor-lms-migration-tool' ),
				'pending' => array( OrderMigrator::class, 'pending' ),
				'total'   => array( OrderMigrator::class, 'count_total' ),
				'migrate' => function ( $id ) {
					( new OrderMigrator() )->migrate( (int) $id );
				},
			),
			array(
				'entity'  => Customers::ENTITY,
				/* translators: %d: record ID */
				'label'   => __( 'Billing details of user #%d', 'tutor-lms-migration-tool' ),
				'pending' => array( Customers::class, 'pending' ),
				'total'   => array( Customers::class, 'count_total' ),
				'migrate' => function ( $id ) {
					( new Customers() )->migrate( (int) $id );
				},
			),
			array(
				'entity'  => EarningCopier::ENTITY,
				/* translators: %d: record ID */
				'label'   => __( 'Earning #%d', 'tutor-lms-migration-tool' ),
				'pending' => array( EarningCopier::class, 'pending' ),
				'total'   => array( EarningCopier::class, 'count_total' ),
				'migrate' => function ( $id ) {
					( new EarningCopier() )->migrate( (int) $id );
				},
			),
			array(
				'entity'  => WithdrawMigrator::ENTITY,
				/* translators: %d: record ID */
				'label'   => __( 'Withdrawal #%d', 'tutor-lms-migration-tool' ),
				'pending' => array( WithdrawMigrator::class, 'pending' ),
				'total'   => array( WithdrawMigrator::class, 'count_total' ),
				'migrate' => function ( $id ) {
					( new WithdrawMigrator() )->migrate( (int) $id );
				},
			),
			array(
				'entity'  => WithdrawMigrator::PAYOUT_ENTITY,
				/* translators: %d: record ID */
				'label'   => __( 'Payout method of user #%d', 'tutor-lms-migration-tool' ),
				'pending' => array( WithdrawMigrator::class, 'pending_payout_methods' ),
				'total'   => array( WithdrawMigrator::class, 'count_payout_methods' ),
				'migrate' => function ( $id ) {
					( new WithdrawMigrator() )->migrate_payout_method( (int) $id );
				},
			),
		);
	}

	/**
	 * Reset a run: retry failures and orders that had no migrated course.
	 *
	 * @return void
	 */
	public static function start() {
		OrderMigrator::reset_retryable();
		foreach ( self::parts() as $part ) {
			Helper::map()->clear( $part['entity'], MigrationMap::STATUS_FAILED );
		}
		delete_option( self::REPORTED_OPT );
	}

	/**
	 * Run one batch.
	 *
	 * @param int $batch_size Batch size.
	 *
	 * @return array{has_more:bool, migrated:int, failed:int, total:int, remaining:int, batch_size:int}
	 */
	public static function run_batch( int $batch_size ): array {
		$room   = $batch_size;
		$failed = 0;

		foreach ( self::parts() as $part ) {
			if ( $room <= 0 ) {
				break;
			}
			$ids = call_user_func( $part['pending'], $room );
			foreach ( $ids as $id ) {
				--$room;
				try {
					call_user_func( $part['migrate'], $id );
				} catch ( \Throwable $e ) {
					++$failed;
					Helper::map()->set( $part['entity'], (int) $id, 0, MigrationMap::STATUS_FAILED, $e->getMessage() );
					Helper::fail( 'orders', sprintf( $part['label'], (int) $id ) . ': ' . $e->getMessage() );
				}
			}
		}

		$has_more = false;
		$total    = 0;
		$done     = 0;
		foreach ( self::parts() as $part ) {
			$has_more = $has_more || count( call_user_func( $part['pending'], 1 ) ) > 0;
			$total   += (int) call_user_func( $part['total'] );
			$done    += Helper::map()->count( $part['entity'] );
		}

		if ( ! $has_more && ! get_option( self::REPORTED_OPT ) ) {
			update_option( self::REPORTED_OPT, 1, false );
			EarningCopier::report_orders_without_earnings();
		}

		return array(
			'has_more'   => $has_more,
			'migrated'   => min( $done, $total ),
			'failed'     => $failed,
			'total'      => $total,
			'remaining'  => max( 0, $total - $done ),
			'batch_size' => $batch_size,
		);
	}
}
