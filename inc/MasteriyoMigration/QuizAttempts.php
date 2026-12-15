<?php
/**
 * Masteriyo quiz attempts to Tutor attempts and attempt answers.
 *
 * Masteriyo stores each attempt's answers serialized in `masteriyo_quiz_attempts.answers`, keyed
 * by question ID. Current versions store `{answered, correct, points, is_reviewed, note, …}`;
 * older ones store only the answer. Answers are matched to the migrated Tutor answers by their
 * text, as Masteriyo itself grades them.
 *
 * @package TutorLMSMigrationTool\MasteriyoMigration
 * @author Themeum <support@themeum.com>
 * @link https://themeum.com
 * @since 2.8.0
 */

namespace Themeum\TutorLMSMigrationTool\MasteriyoMigration;

use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Quizzes\QuestionMigrator;
use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Quizzes\QuizMeta;
use Themeum\TutorLMSMigrationTool\MigrationMap;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * QuizAttempts class.
 */
class QuizAttempts {

	/**
	 * Map entity.
	 */
	const ENTITY = 'attempt';

	/**
	 * Masteriyo attempt statuses.
	 */
	const STARTED = 'attempt_started';
	const PENDING = 'attempt_pending';
	const ENDED   = 'attempt_ended';

	/**
	 * Tutor questions of a quiz with their answers and source question ID, cached per request.
	 *
	 * @var array
	 */
	private $questions = array();

