<?php
/**
 * Masteriyo course progress to Tutor lesson and course completion.
 *
 * Masteriyo keeps progress in `masteriyo_user_activities`: one `course_progress` row per
 * (user, course) run, with `lesson` and `quiz` rows under it (`parent_id`). Quiz completion is
 * not written: Tutor derives it from the migrated attempts.
 *
 * @package TutorLMSMigrationTool\MasteriyoMigration
 * @author Themeum <support@themeum.com>
 * @link https://themeum.com
 * @since 2.8.0
 */

namespace Themeum\TutorLMSMigrationTool\MasteriyoMigration;

use Themeum\TutorLMSMigrationTool\Interfaces\StudentProgress as StudentProgressInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * StudentProgress class.
 */
class StudentProgress implements StudentProgressInterface {

	/**
	 * Migrate a student's progress in a course.
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id   User ID.
	 *
	 * @return void
	 */
	public function migrate( int $course_id, int $user_id = 0 ) {
		global $wpdb;

		if ( $user_id <= 0 ) {
			return;
		}

		$table = $wpdb->prefix . 'masteriyo_user_activities';

		// The latest run of the course: a retaken course keeps only its current progress.
		$progress = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE user_id = %d AND item_id = %d AND activity_type = 'course_progress' ORDER BY id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$user_id,
				$course_id
			)
		);
		if ( ! $progress ) {
			return;
		}

		$lessons = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT item_id, completed_at, modified_at FROM {$table} WHERE user_id = %d AND parent_id = %d AND activity_type = 'lesson' AND activity_status = 'completed'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$user_id,
				(int) $progress->id
			)
		);

		foreach ( $lessons as $lesson ) {
			$lesson_id = (int) $lesson->item_id;
			if ( tutor()->lesson_post_type !== get_post_type( $lesson_id ) ) {
				continue;
			}
			$time = Helper::utc_to_timestamp( $lesson->completed_at );
			$time = $time > 0 ? $time : Helper::utc_to_timestamp( $lesson->modified_at );
			update_user_meta( $user_id, '_tutor_completed_lesson_id_' . $lesson_id, $time > 0 ? $time : time() );
		}

		if ( 'completed' === $progress->activity_status ) {
			$completed_at = '' !== Helper::utc_to_site( $progress->completed_at ) ? $progress->completed_at : $progress->modified_at;
			self::mark_course_complete( $course_id, $user_id, (string) $completed_at );
		}
	}

	/**
	 * Add Tutor's course completion comment once, dated at the Masteriyo completion.
	 *
	 * @param int    $course_id    Course ID.
	 * @param int    $user_id      User ID.
	 * @param string $completed_at Completion time, UTC.
	 *
	 * @return void
	 */
	public static function mark_course_complete( int $course_id, int $user_id, string $completed_at ) {
		global $wpdb;

		$exists = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT comment_ID FROM {$wpdb->comments} WHERE comment_post_ID = %d AND user_id = %d AND comment_type = 'course_completed' AND comment_agent = 'TutorLMSPlugin' LIMIT 1",
				$course_id,
				$user_id
			)
		);
		if ( $exists ) {
			return;
		}

		$date_gmt = '' !== Helper::utc_to_site( $completed_at ) ? $completed_at : current_time( 'mysql', true );

		do {
			$hash     = substr( md5( wp_generate_password( 32 ) . $date_gmt . $course_id . $user_id ), 0, 16 );
			$has_hash = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(comment_ID) FROM {$wpdb->comments} WHERE comment_agent = 'TutorLMSPlugin' AND comment_type = 'course_completed' AND comment_content = %s",
					$hash
				)
			);
		} while ( $has_hash > 0 );

		$wpdb->insert(
			$wpdb->comments,
			array(
				'comment_post_ID'  => $course_id,
				'comment_author'   => $user_id,
				'comment_date'     => get_date_from_gmt( $date_gmt ),
				'comment_date_gmt' => $date_gmt,
				'comment_content'  => $hash,
				'comment_approved' => 'approved',
				'comment_agent'    => 'TutorLMSPlugin',
				'comment_type'     => 'course_completed',
				'user_id'          => $user_id,
			)
		);
	}
}
