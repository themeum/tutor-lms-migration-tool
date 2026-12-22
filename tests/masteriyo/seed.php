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
	$beginner        = wp_insert_term( 'Beginner', 'course_difficulty', array( 'slug' => 'beginner' ) );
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

$make_lesson(
	'text_draft',
	$s1,
	$c1,
	0,
	array(
		'status'  => 'draft',
		'content' => '<p>Draft text</p>[masteriyo_related_courses]',
	)
);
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
$make_lesson(
	'bunny',
	$s1,
	$c1,
	3,
	array(
		'video_source'     => 'bunny-net',
		'video_source_url' => 'https://iframe.mediadelivery.net/embed/1/abc',
	)
);
$make_lesson(
	'audio',
	$s1,
	$c1,
	4,
	array(
		'audio_source'       => 'self-hosted',
		'audio_source_files' => array( $audio ),
	)
);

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

$make_question(
	'tf',
	$q1,
	$c1,
	'true-false',
	array(
		array(
			'name'    => 'True',
			'correct' => true,
		),
		array(
			'name'    => 'False',
			'correct' => false,
		),
	),
	0,
	array(
		'answer_explanation' => 'Because it is.',
		'positive_feedback'  => 'Well done',
		'negative_feedback'  => 'Try again',
	)
);
$make_question(
	'single',
	$q1,
	$c1,
	'single-choice',
	array(
		array(
			'name'    => 'Red',
			'correct' => false,
		),
		array(
			'name'    => 'Blue',
			'correct' => true,
		),
		array(
			'name'    => 'Green',
			'correct' => false,
		),
	),
	1,
	array( 'description' => 'Pick the sky colour' )
);
$make_question(
	'multi',
	$q1,
	$c1,
	'multiple-choice',
	array(
		array(
			'name'    => 'A',
			'correct' => true,
		),
		array(
			'name'    => 'B',
			'correct' => false,
		),
		array(
			'name'    => 'C',
			'correct' => true,
		),
		array(
			'name'    => 'D',
			'correct' => false,
		),
	),
	2,
	array( 'points' => 2 )
);
$make_question( 'sortable', $q1, $c1, 'sortable', array( array( 'name' => 'First' ), array( 'name' => 'Second' ), array( 'name' => 'Third' ) ), 3 );
$make_question(
	'matching',
	$q1,
	$c1,
	'matching',
	array(
		array(
			'prompt' => 'Cat',
			'match'  => 'Meow',
		),
		array(
			'prompt' => 'Dog',
			'match'  => 'Woof',
		),
	),
	4
);
$make_question(
	'text',
	$q1,
	$c1,
	'text-answer',
	array(),
	5,
	array(
		'points'   => 2,
		'required' => false,
	)
);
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

$make_lesson(
	'embed',
	$s2,
	$c1,
	0,
	array(
		'video_source'     => 'embed-video',
		'video_source_url' => '<iframe src="https://player.example/1" onload="x()"></iframe>',
	)
);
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
$make_question(
	'q2_single',
	$q2,
	$c1,
	'single-choice',
	array(
		array(
			'name'    => 'Yes',
			'correct' => true,
		),
		array(
			'name'    => 'No',
			'correct' => false,
		),
	),
	0
);

