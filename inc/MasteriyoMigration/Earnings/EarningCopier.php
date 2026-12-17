<?php
/**
 * Masteriyo earnings copied to Tutor earnings as Masteriyo recorded them.
 *
 * Each `mto-earning` post (revenue-sharing add-on) becomes one `tutor_earnings` row with the same
 * amounts and rates. Tutor's commission settings are not applied: recalculating would change every
 * instructor's balance against withdrawals already paid (design D8, an exception to the rule that
 * earnings go through Tutor's Earnings class).
 *
 * Masteriyo writes the earning's site time into both post_date and post_date_gmt, so the UTC time
 * is worked out from post_date.
 *
 * @package TutorLMSMigrationTool\MasteriyoMigration\Earnings
 * @author Themeum <support@themeum.com>
 * @link https://themeum.com
 * @since 2.8.0
 */

namespace Themeum\TutorLMSMigrationTool\MasteriyoMigration\Earnings;

use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Helper;
use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Orders\OrderMigrator;
use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Orders\StatusMapper;
use Themeum\TutorLMSMigrationTool\MigrationMap;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * EarningCopier class.
 */
class EarningCopier {

	/**
	 * Map entity.
	 */
	const ENTITY = 'earning';

	/**
	 * Earnings still to process.
	 *
	 * @param int $limit Most to return.
	 *
	 * @return array Earning post IDs.
	 */
	public static function pending( int $limit ): array {
		global $wpdb;

		$not_done = Helper::map()->not_exists_sql( self::ENTITY, 'p.ID' );
		return array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = %s AND p.post_status <> 'trash' AND {$not_done} ORDER BY p.ID ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					Helper::EARNING,
					$limit
				)
			)
		);
	}

	/**
	 * All Masteriyo earnings.
	 *
	 * @return int
	 */
	public static function count_total(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_type = %s AND post_status <> 'trash'", Helper::EARNING ) );
	}

	/**
	 * Copy one earning.
	 *
	 * @param int $earning_id Earning post ID.
	 *
	 * @throws \RuntimeException When the row cannot be inserted.
	 *
	 * @return void
	 */
	public function migrate( int $earning_id ) {
		global $wpdb;

		$post     = get_post( $earning_id );
		$meta     = function ( $key ) use ( $earning_id ) {
			return (string) get_post_meta( $earning_id, $key, true );
		};
		$order_id = (int) $meta( '_order_id' );
		$tutor_id = $order_id ? (int) Helper::map()->get_target( OrderMigrator::ENTITY, $order_id ) : 0;

		if ( ! $tutor_id ) {
			Helper::map()->set( self::ENTITY, $earning_id, 0, MigrationMap::STATUS_SKIPPED, 'order not migrated' );
			Helper::report(
				'orders',
				sprintf(
					/* translators: 1: earning ID, 2: order ID */
					__( 'Earning #%1$d was not migrated: its order #%2$d was not migrated.', 'tutor-lms-migration-tool' ),
					$earning_id,
					$order_id
				)
			);
			return;
		}

		$order_status = get_post_status( $order_id );
		$statuses     = StatusMapper::map( $order_status ? $order_status : (string) $meta( '_order_status' ) );
		$user_id      = (int) $meta( '_user_id' );
		$commission   = $meta( '_commission_type' );

		$inserted = $wpdb->insert(
			$wpdb->prefix . 'tutor_earnings',
			array(
				'user_id'                  => $user_id > 0 ? $user_id : (int) $post->post_author,
				'course_id'                => (int) $meta( '_course_id' ),
				'order_id'                 => $tutor_id,
				'order_status'             => $statuses['order_status'],
				'course_price_total'       => (float) $meta( '_total_amount' ),
				'course_price_grand_total' => (float) $meta( '_grand_total_amount' ),
				'instructor_amount'        => (float) $meta( '_instructor_amount' ),
				'instructor_rate'          => (float) $meta( '_instructor_rate' ),
				'admin_amount'             => (float) $meta( '_admin_amount' ),
				'admin_rate'               => (float) $meta( '_admin_rate' ),
				'commission_type'          => 'percentage' === $commission || '' === $commission ? 'percent' : sanitize_key( $commission ),
				'deduct_fees_amount'       => (float) $meta( '_deductible_fee_amount' ),
				'deduct_fees_name'         => sanitize_text_field( $meta( '_deductible_fee_name' ) ),
				'deduct_fees_type'         => sanitize_key( $meta( '_deductible_fee_type' ) ),
				'process_by'               => 'Tutor',
				'created_at'               => get_gmt_from_date( $post->post_date ),
			)
		);
		if ( ! $inserted ) {
			throw new \RuntimeException( 'The earning could not be saved: ' . esc_html( $wpdb->last_error ) );
		}

		Helper::map()->set( self::ENTITY, $earning_id, (int) $wpdb->insert_id, MigrationMap::STATUS_MIGRATED );
	}

	/**
	 * Report paid orders that have no Masteriyo earning (once per run).
	 *
	 * @return void
	 */
	public static function report_orders_without_earnings() {
		global $wpdb;

		$map      = MigrationMap::table();
		$earnings = self::count_total();
		$paid     = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(o.id) FROM {$wpdb->prefix}tutor_orders o INNER JOIN {$map} m ON m.target_id = o.id AND m.lms = %s AND m.entity = %s AND m.status = %s WHERE o.payment_status = 'paid' AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}tutor_earnings e WHERE e.order_id = o.id)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				Helper::LMS,
				OrderMigrator::ENTITY,
				MigrationMap::STATUS_MIGRATED
			)
		);

		if ( 0 === $earnings && $paid > 0 ) {
			Helper::report( 'orders', __( 'No earnings were recorded in Masteriyo (its revenue-sharing add-on was not used), so the migrated orders have no instructor earnings.', 'tutor-lms-migration-tool' ) );
		} elseif ( $paid > 0 ) {
			Helper::report(
				'orders',
				sprintf(
					/* translators: %d: number of orders */
					_n( '%d paid order has no Masteriyo earning, so it has no instructor earning in Tutor LMS.', '%d paid orders have no Masteriyo earning, so they have no instructor earning in Tutor LMS.', $paid, 'tutor-lms-migration-tool' ),
					$paid
				)
			);
		}
	}
}
