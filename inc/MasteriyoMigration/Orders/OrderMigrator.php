<?php
/**
 * Masteriyo orders to Tutor native orders.
 *
 * A Masteriyo order is an `mto-order` post (status = order status, dates in post_date_gmt,
 * amounts and billing in post meta) with lines in `masteriyo_order_items` / `_itemmeta`
 * (course lines: `course_id`, `quantity`, `subtotal`, `total`). Source orders are kept;
 * map entity `order` holds the Tutor order ID.
 *
 * @package TutorLMSMigrationTool\MasteriyoMigration\Orders
 * @author Themeum <support@themeum.com>
 * @link https://themeum.com
 * @since 2.8.0
 */

namespace Themeum\TutorLMSMigrationTool\MasteriyoMigration\Orders;

use Themeum\TutorLMSMigrationTool\MasteriyoMigration\CourseMigrator;
use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Enrollments;
use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Helper;
use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Users;
use Themeum\TutorLMSMigrationTool\MigrationMap;
use Themeum\TutorLMSMigrationTool\SalesData\WooToNative\Helper as SalesHelper;
use Tutor\Models\OrderModel;
use Tutor\Models\EnrollmentModel;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * OrderMigrator class.
 */
class OrderMigrator {

	/**
	 * Map entity.
	 */
	const ENTITY = 'order';

	/**
	 * Tutor order meta holding the Masteriyo order ID.
	 */
	const SOURCE_META = '_tlmt_masteriyo_order_id';

	/**
	 * Map note for an order skipped because none of its courses is migrated (retried next run).
	 */
	const NOTE_NO_COURSE = 'no migrated course';

	/**
	 * Order statuses that are not orders.
	 */
	const IGNORED_STATUSES = array( 'trash', 'auto-draft', 'draft', 'inherit' );