// Question bank question shared by both quizzes through the relation table.
$bank = $make_question(
	'bank',
	0,
	$c1,
	'true-false',
	array(
		array(
			'name'    => 'True',
			'correct' => false,
		),
		array(
			'name'    => 'False',
			'correct' => true,
		),
	),
	0,
	array( 'name' => 'Bank question' )
);
update_post_meta( $bank, '_is_from_bank', '1' );
$rel = $wpdb->prefix . 'masteriyo_quiz_question_rel';
$wpdb->insert(
	$rel,
	array(
		'quiz_id'     => $q1,
		'question_id' => $bank,
		'menu_order'  => 0,
	)
); // Same order as tf (0): Masteriyo then sorts by ID, so after tf.
$wpdb->insert(
	$rel,
	array(
		'quiz_id'     => $q2,
		'question_id' => $bank,
		'menu_order'  => 5,
	)
);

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
$c6     = $make_course(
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

// ---------- Learner data ----------
$items_table        = $wpdb->prefix . 'masteriyo_user_items';
$act_table          = $wpdb->prefix . 'masteriyo_user_activities';
$att_table          = $wpdb->prefix . 'masteriyo_quiz_attempts';
$seed['user_items'] = array();
$seed['attempts']   = array();

$enroll = function ( $key, $user_id, $course_id, $status, $start, $end = null, $meta = array() ) use ( &$seed, $wpdb, $items_table ) {
	$wpdb->insert(
		$items_table,
		array(
			'user_id'       => (string) $user_id,
			'item_id'       => $course_id,
			'item_type'     => 'user_course',
			'status'        => $status,
			'parent_id'     => 0,
			'date_start'    => $start,
			'date_modified' => $start,
			'date_end'      => $end,
		)
	);
	$id = (int) $wpdb->insert_id;
	foreach ( $meta as $k => $v ) {
		add_metadata( 'user_item', $id, $k, $v );
	}
	$seed['user_items'][ $key ] = $id;
	return $id;
};

$activity = function ( $user_id, $item_id, $type, $status, $parent, $completed_at = null ) use ( $wpdb, $act_table ) {
	$wpdb->insert(
		$act_table,
		array(
			'user_id'         => $user_id,
			'item_id'         => $item_id,
			'activity_type'   => $type,
			'activity_status' => $status,
			'parent_id'       => $parent,
			'created_at'      => '2026-02-10 05:00:00',
			'modified_at'     => $completed_at ? $completed_at : '2026-02-11 05:00:00',
			'completed_at'    => $completed_at,
		)
	);
	return (int) $wpdb->insert_id;
};

$sa = $seed['users']['student_a'];
$sb = $seed['users']['student_b'];
$L  = $seed['lessons'];
$Q  = $seed['questions'];

// Course 1 expires enrollments after 30 days, and Masteriyo's background job revokes older ones,
// so this active enrollment starts a few days before the seed runs.
$seed['dates']['a_paid'] = gmdate( 'Y-m-d 04:00:00', time() - 5 * DAY_IN_SECONDS );
$enroll( 'a_paid', $sa, $c1, 'active', $seed['dates']['a_paid'] );
$enroll( 'a_closed_manual', $sa, $c3, 'active', '2026-02-12 18:30:00', null, array( '_source' => 'manual' ) );
$enroll( 'b_closed_inactive', $sb, $c3, 'inactive', '2026-02-13 00:00:00' );
$enroll( 'b_open_expired', $sb, $seed['courses']['open_empty'], 'active', '2025-01-01 00:00:00', '2025-06-01 00:00:00' );
$enroll( 'b_registration_group', $sb, $seed['courses']['registration'], 'active', '2026-03-01 00:00:00', null, array( '_group_id' => 987654 ) );
$enroll( 'guest', 'a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6', $seed['courses']['open_empty'], 'active', '2026-03-01 00:00:00' );
$enroll( 'deleted_user', 99999999, $seed['courses']['open_empty'], 'active', '2026-03-01 00:00:00' );

// Student A: an older run of the course (retake) and the current, completed run.
$old_run = $activity( $sa, $c1, 'course_progress', 'progress', 0 );
$activity( $sa, $L['bunny'], 'lesson', 'completed', $old_run, '2026-02-10 06:00:00' );
$run = $activity( $sa, $c1, 'course_progress', 'completed', 0, '2026-03-05 10:00:00' );
$activity( $sa, $L['youtube'], 'lesson', 'completed', $run, '2026-02-20 08:15:00' );
$activity( $sa, $L['selfhosted'], 'lesson', 'completed', $run, '2026-02-21 09:00:00' );
$activity( $sa, $L['embed'], 'lesson', 'started', $run );
$activity( $sa, $seed['quizzes']['all_types'], 'quiz', 'completed', $run, '2026-02-22 10:00:00' );

// Student B: progress in the closed course, not complete.
$b_run = $activity( $sb, $c3, 'course_progress', 'progress', 0 );
$activity( $sb, $L['closed_lesson'], 'lesson', 'completed', $b_run, '2026-02-14 12:00:00' );

// Quiz attempts graded by Masteriyo's own code.
$controller = new \Masteriyo\RestApi\Controllers\Version1\QuizesController();
$grade      = new ReflectionMethod( $controller, 'grade_quiz' );
$grade->setAccessible( true );

$attempt = function ( $key, $user_id, $quiz_id, $course_id, $answers, $status, $started, $ended, $review = array() ) use ( &$seed, $wpdb, $att_table, $grade, $controller ) {
	$graded = $grade->invoke( $controller, $quiz_id, $answers );
	if ( is_wp_error( $graded ) ) {
		WP_CLI::error( $graded->get_error_message() );
	}
	$stored = $graded['answers'];
	foreach ( $review as $qid => $r ) {
		$stored[ $qid ] = array_merge( $stored[ $qid ], $r, array( 'is_reviewed' => true ) );
	}
	$wpdb->insert(
		$att_table,
		array(
			'course_id'                => $course_id,
			'quiz_id'                  => $quiz_id,
			'user_id'                  => $user_id,
			'total_questions'          => $graded['total_questions'],
			'total_answered_questions' => $graded['total_answered_questions'],
			'total_marks'              => $graded['total_marks'],
			'total_attempts'           => 1,
			'total_correct_answers'    => $graded['total_correct_answers'],
			'total_incorrect_answers'  => $graded['total_incorrect_answers'],
			'earned_marks'             => $graded['earned_marks'],
			'answers'                  => maybe_serialize( $stored ),
			'attempt_status'           => $status,
			'attempt_started_at'       => $started,
			'attempt_ended_at'         => $ended,
		)
	);
	$seed['attempts'][ $key ] = (int) $wpdb->insert_id;
};

$full_answers = array(
	$Q['tf']       => 'True',
	$Q['bank']     => 'True',
	$Q['single']   => 'Blue',
	$Q['multi']    => array( 'A', 'C' ),
	$Q['sortable'] => array( // Masteriyo's quiz page sends sortable answers as objects with a name.
		array( 'name' => 'First' ),
		array( 'name' => 'Second' ),
		array( 'name' => 'Third' ),
	),
	$Q['matching'] => array(
		array(
			'prompt' => 'Cat',
			'match'  => 'Meow',
		),
		array(
			'prompt' => 'Dog',
			'match'  => 'Woof',
		),
	),
	$Q['text']     => 'My essay',
);
$attempt( 'a_pending', $sa, $q1, $c1, $full_answers, 'attempt_pending', '2026-02-22 09:00:00', '2026-02-22 09:20:00' );

$second                   = $full_answers;
$second[ $Q['multi'] ]    = array( 'A', 'B' );
$second[ $Q['matching'] ] = array(
	array(
		'prompt' => 'Cat',
		'match'  => 'Woof',
	),
	array(
		'prompt' => 'Dog',
		'match'  => 'Meow',
	),
);
unset( $second[ $Q['sortable'] ] );
$attempt(
	'a_reviewed',
	$sa,
	$q1,
	$c1,
	$second,
	'attempt_ended',
	'2026-02-23 09:00:00',
	'2026-02-23 09:30:00',
	array(
		$Q['text'] => array(
			'points' => 2,
			'note'   => 'Good example',
		),
	)
);

// An in-progress attempt: not migrated.
$wpdb->insert(
	$att_table,
	array(
		'course_id'          => $c1,
		'quiz_id'            => $q1,
		'user_id'            => $sa,
		'total_questions'    => 0,
		'answers'            => '',
		'attempt_status'     => 'attempt_started',
		'attempt_started_at' => '2026-02-24 09:00:00',
	)
);
$seed['attempts']['a_started'] = (int) $wpdb->insert_id;

// Old-format attempt (answers only) on the percentage quiz.
$wpdb->insert(
	$att_table,
	array(
		'course_id'          => $c1,
		'quiz_id'            => $q2,
		'user_id'            => $sa,
		'total_questions'    => 2,
		'total_marks'        => 2,
		'earned_marks'       => 2,
		'answers'            => maybe_serialize(
			array(
				$Q['q2_single'] => 'Yes',
				$Q['bank']      => 'False',
			)
		),
		'attempt_status'     => 'attempt_ended',
		'attempt_started_at' => '2026-02-25 09:00:00',
		'attempt_ended_at'   => '2026-02-25 09:05:00',
	)
);
$seed['attempts']['a_old_format'] = (int) $wpdb->insert_id;

// Wishlists (the Masteriyo wishlist add-on may be off: plain posts, as its repository writes them).
$seed['wishlist'] = array();
foreach ( array(
	'a_paid'         => array( $sa, $c1 ),
	'a_registration' => array( $sa, $seed['courses']['registration'] ),
	'guest'          => array( 0, $c1 ),
) as $key => $pair ) {
	$id = wp_insert_post(
		array(
			'post_type'   => 'mto-wishlist-item',
			'post_status' => 'publish',
			'post_title'  => 'Wishlist item',
			'post_author' => $pair[0],
			'post_parent' => $pair[1],
		)
	);
	update_post_meta( $id, '_tlmt_seed', 1 );
	$seed['wishlist'][ $key ] = $id;
}
// Already in student A's Tutor wishlist: must not be added twice.
add_user_meta( $sa, '_tutor_course_wishlist', $seed['courses']['registration'] );

update_option( 'tlmt_masteriyo_seed', $seed, false );

// ---------- Sales ----------
$buyer          = $make_user(
	'buyer',
	'masteriyo_student',
	array(
		'_billing_first_name' => 'Bea',
		'_billing_last_name'  => 'Buyer',
		'_billing_email'      => 'bea@example.test',
		'_billing_phone'      => '555-0100',
		'_billing_address_1'  => '1 Main St',
		'_billing_city'       => 'Springfield',
		'_billing_state'      => 'IL',
		'_billing_postcode'   => '62701',
		'_billing_country'    => 'US',
	)
);
$buyer2         = $make_user( 'buyer2', 'masteriyo_student' );
$seed['orders'] = array();

$make_order = function ( $key, $customer, $lines, $status, $total, $args = array() ) use ( &$seed ) {
	$order = masteriyo( 'order' );
	$order->set_customer_id( $customer );
	$order->set_status( 'pending' );
	$order->set_currency( $args['currency'] ?? 'USD' );
	$order->set_total( $total );
	$order->set_payment_method( $args['method'] ?? 'paypal' );
	$order->set_payment_method_title( $args['method_title'] ?? '' );
	$order->set_transaction_id( $args['transaction_id'] ?? '' );
	$order->set_discount_total( $args['discount'] ?? 0 );
	$order->set_tax_total( $args['tax'] ?? 0 );
	$order->set_date_created( $args['date'] ?? '2025-02-14 10:00:00' );
	$order->set_customer_note( $args['note'] ?? '' );
	if ( isset( $args['conversion_total'] ) ) {
		$order->set_conversion_total( $args['conversion_total'] );
	}
	if ( isset( $args['base_currency'] ) ) {
		$order->set_base_currency( $args['base_currency'] );
	}
	foreach ( $args['billing'] ?? array() as $field => $value ) {
		$order->{'set_billing_' . $field}( $value );
	}
	$order->save();
	update_post_meta( $order->get_id(), '_tlmt_seed', 1 );
	$seed['orders'][ $key ] = $order->get_id();
	update_option( 'tlmt_masteriyo_seed', $seed, false );
	foreach ( $lines as $line ) {
		$item = masteriyo( 'order-item.course' );
		$item->set_course_id( $line[0] );
		$item->set_name( get_the_title( $line[0] ) ? get_the_title( $line[0] ) : 'Deleted course' );
		$item->set_quantity( 1 );
		$item->set_subtotal( $line[1] );
		$item->set_total( $line[2] ?? $line[1] );
		$order->add_item( $item );
	}
	$order->save();
	if ( 'pending' !== $status ) {
		$order = masteriyo_get_order( $order->get_id() );
		$order->update_status( $status );
		$order = masteriyo_get_order( $order->get_id() );
		if ( $order->get_status() !== $status ) {
			WP_CLI::error( "Order $key stayed " . $order->get_status() );
		}
		// Masteriyo stamps the paid/completed time with "now": use the order date.
		if ( $order->get_date_paid( 'edit' ) ) {
			$order->set_date_paid( strtotime( ( $args['date'] ?? '2025-02-14 10:00:00' ) . ' UTC' ) + 300 );
		}
		if ( $order->get_date_completed( 'edit' ) ) {
			$order->set_date_completed( strtotime( ( $args['date'] ?? '2025-02-14 10:00:00' ) . ' UTC' ) + 300 );
		}
		$order->save();
	}
	foreach ( $args['notes'] ?? array() as $note ) {
		$order->add_order_note( $note );
	}
	// Masteriyo keeps only methods of enabled gateways; a site that had the gateway stored the key.
	if ( '' === (string) get_post_meta( $order->get_id(), '_payment_method', true ) ) {
		update_post_meta( $order->get_id(), '_payment_method', $args['method'] ?? 'paypal' );
	}
	update_post_meta( $order->get_id(), '_tlmt_seed', 1 );
	$seed['orders'][ $key ] = $order->get_id();
	update_option( 'tlmt_masteriyo_seed', $seed, false ); // Keep IDs if a later step fails.
	return $order->get_id();
};

$cp   = $c1;                                  // 100, sale 80.
$cc   = $seed['courses']['closed'];           // 50.
$cr   = $seed['courses']['registration'];     // 30.
$ce   = $seed['courses']['expired_sale'];     // 40.
$bill = array(
	'first_name' => 'Bea',
	'last_name'  => 'Buyer',
	'email'      => 'bea@example.test',
	'address_1'  => '1 Main St',
	'city'       => 'Springfield',
	'postcode'   => '62701',
	'country'    => 'US',
);

$make_order(
	'completed',
	$buyer,
	array( array( $cp, 80 ) ),
	'completed',
	80,
	array(
		'transaction_id' => 'TXN-1',
		'billing'        => $bill,
		'notes'          => array( 'Payment received.' ),
	)
);
$make_order( 'raised', $buyer, array( array( $ce, 25 ) ), 'completed', 25, array( 'date' => '2025-03-01 08:00:00' ) );
$make_order(
	'discount_tax',
	$buyer2,
	array( array( $cc, 50, 40 ) ),
	'completed',
	44,
	array(
		'discount' => 10,
		'tax'      => 4,
		'method'   => 'stripe',
	)
);
$make_order( 'refunded', $buyer2, array( array( $cr, 30 ) ), 'refunded', 30, array( 'method' => 'stripe' ) );
$make_order( 'pending', $buyer2, array( array( $ce, 40 ) ), 'pending', 40, array( 'method' => 'offline' ) );
$make_order( 'on_hold', $buyer2, array( array( $ce, 40 ) ), 'on-hold', 40, array( 'method' => 'offline' ) );
$make_order( 'cancelled', $buyer2, array( array( $ce, 40 ) ), 'cancelled', 40 );
$make_order(
	'failed',
	$buyer2,
	array( array( $ce, 40 ) ),
	'failed',
	40,
	array(
		'method'       => 'razorpay',
		'method_title' => 'Razorpay India',
	)
);
// On a course nobody is enrolled in: Masteriyo's guest-order enrollment lookup drops the empty user filter
// and takes over the first enrollment it finds on the course.
$make_order(
	'guest',
	0,
	array( array( $seed['courses']['recurring'], 20 ) ),
	'completed',
	20,
	array(
		'method'  => 'mollie',
		'billing' => array( 'email' => 'guest@example.test' ),
	)
);
$make_order(
	'foreign',
	$buyer2,
	array( array( $cc, 45 ) ),
	'completed',
	45,
	array(
		'currency'      => 'EUR',
		'base_currency' => 'USD',
	)
);
$make_order(
	'foreign_conv',
	$buyer2,
	array( array( $cr, 28 ) ),
	'completed',
	28,
	array(
		'currency'         => 'EUR',
		'base_currency'    => 'USD',
		'conversion_total' => 30,
	)
);
// A course deleted after it was sold.
$gone = $make_course(
	'deleted_after_sale',
	array(
		'name'          => 'TLMT Seed Deleted Course',
		'author'        => $seed['users']['instructor_ok'],
		'access_mode'   => 'one_time',
		'regular_price' => '15',
	)
);
$make_order( 'no_course', $buyer2, array( array( $gone, 15 ) ), 'completed', 15, array( 'method' => 'lemon-squeezy' ) );
wp_delete_post( $gone, true );
unset( $seed['courses']['deleted_after_sale'] );
$make_order( 'two_courses', $buyer, array( array( $cc, 50 ), array( $cr, 30 ) ), 'completed', 80 );

/**
 * Set a post's status without status-change hooks: Masteriyo handles "completed"/"refunded" transitions
 * of any post as order changes and, finding no order, rewrites the first enrollment in its table.
 *
 * @param int    $id     Post ID.
 * @param string $status Status.
 */
function tlmt_seed_set_status( $id, $status ) {
	global $wpdb;
	$wpdb->update( $wpdb->posts, array( 'post_status' => $status ), array( 'ID' => $id ) );
	clean_post_cache( $id );
}

// Earnings and withdrawals, as the revenue-sharing add-on writes them (post author = instructor).
$instr            = $seed['users']['instructor_ok'];
$earning          = function ( $key, $order_key, $course, $status, $amounts ) use ( &$seed, $instr ) {
	$id   = wp_insert_post(
		array(
			'post_type'     => 'mto-earning',
			'post_status'   => 'draft',
			'post_author'   => $instr,
			'post_title'    => 'Earning',
			'post_date'     => '2025-02-14 16:00:00',
			'post_date_gmt' => '2025-02-14 16:00:00',
		)
	);
	$meta = array_merge(
		array(
			'_user_id'               => $instr,
			'_course_id'             => $course,
			'_order_id'              => $seed['orders'][ $order_key ],
			'_order_status'          => $status,
			'_commission_type'       => 'percentage',
			'_deductible_fee_type'   => '',
			'_deductible_fee_name'   => '',
			'_deductible_fee_amount' => 0,
		),
		$amounts
	);
	foreach ( $meta as $k => $v ) {
		update_post_meta( $id, $k, $v );
	}
	update_post_meta( $id, '_tlmt_seed', 1 );
	tlmt_seed_set_status( $id, $status );
	$seed['earnings'][ $key ] = $id;
};
$seed['earnings'] = array();
$rates            = function ( $total ) {
	return array(
		'_total_amount'       => $total,
		'_grand_total_amount' => $total,
		'_instructor_rate'    => 70,
		'_instructor_amount'  => round( $total * 0.7, 2 ),
		'_admin_rate'         => 30,
		'_admin_amount'       => round( $total * 0.3, 2 ),
	);
};
$earning( 'completed', 'completed', $cp, 'completed', $rates( 80 ) );       // 56.
$earning( 'raised', 'raised', $ce, 'completed', $rates( 25 ) );             // 17.5.
$earning( 'discount_tax', 'discount_tax', $cc, 'completed', $rates( 40 ) ); // 28.
$earning( 'refunded', 'refunded', $cr, 'refunded', $rates( 30 ) );          // 21, not in the balance.

$seed['withdraws'] = array();
$withdraw          = function ( $key, $amount, $status, $method, $reason = '' ) use ( &$seed, $instr ) {
	$id = wp_insert_post(
		array(
			'post_type'     => 'mto-withdraw',
			'post_status'   => 'draft',
			'post_author'   => $instr,
			'post_title'    => 'Withdraw',
			'post_date'     => '2025-04-01 09:00:00',
			'post_date_gmt' => '2025-04-01 03:00:00',
		)
	);
	update_post_meta( $id, '_withdraw_amount', $amount );
	update_post_meta( $id, '_withdraw_method', $method );
	if ( $reason ) {
		update_post_meta( $id, '_rejection_detail', $reason );
	}
	update_post_meta( $id, '_tlmt_seed', 1 );
	tlmt_seed_set_status( $id, $status );
	$seed['withdraws'][ $key ] = $id;
};
$withdraw(
	'approved',
	30,
	'approved',
	array(
		'method'       => 'paypal',
		'paypal_email' => 'instr@example.test',
	)
);
$withdraw(
	'rejected',
	20,
	'rejected',
	array(
		'method'       => 'paypal',
		'paypal_email' => 'instr@example.test',
	),
	'Wrong PayPal email'
);
$withdraw(
	'pending',
	10,
	'pending',
	array(
		'method'         => 'bank_transfer',
		'bank_name'      => 'First Bank',
		'account_name'   => 'Instructor OK',
		'account_number' => '123456',
		'iban'           => 'DE00 1234',
		'swift_code'     => 'FBXX',
	)
);
$withdraw(
	'unsafe',
	5,
	'approved',
	array(
		'method'       => 'paypal',
		'paypal_email' => '../wp-content/uploads/x.php',
	)
);
$withdraw(
	'unknown',
	3,
	'approved',
	array(
		'method'      => 'payoneer',
		'payoneer_id' => 'P-1',
	)
);
update_user_meta(
	$instr,
	'_withdraw_method_preference',
	array(
		'method'           => 'e_check',
		'physical_address' => '9 Elm Rd',
	)
);

// Reviews and Q&A.
$seed['comments'] = array();
$comment          = function ( $key, $type, $course, $user, $content, $args = array() ) use ( &$seed ) {
	$u  = get_userdata( $user );
	$id = wp_insert_comment(
		array(
			'comment_post_ID'  => $course,
			'comment_type'     => $type,
			'user_id'          => $user,
			'comment_author'   => $u ? $u->user_login : '',
			'comment_content'  => $content,
			'comment_approved' => $args['approved'] ?? '1',
			'comment_karma'    => $args['rating'] ?? 0,
			'comment_parent'   => $args['parent'] ?? 0,
			'comment_date'     => $args['date'] ?? '2025-05-01 12:00:00',
			'comment_date_gmt' => get_gmt_from_date( $args['date'] ?? '2025-05-01 12:00:00' ),
		)
	);
	if ( isset( $args['title'] ) ) {
		update_comment_meta( $id, '_title', $args['title'] );
	}
	update_comment_meta( $id, '_tlmt_seed', 1 );
	$seed['comments'][ $key ] = $id;
	return $id;
};
$r1               = $comment(
	'review_a',
	'mto_course_review',
	$cp,
	$sa,
	'Great course',
	array(
		'rating' => 4,
		'title'  => 'Loved it',
	)
);
$comment(
	'review_b',
	'mto_course_review',
	$cp,
	$sb,
	'Too short',
	array(
		'rating'   => 2,
		'approved' => '0',
		'date'     => '2025-05-02 12:00:00',
	)
);
$comment( 'review_reply', 'mto_course_review', $cp, $instr, 'Thanks!', array( 'parent' => $r1 ) );
$q1 = $comment( 'qa_question', 'mto_course_qa', $cp, $sa, 'How long is it?', array( 'date' => '2025-05-03 09:00:00' ) );
$comment(
	'qa_answer_1',
	'mto_course_qa',
	$cp,
	$instr,
	'About 3 hours.',
	array(
		'parent' => $q1,
		'date'   => '2025-05-03 10:00:00',
	)
);
$comment(
	'qa_answer_2',
	'mto_course_qa',
	$cp,
	$sb,
	'Took me 4.',
	array(
		'parent' => $q1,
		'date'   => '2025-05-03 11:00:00',
	)
);

// Masteriyo Pro sales data left on the site: counted in the report, never migrated.
// Written directly, as Pro is not active to own these post types.
$pro_post    = function ( $type, $title, $parent = 0 ) use ( $wpdb, $tag_post ) {
	$wpdb->insert(
		$wpdb->posts,
		array(
			'post_type'             => $type,
			'post_status'           => 'publish',
			'post_title'            => $title,
			'post_name'             => sanitize_title( $title ),
			'post_parent'           => $parent,
			'post_author'           => 1,
			'post_date'             => '2025-02-14 10:00:00',
			'post_date_gmt'         => '2025-02-14 04:00:00',
			'post_modified'         => '2025-02-14 10:00:00',
			'post_modified_gmt'     => '2025-02-14 04:00:00',
			'post_content'          => '',
			'post_excerpt'          => '',
			'to_ping'               => '',
			'pinged'                => '',
			'post_content_filtered' => '',
		)
	);
	return $tag_post( $wpdb->insert_id );
};
$seed['pro'] = array(
	'coupon' => $pro_post( 'mto-coupon', 'TLMTSEED10' ),
	'refund' => $pro_post( 'mto-order-refund', 'Refund', $seed['orders']['completed'] ),
);
$wpdb->insert(
	$wpdb->prefix . 'masteriyo_order_items',
	array(
		'order_item_name' => 'TLMTSEED10',
		'order_item_type' => 'coupon',
		'order_id'        => $seed['orders']['discount_tax'],
	)
);
$seed['pro']['coupon_line'] = (int) $wpdb->insert_id;

update_option( 'tlmt_masteriyo_seed', $seed, false );
WP_CLI::success( 'Seeded: ' . wp_json_encode( $seed ) );
