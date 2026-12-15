<?php
/**
 * Masteriyo course announcements to Tutor announcements.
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
 * Announcements class.
 */
class Announcements {

	/**
	 * Map entity.
	 */
	const ENTITY = 'announcement';

	/**
	 * Convert a course's announcements in place: post type and parent change, the rest is kept.
	 *
	 * @param int $course_id Course ID.
	 *
	 * @return int Announcements converted.
	 */
	public static function migrate( int $course_id ): int {
		global $wpdb;

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_course_id'
				WHERE p.post_type = %s AND pm.meta_value = %s AND p.post_status NOT IN ('trash', 'auto-draft')",
				Helper::ANNOUNCEMENT,
				(string) $course_id
			)
		);

		$tutor_type = function_exists( 'tutor' ) && ! empty( tutor()->announcement_post_type ) ? tutor()->announcement_post_type : 'tutor_announcements';
		$converted  = 0;

		foreach ( $ids as $id ) {
			$id = (int) $id;
			$wpdb->update(
				$wpdb->posts,
				array(
					'post_type'   => $tutor_type,
					'post_parent' => $course_id,
				),
				array( 'ID' => $id ),
				array( '%s', '%d' ),
				array( '%d' )
			);
			clean_post_cache( $id );
			Helper::map()->set( self::ENTITY, $id, $id );
			++$converted;
		}

		return $converted;
	}
}
