<?php
/**
 * PostMeta Factory
 *
 * @package TutorLMSMigrationTool
 * @author Themeum <support@themeum.com>
 * @link https://themeum.com
 * @since 2.3.0
 */

namespace Themeum\TutorLMSMigrationTool\Factories;

use InvalidArgumentException;
use Themeum\TutorLMSMigrationTool\ContentTypes;
use Themeum\TutorLMSMigrationTool\Interfaces\PostMeta;
use Themeum\TutorLMSMigrationTool\LDMigration\PostMeta\AssignmentMeta;
use Themeum\TutorLMSMigrationTool\LDMigration\PostMeta\CourseMeta;
use Themeum\TutorLMSMigrationTool\LDMigration\PostMeta\LessonMeta;
use Themeum\TutorLMSMigrationTool\LDMigration\PostMeta\QuizMeta;
use Themeum\TutorLMSMigrationTool\LIFMigration\CourseMeta as LifCourseMeta;
use Themeum\TutorLMSMigrationTool\LIFMigration\LessonMeta as LifLessonMeta;
use Themeum\TutorLMSMigrationTool\MasteriyoMigration\CourseMeta as MasteriyoCourseMeta;
use Themeum\TutorLMSMigrationTool\MasteriyoMigration\LessonMeta as MasteriyoLessonMeta;
use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Quizzes\QuizMeta as MasteriyoQuizMeta;
use Themeum\TutorLMSMigrationTool\MigrationTypes;
use Themeum\TutorLMSMigrationTool\SenseiMigration\CourseMeta as SenseiCourseMeta;
use Themeum\TutorLMSMigrationTool\SenseiMigration\LessonMeta as SenseiLessonMeta;
use Themeum\TutorLMSMigrationTool\SenseiMigration\Quizzes\QuizMeta as SenseiQuizMeta;

/**
 * Create the post meta objects based on migration type and meta type
 */
abstract class PostMetaFactory {

	/**
	 * Creates post meta objects based on migration and meta type
	 *
	 * @since 2.3.0
	 *
	 * @param string $meta_type Type of meta (course, lesson, quiz, assignment).
	 * @param string $migration_type Type of migration (LD to Tutor etc).
	 *
	 * @throws InvalidArgumentException If invalid meta or migration type provided.
	 *
	 * @return PostMeta Post meta object for the specified type
	 */
	public static function create( $meta_type, $migration_type ): PostMeta {
		switch ( $migration_type ) {
			case MigrationTypes::LD_TO_TUTOR:
				switch ( $meta_type ) {
					case ContentTypes::COURSE_META:
						return new CourseMeta();
					case ContentTypes::LESSON_META:
						return new LessonMeta();
					case ContentTypes::QUIZ_META:
						return new QuizMeta();
					case ContentTypes::ASSIGNMENT_META:
						return new AssignmentMeta();
					default:
						break;
				}
				break;
			case MigrationTypes::LIF_TO_TUTOR:
				switch ( $meta_type ) {
					case ContentTypes::COURSE_META:
						return new LifCourseMeta();
					case ContentTypes::LESSON_META:
						return new LifLessonMeta();
					default:
						break;
				}
				break;
			case MigrationTypes::SENSEI_TO_TUTOR:
				switch ( $meta_type ) {
					case ContentTypes::COURSE_META:
						return new SenseiCourseMeta();
					case ContentTypes::LESSON_META:
						return new SenseiLessonMeta();
					case ContentTypes::QUIZ_META:
						return new SenseiQuizMeta();
					default:
						break;
				}
				break;
			case MigrationTypes::MASTERIYO_TO_TUTOR:
				switch ( $meta_type ) {
					case ContentTypes::COURSE_META:
						return new MasteriyoCourseMeta();
					case ContentTypes::LESSON_META:
						return new MasteriyoLessonMeta();
					case ContentTypes::QUIZ_META:
						return new MasteriyoQuizMeta();
					default:
						break;
				}
				break;
			default:
				break;
		}

		throw new InvalidArgumentException( esc_html__( 'Invalid argument passed', 'tutor-lms-migration-tool' ) );
	}
}
