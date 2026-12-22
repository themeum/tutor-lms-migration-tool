<?php
/**
 * Masteriyo enrollments to Tutor enrollments, with each student's progress and quiz attempts,
 * then wishlists.
 *
 * Masteriyo enrollments are `user_course` rows in `masteriyo_user_items` (dates in UTC, user_id
 * CHAR(32) that holds a session key for guests). Each row is processed once (map entity
 * `enrollment`), only for courses already migrated.
 *
 * @package TutorLMSMigrationTool\MasteriyoMigration
 * @author Themeum <support@themeum.com>
 * @link https://themeum.com
 * @since 2.8.0
 */

namespace Themeum\TutorLMSMigrationTool\MasteriyoMigration;

use Themeum\TutorLMSMigrationTool\MigrationMap;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Enrollments class.
 */
class Enrollments {

	/**
	 * Map entity.
	 */
	const ENTITY = 'enrollment';

	/**
	 * Meta on the Tutor enrollment holding the Masteriyo user item ID.
	 */
	const SOURCE_META = '_tlmt_masteriyo_user_item_id';

	/**
	 * Option: role-only students were handled in this run.
	 */
	const ROLE_ONLY_DONE_OPT = 'tlmt_masteriyo_role_only_students_done';

	/**
	 * Masteriyo user items table.
	 *
	 * @return string
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'masteriyo_user_items';
	}

	/**
	 * Enrollment rows still to process whose course is migrated.
	 *
	 * @param int $limit Most to return.
	 *
	 * @return array
	 */
	public static function pending( int $limit ): array {
		global $wpdb;

		$table    = self::table();
		$not_done = Helper::map()->not_exists_sql( self::ENTITY, 'ui.id' );
		$migrated = Helper::map()->migrated_sql( CourseMigrator::ENTITY, 'ui.item_id' );

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ui.* FROM {$table} ui WHERE ui.item_type = 'user_course' AND {$migrated} AND {$not_done} ORDER BY ui.id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$limit
			)
		);
	}

	/**
	 * Enrollment rows of migrated courses, processed or not.
	 *
	 * @return int
	 */
	public static function count_total(): int {
		global $wpdb;

		$table    = self::table();
		$migrated = Helper::map()->migrated_sql( CourseMigrator::ENTITY, 'ui.item_id' );
		return (int) $wpdb->get_var( "SELECT COUNT(ui.id) FROM {$table} ui WHERE ui.item_type = 'user_course' AND {$migrated}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Item meta value of a user item.
	 *
	 * @param int    $item_id User item ID.
	 * @param string $key     Meta key.
	 *
	 * @return string
	 */
	public static function item_meta( int $item_id, string $key ): string {
		global $wpdb;
		return (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->prefix}masteriyo_user_itemmeta WHERE user_item_id = %d AND meta_key = %s LIMIT 1",
				$item_id,
				$key
			)
		);
	}

	/**
	 * Run one batch.
	 *
	 * @param int $batch_size Batch size.
	 *
	 * @return array{has_more:bool, migrated:int, failed:int, total:int, remaining:int, batch_size:int}
	 */
	public static function run_batch( int $batch_size ): array {
		$failed = 0;
		$rows   = self::pending( $batch_size );

		foreach ( $rows as $row ) {
			try {
				( new self() )->migrate_row( $row );
			} catch ( \Throwable $e ) {
				++$failed;
				Helper::map()->set( self::ENTITY, (int) $row->id, 0, MigrationMap::STATUS_FAILED, $e->getMessage() );
				Helper::fail(
					'enrollments',
					sprintf(
						/* translators: 1: user ID, 2: course, 3: error */
						__( 'Enrollment of user %1$s in course %2$s failed: %3$s', 'tutor-lms-migration-tool' ),
						$row->user_id,
						Helper::label( (int) $row->item_id ),
						$e->getMessage()
					)
				);
			}
		}

		// Wishlists follow the enrollments, in the room left in this batch.
		$room = $batch_size - count( $rows );
		if ( $room > 0 ) {
			$failed += Wishlists::run_batch( $room );
		}

		$has_more = count( self::pending( 1 ) ) > 0 || count( Wishlists::pending( 1 ) ) > 0;
		if ( ! $has_more ) {
			self::migrate_role_only_students();
			self::report_guests();
		}

		$total     = self::count_total() + Wishlists::count_total();
		$processed = Helper::map()->count( self::ENTITY ) + Helper::map()->count( Wishlists::ENTITY );

		return array(
			'has_more'   => $has_more,
			'migrated'   => min( $processed, $total ),
			'failed'     => $failed,
			'total'      => $total,
			'remaining'  => max( 0, $total - $processed ),
			'batch_size' => $batch_size,
		);
	}

	/**
	 * Migrate one enrollment row with the student's progress and attempts in that course.
	 *
	 * @param object $row User item row.
	 *
	 * @return void
	 */
	public function migrate_row( $row ) {
		$item_id   = (int) $row->id;
		$course_id = (int) $row->item_id;

		if ( ! Helper::is_registered_user( $row->user_id ) ) {
			Helper::map()->set( self::ENTITY, $item_id, 0, MigrationMap::STATUS_SKIPPED, 'guest' );
			return;
		}

		$user_id = (int) $row->user_id;
		if ( ! get_userdata( $user_id ) ) {
			Helper::map()->set( self::ENTITY, $item_id, 0, MigrationMap::STATUS_SKIPPED, 'user deleted' );
			Helper::report(
				'enrollments',
				sprintf(
					/* translators: 1: user ID, 2: course */
					__( 'Enrollment of deleted user #%1$d in course %2$s was not migrated.', 'tutor-lms-migration-tool' ),
					$user_id,
					Helper::label( $course_id )
				)
			);
			return;
		}

		$enrollment_id = $this->enroll( $row, $user_id, $course_id );

		( new StudentProgress() )->migrate( $course_id, $user_id );
		( new QuizAttempts() )->migrate( $course_id, $user_id );

		$group_id = (int) self::item_meta( $item_id, '_group_id' );
		if ( $group_id > 0 ) {
			Helper::report(
				'enrollments',
				sprintf(
					/* translators: 1: user ID, 2: course, 3: group ID */
					__( 'User #%1$d was enrolled in course %2$s through Masteriyo group #%3$d. The enrollment was migrated; Tutor LMS has no groups.', 'tutor-lms-migration-tool' ),
					$user_id,
					Helper::label( $course_id ),
					$group_id
				)
			);
		}

		Helper::map()->set( self::ENTITY, $item_id, $enrollment_id, MigrationMap::STATUS_MIGRATED, self::item_meta( $item_id, '_order_id' ) );
	}

	/**
	 * Create or reuse the Tutor enrollment.
	 *
	 * @param object $row       User item row.
	 * @param int    $user_id   User ID.
	 * @param int    $course_id Course ID.
	 *
	 * @throws \RuntimeException When the enrollment cannot be created.
	 *
	 * @return int Enrollment post ID.
	 */
	private function enroll( $row, int $user_id, int $course_id ): int {
		$item_id    = (int) $row->id;
		$start_utc  = '' !== Helper::utc_to_site( $row->date_start ) ? (string) $row->date_start : '';
		$start_time = Helper::utc_to_timestamp( $start_utc );
		$end_time   = Helper::utc_to_timestamp( $row->date_end );
		$expired    = $end_time > 0 && $end_time < time();
		$status     = ( 'active' === $row->status && ! $expired ) ? 'completed' : 'cancel';

		if ( '' === $start_utc ) {
			$start_utc = current_time( 'mysql', true );
			Helper::report(
				'enrollments',
				sprintf(
					/* translators: 1: user ID, 2: course */
					__( 'Enrollment of user #%1$d in course %2$s has no start date; the migration date was used.', 'tutor-lms-migration-tool' ),
					$user_id,
					Helper::label( $course_id )
				)
			);
		}
		if ( $expired ) {
			Helper::report(
				'enrollments',
				sprintf(
					/* translators: 1: user ID, 2: course */
					__( 'Enrollment of user #%1$d in course %2$s had expired in Masteriyo and was migrated as cancelled.', 'tutor-lms-migration-tool' ),
					$user_id,
					Helper::label( $course_id )
				)
			);
		}

		$enrollment_id = self::find_enrollment( $user_id, $course_id );
		if ( ! $enrollment_id ) {
			$enrollment_id = self::insert_enrollment( $user_id, $course_id, $status, $start_utc, 'tutor-enrolled-' . $item_id );
		}

		update_post_meta( $enrollment_id, self::SOURCE_META, $item_id );
		update_post_meta( $enrollment_id, '_tutor_enrolled_by', $this->enrolled_by( $item_id ) );

		Users::make_student( $user_id, $start_time > 0 ? $start_time : time() );

		self::clear_enrollment_cache( $user_id, $course_id );

		return $enrollment_id;
	}

	/**
	 * How the user was enrolled: order, admin or self.
	 *
	 * @param int $item_id User item ID.
	 *
	 * @return string
	 */
	private function enrolled_by( int $item_id ): string {
		$source   = self::item_meta( $item_id, '_source' );
		$order_id = (int) self::item_meta( $item_id, '_order_id' );

		if ( 'manual' === $source ) {
			return 'admin';
		}
		if ( $order_id > 0 ) {
			$created_via = (string) get_post_meta( $order_id, '_created_via', true );
			return 0 === strpos( $created_via, 'manual-enrollment' ) ? 'admin' : 'order';
		}
		return 'automatic' === $source ? 'order' : 'self';
	}

	/**
	 * The student's Tutor enrollment in a course, or 0.
	 *
	 * @param int $user_id   User ID.
	 * @param int $course_id Course ID.
	 *
	 * @return int
	 */
	public static function find_enrollment( int $user_id, int $course_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'tutor_enrolled' AND post_author = %d AND post_parent = %d ORDER BY ID DESC LIMIT 1",
				$user_id,
				$course_id
			)
		);
	}

	/**
	 * Insert a Tutor enrollment post without firing save hooks.
	 *
	 * @param int    $user_id   User ID.
	 * @param int    $course_id Course ID.
	 * @param string $status    completed, pending or cancel.
	 * @param string $date_gmt  Enrollment time, UTC.
	 * @param string $name      Post slug.
	 *
	 * @throws \RuntimeException When the insert fails.
	 *
	 * @return int Enrollment post ID.
	 */
	public static function insert_enrollment( int $user_id, int $course_id, string $status, string $date_gmt, string $name ): int {
		global $wpdb;

		$inserted = $wpdb->insert(
			$wpdb->posts,
			array(
				'post_type'             => 'tutor_enrolled',
				/* translators: %s: course title */
				'post_title'            => sprintf( __( 'Course Enrolled – %s', 'tutor-lms-migration-tool' ), get_the_title( $course_id ) ),
				'post_status'           => $status,
				'post_author'           => $user_id,
				'post_parent'           => $course_id,
				'post_date'             => get_date_from_gmt( $date_gmt ),
				'post_date_gmt'         => $date_gmt,
				'post_modified'         => get_date_from_gmt( $date_gmt ),
				'post_modified_gmt'     => $date_gmt,
				'post_content'          => '',
				'post_excerpt'          => '',
				'to_ping'               => '',
				'pinged'                => '',
				'post_content_filtered' => '',
				'post_name'             => $name,
				'guid'                  => '',
				'comment_status'        => 'closed',
				'ping_status'           => 'closed',
			)
		);
		if ( ! $inserted ) {
			throw new \RuntimeException( 'The enrollment could not be created: ' . esc_html( $wpdb->last_error ) );
		}

		$enrollment_id = (int) $wpdb->insert_id;
		clean_post_cache( $enrollment_id );
		self::clear_enrollment_cache( $user_id, $course_id );

		return $enrollment_id;
	}

	/**
	 * Clear Tutor's cached enrollment check for a student and course.
	 *
	 * @param int $user_id   User ID.
	 * @param int $course_id Course ID.
	 *
	 * @return void
	 */
	public static function clear_enrollment_cache( int $user_id, int $course_id ) {
		if ( class_exists( '\Tutor\Cache\TutorCache' ) ) {
			\Tutor\Cache\TutorCache::set( "tutor_is_enrolled_{$course_id}_{$user_id}_1", false );
			\Tutor\Cache\TutorCache::set( "tutor_is_enrolled_{$course_id}_{$user_id}_", false );
		}
	}

	/**
	 * Users with the Masteriyo student role and no enrollment become Tutor students too.
	 *
	 * @return void
	 */
	public static function migrate_role_only_students() {
		if ( get_option( self::ROLE_ONLY_DONE_OPT ) ) {
			return;
		}

		$users = get_users(
			array(
				'role__in' => array( Users::STUDENT_ROLE ),
				'fields'   => array( 'ID', 'user_registered' ),
			)
		);
		foreach ( $users as $user ) {
			if ( ! get_user_meta( $user->ID, '_is_tutor_student', true ) ) {
				Users::make_student( (int) $user->ID, (int) strtotime( $user->user_registered . ' UTC' ) );
			}
		}

		update_option( self::ROLE_ONLY_DONE_OPT, 1, false );
	}

	/**
	 * Report guest enrollments once, as a count.
	 *
	 * @return void
	 */
	private static function report_guests() {
		global $wpdb;

		$table  = MigrationMap::table();
		$guests = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(id) FROM {$table} WHERE lms = %s AND entity = %s AND note = 'guest'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				Helper::LMS,
				self::ENTITY
			)
		);
		if ( $guests > 0 && ! get_option( 'tlmt_masteriyo_guests_reported' ) ) {
			update_option( 'tlmt_masteriyo_guests_reported', 1, false );
			Helper::report(
				'enrollments',
				sprintf(
					/* translators: %d: count */
					_n( '%d guest enrollment (no user account) was not migrated.', '%d guest enrollments (no user account) were not migrated.', $guests, 'tutor-lms-migration-tool' ),
					$guests
				)
			);
		}
	}
}
