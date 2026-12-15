<?php
/**
 * Masteriyo instructors, students, profiles and managers.
 *
 * Masteriyo roles are kept: users get Tutor's role and meta next to them.
 *
 * @package TutorLMSMigrationTool\MasteriyoMigration
 * @author Themeum <support@themeum.com>
 * @link https://themeum.com
 * @since 2.8.0
 */

namespace Themeum\TutorLMSMigrationTool\MasteriyoMigration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Users class.
 */
class Users {

	/**
	 * Masteriyo roles.
	 */
	const INSTRUCTOR_ROLE = 'masteriyo_instructor';
	const STUDENT_ROLE    = 'masteriyo_student';
	const MANAGER_ROLE    = 'masteriyo_manager';

	/**
	 * Masteriyo's user_status for an instructor waiting for approval.
	 */
	const STATUS_INACTIVE = 1000;

	/**
	 * Option holding whether managers were reported in this run.
	 */
	const MANAGERS_REPORTED_OPT = 'tlmt_masteriyo_managers_reported';

	/**
	 * Tutor instructor status a Masteriyo user should get, or '' when none.
	 *
	 * @param \WP_User $user User.
	 *
	 * @return string approved, pending or ''.
	 */
	public static function instructor_status( \WP_User $user ): string {
		$apply = (string) get_user_meta( $user->ID, '_instructor_apply_status', true );

		if ( in_array( self::INSTRUCTOR_ROLE, (array) $user->roles, true ) ) {
			if ( Helper::to_bool( get_user_meta( $user->ID, '_approved', true ) ) ) {
				return 'approved';
			}
			return self::STATUS_INACTIVE === (int) $user->user_status ? 'pending' : 'approved';
		}

		if ( 'applied' === $apply ) {
			return 'pending';
		}

		return '';
	}

	/**
	 * Make a user a Tutor instructor. An existing Tutor instructor keeps their status, except that
	 * a pending one is approved when Masteriyo approved them.
	 *
	 * @param int    $user_id User ID.
	 * @param string $status  approved or pending.
	 *
	 * @return bool
	 */
	public static function make_instructor( int $user_id, string $status = 'approved' ): bool {
		$user = get_userdata( $user_id );
		if ( ! $user || ! function_exists( 'tutor_utils' ) ) {
			return false;
		}

		$current = (string) get_user_meta( $user_id, '_tutor_instructor_status', true );

		if ( 'approved' === $current || ( 'pending' === $current && 'pending' === $status ) ) {
			self::migrate_profile( $user_id );
			return true;
		}

		if ( 'approved' === $status ) {
			tutor_utils()->add_instructor_role( $user_id );
			update_user_meta( $user_id, '_tutor_instructor_status', 'approved' );
			update_user_meta( $user_id, '_tutor_instructor_approved', tutor_time() );
		} else {
			update_user_meta( $user_id, '_tutor_instructor_status', 'pending' );
		}

		if ( ! get_user_meta( $user_id, '_is_tutor_instructor', true ) ) {
			update_user_meta( $user_id, '_is_tutor_instructor', tutor_time() );
		}

		self::migrate_profile( $user_id );
		return true;
	}

	/**
	 * Make a course's author an instructor (approved: they published a course) and link the course once.
	 *
	 * @param int $course_id Course ID.
	 *
	 * @return void
	 */
	public static function migrate_course_author( int $course_id ) {
		$author_id = (int) get_post_field( 'post_author', $course_id );
		$author    = $author_id > 0 ? get_userdata( $author_id ) : false;
		if ( ! $author ) {
			return;
		}

		$status = self::instructor_status( $author );
		self::make_instructor( $author_id, '' === $status ? 'approved' : $status );
		self::link_course( $author_id, $course_id );
	}

	/**
	 * Add one `_tutor_instructor_course_id` row for an instructor and course.
	 *
	 * @param int $user_id   User ID.
	 * @param int $course_id Course ID.
	 *
	 * @return void
	 */
	public static function link_course( int $user_id, int $course_id ) {
		$linked = array_map( 'intval', (array) get_user_meta( $user_id, '_tutor_instructor_course_id', false ) );
		if ( ! in_array( $course_id, $linked, true ) ) {
			add_user_meta( $user_id, '_tutor_instructor_course_id', $course_id );
		}
	}

