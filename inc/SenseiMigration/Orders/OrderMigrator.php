<?php
/**
 * Sensei LMS Orders Migrator.
 *
 * @package TutorLMSMigrationTool
 * @author Themeum <support@themeum.com>
 * @link https://themeum.com
 * @since 2.3.0
 */

namespace Themeum\TutorLMSMigrationTool\SenseiMigration\Orders;

use Themeum\TutorLMSMigrationTool\ContentTypes;
use Themeum\TutorLMSMigrationTool\ErrorHandler;
use Themeum\TutorLMSMigrationTool\SalesData\WooToNative\Helper as SalesHelper;
use TUTOR\Earnings;
use Tutor\Models\OrderMetaModel;
use Tutor\Models\OrderModel;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles migration of Sensei course purchases from WooCommerce orders into
 * Tutor LMS native ecommerce (tutor_orders, tutor_order_items, tutor_ordermeta,
 * tutor_earnings) while also ensuring tutor_enrolled records exist and are
 * linked back to the new native order.
 */
class OrderMigrator {

	/**
	 * Post meta key on the WC order post after a successful native order migration.
	 *
	 * Used for idempotency: re-running the migrator skips orders already processed.
	 *
	 * @var string
	 */
	const META_MIGRATED_ORDER_ID = '_tlmt_sensei_migrated_to_native_order_id';

	/**
	 * Order meta key that back-references the original WC order ID.
	 *
	 * @var string
	 */
	const ORDERMETA_WC_ORDER_ID = '_tlmt_wc_order_id';

	/**
	 * Tutor OrderModel instance (null when Tutor ecommerce is unavailable).
	 *
	 * @var OrderModel|null
	 */
	private $order_model;

