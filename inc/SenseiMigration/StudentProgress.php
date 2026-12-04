<?php
/**
 * Sensei LMS Student Progress Migration.
 *
 * @package TutorLMSMigrationTool
 * @author Themeum <support@themeum.com>
 * @link https://themeum.com
 * @since 2.3.0
 */

namespace Themeum\TutorLMSMigrationTool\SenseiMigration;

use Themeum\TutorLMSMigrationTool\ErrorHandler;
use Themeum\TutorLMSMigrationTool\Interfaces\StudentProgress as StudentProgressInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Migrates student lesson completion and quiz attempt progress from Sensei to Tutor LMS.
 */
class StudentProgress implements StudentProgressInterface {

	/**
	 * Tutor question types graded by the instructor, as Tutor's QuizModel::get_manual_review_types().
	 *
	 * @var string[]
	 */
	const MANUAL_REVIEW_TYPES = array( 'open_ended', 'short_answer' );

	/**
	 * Migrate student progress for a course or user.
	 *
	 * @since 2.3.0
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id   User ID (optional, 0 for all students of course).
	 * @return int Total progress items migrated.
	 */
	public function migrate( int $course_id, int $user_id = 0 ): int {
		if ( $course_id <= 0 ) {
			return 0;
		}

		$lessons_migrated  = $this->migrate_lesson_completions( $course_id, $user_id );
		$attempts_migrated = $this->migrate_quiz_attempts( $course_id, $user_id );
		$this->migrate_course_completions( $course_id, $user_id );

		return $lessons_migrated + $attempts_migrated;
	}

