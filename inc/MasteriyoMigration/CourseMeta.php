<?php
/**
 * Masteriyo course settings to Tutor course meta.
 *
 * @package TutorLMSMigrationTool\MasteriyoMigration
 * @author Themeum <support@themeum.com>
 * @link https://themeum.com
 * @since 2.8.0
 */

namespace Themeum\TutorLMSMigrationTool\MasteriyoMigration;

use Themeum\TutorLMSMigrationTool\Interfaces\PostMeta;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CourseMeta class.
 */
class CourseMeta implements PostMeta {

	/**
	 * Tutor Pro add-ons used for course settings.
	 */
	const CONTENT_DRIP_ADDON = 'tutor-pro/addons/content-drip/content-drip.php';
	const ENROLLMENTS_ADDON  = 'tutor-pro/addons/enrollments/enrollments.php';

	/**
	 * Masteriyo's default first-time welcome message, which every course has.
	 */
	const DEFAULT_WELCOME_TITLE = 'Welcome to the Course.';

	/**
	 * Migrate a course's settings.
	 *
	 * @param int $post_id Course ID.
	 *
	 * @return void
	 */
	public function migrate( int $post_id ) {
		$this->migrate_duration( $post_id );
		$this->migrate_level( $post_id );
		$this->migrate_benefits( $post_id );
		$this->migrate_intro_video( $post_id );
		$this->migrate_featured( $post_id );
		$this->migrate_settings( $post_id );
		$this->report_unsupported( $post_id );
	}

	/**
	 * Duration in minutes → hours and minutes.
	 *
	 * @param int $post_id Course ID.
	 *
	 * @return void
	 */
	private function migrate_duration( int $post_id ) {
		$minutes = (int) get_post_meta( $post_id, '_duration', true );
		if ( $minutes <= 0 ) {
			return;
		}
		update_post_meta(
			$post_id,
			'_course_duration',
			array(
				'hours'   => (int) floor( $minutes / 60 ),
				'minutes' => $minutes % 60,
				'seconds' => 0,
			)
		);
	}

	/**
	 * Difficulty term → Tutor level.
	 *
	 * @param int $post_id Course ID.
	 *
	 * @return void
	 */
	private function migrate_level( int $post_id ) {
		$terms = CourseTaxonomies::get_terms( $post_id, CourseTaxonomies::DIFFICULTY );
		if ( empty( $terms ) ) {
			update_post_meta( $post_id, '_tutor_course_level', 'all_levels' );
			return;
		}

		$term   = $terms[0];
		$levels = function_exists( 'tutor_utils' ) ? tutor_utils()->course_levels() : array();
		$slug   = sanitize_key( $term->slug );

		if ( isset( $levels[ $slug ] ) ) {
			update_post_meta( $post_id, '_tutor_course_level', $slug );
			return;
		}

		update_post_meta( $post_id, '_tutor_course_level', 'all_levels' );
		Helper::report(
			'courses',
			sprintf(
				/* translators: 1: course, 2: difficulty name */
				__( 'Course %1$s: difficulty "%2$s" has no Tutor level and was set to All Levels.', 'tutor-lms-migration-tool' ),
				Helper::label( $post_id ),
				$term->name
			)
		);
	}

	/**
	 * Highlights list → benefits, one per line.
	 *
	 * @param int $post_id Course ID.
	 *
	 * @return void
	 */
	private function migrate_benefits( int $post_id ) {
		$highlights = (string) get_post_meta( $post_id, '_highlights', true );
		if ( '' === trim( wp_strip_all_tags( $highlights ) ) ) {
			return;
		}

		$lines = array();
		if ( preg_match_all( '#<li[^>]*>(.*?)</li>#is', $highlights, $matches ) ) {
			$lines = $matches[1];
		} else {
			$lines = preg_split( '/\r\n|\r|\n|<br\s*\/?>/i', $highlights );
		}

		$lines = array_filter(
			array_map(
				function ( $line ) {
					return trim( html_entity_decode( wp_strip_all_tags( $line ), ENT_QUOTES ) );
				},
				$lines
			)
		);

		if ( ! empty( $lines ) ) {
			update_post_meta( $post_id, '_tutor_course_benefits', implode( "\n", $lines ) );
		}
	}

