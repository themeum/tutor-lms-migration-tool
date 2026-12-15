<?php
/**
 * Seeds Masteriyo test data through Masteriyo's own models.
 *
 * Usage: wp eval-file tests/masteriyo/seed.php
 * Every seeded record carries the `_tlmt_seed` meta so cleanup.php can find it. IDs are saved in
 * the `tlmt_masteriyo_seed` option for test scripts.
 *
 * Dev tooling only: not shipped (tests/ is in .distignore).
 *
 * @package TutorLMSMigrationTool
 */

if ( ! function_exists( 'masteriyo' ) ) {
	WP_CLI::error( 'Masteriyo is not active.' );
}

if ( get_option( 'tlmt_masteriyo_seed' ) ) {
	WP_CLI::error( 'Seed data exists. Run tests/masteriyo/cleanup.php first.' );
}

$seed = array(
	'users'       => array(),
	'courses'     => array(),
	'sections'    => array(),
	'lessons'     => array(),
	'quizzes'     => array(),
	'questions'   => array(),
	'attachments' => array(),
	'terms'       => array(),
	'posts'       => array(),
);

/**
 * Tag a post as seeded.
 *
 * @param int $id Post ID.
 */
$tag_post = function ( $id ) {
	update_post_meta( $id, '_tlmt_seed', 1 );
	return (int) $id;
};

/**
 * Create a user.
 */
$make_user = function ( $login, $role, $extra = array() ) use ( &$seed ) {
	$id = wp_insert_user(
		array(
			'user_login' => 'tlmtseed_' . $login,
			'user_email' => 'tlmtseed_' . $login . '@example.test',
			'user_pass'  => wp_generate_password(),
			'role'       => $role,
		)
	);
	if ( is_wp_error( $id ) ) {
		WP_CLI::error( $id->get_error_message() );
	}
	update_user_meta( $id, '_tlmt_seed', 1 );
	foreach ( $extra as $k => $v ) {
		update_user_meta( $id, $k, $v );
	}
	$seed['users'][ $login ] = $id;
	return $id;
};

/**
 * Create an attachment post without a file.
 */
$make_attachment = function ( $name, $mime ) use ( &$seed, $tag_post ) {
	$id = wp_insert_attachment(
		array(
			'post_title'     => 'tlmtseed ' . $name,
			'post_mime_type' => $mime,
			'post_status'    => 'inherit',
			'guid'           => 'https://example.test/uploads/' . $name,
		)
	);
	$tag_post( $id );
	$seed['attachments'][ $name ] = $id;
	return $id;
};

// ---------- Users ----------
$photo = $make_attachment( 'avatar.jpg', 'image/jpeg' );

$approved = $make_user(
	'instructor_ok',
	'masteriyo_instructor',
	array(
		'_profile_image_id'                 => $photo,
		'_public_profile_biographical_info' => 'Teaches <strong>Masteriyo</strong> things.',
		'_public_profile_facebook_url'      => 'https://facebook.com/tlmtseed',
		'_public_profile_website_url'       => 'https://tlmtseed.example',
	)
);
$pending  = $make_user( 'instructor_pending', 'masteriyo_instructor' );
global $wpdb;
$wpdb->update( $wpdb->users, array( 'user_status' => 1000 ), array( 'ID' => $pending ) );
clean_user_cache( $pending );
$make_user( 'applicant', 'masteriyo_student', array( '_instructor_apply_status' => 'applied' ) );
$make_user( 'manager', 'masteriyo_manager' );
$make_user( 'student_a', 'masteriyo_student', array( '_public_profile_biographical_info' => 'Student A bio' ) );
$make_user( 'student_b', 'masteriyo_student' );
$make_user( 'student_roleonly', 'masteriyo_student' );

