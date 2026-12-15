<?php
/**
 * Masteriyo wishlist items to Tutor course wishlists.
 *
 * A Masteriyo wishlist item is an `mto-wishlist-item` post: author = student, parent = course.
 * Tutor keeps one `_tutor_course_wishlist` user meta row per course. Source posts are kept.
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
 * Wishlists class.
 */
class Wishlists {

	/**
	 * Map entity.
	 */
	const ENTITY = 'wishlist';

	/**
	 * Tutor user meta key.
	 */
	const META_KEY = '_tutor_course_wishlist';

	/**
	 * Wishlist items still to process whose course is migrated.
	 *
	 * @param int $limit Most to return.
	 *
	 * @return array
	 */
	public static function pending( int $limit ): array {
		global $wpdb;

		$not_done = Helper::map()->not_exists_sql( self::ENTITY, 'p.ID' );
		$migrated = Helper::map()->migrated_sql( CourseMigrator::ENTITY, 'p.post_parent' );

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_author, p.post_parent FROM {$wpdb->posts} p WHERE p.post_type = %s AND {$migrated} AND {$not_done} ORDER BY p.ID ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				Helper::WISHLIST,
				$limit
			)
		);
	}

	/**
	 * Wishlist items of migrated courses, processed or not.
	 *
	 * @return int
	 */
	public static function count_total(): int {
		global $wpdb;

		$migrated = Helper::map()->migrated_sql( CourseMigrator::ENTITY, 'p.post_parent' );
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(p.ID) FROM {$wpdb->posts} p WHERE p.post_type = %s AND {$migrated}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				Helper::WISHLIST
			)
		);
	}

	/**
	 * Migrate a batch of wishlist items.
	 *
	 * @param int $limit Batch size.
	 *
	 * @return int Failures.
	 */
	public static function run_batch( int $limit ): int {
		$failed = 0;
		foreach ( self::pending( $limit ) as $item ) {
			try {
				self::migrate_item( $item );
			} catch ( \Throwable $e ) {
				++$failed;
				Helper::map()->set( self::ENTITY, (int) $item->ID, 0, MigrationMap::STATUS_FAILED, $e->getMessage() );
				Helper::fail(
					'enrollments',
					sprintf(
						/* translators: 1: wishlist item ID, 2: error */
						__( 'Wishlist item #%1$d failed: %2$s', 'tutor-lms-migration-tool' ),
						(int) $item->ID,
						$e->getMessage()
					)
				);
			}
		}
		return $failed;
	}

	/**
	 * Add one wishlist item to the student's Tutor wishlist.
	 *
	 * @param object $item Item row (ID, post_author, post_parent).
	 *
	 * @return void
	 */
	public static function migrate_item( $item ) {
		global $wpdb;

		$user_id   = (int) $item->post_author;
		$course_id = (int) $item->post_parent;

		if ( $user_id <= 0 || ! get_userdata( $user_id ) ) {
			Helper::map()->set( self::ENTITY, (int) $item->ID, 0, MigrationMap::STATUS_SKIPPED, 'no user' );
			return;
		}

		$exists = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT umeta_id FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s AND meta_value = %d LIMIT 1",
				$user_id,
				self::META_KEY,
				$course_id
			)
		);
		if ( ! $exists ) {
			add_user_meta( $user_id, self::META_KEY, $course_id );
		}

		Helper::map()->set( self::ENTITY, (int) $item->ID, $course_id, MigrationMap::STATUS_MIGRATED );
	}
}
