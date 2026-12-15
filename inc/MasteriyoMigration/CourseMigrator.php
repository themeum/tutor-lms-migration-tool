<?php
/**
 * Migrates one Masteriyo course with its curriculum.
 *
 * Every step before the course's own conversion is idempotent, and the course post type is
 * changed last, so a course that fails part-way stays a Masteriyo course and is retried as a
 * whole on the next run.
 *
 * @package TutorLMSMigrationTool\MasteriyoMigration
 * @author Themeum <support@themeum.com>
 * @link https://themeum.com
 * @since 2.8.0
 */

namespace Themeum\TutorLMSMigrationTool\MasteriyoMigration;

use Themeum\TutorLMSMigrationTool\Factories\ProductFactory;
use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Quizzes\QuestionMigrator;
use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Quizzes\QuizMeta;
use Themeum\TutorLMSMigrationTool\MigrationMap;
use Themeum\TutorLMSMigrationTool\MigrationTypes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CourseMigrator class.
 */
class CourseMigrator {

	/**
	 * Map entity.
	 */
	const ENTITY = 'course';

	/**
	 * Meta marking the topic created for curriculum items outside any section.
	 */
	const DEFAULT_TOPIC_META = '_tlmt_masteriyo_default_topic';

	/**
	 * Masteriyo post types that can sit in a section but have no Tutor equivalent in the free plugin.
	 */
	const UNSUPPORTED_ITEMS = array(
		'mto-google-meet' => 'Google Meet session',
		'mto-zoom'        => 'Zoom meeting (Masteriyo Pro)',
		'mto-assignment'  => 'assignment (Masteriyo Pro)',
	);

	/**
	 * Migrate one course.
	 *
	 * @param int $course_id Masteriyo course ID.
	 *
	 * @throws \RuntimeException When the course cannot be converted.
	 *
	 * @return void
	 */
	public function migrate( int $course_id ) {
		global $wpdb;

		$type = get_post_type( $course_id );
		if ( tutor()->course_post_type === $type ) {
			return;
		}
		if ( Helper::COURSE !== $type ) {
			throw new \RuntimeException( 'Not a Masteriyo course.' );
		}

		// 1. Instructor.
		Users::migrate_course_author( $course_id );

		// 2. Course data.
		( new CourseTaxonomies() )->migrate( $course_id );
		( new CourseMeta() )->migrate( $course_id );
		$monetize_by = function_exists( 'tutor_utils' ) ? (string) tutor_utils()->get_option( 'monetize_by' ) : 'tutor';
		ProductFactory::create( $monetize_by, MigrationTypes::MASTERIYO_TO_TUTOR )->migrate( $course_id, get_the_title( $course_id ) );
		Announcements::migrate( $course_id );
		$this->report_course_extras( $course_id );

		// 3–4. Curriculum.
		$topic_order = 0;
		$sections    = $this->get_children( $course_id, array( Helper::SECTION, 'topics' ) );

		foreach ( $sections as $section ) {
			$this->convert_post( (int) $section->ID, 'topics', $course_id, $topic_order++ );
			$this->migrate_items( (int) $section->ID, $course_id );
		}

		$orphans = $this->get_orphan_items( $course_id, wp_list_pluck( $sections, 'ID' ) );
		if ( ! empty( $orphans ) ) {
			$topic_id = $this->default_topic( $course_id, $topic_order );
			$order    = 0;
			foreach ( $orphans as $item ) {
				$this->migrate_item( $item, $topic_id, $course_id, $order++ );
			}
		}

		ContentCleaner::clean_post( $course_id );

		// 5. The course itself, last.
		$updated = $wpdb->update(
			$wpdb->posts,
			array( 'post_type' => tutor()->course_post_type ),
			array( 'ID' => $course_id ),
			array( '%s' ),
			array( '%d' )
		);
		if ( false === $updated ) {
			throw new \RuntimeException( 'The course post could not be converted: ' . esc_html( $wpdb->last_error ) );
		}
		clean_post_cache( $course_id );

		update_post_meta( $course_id, '_was_masteriyo_course', 1 );
		Helper::map()->set( self::ENTITY, $course_id, $course_id );
	}