	/**
	 * Mark course completion in Tutor LMS for every student who finished the course in Sensei.
	 *
	 * Checks the HPPS progress table first; falls back to wp_comments for default storage.
	 * Creates a Tutor 'course_completed' comment only when one does not already exist.
	 *
	 * @since 2.3.0
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id   Optional student user ID. 0 = all students.
	 * @return void
	 */
	private function migrate_course_completions( int $course_id, int $user_id = 0 ): void {
		global $wpdb;

		$user_clause = $user_id > 0 ? $wpdb->prepare( ' AND user_id = %d', $user_id ) : '';

		$completions = array();

		// Try HPPS custom table first.
		$progress_table = $wpdb->prefix . 'sensei_lms_progress';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $progress_table ) ) === $progress_table ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$completions = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT user_id,
						COALESCE(completed_at, updated_at, created_at) AS completed_at
					FROM {$progress_table}
					WHERE type = 'course'
					AND post_id = %d
					AND status = 'complete'
					AND user_id > 0" . $user_clause,
					$course_id
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		// Fall back to Sensei comment storage when HPPS is not active.
		if ( empty( $completions ) ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$completions = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT user_id, comment_date AS completed_at
					FROM {$wpdb->comments}
					WHERE comment_post_ID = %d
					AND comment_type = 'sensei_course_status'
					AND comment_approved = 'complete'
					AND user_id > 0" . $user_clause,
					$course_id
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		if ( empty( $completions ) ) {
			return;
		}

		foreach ( $completions as $row ) {
			$uid  = (int) $row->user_id;
			$date = ! empty( $row->completed_at ) ? $row->completed_at : current_time( 'mysql' );

			if ( $uid <= 0 ) {
				continue;
			}

			// Skip if Tutor already has a course_completed record for this user+course.
			$exists = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT comment_ID FROM {$wpdb->comments}
					WHERE comment_post_ID = %d
					AND user_id = %d
					AND comment_type = 'course_completed'
					AND comment_agent = 'TutorLMSPlugin'
					LIMIT 1",
					$course_id,
					$uid
				)
			);

			if ( $exists ) {
				continue;
			}

			// Generate a unique hash as Tutor LMS does in CourseModel::mark_course_as_completed().
			$hash = substr( md5( $date . $course_id . $uid . wp_generate_password( 8 ) ), 0, 16 );

			$wpdb->insert(
				$wpdb->comments,
				array(
					'comment_post_ID'  => $course_id,
					'comment_author'   => $uid,
					'comment_date'     => $date,
					'comment_date_gmt' => get_gmt_from_date( $date ),
					'comment_content'  => $hash,
					'comment_approved' => 'approved',
					'comment_agent'    => 'TutorLMSPlugin',
					'comment_type'     => 'course_completed',
					'user_id'          => $uid,
				),
				array( '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d' )
			);
		}
	}

	/**
	 * Migrate lesson completions for a course from Sensei 4.x progress table.
	 *
	 * @since 2.3.0
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id   User ID (optional).
	 * @return int Number of completed lesson records created.
	 */
	public function migrate_lesson_completions( int $course_id, int $user_id = 0 ): int {
		global $wpdb;

		$lessons = get_posts(
			array(
				'post_type'      => array( 'lesson', tutor()->lesson_post_type ),
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array(
						'key'   => '_tutor_course_id_for_lesson',
						'value' => $course_id,
					),
				),
			)
		);

		if ( empty( $lessons ) ) {
			return 0;
		}

		$migrated_count = 0;
		$user_clause    = $user_id > 0 ? $wpdb->prepare( ' AND user_id = %d', $user_id ) : '';
		$format_ids     = implode( ',', array_map( 'intval', $lessons ) );

		// Keyed "lesson:user". Both stores are read: a site can hold some progress only in comments
		// (tables off, or synced partly) and some in the table; mark_lesson_complete() skips repeats.
		$completions = array();

		if ( $this->table_exists( $wpdb->prefix . 'sensei_lms_progress' ) ) {
			// Tables store a finished lesson as 'complete', quiz lessons included, in UTC.
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$rows = $wpdb->get_results(
				"SELECT post_id AS lesson_id, user_id, COALESCE(completed_at, updated_at, created_at) AS completed_at
				FROM {$wpdb->prefix}sensei_lms_progress
				WHERE type = 'lesson'
				AND post_id IN ({$format_ids})
				AND status = 'complete'
				AND user_id > 0" . $user_clause
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			foreach ( $rows as $row ) {
				$row->completed_at = $row->completed_at ? get_date_from_gmt( $row->completed_at ) : '';

				$completions[ $row->lesson_id . ':' . $row->user_id ] = $row;
			}
		}

		// Comments store the lesson's quiz result instead: 'passed' and 'graded' are complete,
		// and so is 'failed' when the quiz does not require a pass (Comments_Based_Lesson_Progress).
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results(
			"SELECT comment_post_ID AS lesson_id, user_id, comment_date AS completed_at, comment_approved AS status
			FROM {$wpdb->comments}
			WHERE comment_type = 'sensei_lesson_status'
			AND comment_approved IN ('complete', 'passed', 'graded', 'failed')
			AND comment_post_ID IN ({$format_ids})
			AND user_id > 0" . $user_clause
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		foreach ( $rows as $row ) {
			$key = $row->lesson_id . ':' . $row->user_id;
			if ( isset( $completions[ $key ] ) ) {
				continue;
			}
			if ( 'failed' === $row->status && $this->lesson_quiz_requires_pass( (int) $row->lesson_id ) ) {
				continue;
			}
			$completions[ $key ] = $row;
		}

		if ( ! empty( $completions ) ) {
			foreach ( $completions as $row ) {
				$lid   = (int) $row->lesson_id;
				$uid   = (int) $row->user_id;
				$cdate = ! empty( $row->completed_at ) ? $row->completed_at : current_time( 'mysql' );

				if ( $this->mark_lesson_complete( $lid, $course_id, $uid, $cdate ) ) {
					++$migrated_count;
				}
			}
		}

		return $migrated_count;
	}

	/**
	 * Whether the lesson's quiz must be passed for the lesson to count as complete.
	 *
	 * @param int $lesson_id Lesson ID.
	 * @return bool
	 */
	private function lesson_quiz_requires_pass( int $lesson_id ): bool {
		global $wpdb;

		$quiz_id = (int) get_post_meta( $lesson_id, '_lesson_quiz', true );
		if ( $quiz_id <= 0 ) {
			$quiz_id = (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_quiz_lesson' AND meta_value = %d LIMIT 1", $lesson_id )
			);
		}
		if ( $quiz_id <= 0 ) {
			return false;
		}

		return ! empty( get_post_meta( $quiz_id, '_pass_required', true ) );
	}

	/**
	 * Mark a lesson completed in Tutor LMS for a student.
	 *
	 * @since 2.3.0
	 *
	 * @param int    $lesson_id    Lesson ID.
	 * @param int    $course_id    Course ID.
	 * @param int    $user_id      Student User ID.
	 * @param string $completed_at Completion timestamp.
	 * @return bool True if newly marked complete, false if already complete or on failure.
	 */
	public function mark_lesson_complete( int $lesson_id, int $course_id, int $user_id, string $completed_at = '' ): bool {
		global $wpdb;

		if ( $lesson_id <= 0 || $user_id <= 0 ) {
			return false;
		}

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return false;
		}

		// Check if already marked complete via comment record.
		$exists = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT comment_ID FROM {$wpdb->comments}
				WHERE comment_post_ID = %d
				AND user_id = %d
				AND comment_type = 'lesson_completed'
				LIMIT 1",
				$lesson_id,
				$user_id
			)
		);

		$time = ! empty( $completed_at ) ? strtotime( $completed_at ) : time();
		$date = ! empty( $completed_at ) ? $completed_at : current_time( 'mysql' );

		// Always keep user meta in sync.
		update_user_meta( $user_id, '_tutor_completed_lesson_id_' . $lesson_id, $time );

		if ( $exists ) {
			return true;
		}

		$comment_id = wp_insert_comment(
			array(
				'comment_post_ID'      => $lesson_id,
				'comment_author'       => $user->display_name,
				'comment_author_email' => $user->user_email,
				'comment_date'         => $date,
				'comment_date_gmt'     => get_gmt_from_date( $date ),
				'comment_content'      => 'completed',
				'comment_approved'     => 1,
				'comment_type'         => 'lesson_completed',
				'user_id'              => $user_id,
			)
		);

		if ( $comment_id ) {
			clean_comment_cache( $comment_id );
			update_comment_meta( $comment_id, 'course_id', $course_id );
			return true;
		}

		// wp_insert_comment() failed — user meta was updated but comment record was not created.
		return false;
	}
	/**
	 * Migrate quiz attempts from Sensei to Tutor LMS.
	 *
	 * Sensei keeps one submission per student per quiz, either in its own tables
	 * (sensei_lms_quiz_submissions / _answers / _grades) or in meta of the student's
	 * 'sensei_lesson_status' comment. Both are read; a submission found in the tables
	 * wins over the comment copy Sensei may keep of it. The Sensei source ID is stored
	 * in attempt_info so re-runs do not duplicate attempts.
	 *
	 * @since 2.3.0
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id   User ID (optional).
	 * @return int Number of quiz attempts migrated.
	 */
	public function migrate_quiz_attempts( int $course_id, int $user_id = 0 ): int {
		$quiz_ids = get_posts(
			array(
				'post_type'      => array( 'quiz', tutor()->quiz_post_type ),
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Limited to one course's quizzes.
					array(
						'key'   => '_tutor_course_id_for_quiz',
						'value' => $course_id,
					),
				),
			)
		);

		if ( empty( $quiz_ids ) ) {
			return 0;
		}

		$quiz_ids = array_map( 'intval', $quiz_ids );
		$attempts = $this->get_table_attempts( $quiz_ids, $user_id );

		$in_tables = array();
		foreach ( $attempts as $attempt ) {
			$in_tables[ $attempt['quiz_id'] . ':' . $attempt['user_id'] ] = true;
		}

		foreach ( $this->get_comment_attempts( $quiz_ids, $user_id ) as $attempt ) {
			if ( ! isset( $in_tables[ $attempt['quiz_id'] . ':' . $attempt['user_id'] ] ) ) {
				$attempts[] = $attempt;
			}
		}

		$migrated_count = 0;
		$question_maps  = array();

		foreach ( $attempts as $attempt ) {
			$quiz_id = $attempt['quiz_id'];
			if ( ! isset( $question_maps[ $quiz_id ] ) ) {
				$question_maps[ $quiz_id ] = $this->build_question_map( $quiz_id );
			}

			// An existing attempt (interrupted migration) still gets any answers not yet written.
			$attempt_id = $this->find_existing_attempt( $attempt );
			$is_new     = false;

			if ( ! $attempt_id ) {
				$attempt_id = $this->record_quiz_attempt( $attempt, $course_id, $question_maps[ $quiz_id ] );
				$is_new     = $attempt_id > 0;
			}

			if ( $attempt_id > 0 ) {
				$this->migrate_submission_answers( $attempt_id, $attempt, $question_maps[ $quiz_id ] );
			}

			if ( $is_new ) {
				++$migrated_count;
			}
		}

		return $migrated_count;
	}

	/**
	 * Read quiz submissions, answers and grades from Sensei's tables.
	 *
	 * @param int[] $quiz_ids Quiz IDs.
	 * @param int   $user_id  Optional student user ID. 0 = all students.
	 * @return array[] Attempts, as described in get_comment_attempts().
	 */
	private function get_table_attempts( array $quiz_ids, int $user_id ): array {
		global $wpdb;

		$submissions_table = $wpdb->prefix . 'sensei_lms_quiz_submissions';
		$answers_table     = $wpdb->prefix . 'sensei_lms_quiz_answers';
		$grades_table      = $wpdb->prefix . 'sensei_lms_quiz_grades';

		if ( ! $this->table_exists( $submissions_table ) ) {
			return array();
		}

		$user_clause = $user_id > 0 ? $wpdb->prepare( ' AND user_id = %d', $user_id ) : '';
		$quiz_in     = implode( ',', array_map( 'intval', $quiz_ids ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Table names and integer lists only.
		// The quiz progress row holds when the student started the quiz.
		$progress_table = $wpdb->prefix . 'sensei_lms_progress';
		$has_progress   = $this->table_exists( $progress_table );
		$started_select = $has_progress
			? "(SELECT p.started_at FROM {$progress_table} p WHERE p.type = 'quiz' AND p.post_id = s.quiz_id AND p.user_id = s.user_id LIMIT 1)"
			: 'NULL';
		$status_select  = $has_progress
			? "(SELECT p.status FROM {$progress_table} p WHERE p.type = 'quiz' AND p.post_id = s.quiz_id AND p.user_id = s.user_id LIMIT 1)"
			: 'NULL';

		$rows = $wpdb->get_results(
			"SELECT s.id, s.quiz_id, s.user_id, s.final_grade, s.created_at, {$started_select} AS started_at, {$status_select} AS quiz_status
			FROM {$submissions_table} s
			WHERE s.quiz_id IN ({$quiz_in}) AND s.user_id > 0{$user_clause}
			ORDER BY s.id ASC"
		);

		if ( empty( $rows ) ) {
			return array();
		}

		$answers_by_submission = array();
		$submitted_at          = array();
		if ( $this->table_exists( $answers_table ) ) {
			$submission_in = implode( ',', array_map( 'intval', wp_list_pluck( $rows, 'id' ) ) );
			$points_select = $this->table_exists( $grades_table ) ? 'g.points, g.feedback' : 'NULL AS points, NULL AS feedback';
			$grades_join   = $this->table_exists( $grades_table )
				? "LEFT JOIN {$grades_table} g ON g.answer_id = a.id AND g.question_id = a.question_id"
				: '';

			$answer_rows = $wpdb->get_results(
				"SELECT a.submission_id, a.question_id, a.value, a.created_at, {$points_select}
				FROM {$answers_table} a {$grades_join}
				WHERE a.submission_id IN ({$submission_in})
				ORDER BY a.id ASC"
			);

			foreach ( $answer_rows as $answer_row ) {
				$submission_id                  = (int) $answer_row->submission_id;
				$submitted_at[ $submission_id ] = max( $submitted_at[ $submission_id ] ?? '', (string) $answer_row->created_at );

				$answers_by_submission[ (int) $answer_row->submission_id ][ (int) $answer_row->question_id ] = array(
					'value'    => $this->decode_answer( $answer_row->value ),
					'points'   => null !== $answer_row->points ? (float) $answer_row->points : null,
					'feedback' => $this->decode_feedback( $answer_row->feedback ),
				);
			}
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

		$attempts = array();
		foreach ( $rows as $row ) {
			// Answers saved with "Save quiz" but never submitted. Without a progress row there is
			// no sign of a draft, so the submission is kept.
			if ( null !== $row->quiz_status && ! $this->is_submitted( (string) $row->quiz_status, $row->final_grade ) ) {
				continue;
			}

			$answers  = $answers_by_submission[ (int) $row->id ] ?? array();
			$ended_at = $submitted_at[ (int) $row->id ] ?? (string) $row->created_at;
			$started  = ! empty( $row->started_at ) && $row->started_at <= $ended_at ? (string) $row->started_at : (string) $row->created_at;

			$attempts[] = array(
				'quiz_id'    => (int) $row->quiz_id,
				'user_id'    => (int) $row->user_id,
				// Started when the quiz was opened, ended when the answers were saved (not when
				// graded). Sensei's tables store UTC; Tutor stores site time.
				'started_at' => get_date_from_gmt( $started ),
				'ended_at'   => get_date_from_gmt( $ended_at ),
				'grade'      => null !== $row->final_grade ? (float) $row->final_grade : null,
				'source_key' => '_sensei_submission_id',
				'source_id'  => (int) $row->id,
				// Sensei's tables record the questions asked as the answer rows.
				'asked'      => array_keys( $answers ),
				'answers'    => $answers,
			);
		}

		return $attempts;
	}

	/**
	 * Read quiz submissions from Sensei's comment storage: meta of the student's
	 * 'sensei_lesson_status' comment on the quiz's lesson.
	 *
	 * @param int[] $quiz_ids Quiz IDs.
	 * @param int   $user_id  Optional student user ID. 0 = all students.
	 * @return array[] Attempts: quiz_id, user_id, started_at, ended_at, grade (percentage, or null
	 *                 when not graded yet), source_key and source_id (the Sensei record), asked
	 *                 (Sensei question IDs) and answers (Sensei question ID => value, points, feedback).
	 */
	private function get_comment_attempts( array $quiz_ids, int $user_id ): array {
		global $wpdb;

		$quiz_by_lesson = array();
		foreach ( $quiz_ids as $quiz_id ) {
			$lesson_id = (int) get_post_meta( $quiz_id, '_tutor_lesson_id_for_quiz', true );
			if ( ! $lesson_id ) {
				$lesson_id = (int) get_post_meta( $quiz_id, '_quiz_lesson', true );
			}
			if ( $lesson_id ) {
				$quiz_by_lesson[ $lesson_id ] = $quiz_id;
			}
		}

		if ( empty( $quiz_by_lesson ) ) {
			return array();
		}

		$user_clause = $user_id > 0 ? $wpdb->prepare( ' AND user_id = %d', $user_id ) : '';
		$lesson_in   = implode( ',', array_map( 'intval', array_keys( $quiz_by_lesson ) ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Integer lists only.
		$comments = $wpdb->get_results(
			"SELECT comment_ID, comment_post_ID, user_id, comment_date, comment_approved
			FROM {$wpdb->comments}
			WHERE comment_type = 'sensei_lesson_status'
			AND comment_post_ID IN ({$lesson_in}) AND user_id > 0{$user_clause}
			ORDER BY comment_ID ASC"
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

		$attempts = array();
		foreach ( $comments as $comment ) {
			$comment_id  = (int) $comment->comment_ID;
			$answers_map = get_comment_meta( $comment_id, 'quiz_answers', true );
			$grades_map  = get_comment_meta( $comment_id, 'quiz_grades', true );
			$feedback    = get_comment_meta( $comment_id, 'quiz_answers_feedback', true );
			$asked_csv   = (string) get_comment_meta( $comment_id, 'questions_asked', true );
			$grade       = get_comment_meta( $comment_id, 'grade', true );

			$answers_map = is_array( $answers_map ) ? $answers_map : array();
			$grades_map  = is_array( $grades_map ) ? $grades_map : array();
			$feedback    = is_array( $feedback ) ? $feedback : array();

			// A lesson status without quiz data is a lesson completion, not a quiz submission.
			if ( empty( $answers_map ) && '' === $asked_csv && ! is_numeric( $grade ) ) {
				continue;
			}

			// Answers saved with "Save quiz" but never submitted (the lesson is still in progress).
			if ( ! $this->is_submitted( (string) $comment->comment_approved, is_numeric( $grade ) ? $grade : null ) ) {
				continue;
			}

			$answers = array();
			foreach ( $answers_map as $question_id => $value ) {
				$answers[ (int) $question_id ] = array(
					'value'    => $this->decode_answer( $value ),
					'points'   => isset( $grades_map[ $question_id ] ) && is_numeric( $grades_map[ $question_id ] ) ? (float) $grades_map[ $question_id ] : null,
					'feedback' => $this->decode_feedback( $feedback[ $question_id ] ?? '' ),
				);
			}

			$asked = '' !== $asked_csv ? array_filter( array_map( 'intval', explode( ',', $asked_csv ) ) ) : array_keys( $answers );

			$attempts[] = array(
				'quiz_id'    => $quiz_by_lesson[ (int) $comment->comment_post_ID ],
				'user_id'    => (int) $comment->user_id,
				// Comment storage keeps no quiz start or submission time: the 'start' meta is when the
				// lesson began. The comment date, its last status change, is the closest record.
				'started_at' => (string) $comment->comment_date,
				'ended_at'   => (string) $comment->comment_date,
				'grade'      => is_numeric( $grade ) ? (float) $grade : null,
				'source_key' => '_sensei_lesson_status_id',
				'source_id'  => $comment_id,
				'asked'      => array_values( $asked ),
				'answers'    => $answers,
			);
		}

		return $attempts;
	}

	/**
	 * Whether Sensei counts a quiz as submitted, as Sensei_Quiz::is_quiz_completed() does:
	 * submitted and awaiting grading ('ungraded'), or graded (a final grade or a graded status).
	 * Answers kept with "Save quiz" leave the quiz 'in-progress' with no grade.
	 *
	 * @param string $status      Quiz progress status (comment status in comment storage).
	 * @param mixed  $final_grade Final grade, or null when there is none.
	 * @return bool
	 */
	private function is_submitted( string $status, $final_grade ): bool {
		if ( null !== $final_grade && '' !== $final_grade ) {
			return true;
		}

		return in_array( $status, array( 'ungraded', 'graded', 'passed', 'failed' ), true );
	}

	/**
	 * Record a single quiz attempt into tutor_quiz_attempts table.
	 *
	 * Totals count the questions the student was asked, not every question of the
	 * quiz: a quiz migrated from Sensei category questions holds the whole category.
	 *
	 * @since 2.3.0
	 *
	 * @param array $attempt      Attempt, as get_comment_attempts() describes it.
	 * @param int   $course_id    Course ID.
	 * @param array $question_map Map from build_question_map().
	 * @return int Inserted attempt_id on success, 0 on failure.
	 */
	private function record_quiz_attempt( array $attempt, int $course_id, array $question_map ): int {
		global $wpdb;

		$quiz_id         = $attempt['quiz_id'];
		$total_questions = 0;
		$total_marks     = 0.0;

		foreach ( $attempt['asked'] as $sensei_question_id ) {
			if ( isset( $question_map[ $sensei_question_id ] ) ) {
				++$total_questions;
				$total_marks += (float) $question_map[ $sensei_question_id ]->question_mark;
			}
		}

		// No record of the questions asked: count the whole quiz.
		if ( 0 === $total_questions ) {
			$questions_data = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT COUNT(question_id) AS total_q, COALESCE(SUM(question_mark), 0) AS total_m
					FROM {$wpdb->prefix}tutor_quiz_questions
					WHERE quiz_id = %d",
					$quiz_id
				)
			);

			$total_questions = ! empty( $questions_data ) ? (int) $questions_data->total_q : 0;
			$total_marks     = ! empty( $questions_data ) ? (float) $questions_data->total_m : 0.0;
		}

		$passmark = 80;
		$opts     = get_post_meta( $quiz_id, 'tutor_quiz_option', true );
		$opts     = is_array( $opts ) ? $opts : array();
		if ( ! empty( $opts['passing_grade'] ) ) {
			$passmark = (int) $opts['passing_grade'];
		}

		// Sensei leaves the grade empty while a submission awaits manual grading.
		$grade        = $attempt['grade'];
		$is_pending   = null === $grade;
		$earned_marks = ( ! $is_pending && $total_marks > 0 ) ? ( $grade / 100 * $total_marks ) : 0.0;

		if ( $is_pending ) {
			$result = 'pending';
		} else {
			$result = $grade >= $passmark ? 'pass' : 'fail';
		}

		$now        = current_time( 'mysql' );
		$started_at = '' !== $attempt['started_at'] ? $attempt['started_at'] : $now;
		$ended_at   = '' !== $attempt['ended_at'] ? $attempt['ended_at'] : $started_at;

		// Skipped questions are asked but not answered; an instructor grade on a
		// manual-review answer means Sensei's submission was reviewed by hand.
		$answered_count  = 0;
		$manually_graded = false;
		foreach ( $attempt['answers'] as $sensei_question_id => $answer ) {
			if ( ! $this->is_empty_answer( $answer['value'] ) ) {
				++$answered_count;
			}
			$tutor_question = $question_map[ $sensei_question_id ] ?? null;
			if ( $tutor_question && null !== $answer['points'] && in_array( $tutor_question->question_type, self::MANUAL_REVIEW_TYPES, true ) ) {
				$manually_graded = true;
			}
		}
		$is_manually_reviewed = ! $is_pending && $manually_graded;

		$inserted = $wpdb->insert(
			$wpdb->prefix . 'tutor_quiz_attempts',
			array(
				'course_id'                => $course_id,
				'quiz_id'                  => $quiz_id,
				'user_id'                  => $attempt['user_id'],
				'total_questions'          => $total_questions,
				'total_answered_questions' => $answered_count,
				'total_marks'              => $total_marks > 0 ? $total_marks : 100.00,
				'earned_marks'             => $earned_marks,
				'attempt_info'             => maybe_serialize( $this->get_attempt_info( $opts, $attempt ) ),
				'attempt_status'           => $is_pending ? 'review_required' : 'attempt_ended',
				'attempt_ip'               => '',
				'attempt_started_at'       => $started_at,
				'attempt_ended_at'         => $ended_at,
				'is_manually_reviewed'     => $is_manually_reviewed ? 1 : 0,
				'manually_reviewed_at'     => $is_manually_reviewed ? get_gmt_from_date( $ended_at ) : null,
				'result'                   => $result,
			),
			array( '%d', '%d', '%d', '%d', '%d', '%f', '%f', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
		);

		return $inserted ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Build attempt_info as Tutor writes it when an attempt starts: a snapshot of the
	 * quiz options, which review pages and result recalculation read (passing_grade).
	 * The Sensei source ID is added so re-runs can find the attempt.
	 *
	 * @param array $quiz_options The quiz's tutor_quiz_option.
	 * @param array $attempt      Attempt, as get_comment_attempts() describes it.
	 * @return array
	 */
	private function get_attempt_info( array $quiz_options, array $attempt ): array {
		$time_limit = $quiz_options['time_limit'] ?? array();
		if ( is_array( $time_limit ) ) {
			$multipliers = array(
				'seconds' => 1,
				'minutes' => MINUTE_IN_SECONDS,
				'hours'   => HOUR_IN_SECONDS,
				'days'    => DAY_IN_SECONDS,
				'weeks'   => WEEK_IN_SECONDS,
			);
			$time_value  = (int) ( $time_limit['time_value'] ?? 0 );
			$time_type   = (string) ( $time_limit['time_type'] ?? 'minutes' );

			$time_limit['time_limit_seconds'] = $time_value * ( $multipliers[ $time_type ] ?? MINUTE_IN_SECONDS );
			$quiz_options['time_limit']       = $time_limit;
		}

		$quiz_options[ $attempt['source_key'] ] = (int) $attempt['source_id'];

		return $quiz_options;
	}

	/**
	 * Look up the Tutor attempt already migrated from a Sensei submission.
	 *
	 * @param array $attempt Attempt, as get_comment_attempts() describes it.
	 * @return int Attempt ID, or 0 if not found.
	 */
	private function find_existing_attempt( array $attempt ): int {
		global $wpdb;

		$marker = $wpdb->esc_like( '"' . $attempt['source_key'] . '";i:' . (int) $attempt['source_id'] . ';' );

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT attempt_id FROM {$wpdb->prefix}tutor_quiz_attempts
				WHERE quiz_id = %d AND user_id = %d AND attempt_info LIKE %s
				LIMIT 1",
				$attempt['quiz_id'],
				$attempt['user_id'],
				'%' . $marker . '%'
			)
		);
	}

	/**
	 * Build a map of Sensei question post ID → Tutor question row for a given quiz.
	 *
	 * Uses PHP-side deserialization of question_settings to avoid the esc_like/prepare
	 * double-escaping issue that causes SQL LIKE to miss the "_sensei_question_id" key.
	 *
	 * @param int $quiz_id Tutor quiz post ID.
	 * @return array<int, object> Map of sensei_question_id => stdClass{question_id, question_mark, question_type}.
	 */
	private function build_question_map( int $quiz_id ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT question_id, question_mark, question_type, question_settings
				FROM {$wpdb->prefix}tutor_quiz_questions
				WHERE quiz_id = %d",
				$quiz_id
			)
		);

		$map = array();
		foreach ( $rows as $row ) {
			$settings = maybe_unserialize( $row->question_settings );
			if ( ! is_array( $settings ) ) {
				continue;
			}
			$sensei_id = isset( $settings['_sensei_question_id'] ) ? (int) $settings['_sensei_question_id'] : 0;
			if ( $sensei_id > 0 ) {
				$map[ $sensei_id ] = $row;
			}
		}

		return $map;
	}

	/**
	 * Migrate the answers of a Sensei submission into tutor_quiz_attempt_answers.
	 *
	 * Requires that questions were migrated with _sensei_question_id stored in
	 * question_settings. Answers to questions that are no longer in the quiz are
	 * reported and skipped.
	 *
	 * @since 2.3.0
	 *
	 * @param int   $attempt_id   Tutor attempt ID.
	 * @param array $attempt      Attempt, as get_comment_attempts() describes it.
	 * @param array $question_map Map from build_question_map().
	 * @return void
	 */
	private function migrate_submission_answers( int $attempt_id, array $attempt, array $question_map ): void {
		global $wpdb;

		if ( $attempt_id <= 0 || empty( $attempt['answers'] ) ) {
			return;
		}

		$feedback_map = array();
		$existing     = array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT question_id FROM {$wpdb->prefix}tutor_quiz_attempt_answers WHERE quiz_attempt_id = %d",
					$attempt_id
				)
			)
		);

		foreach ( $attempt['answers'] as $sensei_question_id => $answer ) {
			$tutor_question = $question_map[ $sensei_question_id ] ?? null;

			if ( ! $tutor_question ) {
				ErrorHandler::set_error(
					'quiz',
					sprintf(
						/* translators: 1: Sensei question ID, 2: quiz ID, 3: user ID */
						__( 'Skipped the answer to question #%1$d in quiz #%2$d for user #%3$d: the question was not migrated into the quiz.', 'tutor-lms-migration-tool' ),
						$sensei_question_id,
						$attempt['quiz_id'],
						$attempt['user_id']
					)
				);
				continue;
			}

			$tutor_question_id = (int) $tutor_question->question_id;
			if ( in_array( $tutor_question_id, $existing, true ) ) {
				continue;
			}

			$question_mark = (float) $tutor_question->question_mark;
			$given_answer  = $this->format_given_answer( $answer['value'], $tutor_question );
			$is_manual     = in_array( $tutor_question->question_type, self::MANUAL_REVIEW_TYPES, true );

			if ( null !== $answer['points'] ) {
				// Graded in Sensei, automatically or by the instructor.
				$achieved_mark = (float) $answer['points'];
				$is_correct    = $achieved_mark > 0 ? 1 : 0;
			} elseif ( $is_manual ) {
				// Awaiting instructor review, as Tutor stores it (also when skipped).
				$achieved_mark = 0.0;
				$is_correct    = null;
			} elseif ( '' === $given_answer ) {
				// Skipped: no marks, as Tutor grades an unanswered question.
				$achieved_mark = 0.0;
				$is_correct    = 0;
			} else {
				// Not graded in Sensei (a manually graded quiz): Tutor grades these types on submission.
				$is_correct    = $this->is_given_answer_correct( $given_answer, $tutor_question ) ? 1 : 0;
				$achieved_mark = $is_correct ? $question_mark : 0.0;
			}

			$inserted = $wpdb->insert(
				$wpdb->prefix . 'tutor_quiz_attempt_answers',
				array(
					'user_id'         => $attempt['user_id'],
					'quiz_id'         => $attempt['quiz_id'],
					'question_id'     => $tutor_question_id,
					'quiz_attempt_id' => $attempt_id,
					'given_answer'    => $given_answer,
					'question_mark'   => $question_mark,
					'achieved_mark'   => $achieved_mark,
					'minus_mark'      => 0,
					'is_correct'      => $is_correct,
				),
				array( '%d', '%d', '%d', '%d', '%s', '%f', '%f', '%d', '%d' )
			);

			if ( $inserted && '' !== ( $answer['feedback'] ?? '' ) ) {
				$feedback_map[ (int) $wpdb->insert_id ] = $answer['feedback'];
			}
		}

		$this->save_attempt_feedback( $attempt_id, $feedback_map );

		// A pending attempt carries the marks of its automatically graded answers, as in Tutor.
		if ( null === $attempt['grade'] ) {
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}tutor_quiz_attempts
					SET earned_marks = (
						SELECT COALESCE(SUM(achieved_mark), 0) FROM {$wpdb->prefix}tutor_quiz_attempt_answers WHERE quiz_attempt_id = %d
					)
					WHERE attempt_id = %d",
					$attempt_id,
					$attempt_id
				)
			);
		}
	}

	/**
	 * Store Sensei's per-question instructor feedback where Tutor reads it:
	 * attempt_info['question_feedback'], keyed by attempt answer ID.
	 *
	 * @param int                $attempt_id   Tutor attempt ID.
	 * @param array<int, string> $feedback_map Feedback keyed by attempt answer ID.
	 * @return void
	 */
	private function save_attempt_feedback( int $attempt_id, array $feedback_map ): void {
		global $wpdb;

		if ( empty( $feedback_map ) ) {
			return;
		}

		$attempt_info = maybe_unserialize(
			(string) $wpdb->get_var(
				$wpdb->prepare( "SELECT attempt_info FROM {$wpdb->prefix}tutor_quiz_attempts WHERE attempt_id = %d", $attempt_id )
			)
		);
		$attempt_info = is_array( $attempt_info ) ? $attempt_info : array();

		$existing                          = is_array( $attempt_info['question_feedback'] ?? null ) ? $attempt_info['question_feedback'] : array();
		$attempt_info['question_feedback'] = $existing + $feedback_map;

		$wpdb->update(
			$wpdb->prefix . 'tutor_quiz_attempts',
			array( 'attempt_info' => maybe_serialize( $attempt_info ) ),
			array( 'attempt_id' => $attempt_id ),
			array( '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Grade a migrated answer the way Tutor grades it on submission.
	 *
	 * @param string $given_answer   Answer in Tutor's given_answer format.
	 * @param object $tutor_question Row from build_question_map().
	 * @return bool
	 */
	private function is_given_answer_correct( string $given_answer, $tutor_question ): bool {
		global $wpdb;

		$options = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT answer_id, is_correct, answer_two_gap_match FROM {$wpdb->prefix}tutor_quiz_question_answers WHERE belongs_question_id = %d",
				(int) $tutor_question->question_id
			)
		);

		switch ( $tutor_question->question_type ) {
			case 'true_false':
			case 'single_choice':
				foreach ( $options as $option ) {
					if ( (string) $option->answer_id === $given_answer ) {
						return (bool) $option->is_correct;
					}
				}
				return false;

			case 'multiple_choice':
				$given   = array_map( 'strval', (array) maybe_unserialize( $given_answer ) );
				$correct = array();
				foreach ( $options as $option ) {
					if ( $option->is_correct ) {
						$correct[] = (string) $option->answer_id;
					}
				}
				sort( $given );
				sort( $correct );
				return ! empty( $correct ) && $given === $correct;

			case 'fill_in_the_blank':
				$gaps  = array_map( 'trim', explode( '|', (string) ( $options[0]->answer_two_gap_match ?? '' ) ) );
				$given = array_map( 'trim', array_map( 'strval', (array) maybe_unserialize( $given_answer ) ) );
				return array_map( 'strtolower', $gaps ) === array_map( 'strtolower', $given );
		}

		return false;
	}

	/**
	 * Whether a Sensei answer is empty (the question was skipped).
	 *
	 * @param mixed $value Decoded Sensei answer.
	 * @return bool
	 */
	private function is_empty_answer( $value ): bool {
		if ( is_array( $value ) ) {
			return '' === trim( implode( '', array_map( 'strval', $value ) ) );
		}

		return '' === trim( (string) $value );
	}

	/**
	 * Turn a Sensei answer into the given_answer format Tutor LMS stores for the question type.
	 *
	 * Sensei stores choice answers as the option text; Tutor stores the answer IDs.
	 *
	 * @param mixed  $value          Decoded Sensei answer.
	 * @param object $tutor_question Row from build_question_map().
	 * @return string
	 */
	private function format_given_answer( $value, $tutor_question ): string {
		global $wpdb;

		// A skipped question has no answer; never map it onto an option (True/False would become "False").
		if ( $this->is_empty_answer( $value ) ) {
			return '';
		}

		$type = (string) $tutor_question->question_type;

		if ( in_array( $type, array( 'true_false', 'single_choice', 'multiple_choice' ), true ) ) {
			$options = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT answer_id, answer_title, answer_order
					FROM {$wpdb->prefix}tutor_quiz_question_answers
					WHERE belongs_question_id = %d
					ORDER BY answer_order ASC",
					(int) $tutor_question->question_id
				)
			);

			if ( 'true_false' === $type ) {
				// QuestionMigrator writes True first, then False.
				$chosen   = is_array( $value ) ? reset( $value ) : $value;
				$is_true  = in_array( strtolower( trim( (string) $chosen ) ), array( 'true', '1', 'yes' ), true );
				$position = $is_true ? 0 : 1;

				return isset( $options[ $position ] ) ? (string) $options[ $position ]->answer_id : '';
			}

			$answer_ids = array();
			foreach ( (array) $value as $chosen ) {
				$chosen = sanitize_text_field( (string) $chosen );
				foreach ( $options as $option ) {
					if ( $option->answer_title === $chosen ) {
						$answer_ids[] = (string) $option->answer_id;
						break;
					}
				}
			}

			if ( 'single_choice' === $type ) {
				return $answer_ids ? $answer_ids[0] : '';
			}

			return maybe_serialize( $answer_ids );
		}

		if ( 'fill_in_the_blank' === $type ) {
			return maybe_serialize( array_map( 'sanitize_text_field', array_map( 'strval', (array) $value ) ) );
		}

		if ( is_array( $value ) ) {
			$value = implode( ', ', array_map( 'strval', $value ) );
		}

		return wp_kses_post( (string) $value );
	}

	/**
	 * Decode instructor feedback as Sensei stores it: base64 text.
	 *
	 * @param mixed $value Stored feedback.
	 * @return string
	 */
	private function decode_feedback( $value ): string {
		if ( ! is_string( $value ) || '' === $value ) {
			return '';
		}

		$decoded = $this->decode_sensei_base64( $value );

		return wp_check_invalid_utf8( wp_kses_post( null === $decoded ? $value : $decoded ), true );
	}

	/**
	 * Decode an answer as Sensei stores it: base64 of the (maybe serialized) value.
	 *
	 * @param mixed $value Stored answer.
	 * @return mixed
	 */
	private function decode_answer( $value ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return $value;
		}

		$decoded = $this->decode_sensei_base64( $value );

		if ( null === $decoded ) {
			return $value;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Objects are refused.
		return is_serialized( $decoded ) ? unserialize( trim( $decoded ), array( 'allowed_classes' => false ) ) : $decoded;
	}

	/**
	 * Decode a value only when it really is Sensei's base64 encoding.
	 *
	 * Sensei stores answers and feedback as base64_encode() output, but older versions, imports
	 * and direct writes can leave plain text. PHP's strict base64_decode() still skips spaces, so
	 * text such as "Good job" decodes to binary junk; that junk then fails the database write.
	 * A value counts as base64 only when it is canonical (round-trips exactly, no whitespace)
	 * and decodes to valid UTF-8 text.
	 *
	 * @param string $value Stored value.
	 * @return string|null Decoded text, or null when the value is not Sensei's base64.
	 */
	private function decode_sensei_base64( string $value ): ?string {
		if ( 0 !== strlen( $value ) % 4 || ! preg_match( '#^[A-Za-z0-9+/]+={0,2}$#', $value ) ) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Sensei's encoding.
		$decoded = base64_decode( $value, true );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Round-trip check.
		if ( false === $decoded || base64_encode( $decoded ) !== $value ) {
			return null;
		}

		if ( wp_check_invalid_utf8( $decoded ) !== $decoded || preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $decoded ) ) {
			return null;
		}

		return $decoded;
	}

	/**
	 * Whether a database table exists.
	 *
	 * @param string $table Table name.
	 * @return bool
	 */
	private function table_exists( string $table ): bool {
		global $wpdb;

		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
	}
}