// ---------- Taxonomies ----------
$parent_cat = wp_insert_term( 'TLMT Seed Parent', 'course_cat', array( 'slug' => 'tlmt-seed-parent' ) );
$child_cat  = wp_insert_term(
	'TLMT Seed Child',
	'course_cat',
	array(
		'slug'   => 'tlmt-seed-child',
		'parent' => $parent_cat['term_id'],
	)
);
$tag        = wp_insert_term( 'TLMT Seed Tag', 'course_tag', array( 'slug' => 'tlmt-seed-tag' ) );
$beginner   = term_exists( 'beginner', 'course_difficulty' );
if ( ! $beginner ) {
	$beginner = wp_insert_term( 'Beginner', 'course_difficulty', array( 'slug' => 'beginner' ) );
	$seed['terms'][] = array( (int) $beginner['term_id'], 'course_difficulty' );
}
$custom_level = wp_insert_term( 'TLMT Seed Pro Level', 'course_difficulty', array( 'slug' => 'tlmt-seed-pro-level' ) );
$featured     = term_exists( 'featured', 'course_visibility' );
if ( ! $featured ) {
	$featured        = wp_insert_term( 'featured', 'course_visibility', array( 'slug' => 'featured' ) );
	$seed['terms'][] = array( (int) $featured['term_id'], 'course_visibility' );
}
$seed['terms'][] = array( (int) $child_cat['term_id'], 'course_cat' );
$seed['terms'][] = array( (int) $parent_cat['term_id'], 'course_cat' );
$seed['terms'][] = array( (int) $tag['term_id'], 'course_tag' );
$seed['terms'][] = array( (int) $custom_level['term_id'], 'course_difficulty' );

// ---------- Helpers for content ----------
$make_course = function ( $key, $args ) use ( &$seed, $tag_post ) {
	$course = masteriyo( 'course' );
	$course->set_name( $args['name'] );
	$course->set_status( $args['status'] ?? 'publish' );
	$course->set_author_id( $args['author'] );
	$course->set_description( $args['description'] ?? '' );
	$course->set_access_mode( $args['access_mode'] ?? 'open' );
	if ( isset( $args['regular_price'] ) ) {
		$course->set_regular_price( $args['regular_price'] );
	}
	if ( isset( $args['sale_price'] ) ) {
		$course->set_sale_price( $args['sale_price'] );
	}
	foreach ( array( 'date_on_sale_from', 'date_on_sale_to', 'enrollment_opens_on', 'enrollment_closes_on' ) as $date ) {
		if ( isset( $args[ $date ] ) ) {
			$course->{"set_$date"}( $args[ $date ] );
		}
	}
	foreach ( array( 'duration', 'highlights', 'flow', 'enrollment_limit', 'featured_video_source', 'featured_video_url', 'enable_cohort_mode' ) as $prop ) {
		if ( isset( $args[ $prop ] ) && is_callable( array( $course, "set_$prop" ) ) ) {
			$course->{"set_$prop"}( $args[ $prop ] );
		}
	}
	$course->save();
	$id = $course->get_id();
	$tag_post( $id );
	foreach ( $args['meta'] ?? array() as $k => $v ) {
		update_post_meta( $id, $k, $v );
	}
	$seed['courses'][ $key ] = $id;
	return $id;
};

$make_section = function ( $key, $course_id, $name, $order ) use ( &$seed, $tag_post ) {
	$section = masteriyo( 'section' );
	$section->set_name( $name );
	$section->set_parent_id( $course_id );
	$section->set_course_id( $course_id );
	$section->set_menu_order( $order );
	$section->set_author_id( (int) get_post_field( 'post_author', $course_id ) );
	$section->save();
	$seed['sections'][ $key ] = $tag_post( $section->get_id() );
	return $section->get_id();
};

$make_lesson = function ( $key, $section_id, $course_id, $order, $args = array() ) use ( &$seed, $tag_post ) {
	$lesson = masteriyo( 'lesson' );
	$lesson->set_name( $args['name'] ?? "Lesson $key" );
	$lesson->set_parent_id( $section_id );
	$lesson->set_course_id( $course_id );
	$lesson->set_menu_order( $order );
	$lesson->set_status( $args['status'] ?? 'publish' );
	$lesson->set_description( $args['content'] ?? "<p>Content of $key</p>" );
	$lesson->set_author_id( (int) get_post_field( 'post_author', $course_id ) );
	foreach ( array( 'video_source', 'video_source_url', 'video_playback_time', 'enable_preview', 'download_materials', 'pdf', 'audio_source', 'audio_source_url', 'audio_source_files' ) as $prop ) {
		if ( isset( $args[ $prop ] ) ) {
			$lesson->{"set_$prop"}( $args[ $prop ] );
		}
	}
	$lesson->save();
	$seed['lessons'][ $key ] = $tag_post( $lesson->get_id() );
	return $lesson->get_id();
};