	/**
	 * Migrate a student's finished attempts in a course.
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id   User ID.
	 *
	 * @return int Attempts migrated.
	 */
	public function migrate( int $course_id, int $user_id ): int {
		global $wpdb;

		$table    = $wpdb->prefix . 'masteriyo_quiz_attempts';
		$attempts = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE course_id = %d AND user_id = %d AND attempt_status IN (%s, %s) ORDER BY id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$course_id,
				$user_id,
				self::ENDED,
				self::PENDING
			)
		);

		$migrated = 0;
		foreach ( $attempts as $attempt ) {
			if ( Helper::map()->has( self::ENTITY, (int) $attempt->id ) ) {
				continue;
			}
			if ( 'tutor_quiz' !== get_post_type( (int) $attempt->quiz_id ) ) {
				Helper::map()->set( self::ENTITY, (int) $attempt->id, 0, MigrationMap::STATUS_SKIPPED, 'quiz not migrated' );
				continue;
			}

			$attempt_id = $this->migrate_attempt( $attempt );
			Helper::map()->set( self::ENTITY, (int) $attempt->id, $attempt_id, $attempt_id ? MigrationMap::STATUS_MIGRATED : MigrationMap::STATUS_SKIPPED );
			if ( $attempt_id ) {
				++$migrated;
			}
		}

		return $migrated;
	}

	/**
	 * Tutor questions of a quiz, keyed by Tutor question ID, each with `source_id` and `answers`.
	 *
	 * @param int $quiz_id Quiz ID.
	 *
	 * @return array
	 */
	private function quiz_questions( int $quiz_id ): array {
		global $wpdb;

		if ( isset( $this->questions[ $quiz_id ] ) ) {
			return $this->questions[ $quiz_id ];
		}

		$map_table = MigrationMap::table();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT q.*, m.source_id FROM {$wpdb->prefix}tutor_quiz_questions q
				INNER JOIN {$map_table} m ON m.target_id = q.question_id AND m.lms = %s AND m.entity = %s AND m.source_key = %s AND m.status = %s
				WHERE q.quiz_id = %d ORDER BY q.question_order ASC",
				Helper::LMS,
				QuestionMigrator::ENTITY,
				(string) $quiz_id,
				MigrationMap::STATUS_MIGRATED,
				$quiz_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$questions = array();
		foreach ( $rows as $row ) {
			$row->answers                         = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT answer_id, answer_title, answer_two_gap_match, is_correct, answer_order FROM {$wpdb->prefix}tutor_quiz_question_answers WHERE belongs_question_id = %d ORDER BY answer_order ASC",
					$row->question_id
				)
			);
			$questions[ (int) $row->question_id ] = $row;
		}

		$this->questions[ $quiz_id ] = $questions;
		return $questions;
	}

	/**
	 * Insert one attempt with its answer rows.
	 *
	 * @param object $attempt Masteriyo attempt row.
	 *
	 * @return int Tutor attempt ID, or 0.
	 */
	private function migrate_attempt( $attempt ): int {
		global $wpdb;

		$quiz_id   = (int) $attempt->quiz_id;
		$questions = $this->quiz_questions( $quiz_id );
		$answers   = maybe_unserialize( $attempt->answers );
		$answers   = is_array( $answers ) ? $answers : array();

		$rows        = array();
		$feedback    = array();
		$total_marks = 0.0;
		$earned      = 0.0;
		$answered    = 0;
		$pending     = false;
		$reviewed    = false;

		foreach ( $questions as $question ) {
			$mark         = (float) $question->question_mark;
			$total_marks += $mark;
			$entry        = $answers[ $question->source_id ] ?? ( $answers[ (string) $question->source_id ] ?? null );
			$row          = $this->answer_row( $question, $entry );

			if ( '' !== $row['given_answer'] ) {
				++$answered;
			}
			if ( null === $row['is_correct'] ) {
				$pending = true;
			}
			if ( ! empty( $row['reviewed'] ) ) {
				$reviewed = true;
			}
			$earned += (float) $row['achieved_mark'];

			$rows[] = $row;
		}

		$options     = get_post_meta( $quiz_id, 'tutor_quiz_option', true );
		$options     = is_array( $options ) ? $options : array();
		$started_utc = (string) $attempt->attempt_started_at;
		$ended_utc   = '' !== Helper::utc_to_site( $attempt->attempt_ended_at ) ? (string) $attempt->attempt_ended_at : $started_utc;
		$started     = Helper::utc_to_site( $started_utc );
		$ended       = Helper::utc_to_site( $ended_utc );
		$started     = '' !== $started ? $started : current_time( 'mysql' );
		$ended       = '' !== $ended ? $ended : $started;

		$info                                     = $options;
		$info['passing_grade']                    = QuizMeta::passing_grade( $quiz_id );
		$info['_masteriyo_attempt_id']            = (int) $attempt->id;
		$info['question_feedback']                = array();
		$time_value                               = (int) ( $options['time_limit']['time_value'] ?? 0 );
		$info['time_limit']                       = is_array( $options['time_limit'] ?? null ) ? $options['time_limit'] : array();
		$info['time_limit']['time_limit_seconds'] = $time_value * MINUTE_IN_SECONDS;

		$pending = $pending || self::PENDING === $attempt->attempt_status;

		$inserted = $wpdb->insert(
			$wpdb->prefix . 'tutor_quiz_attempts',
			array(
				'course_id'                => (int) $attempt->course_id,
				'quiz_id'                  => $quiz_id,
				'user_id'                  => (int) $attempt->user_id,
				'total_questions'          => count( $questions ),
				'total_answered_questions' => $answered,
				'total_marks'              => $total_marks,
				'earned_marks'             => $earned,
				'attempt_info'             => maybe_serialize( $info ),
				'attempt_status'           => $pending ? 'review_required' : 'attempt_ended',
				'attempt_ip'               => '',
				'attempt_started_at'       => $started,
				'attempt_ended_at'         => $ended,
				'is_manually_reviewed'     => ( $reviewed && ! $pending ) ? 1 : 0,
				'manually_reviewed_at'     => ( $reviewed && ! $pending ) ? $ended_utc : null,
				'result'                   => $pending ? 'pending' : ( $this->passed( $quiz_id, $earned, $total_marks ) ? 'pass' : 'fail' ),
			),
			array( '%d', '%d', '%d', '%d', '%d', '%f', '%f', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
		);

		if ( ! $inserted ) {
			Helper::fail(
				'enrollments',
				sprintf(
					/* translators: 1: attempt ID, 2: database error */
					__( 'Quiz attempt #%1$d could not be saved: %2$s', 'tutor-lms-migration-tool' ),
					(int) $attempt->id,
					$wpdb->last_error
				)
			);
			return 0;
		}

		$tutor_attempt_id = (int) $wpdb->insert_id;

		foreach ( $rows as $row ) {
			$wpdb->insert(
				$wpdb->prefix . 'tutor_quiz_attempt_answers',
				array(
					'user_id'         => (int) $attempt->user_id,
					'quiz_id'         => $quiz_id,
					'question_id'     => $row['question_id'],
					'quiz_attempt_id' => $tutor_attempt_id,
					'given_answer'    => $row['given_answer'],
					'question_mark'   => $row['question_mark'],
					'achieved_mark'   => $row['achieved_mark'],
					'minus_mark'      => 0,
					'is_correct'      => $row['is_correct'],
				),
				// A null is_correct (pending review) is written as NULL by wpdb.
				array( '%d', '%d', '%d', '%d', '%s', '%f', '%f', '%f', '%d' )
			);
			if ( '' !== $row['note'] ) {
				$feedback[ (int) $wpdb->insert_id ] = $row['note'];
			}
		}

		if ( $feedback ) {
			$info['question_feedback'] = $feedback;
			$wpdb->update(
				$wpdb->prefix . 'tutor_quiz_attempts',
				array( 'attempt_info' => maybe_serialize( $info ) ),
				array( 'attempt_id' => $tutor_attempt_id ),
				array( '%s' ),
				array( '%d' )
			);
		}

		return $tutor_attempt_id;
	}

	/**
	 * Whether earned marks pass the Masteriyo pass mark.
	 *
	 * @param int   $quiz_id Quiz ID.
	 * @param float $earned  Earned marks.
	 * @param float $total   Total marks.
	 *
	 * @return bool
	 */
	private function passed( int $quiz_id, float $earned, float $total ): bool {
		$pass_mark = (float) get_post_meta( $quiz_id, '_pass_mark', true );
		if ( 'percentage' === get_post_meta( $quiz_id, '_pass_mark_type', true ) ) {
			return $total > 0 ? ( $earned / $total * 100 ) >= $pass_mark : $pass_mark <= 0;
		}
		return $earned >= $pass_mark;
	}

	/**
	 * Tutor answer row for one question.
	 *
	 * @param object     $question Tutor question with answers.
	 * @param mixed|null $entry    Masteriyo answer entry (new format array or old-format value), or null.
	 *
	 * @return array
	 */
	private function answer_row( $question, $entry ): array {
		$mark = (float) $question->question_mark;
		$row  = array(
			'question_id'   => (int) $question->question_id,
			'given_answer'  => '',
			'question_mark' => $mark,
			'achieved_mark' => 0,
			'is_correct'    => 0,
			'note'          => '',
			'reviewed'      => false,
		);

		if ( null === $entry ) {
			return $row;
		}

		$new_format = is_array( $entry ) && array_key_exists( 'answered', $entry );
		$value      = $new_format ? $entry['answered'] : $entry;
		$given      = $this->given_answer( $question, $value );

		$row['given_answer'] = $given;
		if ( $new_format && isset( $entry['note'] ) && '' !== trim( (string) $entry['note'] ) ) {
			$row['note'] = wp_kses_post( (string) $entry['note'] );
		}

		if ( 'open_ended' === $question->question_type ) {
			$is_reviewed = $new_format && Helper::to_bool( $entry['is_reviewed'] ?? false );
			if ( ! $is_reviewed ) {
				$row['is_correct'] = '' === $given ? 0 : null;
				return $row;
			}
			$points               = min( $mark, max( 0, (float) ( $entry['points'] ?? 0 ) ) );
			$row['achieved_mark'] = $points;
			$row['is_correct']    = $points > 0 ? 1 : 0;
			$row['reviewed']      = true;
			return $row;
		}

		if ( $new_format && array_key_exists( 'correct', $entry ) ) {
			$correct = Helper::to_bool( $entry['correct'] );
		} else {
			// Old format: grade from the stored answer text.
			$correct = $this->is_correct( $question, $given );
		}

		$row['is_correct']    = $correct ? 1 : 0;
		$row['achieved_mark'] = $correct ? $mark : 0;
		return $row;
	}

	/**
	 * Masteriyo answer value → Tutor given_answer.
	 *
	 * @param object $question Tutor question with answers.
	 * @param mixed  $value    Masteriyo answer.
	 *
	 * @return string
	 */
	private function given_answer( $question, $value ): string {
		$by_title = function ( $text ) use ( $question ) {
			$text = $this->normalize( $text );
			foreach ( $question->answers as $answer ) {
				if ( $this->normalize( $answer->answer_title ) === $text ) {
					return (string) $answer->answer_id;
				}
			}
			return '';
		};

		switch ( $question->question_type ) {
			case 'true_false':
			case 'single_choice':
				if ( is_array( $value ) ) {
					$value = reset( $value );
				}
				return is_scalar( $value ) ? $by_title( $value ) : '';

			case 'multiple_choice':
				$ids = array_filter( array_map( $by_title, array_filter( (array) $value, 'is_scalar' ) ) );
				return $ids ? maybe_serialize( array_values( array_map( 'intval', $ids ) ) ) : '';

			case 'ordering':
				$names = array();
				foreach ( (array) $value as $item ) {
					$item    = is_object( $item ) ? (array) $item : $item;
					$names[] = is_array( $item ) ? ( $item['name'] ?? '' ) : $item;
				}
				$ids = array_filter( array_map( $by_title, $names ) );
				return $ids ? maybe_serialize( array_values( $ids ) ) : '';

			case 'matching':
				$chosen = array();
				foreach ( (array) $value as $pair ) {
					$pair = is_object( $pair ) ? (array) $pair : $pair;
					if ( is_array( $pair ) && isset( $pair['prompt'] ) ) {
						$chosen[ $this->normalize( $pair['prompt'] ) ] = $this->normalize( $pair['match'] ?? '' );
					}
				}
				if ( ! $chosen ) {
					return '';
				}
				// One slot per prompt, in answer order: the answer whose match was chosen for it.
				$slots = array();
				foreach ( $question->answers as $prompt ) {
					$match = $chosen[ $this->normalize( $prompt->answer_title ) ] ?? null;
					$id    = '';
					if ( null !== $match ) {
						foreach ( $question->answers as $candidate ) {
							if ( $this->normalize( $candidate->answer_two_gap_match ) === $match ) {
								$id = (string) $candidate->answer_id;
								break;
							}
						}
					}
					$slots[] = $id;
				}
				return maybe_serialize( $slots );

			case 'open_ended':
				return is_scalar( $value ) ? sanitize_textarea_field( (string) $value ) : '';
		}

		return '';
	}

	/**
	 * Grade a given answer against the Tutor answers (old-format attempts).
	 *
	 * @param object $question Tutor question with answers.
	 * @param string $given    Given answer.
	 *
	 * @return bool
	 */
	private function is_correct( $question, string $given ): bool {
		if ( '' === $given ) {
			return false;
		}

		$correct_ids = array();
		foreach ( $question->answers as $answer ) {
			if ( (int) $answer->is_correct ) {
				$correct_ids[] = (string) $answer->answer_id;
			}
		}

		switch ( $question->question_type ) {
			case 'true_false':
			case 'single_choice':
				return in_array( $given, $correct_ids, true );
			case 'multiple_choice':
				$ids = array_map( 'strval', (array) maybe_unserialize( $given ) );
				sort( $ids );
				sort( $correct_ids );
				return $ids === $correct_ids;
			case 'ordering':
			case 'matching':
				$expected = array_map(
					function ( $answer ) {
						return (string) $answer->answer_id;
					},
					$question->answers
				);
				return array_map( 'strval', (array) maybe_unserialize( $given ) ) === $expected;
		}

		return false;
	}

	/**
	 * Answer text as Masteriyo compares it.
	 *
	 * @param mixed $text Text.
	 *
	 * @return string
	 */
	private function normalize( $text ): string {
		return trim( html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES ) );
	}
}