	/**
	 * Children of a post with the given types, in order.
	 *
	 * @param int   $parent_id Parent ID.
	 * @param array $types     Post types.
	 *
	 * @return array
	 */
	private function get_children( int $parent_id, array $types ): array {
		global $wpdb;

		$in = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Placeholder list only.
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_type FROM {$wpdb->posts}
				WHERE post_parent = %d AND post_type IN ({$in}) AND post_status NOT IN ('trash', 'auto-draft')
				ORDER BY menu_order ASC, ID ASC",
				array_merge( array( $parent_id ), $types )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Convert the lessons and quizzes of a section and report other items.
	 *
	 * @param int $section_id Section (topic) ID.
	 * @param int $course_id  Course ID.
	 *
	 * @return void
	 */
	private function migrate_items( int $section_id, int $course_id ) {
		$types = array_merge(
			array( Helper::LESSON, Helper::QUIZ, 'lesson', 'tutor_quiz' ),
			array_keys( self::UNSUPPORTED_ITEMS )
		);

		$order = 0;
		foreach ( $this->get_children( $section_id, $types ) as $item ) {
			$this->migrate_item( $item, $section_id, $course_id, $order++ );
		}
	}

	/**
	 * Convert one lesson or quiz into a topic.
	 *
	 * @param object $item      Row with ID and post_type.
	 * @param int    $topic_id  Topic ID.
	 * @param int    $course_id Course ID.
	 * @param int    $order     Order in the topic.
	 *
	 * @return void
	 */
	private function migrate_item( $item, int $topic_id, int $course_id, int $order ) {
		$id   = (int) $item->ID;
		$type = (string) $item->post_type;

		if ( isset( self::UNSUPPORTED_ITEMS[ $type ] ) ) {
			Helper::report(
				'courses',
				sprintf(
					/* translators: 1: item type, 2: item, 3: course */
					__( 'The %1$s %2$s in course %3$s has no Tutor LMS equivalent and was not migrated.', 'tutor-lms-migration-tool' ),
					self::UNSUPPORTED_ITEMS[ $type ],
					Helper::label( $id ),
					Helper::label( $course_id )
				)
			);
			return;
		}

		if ( in_array( $type, array( Helper::LESSON, 'lesson' ), true ) ) {
			if ( Helper::LESSON === $type ) {
				( new LessonMeta() )->migrate( $id );
				ContentCleaner::clean_post( $id );
			}
			$this->convert_post( $id, tutor()->lesson_post_type, $topic_id, $order );
			update_post_meta( $id, '_tutor_course_id_for_lesson', $course_id );
			return;
		}

		if ( Helper::QUIZ === $type ) {
			( new QuestionMigrator() )->migrate( $id );
			( new QuizMeta() )->migrate( $id );
			ContentCleaner::clean_post( $id );
			if ( 0 === count( QuestionMigrator::get_quiz_questions( $id ) ) ) {
				Helper::report(
					'courses',
					sprintf(
						/* translators: 1: quiz, 2: course */
						__( 'Quiz %1$s in course %2$s has no questions.', 'tutor-lms-migration-tool' ),
						Helper::label( $id ),
						Helper::label( $course_id )
					)
				);
			}
		}

		$this->convert_post( $id, 'tutor_quiz', $topic_id, $order );
		update_post_meta( $id, '_tutor_course_id_for_lesson', $course_id );
	}

	/**
	 * Change a post's type, parent and order in place, keeping its status, author and dates.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $post_type New post type.
	 * @param int    $parent_id New parent.
	 * @param int    $order     Menu order.
	 *
	 * @throws \RuntimeException When the update fails.
	 *
	 * @return void
	 */
	private function convert_post( int $post_id, string $post_type, int $parent_id, int $order ) {
		global $wpdb;

		$updated = $wpdb->update(
			$wpdb->posts,
			array(
				'post_type'   => $post_type,
				'post_parent' => $parent_id,
				'menu_order'  => $order,
			),
			array( 'ID' => $post_id ),
			array( '%s', '%d', '%d' ),
			array( '%d' )
		);

		if ( false === $updated ) {
			throw new \RuntimeException( sprintf( 'Post %d could not be converted: %s', $post_id, $wpdb->last_error ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		clean_post_cache( $post_id );
	}

	/**
	 * Lessons and quizzes of the course (by `_course_id`) that are not inside one of its sections.
	 *
	 * @param int   $course_id   Course ID.
	 * @param array $section_ids Section IDs.
	 *
	 * @return array
	 */
	private function get_orphan_items( int $course_id, array $section_ids ): array {
		global $wpdb;

		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_type, p.post_parent FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_course_id'
				WHERE pm.meta_value = %s AND p.post_type IN (%s, %s) AND p.post_status NOT IN ('trash', 'auto-draft')
				ORDER BY p.menu_order ASC, p.ID ASC",
				(string) $course_id,
				Helper::LESSON,
				Helper::QUIZ
			)
		);

		$section_ids = array_map( 'intval', $section_ids );
		return array_values(
			array_filter(
				$rows,
				function ( $row ) use ( $section_ids ) {
					return ! in_array( (int) $row->post_parent, $section_ids, true );
				}
			)
		);
	}

	/**
	 * The topic for items outside any section, created once.
	 *
	 * @param int $course_id Course ID.
	 * @param int $order     Topic order.
	 *
	 * @throws \RuntimeException When the topic cannot be created.
	 *
	 * @return int
	 */
	private function default_topic( int $course_id, int $order ): int {
		global $wpdb;

		$existing = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
				WHERE p.post_parent = %d AND p.post_type = 'topics' LIMIT 1",
				self::DEFAULT_TOPIC_META,
				$course_id
			)
		);
		if ( $existing > 0 ) {
			return $existing;
		}

		$topic_id = wp_insert_post(
			array(
				'post_type'   => 'topics',
				'post_title'  => __( 'Course content', 'tutor-lms-migration-tool' ),
				'post_status' => 'publish',
				'post_parent' => $course_id,
				'post_author' => (int) get_post_field( 'post_author', $course_id ),
				'menu_order'  => $order,
			),
			true
		);
		if ( is_wp_error( $topic_id ) ) {
			throw new \RuntimeException( $topic_id->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		update_post_meta( $topic_id, self::DEFAULT_TOPIC_META, 1 );
		return (int) $topic_id;
	}

	/**
	 * Report course-level data that is not migrated.
	 *
	 * @param int $course_id Course ID.
	 *
	 * @return void
	 */
	private function report_course_extras( int $course_id ) {
		if ( '' !== (string) get_post_meta( $course_id, '_scorm_package', true ) ) {
			Helper::report(
				'courses',
				sprintf(
					/* translators: %s: course */
					__( 'Course %s has a SCORM package, which was not migrated. The course text was migrated.', 'tutor-lms-migration-tool' ),
					Helper::label( $course_id )
				)
			);
		}
	}

	/**
	 * Masteriyo courses not yet migrated and not failed in this run.
	 *
	 * @param int $limit Most to return.
	 *
	 * @return int[]
	 */
	public static function pending_ids( int $limit ): array {
		global $wpdb;

		$not_done = Helper::map()->not_exists_sql( self::ENTITY, 'p.ID' );

		/**
		 * Extra SQL condition on the Masteriyo courses to migrate (alias `p`), e.g. to migrate
		 * selected courses only.
		 *
		 * @since 2.8.0
		 *
		 * @param string $where SQL starting with AND, or ''.
		 */
		$where = (string) apply_filters( 'tlmt_masteriyo_course_where', '' );

		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = %s AND p.post_status NOT IN ('trash', 'auto-draft') AND {$not_done} {$where} ORDER BY p.ID ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					Helper::COURSE,
					$limit
				)
			)
		);
	}

	/**
	 * Masteriyo courses still to migrate (failed ones included).
	 *
	 * @return int
	 */
	public static function count_remaining(): int {
		global $wpdb;
		$where = (string) apply_filters( 'tlmt_masteriyo_course_where', '' );
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(p.ID) FROM {$wpdb->posts} p WHERE p.post_type = %s AND p.post_status NOT IN ('trash', 'auto-draft') {$where}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				Helper::COURSE
			)
		);
	}

	/**
	 * Run one batch of courses.
	 *
	 * @param int $batch_size Batch size.
	 *
	 * @return array{has_more:bool, migrated:int, failed:int, total:int, remaining:int, batch_size:int}
	 */
	public static function run_batch( int $batch_size ): array {
		$failed = 0;

		foreach ( self::pending_ids( $batch_size ) as $course_id ) {
			try {
				( new self() )->migrate( $course_id );
			} catch ( \Throwable $e ) {
				++$failed;
				Helper::map()->set( self::ENTITY, $course_id, 0, MigrationMap::STATUS_FAILED, $e->getMessage() );
				Helper::fail(
					'courses',
					sprintf(
						/* translators: 1: course, 2: error */
						__( 'Course %1$s failed and was left in Masteriyo: %2$s', 'tutor-lms-migration-tool' ),
						Helper::label( $course_id ),
						$e->getMessage()
					)
				);
			}
		}

		$migrated = Helper::map()->count( self::ENTITY, MigrationMap::STATUS_MIGRATED );
		$left     = self::count_remaining();

		return array(
			'has_more'   => count( self::pending_ids( 1 ) ) > 0,
			'migrated'   => $migrated,
			'failed'     => $failed,
			'total'      => $migrated + $left,
			'remaining'  => $left,
			'batch_size' => $batch_size,
		);
	}
}