	/**
	 * Orders still to process.
	 *
	 * @param int $limit Most to return.
	 *
	 * @return array
	 */
	public static function pending( int $limit ): array {
		global $wpdb;

		$not_done = Helper::map()->not_exists_sql( self::ENTITY, 'p.ID' );
		$ignored  = "'" . implode( "','", self::IGNORED_STATUSES ) . "'";

		return (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = %s AND p.post_status NOT IN ({$ignored}) AND {$not_done} ORDER BY p.ID ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				Helper::ORDER,
				$limit
			)
		);
	}

	/**
	 * All Masteriyo orders.
	 *
	 * @return int
	 */
	public static function count_total(): int {
		global $wpdb;

		$ignored = "'" . implode( "','", self::IGNORED_STATUSES ) . "'";
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(p.ID) FROM {$wpdb->posts} p WHERE p.post_type = %s AND p.post_status NOT IN ({$ignored})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				Helper::ORDER
			)
		);
	}

	/**
	 * Forget orders skipped for lack of a migrated course, so a new run retries them.
	 *
	 * @return void
	 */
	public static function reset_retryable() {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM ' . MigrationMap::table() . ' WHERE lms = %s AND entity = %s AND status IN (%s, %s) AND (note = %s OR status = %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				Helper::LMS,
				self::ENTITY,
				MigrationMap::STATUS_SKIPPED,
				MigrationMap::STATUS_FAILED,
				self::NOTE_NO_COURSE,
				MigrationMap::STATUS_FAILED
			)
		);
	}

	/**
	 * Lines of a Masteriyo order with their meta.
	 *
	 * @param int $order_id Order ID.
	 *
	 * @return array List of {id, type, name, meta}.
	 */
	public static function lines( int $order_id ): array {
		global $wpdb;

		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT i.order_item_id, i.order_item_type, i.order_item_name, m.meta_key, m.meta_value
				FROM {$wpdb->prefix}masteriyo_order_items i
				LEFT JOIN {$wpdb->prefix}masteriyo_order_itemmeta m ON m.order_item_id = i.order_item_id
				WHERE i.order_id = %d ORDER BY i.order_item_id ASC",
				$order_id
			)
		);
		$lines = array();
		foreach ( $rows as $row ) {
			$id = (int) $row->order_item_id;
			if ( ! isset( $lines[ $id ] ) ) {
				$lines[ $id ] = array(
					'id'   => $id,
					'type' => (string) $row->order_item_type,
					'name' => (string) $row->order_item_name,
					'meta' => array(),
				);
			}
			if ( null !== $row->meta_key ) {
				$lines[ $id ]['meta'][ $row->meta_key ] = $row->meta_value;
			}
		}
		return array_values( $lines );
	}

	/**
	 * Migrate one order.
	 *
	 * @param int $order_id Masteriyo order ID.
	 *
	 * @throws \RuntimeException When the Tutor order cannot be created.
	 *
	 * @return void
	 */
	public function migrate( int $order_id ) {
		$post  = get_post( $order_id );
		$label = sprintf( '#%d', $order_id );
		$meta  = function ( $key ) use ( $order_id ) {
			return (string) get_post_meta( $order_id, $key, true );
		};

		// ----- Course lines -----
		$courses = array();
		$other   = array();
		foreach ( self::lines( $order_id ) as $line ) {
			$course_id = (int) ( $line['meta']['course_id'] ?? 0 );
			if ( 'course' === $line['type'] && $course_id > 0 && Helper::map()->get_target( CourseMigrator::ENTITY, $course_id ) ) {
				$courses[] = array(
					'course_id' => $course_id,
					'quantity'  => max( 1, (int) ( $line['meta']['quantity'] ?? 1 ) ),
					'subtotal'  => (float) ( $line['meta']['subtotal'] ?? 0 ),
					'total'     => (float) ( $line['meta']['total'] ?? 0 ),
				);
			} elseif ( 'coupon' !== $line['type'] ) {
				// Coupon lines (Masteriyo Pro) are counted once for the whole run; the total already includes them.
				$other[] = 'course' === $line['type'] ? sprintf( '"%s"', $line['name'] ) : $line['type'];
			}
		}

		if ( ! $courses ) {
			Helper::map()->set( self::ENTITY, $order_id, 0, MigrationMap::STATUS_SKIPPED, self::NOTE_NO_COURSE );
			Helper::report(
				'orders',
				sprintf(
					/* translators: 1: order number, 2: line list */
					__( 'Order %1$s was not migrated: it has no migrated course (lines: %2$s).', 'tutor-lms-migration-tool' ),
					$label,
					$other ? implode( ', ', $other ) : __( 'none', 'tutor-lms-migration-tool' )
				)
			);
			return;
		}
		if ( $other ) {
			Helper::report(
				'orders',
				sprintf(
					/* translators: 1: order number, 2: line list */
					__( 'Order %1$s: lines not migrated (not a migrated course): %2$s. The order total is kept.', 'tutor-lms-migration-tool' ),
					$label,
					implode( ', ', $other )
				)
			);
		}

		// ----- Currency -----
		$total    = (float) $meta( '_total' );
		$currency = strtoupper( $meta( '_currency' ) );
		$base     = strtoupper( '' !== $meta( '_base_currency' ) ? $meta( '_base_currency' ) : ( function_exists( 'masteriyo_get_currency' ) ? (string) masteriyo_get_currency() : $currency ) );
		$factor   = 1.0;
		if ( '' !== $currency && '' !== $base && $currency !== $base ) {
			$converted = (float) $meta( '_conversion_total' );
			if ( $converted <= 0 || $total <= 0 ) {
				Helper::map()->set( self::ENTITY, $order_id, 0, MigrationMap::STATUS_SKIPPED, 'currency' );
				Helper::report(
					'orders',
					sprintf(
						/* translators: 1: order number, 2: order currency, 3: store currency */
						__( 'Order %1$s was not migrated: it was paid in %2$s and has no recorded %3$s amount.', 'tutor-lms-migration-tool' ),
						$label,
						$currency,
						$base
					)
				);
				return;
			}
			$factor = $converted / $total;
			$total  = $converted;
		}

		// ----- Buyer -----
		$customer_id = (int) $meta( '_customer_id' );
		$user_id     = ( $customer_id > 0 && get_userdata( $customer_id ) ) ? $customer_id : 0;
		if ( $customer_id > 0 && ! $user_id ) {
			Helper::report(
				'orders',
				sprintf(
					/* translators: 1: order number, 2: user ID */
					__( 'Order %1$s belongs to deleted user #%2$d; it was migrated as a guest order.', 'tutor-lms-migration-tool' ),
					$label,
					$customer_id
				)
			);
		}

		// ----- Items and amounts -----
		$decimals = 2;
		$items    = array();
		$subtotal = 0.0;
		$sale     = 0.0;
		foreach ( $courses as $line ) {
			// The course price is in the store currency already; only the paid amounts are converted.
			$regular_unit = (float) get_post_meta( $line['course_id'], '_regular_price', true );
			$prices       = SalesHelper::get_order_item_prices(
				$regular_unit,
				$line['quantity'],
				$line['subtotal'] * $factor,
				0.0,
				$line['total'] * $factor,
				false
			);
			$items[]      = array(
				'item_id'        => $line['course_id'],
				'regular_price'  => $prices['regular_price'],
				'sale_price'     => $prices['sale_price'],
				'discount_price' => $prices['discount_price'],
			);
			$subtotal    += (float) $prices['regular_price'];
			$sale        += (float) $prices['sale_discount'];
		}

		$tax        = round( (float) $meta( '_tax_total' ) * $factor, $decimals );
		$discount   = round( (float) $meta( '_discount_total' ) * $factor, $decimals );
		$inclusive  = Helper::to_bool( $meta( '_prices_include_tax' ) );
		$statuses   = StatusMapper::map( $post->post_status );
		$refunded   = OrderModel::PAYMENT_REFUNDED === $statuses['payment_status'];
		$refund     = $refunded ? $total : 0.0;
		$date_gmt   = '' !== Helper::utc_to_site( $post->post_date_gmt ) ? $post->post_date_gmt : get_gmt_from_date( $post->post_date );
		$paid_time  = (int) $meta( '_date_paid' );
		$method_key = $meta( '_payment_method' );
		$txn        = $meta( '_transaction_id' );

		if ( $sale > 0 ) {
			Helper::report(
				'orders',
				sprintf(
					/* translators: %s: order number */
					__( 'Order %s: the sale discount is worked out from the course\'s current regular price (Masteriyo does not store the price at the time of sale).', 'tutor-lms-migration-tool' ),
					$label
				)
			);
		}

		$data = array(
			'parent_id'        => 0,
			'transaction_id'   => '' !== $txn ? $txn : null,
			'user_id'          => $user_id,
			'order_type'       => OrderModel::TYPE_SINGLE_ORDER,
			'order_status'     => $statuses['order_status'],
			'payment_status'   => $statuses['payment_status'],
			'subtotal_price'   => round( $subtotal, $decimals ),
			'pre_tax_price'    => round( $inclusive ? $total : $total - $tax, $decimals ),
			'tax_type'         => $tax > 0 ? ( $inclusive ? 'inclusive' : 'exclusive' ) : null,
			// Masteriyo stores only the tax amount; the rate is worked out from the price before tax.
			'tax_rate'         => $tax > 0 && $total - $tax > 0 ? round( $tax / ( $total - $tax ) * 100, 2 ) : 0,
			'tax_amount'       => $tax,
			'total_price'      => round( $total, $decimals ),
			'net_payment'      => round( max( 0.0, $total - $refund ), $decimals ),
			'coupon_code'      => null,
			'coupon_amount'    => $discount > 0 ? $discount : null,
			'discount_type'    => $sale > 0 ? 'flat' : null,
			'discount_amount'  => $sale > 0 ? round( $sale, $decimals ) : null,
			'discount_reason'  => $sale > 0 ? __( 'Sale discount', 'tutor-lms-migration-tool' ) : null,
			'fees'             => 0,
			'earnings'         => 0,
			'refund_amount'    => round( $refund, $decimals ),
			'payment_method'   => PaymentMethodMapper::map( $method_key, $meta( '_payment_method_title' ) ),
			'payment_payloads' => wp_json_encode(
				array(
					'source'             => 'masteriyo',
					'masteriyo_order_id' => $order_id,
					'payment_method'     => $method_key,
					'transaction_id'     => $txn,
					'currency'           => $currency,
				)
			),
			'note'             => (string) $post->post_excerpt,
			'created_at_gmt'   => $date_gmt,
			'created_by'       => $user_id,
			'updated_at_gmt'   => $paid_time > 0 ? gmdate( 'Y-m-d H:i:s', $paid_time ) : $date_gmt,
			'updated_by'       => $user_id,
			'items'            => $items,
		);

		$tutor_order_id = (int) ( new OrderModel() )->create_order( $data );
		if ( $tutor_order_id < 1 ) {
			throw new \RuntimeException( 'The Tutor order could not be created.' );
		}

		$this->add_meta( $tutor_order_id, self::SOURCE_META, (string) $order_id, $date_gmt );
		$this->add_meta( $tutor_order_id, OrderModel::META_KEY_BILLING_ADDRESS, (string) wp_json_encode( $this->billing( $order_id, $user_id ) ), $date_gmt );
		$this->add_history( $tutor_order_id, $order_id, $date_gmt );
		if ( $refunded ) {
			$this->add_meta(
				$tutor_order_id,
				OrderModel::META_KEY_REFUND,
				(string) wp_json_encode(
					array(
						'amount'  => round( $refund, $decimals ),
						'reason'  => '',
						'message' => __( 'Refunded in Masteriyo', 'tutor-lms-migration-tool' ),
					)
				),
				$date_gmt
			);
		}

		if ( $user_id && StatusMapper::links_enrollments( $statuses ) ) {
			$this->link_enrollments( $tutor_order_id, $user_id, wp_list_pluck( $courses, 'course_id' ), StatusMapper::is_paid( $statuses ), $paid_time > 0 ? gmdate( 'Y-m-d H:i:s', $paid_time ) : $date_gmt );
		}

		Helper::map()->set( self::ENTITY, $order_id, $tutor_order_id, MigrationMap::STATUS_MIGRATED );
	}

	/**
	 * Link the buyer's enrollments to the order; create a missing one for a paid order.
	 *
	 * @param int    $tutor_order_id Tutor order ID.
	 * @param int    $user_id        Buyer.
	 * @param int[]  $course_ids     Courses on the order.
	 * @param bool   $paid           Whether the order is paid (not refunded).
	 * @param string $date_gmt       Payment time, UTC.
	 *
	 * @return void
	 */
	private function link_enrollments( int $tutor_order_id, int $user_id, array $course_ids, bool $paid, string $date_gmt ) {
		foreach ( array_unique( $course_ids ) as $course_id ) {
			$enrollment_id = Enrollments::find_enrollment( $user_id, (int) $course_id );
			if ( ! $enrollment_id ) {
				if ( ! $paid ) {
					continue;
				}
				$enrollment_id = Enrollments::insert_enrollment( $user_id, (int) $course_id, 'completed', $date_gmt, 'tutor-enrolled-order-' . $tutor_order_id . '-' . $course_id );
				update_post_meta( $enrollment_id, '_tutor_enrolled_by', 'order' );
				Users::make_student( $user_id, Helper::utc_to_timestamp( $date_gmt ) );
				Helper::report(
					'orders',
					sprintf(
						/* translators: 1: user ID, 2: course */
						__( 'User #%1$d had a paid order for course %2$s but no enrollment; the enrollment was created from the order.', 'tutor-lms-migration-tool' ),
						$user_id,
						Helper::label( (int) $course_id )
					)
				);
			}
			update_post_meta( $enrollment_id, EnrollmentModel::ENROLLMENT_ORDER_ID_META, $tutor_order_id );
		}
	}

	/**
	 * Billing address for the Tutor order, from the order, then the user.
	 *
	 * @param int $order_id Masteriyo order ID.
	 * @param int $user_id  Buyer or 0.
	 *
	 * @return array
	 */
	private function billing( int $order_id, int $user_id ): array {
		$get   = function ( $field ) use ( $order_id ) {
			return sanitize_text_field( (string) get_post_meta( $order_id, '_billing_' . $field, true ) );
		};
		$first = $get( 'first_name' );
		$last  = $get( 'last_name' );
		$email = sanitize_email( $get( 'email' ) );

		$user = $user_id ? get_userdata( $user_id ) : false;
		if ( $user ) {
			$first = '' !== $first ? $first : (string) $user->first_name;
			$last  = '' !== $last ? $last : (string) $user->last_name;
			$email = '' !== $email ? $email : (string) $user->user_email;
			if ( '' === $first && '' === $last ) {
				$first = (string) $user->display_name;
			}
		}

		return array(
			'billing_first_name' => $first,
			'billing_last_name'  => $last,
			'billing_email'      => $email,
			'billing_phone'      => $get( 'phone' ),
			'billing_zip_code'   => $get( 'postcode' ),
			'billing_address'    => trim( $get( 'address_1' ) . ' ' . $get( 'address_2' ) ),
			'billing_country'    => $get( 'country' ),
			'billing_state'      => $get( 'state' ),
			'billing_city'       => $get( 'city' ),
		);
	}

	/**
	 * Order history: where the order came from, then Masteriyo's order notes with their dates.
	 *
	 * @param int    $tutor_order_id Tutor order ID.
	 * @param int    $order_id       Masteriyo order ID.
	 * @param string $date_gmt       Order date, UTC.
	 *
	 * @return void
	 */
	private function add_history( int $tutor_order_id, int $order_id, string $date_gmt ) {
		$this->add_meta(
			$tutor_order_id,
			OrderModel::META_KEY_HISTORY,
			(string) wp_json_encode(
				array(
					'date'    => get_date_from_gmt( $date_gmt ),
					/* translators: %d: Masteriyo order ID */
					'message' => sprintf( __( 'Order migrated from Masteriyo order #%d', 'tutor-lms-migration-tool' ), $order_id ),
				)
			),
			$date_gmt
		);

		$notes = get_comments(
			array(
				'post_id' => $order_id,
				'type'    => 'mto_order_note',
				'orderby' => 'comment_ID',
				'order'   => 'ASC',
				'status'  => 'any',
			)
		);
		foreach ( $notes as $note ) {
			$this->add_meta(
				$tutor_order_id,
				OrderModel::META_KEY_HISTORY,
				(string) wp_json_encode(
					array(
						'date'    => $note->comment_date,
						'message' => wp_strip_all_tags( $note->comment_content ),
					)
				),
				$note->comment_date_gmt
			);
		}
	}

	/**
	 * Insert a Tutor order meta row with a given time.
	 *
	 * @param int    $order_id Tutor order ID.
	 * @param string $key      Meta key.
	 * @param string $value    Meta value.
	 * @param string $date_gmt Time, UTC.
	 *
	 * @return void
	 */
	private function add_meta( int $order_id, string $key, string $value, string $date_gmt ) {
		global $wpdb;

		$wpdb->insert(
			$wpdb->prefix . 'tutor_ordermeta',
			array(
				'order_id'       => $order_id,
				'meta_key'       => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'created_at_gmt' => $date_gmt,
				'created_by'     => get_current_user_id(),
				'updated_at_gmt' => $date_gmt,
				'updated_by'     => get_current_user_id(),
			)
		);
	}
}
