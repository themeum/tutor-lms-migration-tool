<?php
/**
 * Masteriyo questions to Tutor quiz question and answer rows.
 *
 * Masteriyo questions are `mto-question` posts linked to a quiz by `post_parent` or, for
 * question bank questions, by rows in `masteriyo_quiz_question_rel`. Their answers are JSON in
 * `post_content`. Questions are copied into Tutor's tables; the source posts are kept.
 *
 * @package TutorLMSMigrationTool\MasteriyoMigration
 * @author Themeum <support@themeum.com>
 * @link https://themeum.com
 * @since 2.8.0
 */

namespace Themeum\TutorLMSMigrationTool\MasteriyoMigration\Quizzes;

use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Helper;
use Themeum\TutorLMSMigrationTool\MigrationMap;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * QuestionMigrator class.
 */
class QuestionMigrator {

	/**
	 * Map entity for questions; source_key is the quiz ID.
	 */
	const ENTITY = 'question';

	/**
	 * Masteriyo type → Tutor type.
	 */
	const TYPE_MAP = array(
		'true-false'      => 'true_false',
		'single-choice'   => 'single_choice',
		'multiple-choice' => 'multiple_choice',
		'sortable'        => 'ordering',
		'matching'        => 'matching',
		'text-answer'     => 'open_ended',
	);