	/**
	 * Convert every Masteriyo instructor and pending applicant.
	 *
	 * @return int Users converted.
	 */
	public static function convert_all_instructors(): int {
		$users = get_users(
			array(
				'role__in' => array( self::INSTRUCTOR_ROLE ),
				'fields'   => 'all',
			)
		);

		$applicants = get_users(
			array(
				'meta_key'   => '_instructor_apply_status', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => 'applied', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'fields'     => 'all',
			)
		);

		$converted = 0;
		$seen      = array();
		foreach ( array_merge( $users, $applicants ) as $user ) {
			if ( isset( $seen[ $user->ID ] ) ) {
				continue;
			}
			$seen[ $user->ID ] = true;

			$status = self::instructor_status( $user );
			if ( '' !== $status && self::make_instructor( (int) $user->ID, $status ) ) {
				++$converted;
			}
		}

		return $converted;
	}

	/**
	 * Copy a user's Masteriyo profile picture, bio and links, without overwriting Tutor values.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return void
	 */
	public static function migrate_profile( int $user_id ) {
		$photo = (int) get_user_meta( $user_id, '_profile_image_id', true );
		if ( $photo > 0 && 'attachment' === get_post_type( $photo ) ) {
			self::set_if_empty( $user_id, '_tutor_profile_photo', $photo );
		}

		$fields = array(
			'_public_profile_biographical_info' => '_tutor_profile_bio',
			'_public_profile_facebook_url'      => '_tutor_profile_facebook',
			'_public_profile_website_url'       => '_tutor_profile_website',
			'_public_profile_linkedin_url'      => '_tutor_profile_linkedin',
		);
		foreach ( $fields as $source => $target ) {
			$value = trim( (string) get_user_meta( $user_id, $source, true ) );
			if ( '' === $value ) {
				continue;
			}
			$value = '_tutor_profile_bio' === $target ? wp_kses_post( $value ) : esc_url_raw( $value );
			self::set_if_empty( $user_id, $target, $value );
		}
	}

	/**
	 * Make a user a Tutor student, keeping the earliest student time.
	 *
	 * @param int $user_id   User ID.
	 * @param int $timestamp Unix time the user became a student.
	 *
	 * @return void
	 */
	public static function make_student( int $user_id, int $timestamp ) {
		$timestamp = $timestamp > 0 ? $timestamp : time();
		$current   = get_user_meta( $user_id, '_is_tutor_student', true );
		$current   = is_numeric( $current ) ? (int) $current : (int) strtotime( (string) $current );

		if ( $current <= 0 || $timestamp < $current ) {
			update_user_meta( $user_id, '_is_tutor_student', $timestamp );
		}

		self::migrate_profile( $user_id );
	}

	/**
	 * Report Masteriyo managers once per run.
	 *
	 * @return void
	 */
	public static function report_managers() {
		if ( get_option( self::MANAGERS_REPORTED_OPT ) ) {
			return;
		}
		update_option( self::MANAGERS_REPORTED_OPT, 1, false );

		$managers = get_users(
			array(
				'role__in' => array( self::MANAGER_ROLE ),
				'fields'   => array( 'ID', 'user_login' ),
			)
		);
		foreach ( $managers as $manager ) {
			Helper::report(
				'courses',
				sprintf(
					/* translators: 1: user login, 2: user ID */
					__( 'User %1$s (#%2$d) is a Masteriyo manager. Tutor LMS has no manager role; the account and its other roles are unchanged.', 'tutor-lms-migration-tool' ),
					$manager->user_login,
					$manager->ID
				)
			);
		}
	}

	/**
	 * Set user meta only when it has no value.
	 *
	 * @param int    $user_id User ID.
	 * @param string $key     Meta key.
	 * @param mixed  $value   Value.
	 *
	 * @return void
	 */
	private static function set_if_empty( int $user_id, string $key, $value ) {
		$current = get_user_meta( $user_id, $key, true );
		if ( '' === $current || null === $current || false === $current ) {
			update_user_meta( $user_id, $key, $value );
		}
	}
}
