<?php
/**
 * Masteriyo quiz settings to Tutor's tutor_quiz_option.
 *
 * @package TutorLMSMigrationTool\MasteriyoMigration
 * @author Themeum <support@themeum.com>
 * @link https://themeum.com
 * @since 2.8.0
 */

namespace Themeum\TutorLMSMigrationTool\MasteriyoMigration\Quizzes;

use Themeum\TutorLMSMigrationTool\Interfaces\PostMeta;
use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Helper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * QuizMeta class.
 */
class QuizMeta implements PostMeta {

	/**
	 * Write the Tutor quiz options of a Masteriyo quiz.
	 *
	 * @param int $post_id Quiz ID.
	 *
	 * @return void
	 */
	public function migrate( int $post_id ) {
		update_post_meta( $post_id, 'tutor_quiz_option', self::build_options( $post_id ) );
	}

	/**
	 * Passing grade in percent of a Masteriyo quiz.
	 *
	 * @param int $quiz_id Quiz ID.
	 *
	 * @return int
	 */
	public static function passing_grade( int $quiz_id ): int {
		$pass_mark = (float) get_post_meta( $quiz_id, '_pass_mark', true );
		$type      = (string) get_post_meta( $quiz_id, '_pass_mark_type', true );

		if ( 'percentage' === $type ) {
			return (int) min( 100, max( 0, round( $pass_mark ) ) );
		}

		$full_mark = (float) get_post_meta( $quiz_id, '_full_mark', true );
		if ( $full_mark <= 0 ) {
			return $pass_mark > 0 ? 100 : 0;
		}

		return (int) min( 100, max( 0, round( $pass_mark / $full_mark * 100 ) ) );
	}

	/**
	 * Tutor quiz options.
	 *
	 * @param int $quiz_id Quiz ID.
	 *
	 * @return array
	 */
	public static function build_options( int $quiz_id ): array {
		$attempts = max( 0, (int) get_post_meta( $quiz_id, '_attempts_allowed', true ) );
		$per_page = max( 0, (int) get_post_meta( $quiz_id, '_questions_display_per_page', true ) );
		$reveal   = Helper::to_bool( get_post_meta( $quiz_id, '_reveal_mode', true ) );
		$random   = Helper::to_bool( get_post_meta( $quiz_id, '_randomize', true ) );

		$options = array(
			'time_limit'               => array(
				'time_type'  => 'minutes',
				'time_value' => max( 0, (int) get_post_meta( $quiz_id, '_duration', true ) ),
			),
			// Masteriyo allows unlimited attempts with 0. Tutor allows retries only when the
			// limit flag is '1', and then 0 attempts means unlimited.
			'limit_attempts_allowed'   => '1',
			'attempts_allowed'         => $attempts,
			'enable_answer_reveal'     => $reveal ? '1' : '0',
			'feedback_mode'            => $reveal ? 'reveal' : 'retry',
			'passing_grade'            => self::passing_grade( $quiz_id ),
			'questions_order'          => $random ? 'rand' : 'sorting',
			// Masteriyo shows all questions on one page with 0, otherwise pages of questions.
			'question_layout_view'     => $per_page > 0 ? 'single_question' : 'question_below_each_other',
			'enable_pagination'        => $per_page > 0 ? '1' : '0',
			'max_questions_for_answer' => 0,
		);

		if ( class_exists( '\\TUTOR\\Quiz' ) && method_exists( '\\TUTOR\\Quiz', 'get_default_quiz_settings' ) ) {
			$options = wp_parse_args( $options, \TUTOR\Quiz::get_default_quiz_settings() );
		}

		return $options;
	}
}
