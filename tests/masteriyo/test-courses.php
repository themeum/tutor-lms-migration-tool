<?php
/**
 * Tests the Masteriyo courses step on seeded data.
 *
 * Usage: wp eval-file tests/masteriyo/test-courses.php [native|wc]
 * Needs a fresh seed (seed.php). Converts the seeded courses in place.
 *
 * @package TutorLMSMigrationTool
 */

use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Helper;
use Themeum\TutorLMSMigrationTool\MigrationMap;

require __DIR__ . '/bootstrap.php';

global $wpdb;

$seed        = tlmt_seed();
$monetize    = ( isset( $args[0] ) && 'wc' === $args[0] ) ? 'wc' : 'tutor';
$tutor_opts  = get_option( 'tutor_option' );
$old_monet   = $tutor_opts['monetize_by'] ?? '';
$tutor_opts['monetize_by'] = $monetize;
update_option( 'tutor_option', $tutor_opts );

tlmt_only_seeded_courses();
$migration = new MasteriyoToTutorMigration();
$c         = $seed['courses'];
$users     = $seed['users'];
$lessons   = $seed['lessons'];
$quizzes   = $seed['quizzes'];

try {
	// ---------- Run 1, with one course made to fail ----------
	WP_CLI::log( "Run 1 ($monetize), recurring course forced to fail" );
	$fail_id = $c['recurring'];
	$breaker = function ( $value, $object_id, $meta_key ) use ( $fail_id ) {
		if ( (int) $object_id === $fail_id && '_duration' === $meta_key ) {
			throw new RuntimeException( 'Injected failure' );
		}
		return $value;
	};
	add_filter( 'get_post_metadata', $breaker, 10, 3 );
	$r1 = tlmt_run_step( array( $migration, 'migrate_courses' ) );
	remove_filter( 'get_post_metadata', $breaker, 10 );

	$GLOBALS['tlmt_saved_report'] = Helper::get_report(); // Run 2 starts a new report.
	tlmt_eq( 1, $r1['failed_total'], 'one course failed' );
	tlmt_eq( 'mto-course', get_post_type( $fail_id ), 'failed course stays a Masteriyo course' );
	tlmt_eq( MigrationMap::STATUS_FAILED, Helper::map()->get( 'course', $fail_id )->status ?? '', 'failed map row written' );
	tlmt_check( tlmt_report_has( 'Injected failure' ), 'failure is in the report' );
	tlmt_eq( false, $r1['has_more'], 'run ends although a course failed' );

	foreach ( array( 'paid_full', 'open_empty', 'closed', 'registration', 'expired_sale' ) as $key ) {
		tlmt_eq( 'courses', get_post_type( $c[ $key ] ), "course $key converted" );
	}

	// ---------- Run 2: the failed course is retried ----------
	WP_CLI::log( 'Run 2: retry' );
	$r2 = tlmt_run_step( array( $migration, 'migrate_courses' ) );
	tlmt_eq( 0, $r2['failed_total'], 'no failures on retry' );
	tlmt_eq( 'courses', get_post_type( $fail_id ), 'failed course migrated on retry' );
	tlmt_eq( 6, count( array_filter( $c, function ( $id ) { return 'courses' === get_post_type( $id ); } ) ), 'six seeded courses migrated' );
	tlmt_eq( 0, $r2['remaining'], 'nothing remaining' );

	// ---------- Instructors ----------
	WP_CLI::log( 'Instructors' );
	$ok = $users['instructor_ok'];
	tlmt_eq( 'approved', get_user_meta( $ok, '_tutor_instructor_status', true ), 'approved instructor' );
	tlmt_check( in_array( 'tutor_instructor', get_userdata( $ok )->roles, true ), 'approved instructor has tutor role' );
	tlmt_check( in_array( 'masteriyo_instructor', get_userdata( $ok )->roles, true ), 'Masteriyo role kept' );
	$links = array_map( 'intval', get_user_meta( $ok, '_tutor_instructor_course_id', false ) );
	tlmt_eq( count( array_unique( $links ) ), count( $links ), 'no duplicate course links' );
	tlmt_check( in_array( $c['paid_full'], $links, true ) && in_array( $c['closed'], $links, true ), 'author linked to courses', $links );
	tlmt_eq( (int) $seed['attachments']['avatar.jpg'], (int) get_user_meta( $ok, '_tutor_profile_photo', true ), 'profile photo' );
	tlmt_eq( 'Teaches <strong>Masteriyo</strong> things.', get_user_meta( $ok, '_tutor_profile_bio', true ), 'profile bio' );
	tlmt_eq( 'https://facebook.com/tlmtseed', get_user_meta( $ok, '_tutor_profile_facebook', true ), 'facebook' );
	tlmt_eq( 'https://tlmtseed.example', get_user_meta( $ok, '_tutor_profile_website', true ), 'website' );
	tlmt_eq( 'pending', get_user_meta( $users['instructor_pending'], '_tutor_instructor_status', true ), 'pending instructor stays pending' );
	tlmt_check( ! in_array( 'tutor_instructor', get_userdata( $users['instructor_pending'] )->roles, true ), 'pending instructor has no tutor role yet' );
	tlmt_eq( 'pending', get_user_meta( $users['applicant'], '_tutor_instructor_status', true ), 'applicant is pending' );
	tlmt_eq( '', get_user_meta( $users['manager'], '_tutor_instructor_status', true ), 'manager not made instructor' );
	tlmt_check( tlmt_report_has( 'tlmtseed_manager' ), 'manager reported' );

	// ---------- Taxonomies ----------
	WP_CLI::log( 'Taxonomies' );
	$cats = wp_get_object_terms( $c['paid_full'], 'course-category' );
	tlmt_eq( array( 'tlmt-seed-child' ), wp_list_pluck( $cats, 'slug' ), 'category copied' );
	$parent = get_term( $cats[0]->parent ?? 0, 'course-category' );
	tlmt_eq( 'tlmt-seed-parent', $parent->slug ?? '', 'parent category kept' );
	tlmt_eq( array( 'tlmt-seed-tag' ), wp_list_pluck( wp_get_object_terms( $c['paid_full'], 'course-tag' ), 'slug' ), 'tag copied' );
	tlmt_eq( array( 'tlmt-seed-child' ), wp_list_pluck( wp_get_object_terms( $c['paid_full'], 'course_cat' ), 'slug' ), 'Masteriyo terms kept' );

	// ---------- Course meta ----------
	WP_CLI::log( 'Course meta' );
	$p = $c['paid_full'];
	tlmt_eq( array( 'hours' => 2, 'minutes' => 15, 'seconds' => 0 ), get_post_meta( $p, '_course_duration', true ), 'duration' );
	tlmt_eq( 'beginner', get_post_meta( $p, '_tutor_course_level', true ), 'level' );
	tlmt_eq( 'all_levels', get_post_meta( $c['closed'], '_tutor_course_level', true ), 'unknown level → all levels' );
	tlmt_check( tlmt_report_has( 'TLMT Seed Pro Level' ), 'unknown level reported' );
	tlmt_eq( "First benefit\nSecond & last", get_post_meta( $p, '_tutor_course_benefits', true ), 'benefits' );
	$video = get_post_meta( $p, '_video', true );
	tlmt_eq( 'youtube', $video['source'] ?? '', 'intro video source' );
	tlmt_eq( 'yes', get_post_meta( $p, '_tutor_is_featured', true ), 'featured flag' );
	$settings = get_post_meta( $p, '_tutor_course_settings', true );
	tlmt_eq( 20, $settings['maximum_students'] ?? null, 'maximum students' );
	tlmt_eq( 30, $settings['enrollment_expiry'] ?? null, 'enrollment expiry' );
	tlmt_eq( 'yes', $settings['course_enrollment_period'] ?? '', 'enrollment period on' );
	tlmt_eq( '2026-01-01 08:00:00', $settings['enrollment_starts_at'] ?? '', 'enrollment start in site time' );
	tlmt_eq( '2027-12-31 20:00:00', $settings['enrollment_ends_at'] ?? '', 'enrollment end in site time' );
	tlmt_eq( 'unlock_sequentially', $settings['content_drip_type'] ?? '', 'sequential flow → content drip' );
	tlmt_check( tlmt_report_has( 'cohort mode' ), 'cohort mode reported' );
	$closed_settings = get_post_meta( $c['closed'], '_tutor_course_settings', true );
	tlmt_eq( 'yes', $closed_settings['pause_enrollment'] ?? '', 'closed course pauses enrollment' );

	// ---------- Pricing ----------
	WP_CLI::log( 'Pricing' );
	tlmt_eq( 'paid', get_post_meta( $p, '_tutor_course_price_type', true ), 'paid course' );
	tlmt_eq( 'free', get_post_meta( $c['open_empty'], '_tutor_course_price_type', true ), 'open course free' );
	tlmt_eq( 'yes', get_post_meta( $c['open_empty'], '_tutor_is_public_course', true ), 'open course public' );
	tlmt_eq( 'free', get_post_meta( $c['registration'], '_tutor_course_price_type', true ), 'need-registration course free' );
	tlmt_eq( '', get_post_meta( $c['registration'], '_tutor_is_public_course', true ), 'need-registration course not public' );
	tlmt_eq( 'paid', get_post_meta( $c['recurring'], '_tutor_course_price_type', true ), 'recurring → paid' );
	tlmt_check( tlmt_report_has( 'subscription' ), 'recurring reported' );
	tlmt_check( tlmt_report_has( 'outside its sale dates' ), 'expired sale reported' );
	if ( 'tutor' === $monetize ) {
		tlmt_eq( 100, (float) get_post_meta( $p, 'tutor_course_price', true ), 'regular price' );
		tlmt_eq( 80, (float) get_post_meta( $p, 'tutor_course_sale_price', true ), 'active sale price' );
		tlmt_eq( 40, (float) get_post_meta( $c['expired_sale'], 'tutor_course_price', true ), 'expired-sale course price' );
		tlmt_eq( '', get_post_meta( $c['expired_sale'], 'tutor_course_sale_price', true ), 'expired sale not migrated' );
		tlmt_eq( 50, (float) get_post_meta( $c['closed'], 'tutor_course_price', true ), 'closed course price' );
	} else {
		$product_id = (int) get_post_meta( $p, '_tutor_course_product_id', true );
		tlmt_check( $product_id > 0 && 'product' === get_post_type( $product_id ), 'WooCommerce product linked' );
		tlmt_eq( 'yes', get_post_meta( $product_id, '_tutor_product', true ), 'product marked for Tutor' );
		$product = wc_get_product( $product_id );
		tlmt_eq( '100', $product ? $product->get_regular_price() : '', 'product regular price' );
		tlmt_eq( '80', $product ? $product->get_sale_price() : '', 'product sale price' );
		tlmt_eq( 0, (int) get_post_meta( $c['open_empty'], '_tutor_course_product_id', true ), 'no product for free course' );
	}

	// ---------- Curriculum ----------
	WP_CLI::log( 'Curriculum' );
	$topics = get_posts(
		array(
			'post_type'   => 'topics',
			'post_parent' => $p,
			'orderby'     => 'menu_order',
			'order'       => 'ASC',
			'post_status' => 'any',
		)
	);
	tlmt_eq( array( $seed['sections']['s1'], $seed['sections']['s2'] ), wp_list_pluck( $topics, 'ID' ), 'sections became topics in order' );
	tlmt_eq( 'lesson', get_post_type( $lessons['youtube'] ), 'lesson converted' );
	tlmt_eq( 'draft', get_post_status( $lessons['text_draft'] ), 'draft lesson stays draft' );
	tlmt_eq( $seed['sections']['s1'], (int) get_post_field( 'post_parent', $lessons['youtube'] ), 'lesson in its topic' );
	tlmt_eq( 1, (int) get_post_field( 'menu_order', $lessons['youtube'] ), 'lesson order kept' );
	tlmt_eq( $p, (int) get_post_meta( $lessons['youtube'], '_tutor_course_id_for_lesson', true ), 'lesson course meta' );
	tlmt_eq( 'tutor_quiz', get_post_type( $quizzes['all_types'] ), 'quiz converted' );
	tlmt_eq( 5, (int) get_post_field( 'menu_order', $quizzes['all_types'] ), 'quiz order kept' );
	tlmt_eq( 'mto-google-meet', get_post_type( $seed['posts'][0] ), 'Google Meet item left alone' );
	tlmt_check( tlmt_report_has( 'Google Meet session' ), 'Google Meet reported' );
	$default_topic = get_posts(
		array(
			'post_type'   => 'topics',
			'post_parent' => $c['expired_sale'],
			'post_status' => 'any',
		)
	);
	tlmt_eq( 1, count( $default_topic ), 'default topic for orphan lesson' );
	tlmt_eq( $default_topic[0]->ID ?? 0, (int) get_post_field( 'post_parent', $lessons['orphan'] ), 'orphan lesson in default topic' );
	tlmt_eq( 0, count( get_posts( array( 'post_type' => 'topics', 'post_parent' => $c['open_empty'], 'post_status' => 'any' ) ) ), 'empty course has no topics' );
	tlmt_eq( 'draft', get_post_status( $c['closed'] ), 'draft course stays draft' );

	// Content clean-up.
	$content = get_post_field( 'post_content', $p );
	tlmt_check( false === strpos( $content, 'masteriyo' ), 'Masteriyo blocks and shortcodes removed', $content );
	tlmt_check( false !== strpos( $content, '[h5p id="7"]' ) && false !== strpos( $content, '<p>Intro</p>' ), 'H5P and other content kept', $content );
	tlmt_check( false === strpos( get_post_field( 'post_content', $lessons['text_draft'] ), 'masteriyo' ), 'lesson shortcode removed' );

	// ---------- Lessons ----------
	WP_CLI::log( 'Lessons' );
	$yt = get_post_meta( $lessons['youtube'], '_video', true );
	tlmt_eq( 'youtube', $yt['source'] ?? '', 'YouTube lesson' );
	tlmt_eq( array( 'hours' => 1, 'minutes' => 2, 'seconds' => 5 ), $yt['runtime'] ?? null, 'playback time' );
	tlmt_eq( 1, (int) get_post_meta( $lessons['youtube'], '_is_preview', true ), 'preview flag' );
	$sh = get_post_meta( $lessons['selfhosted'], '_video', true );
	tlmt_eq( 'html5', $sh['source'] ?? '', 'self-hosted → html5' );
	tlmt_eq( $seed['attachments']['video.mp4'], (int) ( $sh['source_video_id'] ?? 0 ), 'video attachment' );
	tlmt_eq(
		array( $seed['attachments']['files.zip'], $seed['attachments']['notes.pdf'] ),
		get_post_meta( $lessons['selfhosted'], '_tutor_attachments', true ),
		'download materials and PDF as attachments'
	);
	tlmt_eq( '', get_post_meta( $lessons['text_draft'], '_video', true ), 'text lesson has no video' );
	tlmt_eq( '', get_post_meta( $lessons['bunny'], '_video', true ), 'Bunny.net lesson without integration has no video' );
	tlmt_check( tlmt_report_has( 'Bunny.net' ), 'Bunny.net reported' );
	tlmt_eq( array( $seed['attachments']['talk.mp3'] ), get_post_meta( $lessons['audio'], '_tutor_attachments', true ), 'audio as attachment' );
	$em = get_post_meta( $lessons['embed'], '_video', true );
	tlmt_eq( 'embedded', $em['source'] ?? '', 'embed lesson' );
	tlmt_check( false === strpos( $em['source_embedded'] ?? '', 'onload' ), 'embed code sanitized', $em['source_embedded'] ?? '' );

	// ---------- Quizzes ----------
	WP_CLI::log( 'Quizzes' );
	$opt = get_post_meta( $quizzes['all_types'], 'tutor_quiz_option', true );
	tlmt_eq( 67, $opt['passing_grade'] ?? null, '4 of 6 points → 67%' );
	tlmt_eq( array( 'time_type' => 'minutes', 'time_value' => 15 ), $opt['time_limit'] ?? null, 'time limit' );
	tlmt_eq( '1', $opt['limit_attempts_allowed'] ?? null, 'retries allowed' );
	tlmt_eq( 0, $opt['attempts_allowed'] ?? null, 'unlimited attempts' );
	tlmt_eq( 'sorting', $opt['questions_order'] ?? '', 'question order kept' );
	$opt2 = get_post_meta( $quizzes['percent'], 'tutor_quiz_option', true );
	tlmt_eq( 70, $opt2['passing_grade'] ?? null, 'percentage pass mark' );
	tlmt_eq( 3, $opt2['attempts_allowed'] ?? null, 'attempt limit' );
	tlmt_eq( 'rand', $opt2['questions_order'] ?? '', 'randomized' );
	tlmt_eq( '1', $opt2['enable_answer_reveal'] ?? '', 'answer reveal' );
	tlmt_eq( 'single_question', $opt2['question_layout_view'] ?? '', 'one question per page' );
	if ( class_exists( '\TUTOR\Quiz' ) && method_exists( '\TUTOR\Quiz', 'can_retry_quiz' ) ) {
		tlmt_check( \TUTOR\Quiz::can_retry_quiz( $opt['limit_attempts_allowed'], (int) $opt['attempts_allowed'], 50 ), 'Tutor lets a student retry an unlimited quiz' );
	}

	$questions = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}tutor_quiz_questions WHERE quiz_id = %d ORDER BY question_order", $quizzes['all_types'] ) );
	tlmt_eq(
		array( 'Question tf', 'Bank question', 'Question single', 'Question multi', 'Question sortable', 'Question matching', 'Question text' ),
		wp_list_pluck( $questions, 'question_title' ),
		'questions in quiz order, bank question in its place, unsupported skipped'
	);
	tlmt_eq(
		array( 'true_false', 'true_false', 'single_choice', 'multiple_choice', 'ordering', 'matching', 'open_ended' ),
		wp_list_pluck( $questions, 'question_type' ),
		'question types'
	);
	tlmt_check( tlmt_report_has( 'image-to-image' ), 'image matching reported' );
	tlmt_check( tlmt_report_has( 'fill-in-the-blanks' ), 'Pro question type reported' );

	$by_title = array();
	foreach ( $questions as $q ) {
		$by_title[ $q->question_title ] = $q;
	}
	$answers = function ( $title ) use ( $wpdb, $by_title ) {
		return $wpdb->get_results( $wpdb->prepare( "SELECT answer_title, is_correct, answer_two_gap_match, answer_order FROM {$wpdb->prefix}tutor_quiz_question_answers WHERE belongs_question_id = %d ORDER BY answer_order", $by_title[ $title ]->question_id ), ARRAY_A );
	};
	$multi = $answers( 'Question multi' );
	tlmt_eq( array( 'A', 'B', 'C', 'D' ), wp_list_pluck( $multi, 'answer_title' ), 'multiple choice answers in order' );
	tlmt_eq( array( '1', '0', '1', '0' ), wp_list_pluck( $multi, 'is_correct' ), 'two correct answers' );
	tlmt_eq( 2, (float) $by_title['Question multi']->question_mark, 'points' );
	$ms = maybe_unserialize( $by_title['Question multi']->question_settings );
	tlmt_eq( '1', $ms['has_multiple_correct_answer'] ?? '', 'multiple correct flag' );
	tlmt_eq( array( 'First', 'Second', 'Third' ), wp_list_pluck( $answers( 'Question sortable' ), 'answer_title' ), 'ordering items in correct order' );
	$match = $answers( 'Question matching' );
	tlmt_eq( array( 'Cat', 'Dog' ), wp_list_pluck( $match, 'answer_title' ), 'matching prompts' );
	tlmt_eq( array( 'Meow', 'Woof' ), wp_list_pluck( $match, 'answer_two_gap_match' ), 'matching matches' );
	tlmt_eq( 0, count( $answers( 'Question text' ) ), 'open ended has no answers' );
	$ts = maybe_unserialize( $by_title['Question text']->question_settings );
	tlmt_eq( '0', $ts['answer_required'] ?? '', 'answer not required' );
	tlmt_eq( 'Pick the sky colour', $by_title['Question single']->question_description, 'description' );
	$expl = $by_title['Question tf']->answer_explanation;
	tlmt_check( false !== strpos( $expl, 'Because it is.' ) && false !== strpos( $expl, 'Well done' ) && false !== strpos( $expl, 'Try again' ), 'explanation and feedback kept', $expl );

	$q2_titles = $wpdb->get_col( $wpdb->prepare( "SELECT question_title FROM {$wpdb->prefix}tutor_quiz_questions WHERE quiz_id = %d ORDER BY question_order", $quizzes['percent'] ) );
	tlmt_eq( array( 'Question q2_single', 'Bank question' ), $q2_titles, 'bank question copied into the second quiz in its order' );

	// ---------- Announcements ----------
	$ann = $seed['posts'][1];
	tlmt_eq( 'tutor_announcements', get_post_type( $ann ), 'announcement converted' );
	tlmt_eq( $p, (int) get_post_field( 'post_parent', $ann ), 'announcement on its course' );
	tlmt_eq( '2026-03-01 10:00:00', get_post_field( 'post_date', $ann ), 'announcement date kept' );

	// ---------- Run 3: nothing changes ----------
	WP_CLI::log( 'Run 3: idempotency' );
	$snapshot = function () use ( $wpdb, $p ) {
		return array(
			'questions' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tutor_quiz_questions" ),
			'answers'   => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tutor_quiz_question_answers" ),
			'topics'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'topics'" ),
			'terms'     => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE taxonomy IN ('course-category', 'course-tag')" ),
			'products'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product'" ),
			'links'     => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key = '_tutor_instructor_course_id'" ),
			'map'       => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tlmt_migration_map" ),
		);
	};
	$before = $snapshot();
	tlmt_run_step( array( $migration, 'migrate_courses' ) );
	tlmt_eq( $before, $snapshot(), 'third run creates nothing' );
} finally {
	$tutor_opts                = get_option( 'tutor_option' );
	$tutor_opts['monetize_by'] = $old_monet;
	update_option( 'tutor_option', $tutor_opts );
}

tlmt_done();