	/**
	 * Featured video → course intro video.
	 *
	 * @param int $post_id Course ID.
	 *
	 * @return void
	 */
	private function migrate_intro_video( int $post_id ) {
		$source = (string) get_post_meta( $post_id, '_featured_video_source', true );
		$url    = (string) get_post_meta( $post_id, '_featured_video_url', true );
		$reason = '';
		$video  = Helper::tutor_video( $source, $url, 0, $reason );

		if ( $video ) {
			tutor_utils()->update_video( $post_id, $video );
		} elseif ( '' !== $reason ) {
			Helper::report(
				'courses',
				/* translators: 1: course, 2: reason */
				sprintf( __( 'Course %1$s: intro video not migrated, %2$s.', 'tutor-lms-migration-tool' ), Helper::label( $post_id ), $reason )
			);
		}
	}

	/**
	 * Featured flag. Tutor core has no featured course list; the flag is kept in the meta the
	 * Sensei migration writes, for themes that read it.
	 *
	 * @param int $post_id Course ID.
	 *
	 * @return void
	 */
	private function migrate_featured( int $post_id ) {
		$terms = CourseTaxonomies::get_terms( $post_id, CourseTaxonomies::VISIBILITY );
		$slugs = wp_list_pluck( $terms, 'slug' );
		if ( ! in_array( 'featured', $slugs, true ) ) {
			return;
		}

		update_post_meta( $post_id, '_tutor_is_featured', 'yes' );
		Helper::report(
			'courses',
			sprintf(
				/* translators: %s: course */
				__( 'Course %s is featured in Masteriyo. Tutor has no featured course list; the flag is kept in the _tutor_is_featured meta.', 'tutor-lms-migration-tool' ),
				Helper::label( $post_id )
			)
		);
	}

	/**
	 * Enrollment limit, expiry, enrollment window, closed courses and sequential flow.
	 *
	 * @param int $post_id Course ID.
	 *
	 * @return void
	 */
	private function migrate_settings( int $post_id ) {
		$settings = get_post_meta( $post_id, '_tutor_course_settings', true );
		$settings = is_array( $settings ) ? $settings : array();

		$settings['maximum_students'] = max( 0, (int) get_post_meta( $post_id, '_enrollment_limit', true ) );

		if ( Helper::to_bool( get_post_meta( $post_id, '_enrollment_expiration_enabled', true ) ) ) {
			$settings['enrollment_expiry'] = max( 0, (int) get_post_meta( $post_id, '_enrollment_expiration_duration', true ) );
		}

		$has_enrollment_addon = Helper::is_tutor_addon_enabled( self::ENROLLMENTS_ADDON );

		// Closed course: enrolled students keep access, nobody new can enroll.
		if ( 'close' === get_post_meta( $post_id, '_access_mode', true ) ) {
			if ( $has_enrollment_addon ) {
				$settings['pause_enrollment'] = 'yes';
			} else {
				Helper::report(
					'courses',
					sprintf(
						/* translators: %s: course */
						__( 'Course %s is closed in Masteriyo. Closing enrollment needs Tutor Pro\'s Enrollments add-on, so the Tutor course accepts new enrollments.', 'tutor-lms-migration-tool' ),
						Helper::label( $post_id )
					)
				);
			}
		}

		// Enrollment window.
		$opens  = Helper::date_meta_utc( $post_id, '_enrollment_opens_on' );
		$closes = Helper::date_meta_utc( $post_id, '_enrollment_closes_on' );
		if ( '' !== $opens || '' !== $closes ) {
			if ( $has_enrollment_addon ) {
				$settings['course_enrollment_period'] = 'yes';
				$settings['enrollment_starts_at']     = '' !== $opens ? Helper::utc_to_site( $opens ) : '';
				$settings['enrollment_ends_at']       = '' !== $closes ? Helper::utc_to_site( $closes ) : '';
			} else {
				Helper::report(
					'courses',
					sprintf(
						/* translators: %s: course */
						__( 'Course %s has enrollment open/close dates. They need Tutor Pro\'s Enrollments add-on and were not migrated.', 'tutor-lms-migration-tool' ),
						Helper::label( $post_id )
					)
				);
			}
		}

		// Sequential flow.
		if ( 'sequential' === get_post_meta( $post_id, '_flow', true ) ) {
			if ( Helper::is_tutor_addon_enabled( self::CONTENT_DRIP_ADDON ) ) {
				$settings['enable_content_drip'] = 1;
				$settings['content_drip_type']   = 'unlock_sequentially';
			} else {
				Helper::report(
					'courses',
					sprintf(
						/* translators: %s: course */
						__( 'Course %s uses sequential flow. Tutor Pro\'s Content Drip add-on is not active, so its lessons can be opened in any order.', 'tutor-lms-migration-tool' ),
						Helper::label( $post_id )
					)
				);
			}
		}

		update_post_meta( $post_id, '_tutor_course_settings', $settings );
	}

