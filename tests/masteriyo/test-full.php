<?php
/**
 * Full run of the four Masteriyo steps, twice: nothing new on the second run, Masteriyo's own
 * data untouched, Masteriyo Pro leftovers counted in the report.
 *
 * Usage: wp eval-file tests/masteriyo/test-full.php native|wc
 * Needs a fresh seed (seed.php) for each mode: courses convert in place.
 *
 * @package TutorLMSMigrationTool
 */

use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Helper;

require __DIR__ . '/bootstrap.php';

global $wpdb;

$mode = $args[0] ?? 'native';
$seed = tlmt_seed();
tlmt_only_seeded_courses();
tlmt_ajax_setup();

$migration = new MasteriyoToTutorMigration();
$users_in  = implode( ',', array_map( 'intval', $seed['users'] ) );
$course_in = implode( ',', array_map( 'intval', $seed['courses'] ) );

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$masteriyo_rows = function () use ( $wpdb ) {
	$p      = $wpdb->prefix;
	$counts = array();
	foreach ( array( 'masteriyo_user_items', 'masteriyo_user_itemmeta', 'masteriyo_user_activities', 'masteriyo_quiz_attempts', 'masteriyo_order_items', 'masteriyo_order_itemmeta' ) as $table ) {
		$counts[ $table ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}{$table}" );
	}
	foreach ( array( 'mto-order', 'mto-earning', 'mto-withdraw', 'mto-wishlist-item', 'mto-coupon', 'mto-order-refund' ) as $type ) {
		$counts[ $type ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s", $type ) );
	}
	foreach ( array( 'mto_course_review', 'mto_course_qa', 'mto_order_note' ) as $type ) {
		$counts[ $type ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_type = %s", $type ) );
	}
	return $counts;
};
$tutor_rows     = function () use ( $wpdb, $users_in, $course_in ) {
	return array(
		'courses'     => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID IN ($course_in) AND post_type = 'courses'" ),
		'topics'      => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'topics' AND post_parent IN ($course_in)" ),
		'questions'   => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tutor_quiz_questions" ),
		'enrolled'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'tutor_enrolled' AND post_author IN ($users_in)" ),
		'completions' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_type = 'course_completed' AND user_id IN ($users_in)" ),
		'lessons'     => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key LIKE '\_tutor\_completed\_lesson\_id\_%' AND user_id IN ($users_in)" ),
		'attempts'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tutor_quiz_attempts WHERE user_id IN ($users_in)" ),
		'answers'     => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tutor_quiz_attempt_answers WHERE user_id IN ($users_in)" ),
		'wishlist'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key = '_tutor_course_wishlist' AND user_id IN ($users_in)" ),
		'orders'      => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tutor_ordermeta WHERE meta_key = '_tlmt_masteriyo_order_id'" ),
		'earnings'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tutor_earnings WHERE user_id IN ($users_in)" ),
		'withdraws'   => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tutor_withdraws WHERE user_id IN ($users_in)" ),
		'customers'   => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tutor_customers WHERE user_id IN ($users_in)" ),
		'reviews'     => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_type IN ('tutor_course_rating', 'tutor_q_and_a') AND comment_post_ID IN ($course_in)" ),
		'coupons'     => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tutor_coupons" ),
	);
};
// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

$steps = array( 'migrate_courses', 'migrate_enrollments', 'migrate_orders', 'migrate_reviews' );
$run   = function () use ( $migration, $steps ) {
	$failed = 0;
	foreach ( $steps as $step ) {
		$failed += tlmt_run_step( array( $migration, $step ) )['failed_total'];
	}
	return $failed;
};

$opts       = get_option( 'tutor_option' );
$old_monet  = $opts['monetize_by'] ?? '';
$tutor_opts = $opts;

try {
	$tutor_opts['monetize_by'] = 'native' === $mode ? 'tutor' : 'wc';
	update_option( 'tutor_option', $tutor_opts );

	$source_before = $masteriyo_rows();
	$coupons       = $tutor_rows()['coupons'];

	WP_CLI::log( "Full run 1 ($mode)" );
	tlmt_eq( 0, $run(), 'run 1: no failures' );
	$after1 = $tutor_rows();

	// Something of every domain was migrated.
	foreach ( array( 'courses', 'topics', 'enrolled', 'completions', 'lessons', 'attempts', 'answers', 'wishlist', 'reviews' ) as $key ) {
		tlmt_check( $after1[ $key ] > 0, "run 1 migrated $key", $after1[ $key ] );
	}
	if ( 'native' === $mode ) {
		tlmt_eq( 11, $after1['orders'], 'orders migrated' );
		tlmt_check( $after1['earnings'] > 0 && $after1['withdraws'] > 0 && $after1['customers'] > 0, 'earnings, withdrawals and customers migrated' );
	} else {
		tlmt_eq( 0, $after1['orders'], 'WooCommerce monetization: no orders' );
		tlmt_eq( 0, $after1['earnings'], 'WooCommerce monetization: no earnings' );
		tlmt_check( tlmt_report_has( 'Tutor LMS sells courses through WooCommerce' ), 'switch-to-native message in the report' );
	}

	// Report: unsupported data, Masteriyo Pro leftovers.
	tlmt_check( tlmt_report_has( 'Masteriyo Pro data was found and not migrated: 1 coupons, 1 partial refunds, 1 coupon lines on orders' ), 'Pro sales data counted' );
	tlmt_check( tlmt_report_has( 'was sold as a subscription (a Masteriyo Pro feature)' ), 'recurring course reported' );
	tlmt_check( tlmt_report_has( 'fill-in-the-blanks' ), 'Pro question type reported' );
	tlmt_eq( $coupons, $after1['coupons'], 'no Tutor coupon created' );
	$report_size = count( Helper::get_report() );

	// Run 2: nothing new.
	WP_CLI::log( "Full run 2 ($mode)" );
	tlmt_eq( 0, $run(), 'run 2: no failures' );
	tlmt_eq( $after1, $tutor_rows(), 'run 2 creates nothing' );
	tlmt_check( count( Helper::get_report() ) > 0, 'run 2 still has a report', count( Helper::get_report() ) );
	tlmt_check( count( Helper::get_report() ) <= $report_size, 'run 2 report is not longer than run 1', array( $report_size, count( Helper::get_report() ) ) );

	// Masteriyo's own data is kept.
	tlmt_eq( $source_before, $masteriyo_rows(), 'Masteriyo tables, orders and comments unchanged' );
} finally {
	$opts                = get_option( 'tutor_option' );
	$opts['monetize_by'] = $old_monet;
	update_option( 'tutor_option', $opts );
}

tlmt_done();
