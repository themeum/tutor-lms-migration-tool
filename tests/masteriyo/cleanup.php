<?php
/**
 * Deletes everything seed.php created and everything the migration made from it.
 *
 * Usage: wp eval-file tests/masteriyo/cleanup.php
 *
 * @package TutorLMSMigrationTool
 */

global $wpdb;

$seed = get_option( 'tlmt_masteriyo_seed', array() );

// Seeded posts, whatever type the migration gave them.
$post_ids = array_map( 'intval', $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_tlmt_seed'" ) );

// Posts the migration created under seeded posts (default topics, etc.).
if ( $post_ids ) {
	$in       = implode( ',', $post_ids );
	$children = array_map( 'intval', $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_parent IN ($in) AND post_type IN ('topics', 'tutor_enrolled')" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$post_ids = array_values( array_unique( array_merge( $post_ids, $children ) ) );
}

// WooCommerce products created for seeded courses.
$products = array_map( 'intval', $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_tlmt_masteriyo_course_id'" ) );

$user_ids = array_map( 'intval', $wpdb->get_col( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = '_tlmt_seed'" ) );

// Tutor quiz rows keyed by seeded quiz IDs.
if ( $post_ids ) {
	$in        = implode( ',', $post_ids );
	$questions = $wpdb->get_col( "SELECT question_id FROM {$wpdb->prefix}tutor_quiz_questions WHERE quiz_id IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	if ( $questions ) {
		$qin = implode( ',', array_map( 'intval', $questions ) );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}tutor_quiz_question_answers WHERE belongs_question_id IN ($qin)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	$wpdb->query( "DELETE FROM {$wpdb->prefix}tutor_quiz_questions WHERE quiz_id IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DELETE FROM {$wpdb->prefix}tutor_quiz_attempt_answers WHERE quiz_id IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DELETE FROM {$wpdb->prefix}tutor_quiz_attempts WHERE quiz_id IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DELETE FROM {$wpdb->prefix}masteriyo_quiz_question_rel WHERE quiz_id IN ($in) OR question_id IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DELETE FROM {$wpdb->prefix}tlmt_migration_map WHERE lms = 'masteriyo' AND source_id IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DELETE FROM {$wpdb->comments} WHERE comment_post_ID IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

if ( $user_ids ) {
	$uin = implode( ',', $user_ids );
	// Learner rows of seeded users.
	$wpdb->query( "DELETE FROM {$wpdb->prefix}masteriyo_user_items WHERE user_id IN ($uin)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DELETE FROM {$wpdb->prefix}masteriyo_user_activities WHERE user_id IN ($uin)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DELETE FROM {$wpdb->prefix}masteriyo_quiz_attempts WHERE user_id IN ($uin)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DELETE FROM {$wpdb->prefix}tutor_quiz_attempts WHERE user_id IN ($uin)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DELETE FROM {$wpdb->prefix}tutor_quiz_attempt_answers WHERE user_id IN ($uin)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$enrolled = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'tutor_enrolled' AND post_author IN ($uin)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$post_ids = array_values( array_unique( array_merge( $post_ids, array_map( 'intval', $enrolled ) ) ) );
	$wpdb->query( "DELETE FROM {$wpdb->comments} WHERE user_id IN ($uin)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

foreach ( array_merge( $post_ids, $products ) as $id ) {
	wp_delete_post( $id, true );
}

require_once ABSPATH . 'wp-admin/includes/user.php';
foreach ( $user_ids as $id ) {
	wp_delete_user( $id );
}

// Masteriyo terms created by the seed, and Tutor terms copied from them.
foreach ( (array) ( $seed['terms'] ?? array() ) as $term ) {
	wp_delete_term( (int) $term[0], $term[1] );
}
foreach ( array( 'course-category', 'course-tag', 'course_cat', 'course_tag', 'course_difficulty' ) as $taxonomy ) {
	$terms = $wpdb->get_results( $wpdb->prepare( "SELECT t.term_id FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s AND t.slug LIKE %s", $taxonomy, 'tlmt-seed-%' ) );
	foreach ( $terms as $term ) {
		wp_delete_term( (int) $term->term_id, $taxonomy );
	}
}

// Learner rows by seeded ID (guest and deleted-user rows have no seeded user).
$seed_opt = get_option( 'tlmt_masteriyo_seed' );
$seed_opt = is_array( $seed_opt ) ? $seed_opt : array();
$item_ids = array_map( 'intval', $seed_opt['user_items'] ?? array() );
$att_ids  = array_map( 'intval', $seed_opt['attempts'] ?? array() );
if ( $item_ids ) {
	$iin = implode( ',', $item_ids );
	$wpdb->query( "DELETE FROM {$wpdb->prefix}masteriyo_user_itemmeta WHERE user_item_id IN ($iin)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DELETE FROM {$wpdb->prefix}masteriyo_user_items WHERE id IN ($iin)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DELETE FROM {$wpdb->prefix}tlmt_migration_map WHERE lms = 'masteriyo' AND entity = 'enrollment' AND source_id IN ($iin)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}
if ( $att_ids ) {
	$ain = implode( ',', $att_ids );
	$wpdb->query( "DELETE FROM {$wpdb->prefix}masteriyo_quiz_attempts WHERE id IN ($ain)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DELETE FROM {$wpdb->prefix}tlmt_migration_map WHERE lms = 'masteriyo' AND entity = 'attempt' AND source_id IN ($ain)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}
delete_option( 'tlmt_masteriyo_role_only_students_done' );
delete_option( 'tlmt_masteriyo_guests_reported' );

delete_option( 'tlmt_masteriyo_seed' );
delete_option( 'tlmt_masteriyo_report' );
delete_option( 'tlmt_masteriyo_managers_reported' );

// Check nothing seeded is left.
$left_posts = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key IN ('_tlmt_seed', '_tlmt_masteriyo_course_id')" );
$left_users = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key = '_tlmt_seed'" );
$left_terms = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->terms} WHERE slug LIKE 'tlmt-seed-%'" );

if ( $left_posts || $left_users || $left_terms ) {
	WP_CLI::error( "Left behind: posts $left_posts, users $left_users, terms $left_terms" );
}
WP_CLI::success( sprintf( 'Removed %d posts, %d products, %d users.', count( $post_ids ), count( $products ), count( $user_ids ) ) );