	/**
	 * Tutor Earnings instance (null when unavailable).
	 *
	 * @var Earnings|null
	 */
	private $earnings;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->order_model = class_exists( OrderModel::class ) ? new OrderModel() : null;
		$this->earnings    = class_exists( Earnings::class ) ? Earnings::get_instance() : null;
	}

	/**
	 * Migrate WooCommerce orders for Sensei courses in batches.
	 *
	 * @param int $offset Pagination offset.
	 * @param int $limit  Batch limit.
	 * @return array{migrated: int, total: int, remaining: int, has_more: bool}
	 */
	public function migrate( int $offset = 0, int $limit = 50 ): array {
		global $wpdb;

		$course_product_map = $this->get_course_product_map();
		if ( empty( $course_product_map ) ) {
			return array(
				'migrated'  => 0,
				'total'     => 0,
				'remaining' => 0,
				'has_more'  => false,
			);
		}

		$product_ids = array_keys( $course_product_map );
		$format_pids = implode( ',', array_map( 'intval', $product_ids ) );

		// All WC statuses that represent a meaningful order we should migrate.
		$wc_statuses = "'wc-completed','wc-processing','wc-refunded','wc-cancelled','wc-failed','wc-pending'";

		// Orders live in wc_orders with HPOS and in wp_posts otherwise. Refunds also carry
		// product lines, so only shop_order rows are read.
		if ( $this->uses_hpos() ) {
			$order_join   = "INNER JOIN {$wpdb->prefix}wc_orders o ON oi.order_id = o.id AND o.type = 'shop_order'";
			$order_where  = "o.status IN ({$wc_statuses})";
			$order_fields = 'o.date_created_gmt AS order_date_gmt, o.status AS order_status';
		} else {
			$order_join   = "INNER JOIN {$wpdb->posts} p ON oi.order_id = p.ID AND p.post_type = 'shop_order'";
			$order_where  = "p.post_status IN ({$wc_statuses})";
			$order_fields = 'p.post_date AS order_date, p.post_status AS order_status';
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$orders = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT oi.order_id, {$order_fields}
				FROM {$wpdb->prefix}woocommerce_order_items oi
				INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta oim
					ON oi.order_item_id = oim.order_item_id
					AND oim.meta_key IN ('_product_id', '_variation_id')
				{$order_join}
				WHERE oim.meta_value IN ({$format_pids})
				AND {$order_where}
				ORDER BY oi.order_id ASC
				LIMIT %d, %d",
				$offset,
				$limit
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

		$migrated = 0;

		if ( ! empty( $orders ) ) {
			foreach ( $orders as $order ) {
				$order_id = (int) $order->order_id;
				if ( $order_id <= 0 ) {
					continue;
				}

				$wc_order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
				$wc_order = $wc_order instanceof \WC_Order ? $wc_order : null;

				// Idempotency: skip WC orders that already have a Tutor native order.
				$existing = $this->get_order_meta( $order_id, $wc_order, self::META_MIGRATED_ORDER_ID );
				if ( '' !== $existing && false !== $existing ) {
					++$migrated;
					continue;
				}

				$customer_id = $wc_order ? (int) $wc_order->get_customer_id() : (int) get_post_meta( $order_id, '_customer_user', true );
				if ( $customer_id <= 0 ) {
					continue;
				}

				// Site-local order date, as wp_posts.post_date stores it.
				if ( ! empty( $order->order_date ) ) {
					$order_date = $order->order_date;
				} elseif ( ! empty( $order->order_date_gmt ) && '0000-00-00 00:00:00' !== $order->order_date_gmt ) {
					$order_date = get_date_from_gmt( $order->order_date_gmt );
				} else {
					$order_date = current_time( 'mysql' );
				}
				$wc_status = (string) $order->order_status;

				// Get per-item prices for course-linked products in this order.
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
				$product_rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT oim_pid.meta_value AS product_id,
							oim_var.meta_value AS variation_id,
							oim_qty.meta_value AS quantity,
							oim_sub.meta_value AS line_subtotal,
							oim_subtax.meta_value AS line_subtotal_tax,
							oim_tot.meta_value AS line_total
						FROM {$wpdb->prefix}woocommerce_order_items oi
						INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta oim_pid
							ON oi.order_item_id = oim_pid.order_item_id
							AND oim_pid.meta_key = '_product_id'
						LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta oim_var
							ON oi.order_item_id = oim_var.order_item_id
							AND oim_var.meta_key = '_variation_id'
						LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta oim_qty
							ON oi.order_item_id = oim_qty.order_item_id
							AND oim_qty.meta_key = '_qty'
						LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta oim_subtax
							ON oi.order_item_id = oim_subtax.order_item_id
							AND oim_subtax.meta_key = '_line_subtotal_tax'
						LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta oim_sub
							ON oi.order_item_id = oim_sub.order_item_id
							AND oim_sub.meta_key = '_line_subtotal'
						LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta oim_tot
							ON oi.order_item_id = oim_tot.order_item_id
							AND oim_tot.meta_key = '_line_total'
						WHERE oi.order_id = %d
						AND oim_pid.meta_value IN ({$format_pids})",
						$order_id
					)
				);
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

				if ( empty( $product_rows ) ) {
					continue;
				}

				// Build Tutor line items array.
				// _line_subtotal is the price before coupons, which is already the sale price
				// when the product was on sale: the regular price comes from the product.
				$items              = array();
				$prices_include_tax = $this->order_prices_include_tax( $order_id );
				foreach ( $product_rows as $row ) {
					$pid       = (int) $row->product_id;
					$course_id = $course_product_map[ $pid ] ?? 0;
					if ( $course_id <= 0 ) {
						continue;
					}
					$prices  = SalesHelper::get_order_item_prices(
						$this->get_regular_unit_price( $pid, (int) $row->variation_id ),
						(int) $row->quantity,
						(float) $row->line_subtotal,
						(float) $row->line_subtotal_tax,
						(float) $row->line_total,
						$prices_include_tax
					);
					$items[] = array(
						'course_id'      => $course_id,
						'regular_price'  => $prices['regular_price'],
						'sale_price'     => $prices['sale_price'],
						'discount_price' => $prices['discount_price'],
						'sale_discount'  => $prices['sale_discount'],
					);
				}

				if ( empty( $items ) ) {
					continue;
				}

				// Attempt to create a Tutor native order for this WC order.
				$tutor_order_id = 0;
				if ( $this->order_model ) {
					try {
						$tutor_order_id = $this->create_native_order( $order_id, $customer_id, $wc_status, $order_date, $items );
					} catch ( \Throwable $th ) {
						ErrorHandler::set_error(
							ContentTypes::ORDERS,
							sprintf(
								/* translators: 1: WC order ID, 2: error message */
								__( 'WC order #%1$d failed native order creation: %2$s', 'tutor-lms-migration-tool' ),
								$order_id,
								$th->getMessage()
							)
						);
					}
				}

				// Only create/update enrollments for statuses that grant course access.
				$clean_status    = strtolower( trim( str_replace( 'wc-', '', $wc_status ) ) );
				$grants_access   = in_array( $clean_status, array( 'completed', 'processing', 'on-hold' ), true );

				// Ensure tutor_enrolled posts exist and are linked to the native order.
				foreach ( $items as $item ) {
					$course_id = (int) $item['course_id'];
					if ( $course_id <= 0 ) {
						continue;
					}

					if ( ! $grants_access ) {
						continue;
					}

					$link_order_id = $tutor_order_id > 0 ? $tutor_order_id : $order_id;

					$existing_enroll_id = $wpdb->get_var(
						$wpdb->prepare(
							"SELECT ID FROM {$wpdb->posts}
							WHERE post_type = 'tutor_enrolled'
							AND post_author = %d
							AND post_parent = %d
							AND post_status = 'completed'
							LIMIT 1",
							$customer_id,
							$course_id
						)
					);

					if ( $existing_enroll_id ) {
						// Backfill order link on an enrollment created earlier by the free-enroll migrator.
						if ( ! get_post_meta( (int) $existing_enroll_id, '_tutor_enrolled_by_order_id', true ) ) {
							update_post_meta( (int) $existing_enroll_id, '_tutor_enrolled_by_order_id', $link_order_id );
						}
					} else {
						// Create the enrollment for a paid course.
						/* translators: %d: WC order ID */
						$enroll_title  = sprintf( __( 'Course Enrolled (Order #%d)', 'tutor-lms-migration-tool' ), $order_id );
						$new_enroll_id = wp_insert_post(
							array(
								'post_type'   => 'tutor_enrolled',
								'post_title'  => $enroll_title,
								'post_status' => 'completed',
								'post_author' => $customer_id,
								'post_parent' => $course_id,
								'post_date'   => $order_date,
							)
						);

						if ( $new_enroll_id && ! is_wp_error( $new_enroll_id ) ) {
							// Force 'completed' via direct DB write, bypassing Tutor's save_post hook
							// that sets paid-course enrollments to 'cancel' without a native order.
							$wpdb->update(
								$wpdb->posts,
								array( 'post_status' => 'completed' ),
								array( 'ID' => $new_enroll_id ),
								array( '%s' ),
								array( '%d' )
							);
							clean_post_cache( $new_enroll_id );
							update_post_meta( $new_enroll_id, '_tutor_enrolled_by', 'sensei_migration' );
							update_post_meta( $new_enroll_id, '_tutor_enrolled_by_order_id', $link_order_id );
							update_user_meta( $customer_id, '_is_tutor_student', $order_date );
						}
					}
				}

				// Store instructor earnings for paid orders.
				if ( $tutor_order_id > 0 ) {
					$this->store_earnings( $tutor_order_id );
				}

				// Mark WC order as processed (idempotency guard).
				$this->set_order_meta( $order_id, $wc_order, self::META_MIGRATED_ORDER_ID, $tutor_order_id > 0 ? $tutor_order_id : -1 );

				++$migrated;
			}
		}

		// Calculate total eligible WC order count.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$total_count = (int) $wpdb->get_var(
			"SELECT COUNT(DISTINCT oi.order_id)
			FROM {$wpdb->prefix}woocommerce_order_items oi
			INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta oim
				ON oi.order_item_id = oim.order_item_id
				AND oim.meta_key IN ('_product_id', '_variation_id')
			{$order_join}
			WHERE oim.meta_value IN ({$format_pids})
			AND {$order_where}"
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

		$remaining = max( 0, $total_count - ( $offset + count( $orders ) ) );

		return array(
			'migrated'  => $migrated,
			'total'     => $total_count,
			'remaining' => $remaining,
			'has_more'  => $remaining > 0,
		);
	}

	/**
	 * Insert a Tutor native order + order items + order meta for one WC order.
	 *
	 * @param int    $wc_order_id WC order post ID.
	 * @param int    $buyer_id    Customer user ID.
	 * @param string $wc_status   WC post_status (e.g. wc-completed).
	 * @param string $order_date  MySQL datetime from WC post_date.
	 * @param array  $items       Line items: [{course_id, regular_price, sale_price, discount_price, sale_discount}].
	 * @return int Tutor order ID.
	 * @throws \RuntimeException When OrderModel::create_order() returns 0.
	 */
	private function create_native_order( int $wc_order_id, int $buyer_id, string $wc_status, string $order_date, array $items ): int {
		// Prefer the WC_Order object API for accurate refund, fee, and tax data.
		// Fall back to raw post_meta reads when WooCommerce is not loaded.
		$wc_obj     = function_exists( 'wc_get_order' ) ? wc_get_order( $wc_order_id ) : null;
		$has_wc_obj = $wc_obj instanceof \WC_Order;

		// ----- Totals -----
		$order_total = $has_wc_obj
			? (float) $wc_obj->get_total()
			: (float) get_post_meta( $wc_order_id, '_order_total', true );

		// Tutor's subtotal is the regular price; the sale part is shown as the order's discount.
		$subtotal      = (float) array_sum( array_column( $items, 'regular_price' ) );
		$sale_discount = (float) array_sum( array_column( $items, 'sale_discount' ) );
		if ( $subtotal <= 0 ) {
			$subtotal      = $order_total;
			$sale_discount = 0.0;
		}

		// ----- Refunds, fees, tax -----
		// get_total_refunded() sums all shop_order_refund children; not available via raw meta.
		$refund_amount = $has_wc_obj ? (float) $wc_obj->get_total_refunded() : 0.0;
		$fees          = $has_wc_obj ? (float) $wc_obj->get_total_fees()     : 0.0;
		$tax_amount    = $has_wc_obj ? (float) $wc_obj->get_total_tax()      : 0.0;
		$tax_rate      = 0.0;
		if ( $has_wc_obj ) {
			foreach ( $wc_obj->get_items( 'tax' ) as $tax_item ) {
				$tax_rate = (float) $tax_item->get_rate_percent();
				break; // first tax line is enough for the rate
			}
		}

		// net_payment = what the buyer actually paid after any refunds.
		// earnings    = net_payment minus gateway/processing fees.
		$net_payment = max( 0.0, $order_total - $refund_amount );
		$earnings    = max( 0.0, $net_payment - $fees );

		// ----- Discount / coupon -----
		$coupon_code = null;
		$discount    = 0.0;
		if ( $has_wc_obj ) {
			$discount    = (float) $wc_obj->get_discount_total();
			$wc_coupons  = $wc_obj->get_coupons();
			$first_coupon = ! empty( $wc_coupons ) ? reset( $wc_coupons ) : null;
			$coupon_code  = $first_coupon ? $first_coupon->get_code() : null;
		} else {
			$discount = (float) get_post_meta( $wc_order_id, '_cart_discount', true );
			if ( $discount <= 0 ) {
				$discount = (float) get_post_meta( $wc_order_id, '_discount_total', true );
			}
		}

		// ----- Payment method -----
		$gateway = $has_wc_obj
			? (string) $wc_obj->get_payment_method()
			: (string) get_post_meta( $wc_order_id, '_payment_method', true );

		$gateway_title = $has_wc_obj
			? (string) $wc_obj->get_payment_method_title()
			: (string) get_post_meta( $wc_order_id, '_payment_method_title', true );

		$transaction_id = $has_wc_obj
			? (string) $wc_obj->get_transaction_id()
			: (string) get_post_meta( $wc_order_id, '_transaction_id', true );
		if ( '' === $transaction_id ) {
			$transaction_id = (string) $wc_order_id;
		}

		$payment_method = '' !== $gateway_title ? $gateway_title : PaymentMethodMapper::map( $gateway );
		$created_gmt    = $this->to_gmt( $order_date );

		// ----- Status -----
		// Pass refund figures so StatusMapper can distinguish partial from full refund.
		$statuses = StatusMapper::map( $wc_status, $refund_amount, $order_total );

		$order_items = array();
		foreach ( $items as $item ) {
			$order_items[] = array(
				'item_id'        => (int) $item['course_id'],
				'regular_price'  => (float) $item['regular_price'],
				'sale_price'     => $item['sale_price'],
				'discount_price' => $item['discount_price'] ?? null,
			);
		}

		$data = array(
			'parent_id'        => 0,
			'transaction_id'   => $transaction_id,
			'user_id'          => $buyer_id,
			'order_type'       => OrderModel::TYPE_SINGLE_ORDER,
			'order_status'     => $statuses['order_status'],
			'payment_status'   => $statuses['payment_status'],
			'subtotal_price'   => $subtotal,
			'pre_tax_price'    => $order_total,
			'tax_rate'         => $tax_rate,
			'tax_amount'       => $tax_amount,
			'total_price'      => $order_total,
			'net_payment'      => $net_payment,
			'coupon_code'      => $coupon_code,
			'coupon_amount'    => $discount > 0 ? $discount : 0,
			'discount_type'    => $sale_discount > 0 ? 'flat' : null,
			'discount_amount'  => $sale_discount,
			'discount_reason'  => $sale_discount > 0 ? __( 'Sale discount', 'tutor-lms-migration-tool' ) : '',
			'fees'             => $fees,
			'earnings'         => $earnings,
			'refund_amount'    => $refund_amount,
			'payment_method'   => $payment_method,
			'payment_payloads' => wp_json_encode(
				array(
					'source'         => 'woocommerce',
					'wc_order_id'    => $wc_order_id,
					'wc_gateway'     => $gateway,
					'transaction_id' => $transaction_id,
				)
			),
			'note'             => $has_wc_obj ? (string) $wc_obj->get_customer_note() : '',
			'created_at_gmt'   => $created_gmt,
			'created_by'       => $buyer_id,
			'updated_at_gmt'   => $created_gmt,
			'updated_by'       => $buyer_id,
			'items'            => $order_items,
		);

		$tutor_order_id = (int) $this->order_model->create_order( $data );
		if ( $tutor_order_id < 1 ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: %d: WC order ID */
					__( 'Failed to create Tutor native order for WC order #%d.', 'tutor-lms-migration-tool' ),
					$wc_order_id
				)
			);
		}

		OrderMetaModel::add_meta( $tutor_order_id, self::ORDERMETA_WC_ORDER_ID, $wc_order_id );
		OrderMetaModel::add_meta(
			$tutor_order_id,
			OrderModel::META_KEY_BILLING_ADDRESS,
			wp_json_encode( $this->build_billing_address( $buyer_id, $wc_order_id ) )
		);
		OrderMetaModel::add_meta(
			$tutor_order_id,
			'history',
			sprintf(
				/* translators: %d: WC order ID */
				__( 'Order migrated from WooCommerce #%d (Sensei LMS)', 'tutor-lms-migration-tool' ),
				$wc_order_id
			)
		);

		return $tutor_order_id;
	}

	/**
	 * Whether WooCommerce stores orders in its own tables (HPOS) rather than wp_posts.
	 *
	 * @since 2.7.0
	 *
	 * @return bool
	 */
	private function uses_hpos(): bool {
		return class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * Read a WC order meta value from whichever storage holds the order.
	 *
	 * @since 2.7.0
	 *
	 * @param int            $wc_order_id WC order ID.
	 * @param \WC_Order|null $wc_order    Loaded order, null when WooCommerce isn't loaded.
	 * @param string         $key         Meta key.
	 *
	 * @return mixed
	 */
	private function get_order_meta( int $wc_order_id, $wc_order, string $key ) {
		return $wc_order ? $wc_order->get_meta( $key, true, 'edit' ) : get_post_meta( $wc_order_id, $key, true );
	}

	/**
	 * Write a WC order meta value to whichever storage holds the order.
	 *
	 * @since 2.7.0
	 *
	 * @param int            $wc_order_id WC order ID.
	 * @param \WC_Order|null $wc_order    Loaded order, null when WooCommerce isn't loaded.
	 * @param string         $key         Meta key.
	 * @param mixed          $value       Meta value.
	 *
	 * @return void
	 */
	private function set_order_meta( int $wc_order_id, $wc_order, string $key, $value ): void {
		if ( ! $wc_order ) {
			update_post_meta( $wc_order_id, $key, $value );
			return;
		}

		$wc_order->update_meta_data( $key, $value );
		$wc_order->save_meta_data();
	}

	/**
	 * Whether a WC order's prices were entered with tax.
	 *
	 * @since 2.7.0
	 *
	 * @param int $wc_order_id WC order ID.
	 *
	 * @return bool
	 */
	private function order_prices_include_tax( int $wc_order_id ): bool {
		$wc_order = function_exists( 'wc_get_order' ) ? wc_get_order( $wc_order_id ) : null;
		if ( $wc_order instanceof \WC_Order ) {
			return (bool) $wc_order->get_prices_include_tax();
		}

		return 'yes' === get_post_meta( $wc_order_id, '_prices_include_tax', true );
	}

	/**
	 * Regular price of the product (or variation) a WC order line was bought as.
	 *
	 * WooCommerce doesn't store it on the order, so this is the product's current price.
	 *
	 * @since 2.7.0
	 *
	 * @param int $product_id   Product ID.
	 * @param int $variation_id Variation ID, 0 if none.
	 *
	 * @return float 0 when unknown.
	 */
	private function get_regular_unit_price( int $product_id, int $variation_id ): float {
		$id = $variation_id > 0 ? $variation_id : $product_id;
		if ( function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $id );
			if ( $product ) {
				return (float) $product->get_regular_price();
			}
		}

		return (float) get_post_meta( $id, '_regular_price', true );
	}

	/**
	 * Store instructor earnings for a Tutor native order.
	 *
	 * Earnings are recorded for paid, partially-refunded, and fully-refunded
	 * orders.  For refunded orders Tutor's earnings engine automatically deducts
	 * the refund_amount from the split, resulting in zero (full refund) or
	 * proportionally reduced (partial refund) instructor and admin amounts —
	 * which is the correct accounting representation.
	 *
	 * @param int $tutor_order_id Tutor order ID.
	 * @return void
	 */
	private function store_earnings( int $tutor_order_id ): void {
		if ( $tutor_order_id < 1 || ! $this->earnings || ! $this->order_model ) {
			return;
		}

		$order = $this->order_model->get_order_by_id( $tutor_order_id );
		if ( ! $order ) {
			return;
		}

		$earnable_statuses = array(
			OrderModel::PAYMENT_PAID,
			OrderModel::PAYMENT_PARTIALLY_REFUNDED,
			OrderModel::PAYMENT_REFUNDED,
		);

		if ( ! in_array( $order->payment_status ?? '', $earnable_statuses, true ) ) {
			return;
		}

		try {
			$this->earnings->prepare_order_earnings( $tutor_order_id );
			$this->earnings->remove_before_store_earnings();
		} catch ( \Throwable $th ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// Earnings are best-effort; order migration should still succeed.
		}
	}

	/**
	 * Build billing address array from WC order meta, falling back to WP user data.
	 *
	 * @param int $buyer_id    Customer user ID.
	 * @param int $wc_order_id WC order post ID.
	 * @return array<string, string>
	 */
	private function build_billing_address( int $buyer_id, int $wc_order_id ): array {
		$wc_order = function_exists( 'wc_get_order' ) ? wc_get_order( $wc_order_id ) : null;
		$billing  = function ( string $field ) use ( $wc_order, $wc_order_id ): string {
			if ( $wc_order instanceof \WC_Order ) {
				$getter = 'get_billing_' . $field;
				return (string) $wc_order->$getter();
			}

			return (string) get_post_meta( $wc_order_id, '_billing_' . $field, true );
		};

		$first = $billing( 'first_name' );
		$last  = $billing( 'last_name' );
		$email = $billing( 'email' );
		$phone = $billing( 'phone' );

		if ( $buyer_id > 0 ) {
			$user = get_userdata( $buyer_id );
			if ( $user ) {
				if ( '' === $first ) {
					$first = (string) $user->first_name;
				}
				if ( '' === $last ) {
					$last = (string) $user->last_name;
				}
				if ( '' === $email ) {
					$email = (string) $user->user_email;
				}
				if ( '' === $first && '' === $last ) {
					$first = (string) $user->display_name;
				}
			}
		}

		return array(
			'billing_first_name' => $first,
			'billing_last_name'  => $last,
			'billing_email'      => $email,
			'billing_phone'      => $phone,
			'billing_zip_code'   => $billing( 'postcode' ),
			'billing_address'    => trim( $billing( 'address_1' ) . ' ' . $billing( 'address_2' ) ),
			'billing_country'    => $billing( 'country' ),
			'billing_state'      => $billing( 'state' ),
			'billing_city'       => $billing( 'city' ),
		);
	}

	/**
	 * Convert a local MySQL datetime to UTC.
	 *
	 * @param string $local MySQL datetime in site local time.
	 * @return string UTC datetime string.
	 */
	private function to_gmt( string $local ): string {
		// WordPress runs PHP in UTC, so strtotime() would read the local date as UTC.
		if ( ! empty( $local ) && '0000-00-00 00:00:00' !== $local && false !== strtotime( $local ) ) {
			return get_gmt_from_date( $local );
		}
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Map WooCommerce product ID => Sensei course ID.
	 *
	 * @return array<int, int>
	 */
	private function get_course_product_map(): array {
		global $wpdb;

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id AS course_id, meta_value AS product_id
				FROM {$wpdb->postmeta}
				WHERE meta_key = %s
				AND meta_value > 0",
				'_course_woocommerce_product'
			)
		);

		$map = array();
		if ( ! empty( $results ) ) {
			foreach ( $results as $row ) {
				$map[ (int) $row->product_id ] = (int) $row->course_id;
			}
		}

		return $map;
	}
}
