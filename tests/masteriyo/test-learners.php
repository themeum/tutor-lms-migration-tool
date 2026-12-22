<?php
/**
 * Tests the Masteriyo enrollments step: enrollments, lesson and course completion, quiz attempts.
 *
 * Usage: wp eval-file tests/masteriyo/test-learners.php
 * Needs a fresh seed (seed.php). Migrates the seeded courses first.
 *
 * @package TutorLMSMigrationTool
 */

use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Enrollments;
use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Helper;
use Themeum\TutorLMSMigrationTool\MasteriyoMigration\QuizAttempts;
use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Wishlists;
use Themeum\TutorLMSMigrationTool\MigrationMap;

require __DIR__ . '/bootstrap.php';

global $wpdb;

$seed = tlmt_seed();
tlmt_only_seeded_courses();
tlmt_ajax_setup();

// The role-only pass touches every Masteriyo student on the site: run only when all are seeded.
$all_students    = get_users(
	array(
		'role__in' => array( 'masteriyo_student' ),
		'fields'   => 'ID',
	)
);
$seeded_students = get_users(
	array(
		'role__in' => array( 'masteriyo_student' ),
		'meta_key' => '_tlmt_seed', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		'fields'   => 'ID',
	)
);
if ( count( $all_students ) !== count( $seeded_students ) ) {
	WP_CLI::error( 'This site has Masteriyo students that are not seeded; the test would change them.' );
}

$migration = new MasteriyoToTutorMigration();
$c         = $seed['courses'];
$u         = $seed['users'];
$l         = $seed['lessons'];
$q         = $seed['questions'];
$z         = $seed['quizzes'];
$items     = $seed['user_items'];
$att       = $seed['attempts'];
$sa        = (int) $u['student_a'];
$sb        = (int) $u['student_b'];

$tutor_opts                = get_option( 'tutor_option' );
$old_monet                 = $tutor_opts['monetize_by'] ?? '';
$tutor_opts['monetize_by'] = 'tutor';
update_option( 'tutor_option', $tutor_opts );

$enrollment = function ( $user_id, $course_id ) use ( $wpdb ) {
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE post_type = 'tutor_enrolled' AND post_author = %d AND post_parent = %d", $user_id, $course_id ) );
};
$counts     = function () use ( $wpdb, $sa, $sb ) {
	return array(
		'enrolled'    => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'tutor_enrolled' AND post_author IN (%d, %d)", $sa, $sb ) ),
		'attempts'    => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}tutor_quiz_attempts WHERE user_id IN (%d, %d)", $sa, $sb ) ),
		'answers'     => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}tutor_quiz_attempt_answers WHERE user_id IN (%d, %d)", $sa, $sb ) ),
		'completions' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_type = 'course_completed' AND user_id IN (%d, %d)", $sa, $sb ) ),
		'wishlist'    => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key = '_tutor_course_wishlist' AND user_id IN (%d, %d)", $sa, $sb ) ),
	);
};
$attempt    = function ( $source_id ) use ( $wpdb ) {
	$target = Helper::map()->get_target( QuizAttempts::ENTITY, $source_id );
	return $target ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}tutor_quiz_attempts WHERE attempt_id = %d", $target ) ) : null;
};
$answer     = function ( $attempt_id, $question_id ) use ( $wpdb ) {
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}tutor_quiz_attempt_answers WHERE quiz_attempt_id = %d AND question_id = %d", $attempt_id, $question_id ) );
};
$tutor_q    = function ( $source_question, $quiz ) {
	$row = Helper::map()->get( 'question', $source_question, (string) $quiz );
	return $row ? (int) $row->target_id : 0;
};

