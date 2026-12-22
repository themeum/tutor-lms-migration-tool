<?php
/**
 * Tests the Masteriyo orders step: orders, billing records, earnings, withdrawals, payout methods.
 *
 * Usage: wp eval-file tests/masteriyo/test-sales.php
 * Needs a fresh seed (seed.php). Migrates the seeded courses and enrollments first.
 *
 * @package TutorLMSMigrationTool
 */

use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Enrollments;
use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Helper;
use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Orders\OrderMigrator;
use Tutor\Models\EnrollmentModel;
use Tutor\Models\WithdrawModel;

require __DIR__ . '/bootstrap.php';

global $wpdb;

$seed = tlmt_seed();
tlmt_only_seeded_courses();
tlmt_ajax_setup();

$migration = new MasteriyoToTutorMigration();
$c         = $seed['courses'];
$u         = $seed['users'];
$o         = $seed['orders'];
$w         = $seed['withdraws'];
$buyer     = (int) $u['buyer'];
$buyer2    = (int) $u['buyer2'];
$instr     = (int) $u['instructor_ok'];

$tutor_opts = get_option( 'tutor_option' );
$old_monet  = $tutor_opts['monetize_by'] ?? '';
$set_monet  = function ( $value ) {
	$opts                = get_option( 'tutor_option' );
	$opts['monetize_by'] = $value;
	update_option( 'tutor_option', $opts );
};

