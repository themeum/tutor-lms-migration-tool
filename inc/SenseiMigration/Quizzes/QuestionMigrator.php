<?php
/**
 * Sensei LMS Question Migrator for Tutor LMS.
 *
 * @package TutorLMSMigrationTool
 * @author Themeum <support@themeum.com>
 * @link https://themeum.com
 * @since 2.3.0
 */

namespace Themeum\TutorLMSMigrationTool\SenseiMigration\Quizzes;

use Themeum\TutorLMSMigrationTool\ErrorHandler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles migration of Sensei questions and answer options into Tutor LMS tables.
 */
class QuestionMigrator {

	/**
	 * Sensei's answer feedback blocks, shown only after the student answers.
	 *
	 * @var string[]
	 */
	const FEEDBACK_BLOCKS = array( 'sensei-lms/quiz-question-feedback-correct', 'sensei-lms/quiz-question-feedback-incorrect' );

	/**
	 * Transformer for gap-fill questions.
	 *
	 * @var FillInBlanksTransformer
	 */
	private $blanks_transformer;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->blanks_transformer = new FillInBlanksTransformer();
	}

	/**
	 * Migrate all questions for a given Sensei quiz to Tutor LMS.
	 *
	 * @param int $sensei_quiz_id Sensei quiz post ID.
	 * @param int $tutor_quiz_id  Tutor quiz post ID.
	 * @return int Number of questions migrated.
	 */
	public function migrate( int $sensei_quiz_id, int $tutor_quiz_id ): int {
		global $wpdb;

		if ( $sensei_quiz_id <= 0 || $tutor_quiz_id <= 0 ) {
			return 0;
		}

		$questions = $this->get_migratable_questions( $sensei_quiz_id, true );
		if ( empty( $questions ) ) {
			return 0;
		}

		$migrated_count = 0;
		$order          = 0;

		foreach ( $questions as $question ) {
			$question_id = (int) $question->ID;
			++$order;

			$sensei_type = $this->get_sensei_question_type( $question_id );
			$grade       = $this->get_question_grade( $question_id );

			// Map type and determine single vs multi-choice.
			$right_answers = (array) get_post_meta( $question_id, '_question_right_answer', true );
			$wrong_answers = (array) get_post_meta( $question_id, '_question_wrong_answers', true );

			$tutor_type = $this->map_question_type( $sensei_type, count( $right_answers ) );

			$description = $this->get_question_description( $question );
			$explanation = $this->get_answer_explanation( $question );

			$point = $grade > 0 ? (int) round( $grade ) : 1;

			$question_data = array(
				'quiz_id'              => $tutor_quiz_id,
				'question_title'       => sanitize_text_field( $question->post_title ),
				'question_description' => $description,
				'answer_explanation'   => $explanation,
				'question_type'        => $tutor_type,
				'question_mark'        => $point,
				'question_settings'    => maybe_serialize(
					array(
						'question_type'       => $tutor_type,
						'question_mark'       => $point,
						'answer_required'     => '0',
						'randomize_question'  => in_array( $tutor_type, array( 'single_choice', 'multiple_choice' ), true ) ? '1' : '0',
						'show_question_mark'  => '1',
						'_sensei_question_id' => $question_id,
					)
				),
				'question_order'       => $order,
			);

			$inserted = $wpdb->insert(
				$wpdb->prefix . 'tutor_quiz_questions',
				$question_data,
				array( '%d', '%s', '%s', '%s', '%s', '%f', '%s', '%d' )
			);

			if ( ! $inserted ) {
				continue;
			}

			$tutor_question_id = (int) $wpdb->insert_id;
			$this->migrate_answers( $question, $tutor_question_id, $tutor_type, $sensei_type, $right_answers, $wrong_answers );

			++$migrated_count;
		}

		return $migrated_count;
	}

	/**
	 * Questions of a Sensei quiz that can be migrated, in quiz order.
	 *
	 * Category placeholders are expanded; questions with no Tutor LMS type (file upload) and
	 * incomplete questions are left out, as Sensei leaves incomplete ones out of the quiz page.
	 * A quiz for which this is empty is not migrated.
	 *
	 * @param int  $quiz_id   Sensei quiz post ID.
	 * @param bool $log_skips Record each skipped question in the migration errors.
	 * @return \WP_Post[]
	 */
	public function get_migratable_questions( int $quiz_id, bool $log_skips = false ): array {
		if ( $quiz_id <= 0 ) {
			return array();
		}

		$migratable = array();
		foreach ( $this->expand_category_questions( $quiz_id, $this->get_sensei_questions( $quiz_id ), $log_skips ) as $question ) {
			$reason = $this->get_skip_reason( $question );
			if ( '' === $reason ) {
				$migratable[] = $question;
				continue;
			}

			if ( $log_skips ) {
				ErrorHandler::set_error(
					'quiz',
					sprintf(
						/* translators: 1: Sensei question ID, 2: Sensei quiz ID, 3: reason */
						__( 'Skipped question #%1$d in quiz #%2$d: %3$s', 'tutor-lms-migration-tool' ),
						(int) $question->ID,
						$quiz_id,
						$reason
					)
				);
			}
		}

		return $migratable;
	}

	/**
	 * Why a question cannot be migrated, or '' when it can.
	 *
	 * Follows Sensei's own completeness rules (Sensei_Quiz::filter_out_incomplete_questions()),
	 * except that a multiple choice right answer stored as a single string still counts.
	 *
	 * @param \WP_Post $question Sensei question.
	 * @return string
	 */
	private function get_skip_reason( \WP_Post $question ): string {
		$question_id = (int) $question->ID;
		$sensei_type = $this->get_sensei_question_type( $question_id );
		$right       = get_post_meta( $question_id, '_question_right_answer', true );
		$is_blank    = function ( $value ) {
			return ! is_scalar( $value ) || '' === trim( (string) $value );
		};

		if ( '' === $this->map_question_type( $sensei_type ) ) {
			/* translators: %s: question type */
			return sprintf( __( 'type "%s" has no Tutor LMS equivalent.', 'tutor-lms-migration-tool' ), $sensei_type );
		}

		if ( '' === trim( wp_strip_all_tags( $question->post_title ) ) && '' === trim( wp_strip_all_tags( $question->post_content ) ) ) {
			return __( 'it has no question text.', 'tutor-lms-migration-tool' );
		}

		switch ( $sensei_type ) {
			case 'multiple-choice':
				$right_answers = array_filter(
					(array) $right,
					function ( $value ) use ( $is_blank ) {
						return ! $is_blank( $value );
					}
				);
				if ( empty( $right_answers ) ) {
					return __( 'the multiple choice question has no right answer.', 'tutor-lms-migration-tool' );
				}
				break;

			case 'gap-fill':
				$parts = explode( '||', is_scalar( $right ) ? (string) $right : '' );
				if ( $is_blank( $parts[1] ?? '' ) || ( $is_blank( $parts[0] ) && $is_blank( $parts[2] ?? '' ) ) ) {
					return __( 'the gap fill question has no gap or no text around it.', 'tutor-lms-migration-tool' );
				}
				break;

			case 'boolean':
				if ( ! in_array( strtolower( trim( is_scalar( $right ) ? (string) $right : '' ) ), array( 'true', 'false', '1', '0', 'yes', 'no' ), true ) ) {
					return __( 'the true/false question has no right answer.', 'tutor-lms-migration-tool' );
				}
				break;
		}

		return '';
	}

	/**
	 * The question text shown to students, as Sensei shows it.
	 *
	 * Block-editor questions keep their description in a sensei-lms/question-description block,
	 * next to the answer feedback blocks; only the description may reach the student before they
	 * answer (Sensei_Question::get_the_question_description()). Classic questions use post_content.
	 *
	 * @param \WP_Post $question Sensei question.
	 * @return string
	 */
	private function get_question_description( \WP_Post $question ): string {
		$content = (string) $question->post_content;
		if ( ! has_blocks( $content ) ) {
			return wp_kses_post( $content );
		}

		$description = '';
		$other       = array();
		foreach ( parse_blocks( $content ) as $block ) {
			if ( 'sensei-lms/question-description' === $block['blockName'] ) {
				$description = $this->render_block_content( $block );
			} elseif ( ! in_array( $block['blockName'], self::FEEDBACK_BLOCKS, true ) ) {
				$other[] = $block;
			}
		}

		// No description block: the rest of the content, never the feedback.
		if ( '' === $description ) {
			$description = implode( '', array_map( array( $this, 'render_block_content' ), $other ) );
		}

		return wp_kses_post( trim( $description ) );
	}

	/**
	 * Sensei's answer feedback as Tutor's single answer explanation.
	 *
	 * Sensei (4.6+) shows a "correct" or an "incorrect" feedback block depending on the student's
	 * answer and falls back to the classic _answer_feedback meta when the question has neither
	 * (Sensei_Quiz::get_user_question_feedback()). Tutor shows one explanation whatever the answer,
	 * so each block is labelled with the case it is for. Feedback the question hides is left out.
	 *
	 * @param \WP_Post $question Sensei question.
	 * @return string
	 */
	private function get_answer_explanation( \WP_Post $question ): string {
		if ( get_post_meta( $question->ID, '_hide_answer_feedback', true ) ) {
			return '';
		}

		$feedback = array();
		if ( has_blocks( (string) $question->post_content ) ) {
			foreach ( parse_blocks( (string) $question->post_content ) as $block ) {
				if ( in_array( $block['blockName'], self::FEEDBACK_BLOCKS, true ) && ! isset( $feedback[ $block['blockName'] ] ) ) {
					$text = trim( $this->render_block_content( $block ) );
					if ( '' !== trim( wp_strip_all_tags( $text ) ) ) {
						$feedback[ $block['blockName'] ] = $text;
					}
				}
			}
		}

		if ( empty( $feedback ) ) {
			return wp_kses_post( trim( (string) get_post_meta( $question->ID, '_answer_feedback', true ) ) );
		}

		$correct   = $feedback['sensei-lms/quiz-question-feedback-correct'] ?? '';
		$incorrect = $feedback['sensei-lms/quiz-question-feedback-incorrect'] ?? '';

		// The same text for both cases needs no label.
		if ( $correct === $incorrect ) {
			return wp_kses_post( $correct );
		}

		$parts = array();
		if ( '' !== $correct ) {
			$parts[] = '<p><strong>' . esc_html__( 'If your answer is correct:', 'tutor-lms-migration-tool' ) . '</strong></p>' . $correct;
		}
		if ( '' !== $incorrect ) {
			$parts[] = '<p><strong>' . esc_html__( 'If your answer is incorrect:', 'tutor-lms-migration-tool' ) . '</strong></p>' . $incorrect;
		}

		return wp_kses_post( implode( "\n", $parts ) );
	}

	/**
	 * HTML of a block and its inner blocks, without running block render callbacks of
	 * plugins that may not be loaded during migration.
	 *
	 * @param array $block Parsed block.
	 * @return string
	 */
	private function render_block_content( array $block ): string {
		if ( empty( $block['innerBlocks'] ) ) {
			return (string) ( $block['innerHTML'] ?? '' );
		}

		$html  = '';
		$inner = 0;
		foreach ( (array) ( $block['innerContent'] ?? array() ) as $chunk ) {
			$html .= is_string( $chunk ) ? $chunk : $this->render_block_content( $block['innerBlocks'][ $inner++ ] ?? array() );
		}

		return $html;
	}

	/**
	 * Retrieve questions belonging to a Sensei quiz, respecting ordering.
	 *
	 * @param int $quiz_id Sensei quiz post ID.
	 * @return array
	 */
	private function get_sensei_questions( int $quiz_id ): array {
		$args = array(
			'post_type'      => array( 'question', 'multiple_question' ),
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'meta_query'     => array(
				array(
					'key'   => '_quiz_id',
					'value' => $quiz_id,
				),
			),
			'orderby'        => 'menu_order',
			'order'          => 'ASC',
		);

		$questions = get_posts( $args );

		$order_key = '_quiz_question_order' . $quiz_id;
		usort(
			$questions,
			function ( $a, $b ) use ( $order_key ) {
				$order_a = get_post_meta( $a->ID, $order_key, true );
				$order_b = get_post_meta( $b->ID, $order_key, true );

				if ( '' !== $order_a && '' !== $order_b && (int) $order_a !== (int) $order_b ) {
					return (int) $order_a <=> (int) $order_b;
				}

				return (int) $a->menu_order <=> (int) $b->menu_order;
			}
		);

		return $questions;
	}

	/**
	 * Replace each Sensei category placeholder ('multiple_question') with every question of its category.
	 *
	 * Sensei draws "N questions from category X" at random when a student opens the quiz. Tutor LMS has no
	 * equivalent, so all the category's questions are migrated in the placeholder's position. The selection
	 * follows Sensei's own: published questions in the category (child categories included), excluding those
	 * already in the quiz, and only the quiz author's own questions when the author is not an administrator.
	 *
	 * @param int        $quiz_id   Sensei quiz post ID.
	 * @param \WP_Post[] $questions Ordered quiz questions and category placeholders.
	 * @param bool       $log_skips Record a placeholder whose category is gone.
	 * @return \WP_Post[] Ordered questions, with no placeholders.
	 */
	private function expand_category_questions( int $quiz_id, array $questions, bool $log_skips = true ): array {
		$seen = array();
		foreach ( $questions as $question ) {
			if ( 'question' === $question->post_type ) {
				$seen[ (int) $question->ID ] = true;
			}
		}

		$quiz_author = (int) get_post_field( 'post_author', $quiz_id );

		/** This filter is documented in sensei-lms/includes/class-sensei-lesson.php */
		$filter_by_author = $quiz_author > 0
			&& apply_filters( 'sensei_filter_category_questions_by_author', true, $quiz_id )
			&& ! user_can( $quiz_author, 'manage_options' );

		$expanded = array();
		foreach ( $questions as $question ) {
			if ( 'multiple_question' !== $question->post_type ) {
				$expanded[] = $question;
				continue;
			}

			$category_id = (int) get_post_meta( $question->ID, 'category', true );
			$category    = $category_id ? get_term( $category_id, 'question-category' ) : null;

			if ( ! $category instanceof \WP_Term ) {
				if ( ! $log_skips ) {
					continue;
				}
				ErrorHandler::set_error(
					'quiz',
					sprintf(
						/* translators: 1: Sensei category question ID, 2: Sensei quiz ID */
						__( 'Skipped category question #%1$d in quiz #%2$d: its question category no longer exists.', 'tutor-lms-migration-tool' ),
						(int) $question->ID,
						$quiz_id
					)
				);
				continue;
			}

			$args = array(
				'post_type'        => 'question',
				'post_status'      => 'publish',
				'posts_per_page'   => -1,
				'orderby'          => array(
					'date' => 'ASC',
					'ID'   => 'ASC',
				),
				'tax_query'        => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- One query per category placeholder.
					array(
						'taxonomy' => 'question-category',
						'field'    => 'term_id',
						'terms'    => $category->term_id,
					),
				),
				'suppress_filters' => true,
			);

			if ( $filter_by_author ) {
				$args['author'] = $quiz_author;
			}

			foreach ( get_posts( $args ) as $category_question ) {
				if ( isset( $seen[ (int) $category_question->ID ] ) ) {
					continue;
				}
				$seen[ (int) $category_question->ID ] = true;
				$expanded[]                           = $category_question;
			}
		}

		return $expanded;
	}

	/**
	 * Detect Sensei question type from taxonomy or meta.
	 *
	 * @param int $question_id Question post ID.
	 * @return string
	 */
	private function get_sensei_question_type( int $question_id ): string {
		$types = wp_get_post_terms( $question_id, 'question-type' );
		if ( ! is_wp_error( $types ) && ! empty( $types ) ) {
			return $types[0]->slug;
		}

		$meta_type = get_post_meta( $question_id, '_question_type', true );
		if ( ! empty( $meta_type ) ) {
			return (string) $meta_type;
		}

		return 'multiple-choice';
	}

	/**
	 * Retrieve the grade/points for a question.
	 *
	 * @param int $question_id Question ID.
	 * @return float
	 */
	private function get_question_grade( int $question_id ): float {
		$grade = get_post_meta( $question_id, '_question_grade', true );
		if ( is_numeric( $grade ) ) {
			return (float) $grade;
		}

		return 1.00;
	}

	/**
	 * Map Sensei question type slug to Tutor LMS question type string.
	 *
	 * @param string $sensei_type Sensei question type.
	 * @param int    $right_answer_count Count of correct answers.
	 * @return string
	 */
	private function map_question_type( string $sensei_type, int $right_answer_count = 1 ): string {
		switch ( $sensei_type ) {
			case 'boolean':
				return 'true_false';

			case 'multiple-choice':
				return $right_answer_count > 1 ? 'multiple_choice' : 'single_choice';

			case 'gap-fill':
				return 'fill_in_the_blank';

			case 'single-line':
				return 'short_answer';

			case 'multi-line':
				return 'open_ended';

			case 'file-upload':
				return ''; // No matching Tutor type — skip during migration.

			default:
				return 'single_choice';
		}
	}

	/**
	 * Migrate question answers based on mapped Tutor question type.
	 *
	 * @param \WP_Post $question          Original question post.
	 * @param int      $tutor_question_id Tutor question ID.
	 * @param string   $tutor_type        Tutor question type string.
	 * @param string   $sensei_type       Sensei question type slug.
	 * @param array    $right_answers     Right answers array.
	 * @param array    $wrong_answers     Wrong answers array.
	 * @return void
	 */
	private function migrate_answers(
		\WP_Post $question,
		int $tutor_question_id,
		string $tutor_type,
		string $sensei_type,
		array $right_answers,
		array $wrong_answers
	) {
		global $wpdb;

		$question_id = (int) $question->ID;
		$ans_order   = 0;

		switch ( $tutor_type ) {
			case 'true_false':
				$right_val = strtolower( trim( (string) get_post_meta( $question_id, '_question_right_answer', true ) ) );
				$is_true   = in_array( $right_val, array( 'true', '1', 'yes' ), true );

				$options = array(
					array(
						'title'   => __( 'True', 'tutor-lms-migration-tool' ),
						'correct' => $is_true ? 1 : 0,
					),
					array(
						'title'   => __( 'False', 'tutor-lms-migration-tool' ),
						'correct' => ! $is_true ? 1 : 0,
					),
				);

				foreach ( $options as $opt ) {
					++$ans_order;
					$wpdb->insert(
						$wpdb->prefix . 'tutor_quiz_question_answers',
						array(
							'belongs_question_id'   => $tutor_question_id,
							'belongs_question_type' => $tutor_type,
							'answer_title'          => $opt['title'],
							'is_correct'            => $opt['correct'],
							'image_id'              => 0,
							'answer_two_gap_match'  => '',
							'answer_view_format'    => 'text',
							'answer_settings'       => maybe_serialize( array() ),
							'answer_order'          => $ans_order,
						),
						array( '%d', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%d' )
					);
				}
				break;

			case 'single_choice':
			case 'multiple_choice':
				foreach ( $right_answers as $ans ) {
					$ans_title = is_string( $ans ) ? $ans : ( $ans['label'] ?? '' );
					if ( '' === trim( (string) $ans_title ) ) {
						continue;
					}
					++$ans_order;
					$wpdb->insert(
						$wpdb->prefix . 'tutor_quiz_question_answers',
						array(
							'belongs_question_id'   => $tutor_question_id,
							'belongs_question_type' => $tutor_type,
							'answer_title'          => sanitize_text_field( (string) $ans_title ),
							'is_correct'            => 1,
							'image_id'              => 0,
							'answer_two_gap_match'  => '',
							'answer_view_format'    => 'text',
							'answer_settings'       => maybe_serialize( array() ),
							'answer_order'          => $ans_order,
						),
						array( '%d', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%d' )
					);
				}

				foreach ( $wrong_answers as $ans ) {
					$ans_title = is_string( $ans ) ? $ans : ( $ans['label'] ?? '' );
					if ( '' === trim( (string) $ans_title ) ) {
						continue;
					}
					++$ans_order;
					$wpdb->insert(
						$wpdb->prefix . 'tutor_quiz_question_answers',
						array(
							'belongs_question_id'   => $tutor_question_id,
							'belongs_question_type' => $tutor_type,
							'answer_title'          => sanitize_text_field( (string) $ans_title ),
							'is_correct'            => 0,
							'image_id'              => 0,
							'answer_two_gap_match'  => '',
							'answer_view_format'    => 'text',
							'answer_settings'       => maybe_serialize( array() ),
							'answer_order'          => $ans_order,
						),
						array( '%d', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%d' )
					);
				}
				break;

			case 'fill_in_the_blank':
				$right_val   = (string) get_post_meta( $question_id, '_question_right_answer', true );
				$text_source = trim( wp_strip_all_tags( $this->get_question_description( $question ) ) );
				$text_source = '' !== $text_source ? $text_source : $question->post_title;
				$transformed = $this->blanks_transformer->transform( $right_val, $text_source );

				$wpdb->insert(
					$wpdb->prefix . 'tutor_quiz_question_answers',
					array(
						'belongs_question_id'   => $tutor_question_id,
						'belongs_question_type' => $tutor_type,
						'answer_title'          => sanitize_text_field( $transformed['answer_title'] ),
						'is_correct'            => 1,
						'image_id'              => 0,
						'answer_two_gap_match'  => sanitize_text_field( $transformed['answer_two_gap_match'] ),
						'answer_view_format'    => 'text',
						'answer_settings'       => maybe_serialize( array() ),
						'answer_order'          => 1,
					),
					array( '%d', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%d' )
				);
				break;

			case 'short_answer':
			case 'open_ended':
			case 'image_answering':
			default:
				$right_val = (string) get_post_meta( $question_id, '_question_right_answer', true );
				$wpdb->insert(
					$wpdb->prefix . 'tutor_quiz_question_answers',
					array(
						'belongs_question_id'   => $tutor_question_id,
						'belongs_question_type' => $tutor_type,
						'answer_title'          => sanitize_text_field( $right_val ),
						'is_correct'            => 1,
						'image_id'              => 0,
						'answer_two_gap_match'  => '',
						'answer_view_format'    => 'text',
						'answer_settings'       => maybe_serialize( array() ),
						'answer_order'          => 1,
					),
					array( '%d', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%d' )
				);
				break;
		}
	}
}