	/**
	 * Report settings Tutor cannot represent.
	 *
	 * @param int $post_id Course ID.
	 *
	 * @return void
	 */
	private function report_unsupported( int $post_id ) {
		$unsupported = array();

		if ( Helper::to_bool( get_post_meta( $post_id, '_enable_cohort_mode', true ) ) ) {
			$unsupported[] = __( 'cohort mode', 'tutor-lms-migration-tool' );
		}
		$start = Helper::date_meta_utc( $post_id, '_course_start_date' );
		if ( '' !== $start ) {
			/* translators: %s: date */
			$unsupported[] = sprintf( __( 'course start date %s', 'tutor-lms-migration-tool' ), Helper::utc_to_site( $start ) );
		}
		$end = Helper::date_meta_utc( $post_id, '_end_date' );
		if ( '' !== $end && Helper::to_bool( get_post_meta( $post_id, '_enable_end_date', true ) ) ) {
			/* translators: %s: date */
			$unsupported[] = sprintf( __( 'course end date %s', 'tutor-lms-migration-tool' ), Helper::utc_to_site( $end ) );
		}
		if ( (int) get_post_meta( $post_id, '_fake_enrolled_count', true ) > 0 ) {
			$unsupported[] = __( 'fake enrolled count', 'tutor-lms-migration-tool' );
		}
		if ( '' !== trim( (string) get_post_meta( $post_id, '_course_badge', true ) ) ) {
			$unsupported[] = __( 'course badge', 'tutor-lms-migration-tool' );
		}
		$welcome = maybe_unserialize( get_post_meta( $post_id, '_welcome_message_to_first_time_user', true ) );
		if ( is_array( $welcome ) && ! empty( $welcome['enabled'] ) && self::DEFAULT_WELCOME_TITLE !== ( $welcome['title'] ?? '' ) ) {
			$unsupported[] = __( 'welcome message', 'tutor-lms-migration-tool' );
		}
		$custom_fields = maybe_unserialize( get_post_meta( $post_id, '_custom_fields', true ) );
		if ( ! empty( $custom_fields ) ) {
			$unsupported[] = __( 'custom fields', 'tutor-lms-migration-tool' );
		}
		if ( '0' === (string) get_post_meta( $post_id, '_show_curriculum', true ) ) {
			$unsupported[] = __( 'hidden curriculum', 'tutor-lms-migration-tool' );
		}
		if ( Helper::to_bool( get_post_meta( $post_id, '_review_after_course_completion', true ) ) ) {
			$unsupported[] = __( 'reviews only after completion', 'tutor-lms-migration-tool' );
		}
		if ( Helper::to_bool( get_post_meta( $post_id, '_enable_course_retake', true ) ) ) {
			$unsupported[] = __( 'course retake (set Tutor\'s global course retake option instead)', 'tutor-lms-migration-tool' );
		}

		if ( empty( $unsupported ) ) {
			return;
		}

		Helper::report(
			'courses',
			sprintf(
				/* translators: 1: course, 2: settings */
				__( 'Course %1$s: settings with no Tutor equivalent were not migrated: %2$s.', 'tutor-lms-migration-tool' ),
				Helper::label( $post_id ),
				implode( ', ', $unsupported )
			)
		);
	}
}