$tutor_order = function ( $key ) use ( $wpdb, $o ) {
	$id = (int) Helper::map()->get_target( OrderMigrator::ENTITY, $o[ $key ] );
	return $id ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}tutor_orders WHERE id = %d", $id ) ) : null;
};
$items       = function ( $order ) use ( $wpdb ) {
	return $order ? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}tutor_order_items WHERE order_id = %d ORDER BY id", $order->id ) ) : array();
};
$order_meta  = function ( $order, $key ) use ( $wpdb ) {
	return $order ? $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->prefix}tutor_ordermeta WHERE order_id = %d AND meta_key = %s ORDER BY id", $order->id, $key ) ) : array();
};
$users_in    = implode( ',', array_map( 'intval', $u ) );
$seed_orders = implode( ',', array_map( 'intval', $o ) );
$counts      = function () use ( $wpdb, $users_in, $seed_orders ) {
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	return array(
		'orders'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tutor_ordermeta WHERE meta_key = '_tlmt_masteriyo_order_id' AND meta_value IN ($seed_orders)" ),
		'ordermeta' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tutor_ordermeta WHERE order_id IN (SELECT order_id FROM {$wpdb->prefix}tutor_ordermeta WHERE meta_key = '_tlmt_masteriyo_order_id' AND meta_value IN ($seed_orders))" ),
		'earnings'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tutor_earnings WHERE user_id IN ($users_in)" ),
		'withdraws' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tutor_withdraws WHERE user_id IN ($users_in)" ),
		'customers' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tutor_customers WHERE user_id IN ($users_in)" ),
		'enrolled'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'tutor_enrolled' AND post_author IN ($users_in)" ),
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
};

try {
	$set_monet( 'tutor' );

	// ---------- Refused before courses ----------
	$res = tlmt_ajax( 'masteriyo_migrate_all_data_to_tutor', array( 'migrate_type' => 'orders' ) );
	tlmt_eq( false, $res['success'] ?? null, 'orders step refused before any course is migrated' );

	WP_CLI::log( 'Courses and enrollments' );
	tlmt_eq( 0, tlmt_run_step( array( $migration, 'migrate_courses' ) )['failed_total'], 'courses migrated' );
	tlmt_eq( 0, tlmt_run_step( array( $migration, 'migrate_enrollments' ) )['failed_total'], 'enrollments migrated' );
	$before = $counts();

	// ---------- WooCommerce monetization: nothing migrated ----------
	$set_monet( 'wc' );
	$rw = tlmt_run_step( array( $migration, 'migrate_orders' ) );
	tlmt_eq( 0, $rw['migrated'], 'WooCommerce monetization: no orders migrated' );
	tlmt_check( false !== strpos( $rw['message'] ?? '', 'native monetization' ), 'WooCommerce monetization: switch message' );
	tlmt_eq( $before, $counts(), 'WooCommerce monetization wrote nothing' );
	$set_monet( 'tutor' );

	// ---------- Run 1 ----------
	WP_CLI::log( 'Orders, run 1' );
	$r1 = tlmt_run_step( array( $migration, 'migrate_orders' ) );
	tlmt_eq( 0, $r1['failed_total'], 'no failures' );
	tlmt_eq( 0, $r1['remaining'], 'nothing remaining' );
	tlmt_eq( $r1['total'], $r1['migrated'], 'migrated = total' );
	$after1 = $counts();
	tlmt_eq( 11, $after1['orders'], '11 of 13 orders migrated (foreign without conversion and deleted course skipped)' );

	// Completed order with a sale.
	$t = $tutor_order( 'completed' );
	tlmt_eq( 'completed', $t->order_status ?? '', 'completed → completed' );
	tlmt_eq( 'paid', $t->payment_status ?? '', 'completed → paid' );
	tlmt_eq( $buyer, (int) ( $t->user_id ?? 0 ), 'same customer' );
	tlmt_eq( '2025-02-14 04:00:00', $t->created_at_gmt ?? '', 'order date kept (UTC)' );
	tlmt_eq( 100.0, (float) ( $t->subtotal_price ?? 0 ), 'subtotal = regular price' );
	tlmt_eq( 20.0, (float) ( $t->discount_amount ?? 0 ), 'sale discount' );
	tlmt_eq( 80.0, (float) ( $t->total_price ?? 0 ), 'total = paid' );
	tlmt_eq( 80.0, (float) ( $t->net_payment ?? 0 ), 'net payment' );
	tlmt_eq( 'PayPal', $t->payment_method ?? '', 'PayPal method name' );
	tlmt_eq( 'TXN-1', $t->transaction_id ?? '', 'transaction ID' );
	$it = $items( $t );
	tlmt_eq( $c['paid_full'], (int) ( $it[0]->item_id ?? 0 ), 'course item' );
	tlmt_eq( 100.0, (float) ( $it[0]->regular_price ?? 0 ), 'item regular price' );
	tlmt_eq( 80.0, (float) ( $it[0]->sale_price ?? 0 ), 'item sale price' );
	$billing = json_decode( $order_meta( $t, 'billing_address' )[0] ?? '', true );
	tlmt_eq( 'bea@example.test', $billing['billing_email'] ?? '', 'billing email' );
	tlmt_eq( '62701', $billing['billing_zip_code'] ?? '', 'billing postcode' );
	$history = array_map(
		function ( $v ) {
			return json_decode( $v, true )['message'] ?? '';
		},
		$order_meta( $t, 'history' )
	);
	tlmt_check( in_array( 'Order migrated from Masteriyo order #' . $o['completed'], $history, true ), 'source note in history' );
	tlmt_check( in_array( 'Payment received.', $history, true ), 'order note in history' );
	$enrollment = Enrollments::find_enrollment( $buyer, $c['paid_full'] );
	tlmt_eq( (int) $t->id, (int) get_post_meta( $enrollment, EnrollmentModel::ENROLLMENT_ORDER_ID_META, true ), 'enrollment linked to the order' );
	tlmt_check( tlmt_report_has( "Order #{$o['completed']}: the sale discount is worked out from the course's current regular price" ), 'current regular price noted' );

	// Price raised after the sale.
	$t = $tutor_order( 'raised' );
	tlmt_eq( array( 40.0, 15.0, 25.0 ), array( (float) $t->subtotal_price, (float) $t->discount_amount, (float) $t->total_price ), 'raised price: subtotal 40, sale discount 15, total 25' );

	// Discount and tax.
	$t = $tutor_order( 'discount_tax' );
	tlmt_eq( 50.0, (float) $t->subtotal_price, 'discount order subtotal' );
	tlmt_eq( 10.0, (float) $t->coupon_amount, 'order discount' );
	tlmt_eq( 4.0, (float) $t->tax_amount, 'tax' );
	tlmt_eq( 10.0, (float) $t->tax_rate, 'tax rate worked out from the price before tax' );
	tlmt_check( ! tlmt_report_has( "Order #{$o['discount_tax']}: lines not migrated" ), 'coupon line not reported per order' );
	tlmt_eq( 44.0, (float) $t->total_price, 'total with tax' );
	tlmt_eq( (float) $t->pre_tax_price, (float) $t->subtotal_price - (float) $t->coupon_amount - (float) $t->discount_amount, 'subtotal − discounts = pre-tax price' );
	tlmt_eq( 40.0, (float) ( $items( $t )[0]->discount_price ?? 0 ), 'item price after discount' );
	tlmt_eq( 'Stripe', $t->payment_method, 'Stripe method name' );

	// Statuses.
	$expect = array(
		'refunded'  => array( 'cancelled', 'refunded' ),
		'pending'   => array( 'incomplete', 'unpaid' ),
		'on_hold'   => array( 'incomplete', 'pending' ),
		'cancelled' => array( 'cancelled', 'unpaid' ),
		'failed'    => array( 'cancelled', 'failed' ),
	);
	foreach ( $expect as $key => $pair ) {
		$t = $tutor_order( $key );
		tlmt_eq( $pair, array( $t->order_status ?? '', $t->payment_status ?? '' ), "$key → {$pair[0]}/{$pair[1]}" );
	}
	tlmt_eq( 'manual', $tutor_order( 'pending' )->payment_method, 'offline → manual payment' );
	tlmt_eq( 'Razorpay India', $tutor_order( 'failed' )->payment_method, 'unknown method → stored title' );

	// Refund.
	$t = $tutor_order( 'refunded' );
	tlmt_eq( array( 30.0, 0.0 ), array( (float) $t->refund_amount, (float) $t->net_payment ), 'full refund: refund 30, net 0' );
	tlmt_eq( 30.0, (float) ( new \Tutor\Models\OrderModel() )->get_refund_amount( $t->id ), 'Tutor reads the refund from order meta' );

	// Unpaid orders neither create nor link enrollments.
	$unpaid_ids = array_map(
		function ( $key ) use ( $tutor_order ) {
			return (int) $tutor_order( $key )->id;
		},
		array( 'pending', 'on_hold', 'cancelled', 'failed' )
	);
	$linked     = (int) get_post_meta( Enrollments::find_enrollment( $buyer2, $c['expired_sale'] ), EnrollmentModel::ENROLLMENT_ORDER_ID_META, true );
	tlmt_check( ! in_array( $linked, $unpaid_ids, true ), 'unpaid orders not linked to an enrollment', $linked );

	// Guest, currencies, deleted course, two courses.
	$t = $tutor_order( 'guest' );
	tlmt_eq( 0, (int) $t->user_id, 'guest order kept with no user' );
	tlmt_eq( 'Mollie', $t->payment_method, 'Mollie method name' );
	tlmt_eq( null, Helper::map()->get_target( OrderMigrator::ENTITY, $o['foreign'] ), 'foreign order without conversion skipped' );
	tlmt_check( tlmt_report_has( "Order #{$o['foreign']} was not migrated: it was paid in EUR" ), 'foreign order reported' );
	$t = $tutor_order( 'foreign_conv' );
	tlmt_eq( 30.0, (float) $t->total_price, 'converted total used' );
	tlmt_eq( 30.0, (float) $t->subtotal_price, 'converted subtotal' );
	tlmt_check( tlmt_report_has( "Order #{$o['no_course']} was not migrated: it has no migrated course" ), 'order of a deleted course reported' );
	$t = $tutor_order( 'two_courses' );
	tlmt_eq( 2, count( $items( $t ) ), 'two course items' );
	tlmt_eq( 80.0, (float) $t->total_price, 'two-course total' );
	tlmt_eq( (int) $t->id, (int) get_post_meta( Enrollments::find_enrollment( $buyer, $c['registration'] ), EnrollmentModel::ENROLLMENT_ORDER_ID_META, true ), 'both enrollments linked' );

	// Earnings.
	$earnings = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}tutor_earnings WHERE user_id = %d ORDER BY earning_id", $instr ) );
	tlmt_eq( 4, count( $earnings ), 'one Tutor earning per Masteriyo earning' );
	tlmt_eq( array( 56.0, 17.5, 28.0, 21.0 ), array_map( 'floatval', wp_list_pluck( $earnings, 'instructor_amount' ) ), 'instructor amounts copied' );
	tlmt_eq( array( 'completed', 'completed', 'completed', 'cancelled' ), wp_list_pluck( $earnings, 'order_status' ), 'earning order statuses' );
	tlmt_eq( (int) $tutor_order( 'completed' )->id, (int) $earnings[0]->order_id, 'earning linked to the Tutor order' );
	tlmt_eq( '70.00', $earnings[0]->instructor_rate, 'instructor rate copied' );
	tlmt_eq( 'percent', $earnings[0]->commission_type, 'commission type' );
	tlmt_eq( get_gmt_from_date( '2025-02-14 16:00:00' ), $earnings[0]->created_at, 'earning date in UTC' );
	tlmt_check( tlmt_report_has( '3 paid orders have no Masteriyo earning' ), 'orders without earnings reported' );

	// Withdrawals and balance.
	$withdraws = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}tutor_withdraws WHERE user_id = %d ORDER BY withdraw_id", $instr ) );
	tlmt_eq( 5, count( $withdraws ), 'five withdrawals' );
	tlmt_eq( array( 'approved', 'rejected', 'pending', 'approved', 'approved' ), wp_list_pluck( $withdraws, 'status' ), 'withdrawal statuses' );
	tlmt_eq( '2025-04-01 09:00:00', $withdraws[0]->created_at, 'withdrawal date (site time)' );
	$pp = maybe_unserialize( $withdraws[0]->method_data );
	tlmt_eq( 'paypal_withdraw', $pp['withdraw_method_key'] ?? '', 'PayPal method key' );
	tlmt_eq( 'instr@example.test', $pp['paypal_email']['value'] ?? '', 'PayPal email' );
	$bank = maybe_unserialize( $withdraws[2]->method_data );
	tlmt_eq( 'bank_transfer_withdraw', $bank['withdraw_method_key'] ?? '', 'bank method key' );
	tlmt_eq( 'FBXX', $bank['swift']['value'] ?? '', 'swift code mapped' );
	$unsafe = maybe_unserialize( $withdraws[3]->method_data );
	tlmt_check( ! isset( $unsafe['paypal_email'] ), 'unsafe payout value dropped' );
	tlmt_check( tlmt_report_has( 'held an invalid value' ), 'unsafe payout value reported' );
	tlmt_eq( 'masteriyo_payoneer', maybe_unserialize( $withdraws[4]->method_data )['withdraw_method_key'] ?? '', 'unknown method keeps its name' );
	tlmt_check( tlmt_report_has( '"Wrong PayPal email"' ), 'rejection reason reported' );
	$summary = WithdrawModel::get_withdraw_summary( $instr );
	tlmt_eq( 101.5, (float) $summary->total_income, 'Tutor income = completed Masteriyo earnings' );
	tlmt_eq( 38.0, (float) $summary->total_withdraw, 'Tutor withdrawn = approved withdrawals' );
	tlmt_eq( 63.5, (float) $summary->current_balance, 'Tutor balance' );

	// Payout method and customers.
	$saved = get_user_meta( $instr, '_tutor_withdraw_method_data', true );
	tlmt_eq( 'echeck_withdraw', $saved['withdraw_method_key'] ?? '', 'saved payout method mapped' );
	tlmt_eq( '9 Elm Rd', $saved['physical_address']['value'] ?? '', 'saved payout address' );
	tlmt_eq( 'echeck_withdraw', get_user_meta( $instr, '_tutor_withdraw_selected_method', true ), 'selected payout method' );
	$customer = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}tutor_customers WHERE user_id = %d", $buyer ) );
	tlmt_eq( 'Bea', $customer->billing_first_name ?? '', 'customer record first name' );
	tlmt_eq( 'Springfield', $customer->billing_city ?? '', 'customer record city' );
	tlmt_eq( 'US', $customer->billing_country ?? '', 'customer record country' );

	// ---------- Run 2: nothing new ----------
	WP_CLI::log( 'Orders, run 2' );
	$r2 = tlmt_run_step( array( $migration, 'migrate_orders' ) );
	tlmt_eq( 0, $r2['failed_total'], 're-run: no failures' );
	tlmt_eq( $after1, $counts(), 're-run creates nothing' );
} finally {
	$set_monet( $old_monet );
}

tlmt_done();