$make_quiz = function ( $key, $section_id, $course_id, $order, $args = array() ) use ( &$seed, $tag_post ) {
	$quiz = masteriyo( 'quiz' );
	$quiz->set_name( $args['name'] ?? "Quiz $key" );
	$quiz->set_parent_id( $section_id );
	$quiz->set_course_id( $course_id );
	$quiz->set_menu_order( $order );
	$quiz->set_status( $args['status'] ?? 'publish' );
	$quiz->set_author_id( (int) get_post_field( 'post_author', $course_id ) );
	foreach ( array( 'full_mark', 'pass_mark', 'pass_mark_type', 'duration', 'attempts_allowed', 'randomize', 'reveal_mode', 'questions_display_per_page' ) as $prop ) {
		if ( isset( $args[ $prop ] ) ) {
			$quiz->{"set_$prop"}( $args[ $prop ] );
		}
	}
	$quiz->save();
	$seed['quizzes'][ $key ] = $tag_post( $quiz->get_id() );
	return $quiz->get_id();
};

$make_question = function ( $key, $quiz_id, $course_id, $type, $answers, $order, $args = array() ) use ( &$seed, $tag_post ) {
	$question = masteriyo( 'question.' . $type );
	$question->set_name( $args['name'] ?? "Question $key" );
	$question->set_parent_id( $quiz_id );
	$question->set_course_id( $course_id );
	// Masteriyo's REST API passes answers as objects (decoded JSON).
	$question->set_answers( json_decode( wp_json_encode( $answers ) ) );
	$question->set_points( $args['points'] ?? 1 );
	$question->set_menu_order( $order );
	$question->set_answer_required( $args['required'] ?? true );
	foreach ( array( 'description', 'positive_feedback', 'negative_feedback', 'answer_explanation' ) as $prop ) {
		if ( isset( $args[ $prop ] ) ) {
			$question->{"set_$prop"}( $args[ $prop ] );
		}
	}
	$question->save();
	$id = $question->get_id();
	if ( ! $id ) {
		WP_CLI::error( "Question $key was not saved." );
	}
	$seed['questions'][ $key ] = $tag_post( $id );
	return $id;
};