try {
	// ---------- Refused before courses ----------
	$res = tlmt_ajax( 'masteriyo_migrate_all_data_to_tutor', array( 'migrate_type' => 'enrollments' ) );
	tlmt_eq( false, $res['success'] ?? null, 'enrollments step refused before any course is migrated' );
	tlmt_check( false !== strpos( $res['data']['message'] ?? '', 'Migrate the courses first' ), 'refusal message' );
	tlmt_eq(
		array(
			'enrolled'    => 0,
			'attempts'    => 0,
			'answers'     => 0,
			'completions' => 0,
			'wishlist'    => 1,
		),
		$counts(),
		'refused step wrote nothing'
	);
	tlmt_eq( 0, Helper::map()->count( Enrollments::ENTITY ), 'refused step wrote no map rows' );

	WP_CLI::log( 'Courses' );
	$rc = tlmt_run_step( array( $migration, 'migrate_courses' ) );
	tlmt_eq( 0, $rc['failed_total'], 'courses migrated' );

	// ---------- Run 1 ----------
	WP_CLI::log( 'Enrollments, run 1' );
	$r1 = tlmt_run_step( array( $migration, 'migrate_enrollments' ) );
	tlmt_eq( 0, $r1['failed_total'], 'no failures' );
	$course_in      = implode( ',', array_map( 'intval', $c ) );
	$expected_total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}masteriyo_user_items WHERE item_type = 'user_course' AND item_id IN ($course_in)" ) + count( $seed['wishlist'] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	tlmt_eq( $expected_total, $r1['total'], 'total = enrollment rows + wishlist items of migrated courses' );
	tlmt_eq( $expected_total, $r1['migrated'], 'migrated is cumulative and complete' );
	tlmt_eq( 0, $r1['remaining'], 'nothing remaining' );
	$after1 = $counts();

	// Enrollments.
	$e = $enrollment( $sa, $c['paid_full'] );
	tlmt_eq( 'completed', $e->post_status ?? '', 'active enrollment → completed' );
	tlmt_eq( $seed['dates']['a_paid'], $e->post_date_gmt ?? '', 'post_date_gmt = Masteriyo date_start (UTC)' );
	tlmt_eq( get_date_from_gmt( $seed['dates']['a_paid'] ), $e->post_date ?? '', 'post_date in site time' );
	tlmt_eq( 'self', get_post_meta( $e->ID, '_tutor_enrolled_by', true ), 'self enrollment' );
	tlmt_eq( $items['a_paid'], (int) get_post_meta( $e->ID, Enrollments::SOURCE_META, true ), 'source user item stored' );
	tlmt_check( (bool) tutor_utils()->is_enrolled( $c['paid_full'], $sa ), 'Tutor sees student A enrolled' );

	$e = $enrollment( $sa, $c['closed'] );
	tlmt_eq( 'completed', $e->post_status ?? '', 'manual enrollment migrated' );
	tlmt_eq( 'admin', get_post_meta( $e->ID, '_tutor_enrolled_by', true ), 'manual enrollment → admin' );

	tlmt_eq( 'cancel', $enrollment( $sb, $c['closed'] )->post_status ?? '', 'inactive enrollment → cancel' );
	tlmt_eq( 'cancel', $enrollment( $sb, $c['open_empty'] )->post_status ?? '', 'expired enrollment → cancel' );
	tlmt_check( tlmt_report_has( 'had expired in Masteriyo' ), 'expired enrollment reported' );
	tlmt_eq( 'completed', $enrollment( $sb, $c['registration'] )->post_status ?? '', 'group enrollment migrated' );
	tlmt_check( tlmt_report_has( 'Masteriyo group #987654' ), 'group enrollment reported' );

	tlmt_eq( 'guest', Helper::map()->get( Enrollments::ENTITY, $items['guest'] )->note ?? '', 'guest enrollment skipped' );
	// The seeded guest row plus the one Masteriyo makes for the guest order.
	tlmt_check( tlmt_report_has( '2 guest enrollments' ), 'guest count reported' );
	tlmt_eq( MigrationMap::STATUS_SKIPPED, Helper::map()->get( Enrollments::ENTITY, $items['deleted_user'] )->status ?? '', 'deleted user skipped' );
	tlmt_check( tlmt_report_has( 'deleted user #99999999' ), 'deleted user reported' );
	tlmt_eq( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'tutor_enrolled' AND post_author = 99999999" ), 'no enrollment for deleted user' );

	// Students.
	tlmt_eq( strtotime( '2026-02-12 18:30:00 UTC' ), (int) get_user_meta( $sa, '_is_tutor_student', true ), 'student time = earliest enrollment (Unix)' );
	tlmt_check( (int) get_user_meta( (int) $u['student_roleonly'], '_is_tutor_student', true ) > 0, 'role-only student becomes a Tutor student' );

	// Progress.
	tlmt_eq( strtotime( '2026-02-20 08:15:00 UTC' ), (int) get_user_meta( $sa, '_tutor_completed_lesson_id_' . $l['youtube'], true ), 'lesson completion time from Masteriyo' );
	tlmt_check( (bool) tutor_utils()->is_completed_lesson( $l['selfhosted'], $sa ), 'Tutor sees the lesson completed' );
	tlmt_eq( '', get_user_meta( $sa, '_tutor_completed_lesson_id_' . $l['embed'], true ), 'started lesson not completed' );
	tlmt_eq( '', get_user_meta( $sa, '_tutor_completed_lesson_id_' . $l['bunny'], true ), 'lesson from an older course run not completed' );
	tlmt_eq( strtotime( '2026-02-14 12:00:00 UTC' ), (int) get_user_meta( $sb, '_tutor_completed_lesson_id_' . $l['closed_lesson'], true ), 'student B lesson completion' );

	$done = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->comments} WHERE comment_type = 'course_completed' AND user_id = %d AND comment_post_ID = %d", $sa, $c['paid_full'] ) );
	tlmt_eq( '2026-03-05 10:00:00', $done->comment_date_gmt ?? '', 'course completion dated at Masteriyo completion (UTC)' );
	tlmt_eq( get_date_from_gmt( '2026-03-05 10:00:00' ), $done->comment_date ?? '', 'course completion site time' );
	tlmt_eq( 'TutorLMSPlugin', $done->comment_agent ?? '', 'completion comment agent' );
	tlmt_eq( 'approved', $done->comment_approved ?? '', 'completion comment approved' );
	tlmt_eq( 16, strlen( $done->comment_content ?? '' ), 'completion hash' );
	tlmt_check( (bool) tutor_utils()->is_completed_course( $c['paid_full'], $sa ), 'Tutor sees course completed' );
	tlmt_check( ! tutor_utils()->is_completed_course( $c['closed'], $sb ), 'course in progress not completed' );

	// Attempts.
	tlmt_check( null === Helper::map()->get( QuizAttempts::ENTITY, $att['a_started'] ), 'in-progress attempt not migrated' );
	tlmt_eq( 3, $after1['attempts'], 'three finished attempts migrated' );

	$quiz1 = $z['all_types'];
	$pend  = $attempt( $att['a_pending'] );
	tlmt_eq( 'review_required', $pend->attempt_status ?? '', 'pending attempt → review_required' );
	tlmt_eq( 'pending', $pend->result ?? '', 'pending result' );
	tlmt_eq( 7, (int) ( $pend->total_questions ?? 0 ), 'total questions = migrated questions' );
	tlmt_eq( 7, (int) ( $pend->total_answered_questions ?? 0 ), 'all answered' );
	tlmt_eq( get_date_from_gmt( '2026-02-22 09:00:00' ), $pend->attempt_started_at ?? '', 'attempt start in site time' );
	tlmt_eq( get_date_from_gmt( '2026-02-22 09:20:00' ), $pend->attempt_ended_at ?? '', 'attempt end in site time' );
	$a = $answer( $pend->attempt_id, $tutor_q( $q['text'], $quiz1 ) );
	tlmt_check( $a && null === $a->is_correct, 'unreviewed essay answer is_correct NULL', $a->is_correct ?? 'missing' );
	tlmt_eq( 'My essay', $a->given_answer ?? '', 'essay text kept' );
	$a = $answer( $pend->attempt_id, $tutor_q( $q['single'], $quiz1 ) );
	tlmt_eq( 1, (int) ( $a->is_correct ?? 0 ), 'single choice correct' );
	$blue = (int) $wpdb->get_var( $wpdb->prepare( "SELECT answer_id FROM {$wpdb->prefix}tutor_quiz_question_answers WHERE belongs_question_id = %d AND answer_title = 'Blue'", $tutor_q( $q['single'], $quiz1 ) ) );
	tlmt_eq( (string) $blue, $a->given_answer ?? '', 'single choice given answer = Tutor answer ID' );
	$a     = $answer( $pend->attempt_id, $tutor_q( $q['multi'], $quiz1 ) );
	$given = maybe_unserialize( $a->given_answer ?? '' );
	tlmt_eq( 2, is_array( $given ) ? count( $given ) : 0, 'multiple choice: two Tutor answer IDs' );
	tlmt_eq( 1, (int) ( $a->is_correct ?? 0 ), 'multiple choice correct' );
	$a = $answer( $pend->attempt_id, $tutor_q( $q['matching'], $quiz1 ) );
	tlmt_eq( 1, (int) ( $a->is_correct ?? 0 ), 'matching correct' );
	tlmt_eq( 2, count( (array) maybe_unserialize( $a->given_answer ?? '' ) ), 'matching: one slot per prompt' );
	$a = $answer( $pend->attempt_id, $tutor_q( $q['sortable'], $quiz1 ) );
	tlmt_eq( 3, count( (array) maybe_unserialize( $a->given_answer ?? '' ) ), 'ordering: three answer IDs' );
	tlmt_eq( 1, (int) ( $a->is_correct ?? 0 ), 'ordering correct' );

	$rev = $attempt( $att['a_reviewed'] );
	tlmt_eq( 'attempt_ended', $rev->attempt_status ?? '', 'reviewed attempt ended' );
	tlmt_eq( 1, (int) ( $rev->is_manually_reviewed ?? 0 ), 'manually reviewed' );
	tlmt_eq( 6, (int) ( $rev->total_answered_questions ?? 0 ), 'unanswered ordering question not counted' );
	$a = $answer( $rev->attempt_id, $tutor_q( $q['sortable'], $quiz1 ) );
	tlmt_check( $a && '' === $a->given_answer && 0 === (int) $a->is_correct, 'unanswered question has a row, is_correct 0' );
	$a = $answer( $rev->attempt_id, $tutor_q( $q['text'], $quiz1 ) );
	tlmt_eq( 1, (int) ( $a->is_correct ?? 0 ), 'reviewed essay correct' );
	tlmt_eq( 2.0, (float) ( $a->achieved_mark ?? 0 ), 'reviewed essay points' );
	$info = maybe_unserialize( $rev->attempt_info ?? '' );
	tlmt_eq( 'Good example', $info['question_feedback'][ $a->attempt_answer_id ] ?? '', 'review note as question feedback' );
	tlmt_eq( 0, (int) $answer( $rev->attempt_id, $tutor_q( $q['matching'], $quiz1 ) )->is_correct, 'wrong matching incorrect' );
	tlmt_eq( (float) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(achieved_mark) FROM {$wpdb->prefix}tutor_quiz_attempt_answers WHERE quiz_attempt_id = %d", $rev->attempt_id ) ), (float) $rev->earned_marks, 'earned marks = sum of answer marks' );
	tlmt_eq( $att['a_reviewed'], $info['_masteriyo_attempt_id'] ?? 0, 'source attempt ID in attempt info' );
	tlmt_check( in_array( $rev->result ?? '', array( 'pass', 'fail' ), true ), 'reviewed attempt has a result', $rev->result ?? '' );

	$old = $attempt( $att['a_old_format'] );
	$a   = $answer( $old->attempt_id, $tutor_q( $q['q2_single'], $z['percent'] ) );
	tlmt_check( '' !== ( $a->given_answer ?? '' ), 'old-format answer matched to a Tutor answer' );
	tlmt_eq( (float) $old->total_marks, (float) $old->earned_marks, 'old-format attempt graded: all correct' );
	tlmt_eq( 'pass', $old->result ?? '', 'old-format attempt passed' );

	// Wishlists.
	$wish = $seed['wishlist'];
	tlmt_check( (bool) tutor_utils()->is_wishlisted( $c['paid_full'], $sa ), 'wishlist item → Tutor wishlist' );
	tlmt_eq( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = '_tutor_course_wishlist' AND meta_value = %d", $sa, $c['registration'] ) ), 'course already in the Tutor wishlist not added twice' );
	tlmt_eq( 2, $after1['wishlist'], 'student A has two wishlist courses' );
	tlmt_eq( 'no user', Helper::map()->get( Wishlists::ENTITY, $wish['guest'] )->note ?? '', 'wishlist item without a user skipped' );
	tlmt_eq( 'mto-wishlist-item', get_post_type( $wish['a_paid'] ), 'source wishlist item kept' );

	// ---------- Run 2: nothing new ----------
	WP_CLI::log( 'Enrollments, run 2' );
	$r2 = tlmt_run_step( array( $migration, 'migrate_enrollments' ) );
	tlmt_eq( $expected_total, $r2['migrated'], 're-run: migrated unchanged' );
	tlmt_eq( $after1, $counts(), 're-run creates nothing' );

	// ---------- Re-run after clearing the map: no duplicate enrollments or completions ----------
	$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . MigrationMap::table() . " WHERE lms = 'masteriyo' AND entity = %s AND source_id IN (" . implode( ',', array_map( 'intval', $items ) ) . ')', Enrollments::ENTITY ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	tlmt_run_step( array( $migration, 'migrate_enrollments' ) );
	tlmt_eq( $after1, $counts(), 'enrollment, completion and attempt checks prevent duplicates' );
} finally {
	$tutor_opts                = get_option( 'tutor_option' );
	$tutor_opts['monetize_by'] = $old_monet;
	update_option( 'tutor_option', $tutor_opts );
}

tlmt_done();