	/**
	 * Questions of a Masteriyo quiz in quiz order, as Masteriyo itself reads them.
	 *
	 * @param int $quiz_id Quiz ID.
	 *
	 * @return array Rows with ID, post_title, post_content, post_excerpt, post_status.
	 */
	public static function get_quiz_questions( int $quiz_id ): array {
		global $wpdb;

		$rel_table = $wpdb->prefix . 'masteriyo_quiz_question_rel';
		$has_rel   = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $rel_table ) ) === $rel_table;

		if ( $has_rel ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
			$sql = $wpdb->prepare(
				"SELECT DISTINCT q.ID, q.post_title, q.post_content, q.post_excerpt, q.post_status
				FROM {$wpdb->posts} q
				LEFT JOIN {$rel_table} qr ON q.ID = qr.question_id AND qr.quiz_id = %d
				WHERE q.post_type = %s AND q.post_status NOT IN ('trash', 'auto-draft')
				AND ( qr.quiz_id = %d OR q.post_parent = %d )
				ORDER BY IFNULL( qr.menu_order, q.menu_order ) ASC, q.ID ASC",
				$quiz_id,
				Helper::QUESTION,
				$quiz_id,
				$quiz_id
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} else {
			$sql = $wpdb->prepare(
				"SELECT ID, post_title, post_content, post_excerpt, post_status FROM {$wpdb->posts}
				WHERE post_type = %s AND post_status NOT IN ('trash', 'auto-draft') AND post_parent = %d
				ORDER BY menu_order ASC, ID ASC",
				Helper::QUESTION,
				$quiz_id
			);
		}

		return (array) $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Copy a quiz's questions into Tutor. Questions already in the map for this quiz are left alone,
	 * so a retried course does not duplicate them.
	 *
	 * @param int $quiz_id Quiz ID (kept by the in-place conversion).
	 *
	 * @return array{migrated:int, skipped:int}
	 */
	public function migrate( int $quiz_id ): array {
		$map      = Helper::map();
		$result   = array(
			'migrated' => 0,
			'skipped'  => 0,
		);
		$position = 0;

		foreach ( self::get_quiz_questions( $quiz_id ) as $question ) {
			++$position;
			$question_id = (int) $question->ID;
			$existing    = $map->get( self::ENTITY, $question_id, (string) $quiz_id );

			if ( $existing ) {
				$key            = MigrationMap::STATUS_MIGRATED === $existing->status ? 'migrated' : 'skipped';
				$result[ $key ] = $result[ $key ] + 1;
				continue;
			}

			$reason = '';
			$target = $this->migrate_question( $question, $quiz_id, $position, $reason );

			if ( $target > 0 ) {
				$map->set( self::ENTITY, $question_id, $target, MigrationMap::STATUS_MIGRATED, '', (string) $quiz_id );
				++$result['migrated'];
				continue;
			}

			$map->set( self::ENTITY, $question_id, 0, MigrationMap::STATUS_SKIPPED, $reason, (string) $quiz_id );
			++$result['skipped'];
			Helper::report(
				'courses',
				sprintf(
					/* translators: 1: question, 2: quiz, 3: reason */
					__( 'Question %1$s in quiz %2$s was not migrated: %3$s.', 'tutor-lms-migration-tool' ),
					Helper::label( $question_id ),
					Helper::label( $quiz_id ),
					$reason
				)
			);
		}

		return $result;
	}

	/**
	 * Parsed answers of a question, or null when they cannot be read.
	 *
	 * @param string $content Question post_content.
	 *
	 * @return array|null
	 */
	public static function parse_answers( string $content ) {
		$content = trim( $content );
		if ( '' === $content ) {
			return array();
		}
		$data = json_decode( $content, true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Insert one question and its answers.
	 *
	 * @param object $question Question row.
	 * @param int    $quiz_id  Quiz ID.
	 * @param int    $position Order in the quiz, from 1.
	 * @param string $reason   Receives why it was skipped.
	 *
	 * @return int Tutor question ID, or 0 when skipped.
	 */
	private function migrate_question( $question, int $quiz_id, int $position, string &$reason ): int {
		global $wpdb;

		$question_id = (int) $question->ID;
		$source_type = (string) get_post_meta( $question_id, '_type', true );

		if ( ! isset( self::TYPE_MAP[ $source_type ] ) ) {
			/* translators: %s: question type */
			$reason = sprintf( __( 'type "%s" is not available in Tutor LMS or is a Masteriyo Pro type', 'tutor-lms-migration-tool' ), $source_type );
			return 0;
		}

		$tutor_type = self::TYPE_MAP[ $source_type ];
		$answers    = self::parse_answers( (string) $question->post_content );
		if ( null === $answers ) {
			$reason = __( 'its stored answers cannot be read', 'tutor-lms-migration-tool' );
			return 0;
		}

		$rows = $this->answer_rows( $source_type, $answers, $reason );
		if ( null === $rows ) {
			return 0;
		}

		$points   = (float) get_post_meta( $question_id, '_points', true );
		$points   = $points > 0 ? $points : 1;
		$required = Helper::to_bool( get_post_meta( $question_id, '_answer_required', true ) );

		$settings = array(
			'question_type'       => $tutor_type,
			'question_mark'       => $points,
			'answer_required'     => $required ? '1' : '0',
			'randomize_question'  => '0',
			'show_question_mark'  => '1',
			'_masteriyo_question' => $question_id,
		);
		if ( in_array( $tutor_type, array( 'single_choice', 'multiple_choice' ), true ) ) {
			$settings['has_multiple_correct_answer'] = 'multiple_choice' === $tutor_type ? '1' : '0';
		}

		$inserted = $wpdb->insert(
			$wpdb->prefix . 'tutor_quiz_questions',
			array(
				'quiz_id'              => $quiz_id,
				'question_title'       => wp_strip_all_tags( (string) $question->post_title ),
				'question_description' => wp_kses_post( (string) $question->post_excerpt ),
				'answer_explanation'   => $this->explanation( $question_id ),
				'question_type'        => $tutor_type,
				'question_mark'        => $points,
				'question_settings'    => maybe_serialize( $settings ),
				'question_order'       => $position,
			),
			array( '%d', '%s', '%s', '%s', '%s', '%f', '%s', '%d' )
		);

		if ( ! $inserted ) {
			/* translators: %s: database error */
			$reason = sprintf( __( 'the database refused the question (%s)', 'tutor-lms-migration-tool' ), $wpdb->last_error );
			return 0;
		}

		$tutor_question_id = (int) $wpdb->insert_id;

		foreach ( $rows as $index => $row ) {
			$ok = $wpdb->insert(
				$wpdb->prefix . 'tutor_quiz_question_answers',
				array(
					'belongs_question_id'   => $tutor_question_id,
					'belongs_question_type' => $tutor_type,
					'answer_title'          => $row['title'],
					'is_correct'            => $row['correct'],
					'image_id'              => 0,
					'answer_two_gap_match'  => $row['match'],
					'answer_view_format'    => 'text',
					'answer_settings'       => maybe_serialize( array() ),
					'answer_order'          => $index + 1,
				),
				array( '%d', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%d' )
			);

			if ( ! $ok ) {
				// Leave no half-built question behind.
				$wpdb->delete( $wpdb->prefix . 'tutor_quiz_question_answers', array( 'belongs_question_id' => $tutor_question_id ) );
				$wpdb->delete( $wpdb->prefix . 'tutor_quiz_questions', array( 'question_id' => $tutor_question_id ) );
				/* translators: %s: database error */
				$reason = sprintf( __( 'the database refused an answer (%s)', 'tutor-lms-migration-tool' ), $wpdb->last_error );
				return 0;
			}
		}

		return $tutor_question_id;
	}

	/**
	 * Tutor answer rows for a question.
	 *
	 * @param string $source_type Masteriyo type.
	 * @param array  $answers     Parsed answers.
	 * @param string $reason      Receives why the question cannot be migrated.
	 *
	 * @return array|null Rows with title, correct, match.
	 */
	private function answer_rows( string $source_type, array $answers, string &$reason ) {
		if ( 'text-answer' === $source_type ) {
			return array();
		}

		if ( 'matching' === $source_type ) {
			foreach ( $answers as $answer ) {
				if ( is_array( $answer ) && 'ImageToImage' === ( $answer['type'] ?? '' ) ) {
					$reason = __( 'image-to-image matching has no Tutor equivalent', 'tutor-lms-migration-tool' );
					return null;
				}
			}
		}

		$rows = array();
		foreach ( array_values( $answers ) as $answer ) {
			if ( ! is_array( $answer ) ) {
				continue;
			}

			if ( 'matching' === $source_type ) {
				$prompt = trim( wp_strip_all_tags( (string) ( $answer['prompt'] ?? '' ) ) );
				$match  = trim( wp_strip_all_tags( (string) ( $answer['match'] ?? '' ) ) );
				if ( '' === $prompt || '' === $match ) {
					continue;
				}
				$rows[] = array(
					'title'   => $prompt,
					'correct' => 0,
					'match'   => $match,
				);
				continue;
			}

			$name = trim( wp_strip_all_tags( (string) ( $answer['name'] ?? '' ) ) );
			if ( '' === $name ) {
				continue;
			}
			$rows[] = array(
				'title'   => $name,
				// Sortable answers are stored in the correct order; every item is part of it.
				'correct' => 'sortable' === $source_type ? 1 : ( Helper::to_bool( $answer['correct'] ?? false ) ? 1 : 0 ),
				'match'   => '',
			);
		}

		if ( empty( $rows ) ) {
			$reason = __( 'it has no answers', 'tutor-lms-migration-tool' );
			return null;
		}

		if ( in_array( $source_type, array( 'true-false', 'single-choice', 'multiple-choice' ), true )
			&& 0 === array_sum( wp_list_pluck( $rows, 'correct' ) ) ) {
			$reason = __( 'none of its answers is marked correct', 'tutor-lms-migration-tool' );
			return null;
		}

		return $rows;
	}

	/**
	 * Answer explanation plus correct/incorrect feedback.
	 *
	 * @param int $question_id Question ID.
	 *
	 * @return string
	 */
	private function explanation( int $question_id ): string {
		$parts = array();

		$explanation = trim( (string) get_post_meta( $question_id, '_answer_explanation', true ) );
		if ( '' !== $explanation ) {
			$parts[] = $explanation;
		}

		$feedback = array(
			'_feedback'          => '',
			'_positive_feedback' => __( 'Correct answer feedback:', 'tutor-lms-migration-tool' ),
			'_negative_feedback' => __( 'Incorrect answer feedback:', 'tutor-lms-migration-tool' ),
		);
		foreach ( $feedback as $key => $label ) {
			$text = trim( (string) get_post_meta( $question_id, $key, true ) );
			if ( '' === $text ) {
				continue;
			}
			$parts[] = '' === $label ? $text : '<p><strong>' . esc_html( $label ) . '</strong></p>' . $text;
		}

		return wp_kses_post( implode( "\n", $parts ) );
	}
}
