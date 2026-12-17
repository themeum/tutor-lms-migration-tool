<?php
/**
 * Tests the Masteriyo reviews step: course reviews and Q&A.
 *
 * Usage: wp eval-file tests/masteriyo/test-reviews.php
 * Needs a fresh seed (seed.php). Migrates the seeded courses first.
 *
 * @package TutorLMSMigrationTool
 */

use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Helper;
use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Reviews;

require __DIR__ . '/bootstrap.php';

global $wpdb;

$seed = tlmt_seed();
tlmt_only_seeded_courses();
tlmt_ajax_setup();

$migration = new MasteriyoToTutorMigration();
$course    = (int) $seed['courses']['paid_full'];
$cm        = $seed['comments'];
$u         = $seed['users'];

$tutor_comment = function ( $entity, $key ) use ( $cm ) {
	$id = (int) Helper::map()->get_target( $entity, $cm[ $key ] );
	return $id ? get_comment( $id ) : null;
};
$counts        = function () use ( $wpdb, $course ) {
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_post_ID = %d AND comment_type IN ('tutor_course_rating', 'tutor_q_and_a')", $course ) );
};

$res = tlmt_ajax( 'masteriyo_migrate_all_data_to_tutor', array( 'migrate_type' => 'reviews' ) );
tlmt_eq( false, $res['success'] ?? null, 'reviews step refused before any course is migrated' );

tlmt_eq( 0, tlmt_run_step( array( $migration, 'migrate_courses' ) )['failed_total'], 'courses migrated' );

WP_CLI::log( 'Reviews, run 1' );
$r1 = tlmt_run_step( array( $migration, 'migrate_reviews' ) );
tlmt_eq( 0, $r1['failed_total'], 'no failures' );
tlmt_eq( 6, $r1['total'], 'six Masteriyo comments on migrated courses' );
tlmt_eq( 6, $r1['migrated'], 'all processed' );

// Reviews.
$r = $tutor_comment( Reviews::REVIEW_ENTITY, 'review_a' );
tlmt_eq( 'tutor_course_rating', $r->comment_type ?? '', 'review type' );
tlmt_eq( 'approved', $r->comment_approved ?? '', 'approved review' );
tlmt_eq( (int) $u['student_a'], (int) ( $r->user_id ?? 0 ), 'same reviewer' );
tlmt_eq( 'Great course', $r->comment_content ?? '', 'review text' );
tlmt_eq( '2025-05-01 12:00:00', $r->comment_date ?? '', 'review date' );
tlmt_eq( '4', get_comment_meta( $r->comment_ID, 'tutor_rating', true ), 'rating' );
tlmt_eq( 'Loved it', get_comment_meta( $r->comment_ID, Reviews::TITLE_META, true ), 'title kept' );
tlmt_eq( 'hold', $tutor_comment( Reviews::REVIEW_ENTITY, 'review_b' )->comment_approved ?? '', 'unapproved review on hold' );
tlmt_eq( null, Helper::map()->get_target( Reviews::REVIEW_ENTITY, $cm['review_reply'] ), 'review reply not migrated' );
tlmt_check( tlmt_report_has( '1 reply to a course review was not migrated' ), 'review reply reported' );
$rating = tutor_utils()->get_course_rating( $course );
tlmt_eq( 4.0, (float) $rating->rating_avg, 'course rating average from approved reviews' );
tlmt_eq( 1, (int) $rating->rating_count, 'one approved review counted' );
tlmt_eq( 'mto_course_review', get_comment( $cm['review_a'] )->comment_type ?? '', 'Masteriyo review kept' );

// Q&A.
$q = $tutor_comment( Reviews::QA_ENTITY, 'qa_question' );
tlmt_eq( 'tutor_q_and_a', $q->comment_type ?? '', 'question type' );
tlmt_eq( 0, (int) ( $q->comment_parent ?? -1 ), 'question at the top' );
$a1 = $tutor_comment( Reviews::QA_ENTITY, 'qa_answer_1' );
$a2 = $tutor_comment( Reviews::QA_ENTITY, 'qa_answer_2' );
tlmt_eq( array( (int) $q->comment_ID, (int) $q->comment_ID ), array( (int) $a1->comment_parent, (int) $a2->comment_parent ), 'answers in the question thread' );
$answers = $wpdb->get_col( $wpdb->prepare( "SELECT comment_content FROM {$wpdb->comments} WHERE comment_parent = %d AND comment_type = 'tutor_q_and_a' ORDER BY comment_date ASC, comment_ID ASC", $q->comment_ID ) );
tlmt_eq( array( 'About 3 hours.', 'Took me 4.' ), $answers, 'answers in their original order' );
tlmt_eq( (int) $u['instructor_ok'], (int) $a1->user_id, 'answer author kept' );

// Run 2.
$before = $counts();
WP_CLI::log( 'Reviews, run 2' );
tlmt_run_step( array( $migration, 'migrate_reviews' ) );
tlmt_eq( $before, $counts(), 're-run creates nothing' );

tlmt_done();