// ---------- Course 1: paid, full curriculum ----------
$now = current_time( 'timestamp' ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested

$c1 = $make_course(
	'paid_full',
	array(
		'name'                  => 'TLMT Seed Paid Course',
		'author'                => $approved,
		'description'           => "<!-- wp:paragraph --><p>Intro</p><!-- /wp:paragraph -->\n<!-- wp:masteriyo/course-price {\"x\":1} /-->\n<!-- wp:masteriyo/single-course --><div>inner</div><!-- /wp:masteriyo/single-course -->\n<p>[masteriyo_courses count=\"3\"]</p>\n[h5p id=\"7\"]",
		'access_mode'           => 'one_time',
		'regular_price'         => '100',
		'sale_price'            => '80',
		'date_on_sale_from'     => gmdate( 'Y-m-d H:i:s', $now - DAY_IN_SECONDS ),
		'date_on_sale_to'       => gmdate( 'Y-m-d H:i:s', $now + 30 * DAY_IN_SECONDS ),
		'enrollment_opens_on'   => '2026-01-01 08:00:00',
		'enrollment_closes_on'  => '2027-12-31 20:00:00',
		'duration'              => 135,
		'highlights'            => '<ul><li>First benefit</li><li>Second &amp; last</li></ul>',
		'flow'                  => 'sequential',
		'enrollment_limit'      => 20,
		'featured_video_source' => 'youtube',
		'featured_video_url'    => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
		'meta'                  => array(
			'_enrollment_expiration_enabled'  => '1',
			'_enrollment_expiration_duration' => 30,
			'_enable_cohort_mode'             => '1',
		),
	)
);
wp_set_object_terms( $c1, array( (int) $child_cat['term_id'] ), 'course_cat' );
wp_set_object_terms( $c1, array( (int) $tag['term_id'] ), 'course_tag' );
wp_set_object_terms( $c1, array( (int) ( is_array( $beginner ) ? $beginner['term_id'] : $beginner ) ), 'course_difficulty' );
wp_set_object_terms( $c1, array( (int) ( is_array( $featured ) ? $featured['term_id'] : $featured ) ), 'course_visibility' );

$s1 = $make_section( 's1', $c1, 'Section One', 0 );
$s2 = $make_section( 's2', $c1, 'Section Two', 1 );

$video = $make_attachment( 'video.mp4', 'video/mp4' );
$pdf   = $make_attachment( 'notes.pdf', 'application/pdf' );
$zip   = $make_attachment( 'files.zip', 'application/zip' );
$audio = $make_attachment( 'talk.mp3', 'audio/mpeg' );

$make_lesson( 'text_draft', $s1, $c1, 0, array( 'status' => 'draft', 'content' => '<p>Draft text</p>[masteriyo_related_courses]' ) );
$make_lesson(
	'youtube',
	$s1,
	$c1,
	1,
	array(
		'video_source'        => 'youtube',
		'video_source_url'    => 'https://www.youtube.com/watch?v=abc',
		'video_playback_time' => 3725,
		'enable_preview'      => true,
	)
);
$make_lesson(
	'selfhosted',
	$s1,
	$c1,
	2,
	array(
		'video_source'       => 'self-hosted',
		'video_source_url'   => (string) $video,
		'download_materials' => array( $zip ),
		'pdf'                => $pdf,
	)
);
$make_lesson( 'bunny', $s1, $c1, 3, array( 'video_source' => 'bunny-net', 'video_source_url' => 'https://iframe.mediadelivery.net/embed/1/abc' ) );
$make_lesson( 'audio', $s1, $c1, 4, array( 'audio_source' => 'self-hosted', 'audio_source_files' => array( $audio ) ) );

$q1 = $make_quiz(
	'all_types',
	$s1,
	$c1,
	5,
	array(
		'full_mark'      => 6,
		'pass_mark'      => 4,
		'pass_mark_type' => 'point',
		'duration'       => 15,
	)
);

$make_question( 'tf', $q1, $c1, 'true-false', array( array( 'name' => 'True', 'correct' => true ), array( 'name' => 'False', 'correct' => false ) ), 0, array( 'answer_explanation' => 'Because it is.', 'positive_feedback' => 'Well done', 'negative_feedback' => 'Try again' ) );
$make_question( 'single', $q1, $c1, 'single-choice', array( array( 'name' => 'Red', 'correct' => false ), array( 'name' => 'Blue', 'correct' => true ), array( 'name' => 'Green', 'correct' => false ) ), 1, array( 'description' => 'Pick the sky colour' ) );
$make_question( 'multi', $q1, $c1, 'multiple-choice', array( array( 'name' => 'A', 'correct' => true ), array( 'name' => 'B', 'correct' => false ), array( 'name' => 'C', 'correct' => true ), array( 'name' => 'D', 'correct' => false ) ), 2, array( 'points' => 2 ) );
$make_question( 'sortable', $q1, $c1, 'sortable', array( array( 'name' => 'First' ), array( 'name' => 'Second' ), array( 'name' => 'Third' ) ), 3 );
$make_question( 'matching', $q1, $c1, 'matching', array( array( 'prompt' => 'Cat', 'match' => 'Meow' ), array( 'prompt' => 'Dog', 'match' => 'Woof' ) ), 4 );
$make_question( 'text', $q1, $c1, 'text-answer', array(), 5, array( 'points' => 2, 'required' => false ) );
$make_question(
	'image_matching',
	$q1,
	$c1,
	'matching',
	array(
		array(
			'type'        => 'ImageToImage',
			'imagePrompt' => '1',
			'imageMatch'  => '2',
		),
	),
	6
);

// Pro-type question left from a former Pro install: stored directly.
$pro_q = wp_insert_post(
	array(
		'post_type'    => 'mto-question',
		'post_title'   => 'Question fill blanks',
		'post_status'  => 'publish',
		'post_parent'  => $q1,
		'post_content' => '[]',
		'menu_order'   => 7,
	)
);
update_post_meta( $pro_q, '_type', 'fill-in-the-blanks' );
update_post_meta( $pro_q, '_course_id', $c1 );
$seed['questions']['fill_blanks'] = $tag_post( $pro_q );

$make_lesson( 'embed', $s2, $c1, 0, array( 'video_source' => 'embed-video', 'video_source_url' => '<iframe src="https://player.example/1" onload="x()"></iframe>' ) );
$q2 = $make_quiz(
	'percent',
	$s2,
	$c1,
	1,
	array(
		'pass_mark'                  => 70,
		'pass_mark_type'             => 'percentage',
		'attempts_allowed'           => 3,
		'randomize'                  => true,
		'reveal_mode'                => true,
		'questions_display_per_page' => 1,
	)
);
$make_question( 'q2_single', $q2, $c1, 'single-choice', array( array( 'name' => 'Yes', 'correct' => true ), array( 'name' => 'No', 'correct' => false ) ), 0 );

// Question bank question shared by both quizzes through the relation table.
$bank = $make_question( 'bank', 0, $c1, 'true-false', array( array( 'name' => 'True', 'correct' => false ), array( 'name' => 'False', 'correct' => true ) ), 0, array( 'name' => 'Bank question' ) );
update_post_meta( $bank, '_is_from_bank', '1' );
$rel = $wpdb->prefix . 'masteriyo_quiz_question_rel';
$wpdb->insert( $rel, array( 'quiz_id' => $q1, 'question_id' => $bank, 'menu_order' => 0 ) ); // Same order as tf (0): Masteriyo then sorts by ID, so after tf.
$wpdb->insert( $rel, array( 'quiz_id' => $q2, 'question_id' => $bank, 'menu_order' => 5 ) );

// Google Meet session inside a section.
$meet = wp_insert_post(
	array(
		'post_type'   => 'mto-google-meet',
		'post_title'  => 'Seed meeting',
		'post_status' => 'publish',
		'post_parent' => $s2,
		'menu_order'  => 2,
	)
);
update_post_meta( $meet, '_course_id', $c1 );
$seed['posts'][] = $tag_post( $meet );

// Announcement (add-on post type, stored directly so the add-on need not be active).
$announcement = wp_insert_post(
	array(
		'post_type'    => 'mto-announcement',
		'post_title'   => 'Seed announcement',
		'post_content' => 'Hello class',
		'post_status'  => 'publish',
		'post_author'  => $approved,
		'post_date'    => '2026-03-01 10:00:00',
	)
);
update_post_meta( $announcement, '_course_id', $c1 );
$seed['posts'][] = $tag_post( $announcement );

// ---------- Course 2: open, empty ----------
$make_course(
	'open_empty',
	array(
		'name'        => 'TLMT Seed Open Course',
		'author'      => $pending,
		'access_mode' => 'open',
	)
);

// ---------- Course 3: closed and paid ----------
$c3 = $make_course(
	'closed',
	array(
		'name'          => 'TLMT Seed Closed Course',
		'author'        => $approved,
		'status'        => 'draft',
		'access_mode'   => 'close',
		'regular_price' => '50',
	)
);
wp_set_object_terms( $c3, array( (int) $custom_level['term_id'] ), 'course_difficulty' );
$s3 = $make_section( 's3', $c3, 'Only Section', 0 );
$make_lesson( 'closed_lesson', $s3, $c3, 0 );

// ---------- Course 4: leftover recurring ----------
$make_course(
	'recurring',
	array(
		'name'          => 'TLMT Seed Recurring Course',
		'author'        => $approved,
		'access_mode'   => 'recurring',
		'regular_price' => '20',
	)
);

// ---------- Course 5: need registration with an expired sale ----------
$make_course(
	'registration',
	array(
		'name'              => 'TLMT Seed Registration Course',
		'author'            => $approved,
		'access_mode'       => 'need_registration',
		'regular_price'     => '30',
		'sale_price'        => '10',
		'date_on_sale_from' => '2025-01-01 00:00:00',
		'date_on_sale_to'   => '2025-02-01 00:00:00',
	)
);

// ---------- Course 6: paid with an expired sale, and a lesson outside any section ----------
$c6 = $make_course(
	'expired_sale',
	array(
		'name'              => 'TLMT Seed Expired Sale Course',
		'author'            => $approved,
		'access_mode'       => 'one_time',
		'regular_price'     => '40',
		'sale_price'        => '25',
		'date_on_sale_from' => '2025-01-01 00:00:00',
		'date_on_sale_to'   => '2025-02-01 00:00:00',
	)
);
$orphan = wp_insert_post(
	array(
		'post_type'   => 'mto-lesson',
		'post_title'  => 'Orphan lesson',
		'post_status' => 'publish',
		'post_parent' => $c6,
	)
);
update_post_meta( $orphan, '_course_id', $c6 );
$seed['lessons']['orphan'] = $tag_post( $orphan );

update_option( 'tlmt_masteriyo_seed', $seed, false );
WP_CLI::success( 'Seeded: ' . wp_json_encode( $seed ) );
