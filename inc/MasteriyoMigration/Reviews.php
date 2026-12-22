<?php
/**
 * Masteriyo course reviews and Q&A to Tutor reviews and Q&A.
 *
 * Masteriyo reviews are `mto_course_review` comments (rating in comment_karma, title in `_title`
 * comment meta, replies as child comments); Q&A are `mto_course_qa` comments threaded by
 * comment_parent. Both are copied as new Tutor comments; the Masteriyo comments are kept.
 * Map entities `review` and `qa` hold the new comment IDs.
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
 * Reviews class.
 */
class Reviews {

	/**
	 * Map entities.
	 */
	const REVIEW_ENTITY = 'review';
	const QA_ENTITY     = 'qa';

	/**
	 * Meta on the Tutor review holding the Masteriyo review title.
	 */
	const TITLE_META = '_tlmt_masteriyo_review_title';

	/**
	 * Option: the end-of-step report was written in this run.
	 */
	const REPORTED_OPT = 'tlmt_masteriyo_reviews_reported';

	/**
	 * Comments of a type on migrated courses still to process.
	 *
	 * @param string $type   Masteriyo comment type.
	 * @param string $entity Map entity.
	 * @param int    $limit  Most to return.
	 *
	 * @return array Comment rows.
	 */
	private static function pending_of( string $type, string $entity, int $limit ): array {
		global $wpdb;

		$not_done = Helper::map()->not_exists_sql( $entity, 'c.comment_ID' );
		$migrated = Helper::map()->migrated_sql( CourseMigrator::ENTITY, 'c.comment_post_ID' );

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.* FROM {$wpdb->comments} c WHERE c.comment_type = %s AND {$migrated} AND {$not_done} ORDER BY c.comment_ID ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$type,
				$limit
			)
		);
	}

	/**
	 * Comments of a type on migrated courses.
	 *
	 * @param string $type Masteriyo comment type.
	 *
	 * @return int
	 */
	private static function total_of( string $type ): int {
		global $wpdb;

		$migrated = Helper::map()->migrated_sql( CourseMigrator::ENTITY, 'c.comment_post_ID' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(c.comment_ID) FROM {$wpdb->comments} c WHERE c.comment_type = %s AND {$migrated}", $type ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Reset a run: retry failures.
	 *
	 * @return void
	 */
	public static function start() {
		Helper::map()->clear( self::REVIEW_ENTITY, MigrationMap::STATUS_FAILED );
		Helper::map()->clear( self::QA_ENTITY, MigrationMap::STATUS_FAILED );
		delete_option( self::REPORTED_OPT );
	}

	/**
	 * Run one batch: reviews, then Q&A.
	 *
	 * @param int $batch_size Batch size.
	 *
	 * @return array{has_more:bool, migrated:int, failed:int, total:int, remaining:int, batch_size:int}
	 */
	public static function run_batch( int $batch_size ): array {
		$failed = 0;
		$self   = new self();
		$parts  = array(
			array( Helper::REVIEW_COMMENT, self::REVIEW_ENTITY, array( $self, 'migrate_review' ) ),
			array( Helper::QA_COMMENT, self::QA_ENTITY, array( $self, 'migrate_qa' ) ),
		);

		$room = $batch_size;
		foreach ( $parts as $part ) {
			if ( $room <= 0 ) {
				break;
			}
			foreach ( self::pending_of( $part[0], $part[1], $room ) as $comment ) {
				--$room;
				try {
					call_user_func( $part[2], $comment );
				} catch ( \Throwable $e ) {
					++$failed;
					Helper::map()->set( $part[1], (int) $comment->comment_ID, 0, MigrationMap::STATUS_FAILED, $e->getMessage() );
					/* translators: 1: comment ID, 2: error */
					Helper::fail( 'reviews', sprintf( __( 'Comment #%1$d failed: %2$s', 'tutor-lms-migration-tool' ), (int) $comment->comment_ID, $e->getMessage() ) );
				}
			}
		}

		$has_more = count( self::pending_of( Helper::REVIEW_COMMENT, self::REVIEW_ENTITY, 1 ) ) > 0 || count( self::pending_of( Helper::QA_COMMENT, self::QA_ENTITY, 1 ) ) > 0;
		$total    = self::total_of( Helper::REVIEW_COMMENT ) + self::total_of( Helper::QA_COMMENT );
		$done     = Helper::map()->count( self::REVIEW_ENTITY ) + Helper::map()->count( self::QA_ENTITY );

		if ( ! $has_more && ! get_option( self::REPORTED_OPT ) ) {
			update_option( self::REPORTED_OPT, 1, false );
			self::report_skipped();
		}

		return array(
			'has_more'   => $has_more,
			'migrated'   => min( $done, $total ),
			'failed'     => $failed,
			'total'      => $total,
			'remaining'  => max( 0, $total - $done ),
			'batch_size' => $batch_size,
		);
	}

	/**
	 * Copy one review; a reply to a review is skipped (Tutor reviews have no replies).
	 *
	 * @param object $comment Masteriyo review comment.
	 *
	 * @throws \RuntimeException When the review cannot be saved.
	 *
	 * @return void
	 */
	public function migrate_review( $comment ) {
		$source_id = (int) $comment->comment_ID;

		if ( (int) $comment->comment_parent > 0 ) {
			Helper::map()->set( self::REVIEW_ENTITY, $source_id, 0, MigrationMap::STATUS_SKIPPED, 'reply' );
			return;
		}
		$status = $this->status( $comment->comment_approved );
		if ( null === $status || ! (int) $comment->user_id ) {
			Helper::map()->set( self::REVIEW_ENTITY, $source_id, 0, MigrationMap::STATUS_SKIPPED, null === $status ? 'spam or trash' : 'no user' );
			return;
		}

		$course_id = (int) $comment->comment_post_ID;
		$user_id   = (int) $comment->user_id;
		$existing  = $this->existing_review( $course_id, $user_id );
		if ( $existing ) {
			Helper::map()->set( self::REVIEW_ENTITY, $source_id, $existing, MigrationMap::STATUS_SKIPPED, 'exists' );
			return;
		}

		$review_id = $this->insert( $comment, 'tutor_course_rating', $status, 0 );
		update_comment_meta( $review_id, 'tutor_rating', max( 0, min( 5, (int) $comment->comment_karma ) ) );
		$title = trim( wp_strip_all_tags( (string) get_comment_meta( $source_id, '_title', true ) ) );
		if ( '' !== $title ) {
			update_comment_meta( $review_id, self::TITLE_META, $title );
		}

		Helper::map()->set( self::REVIEW_ENTITY, $source_id, $review_id, MigrationMap::STATUS_MIGRATED );
	}

	/**
	 * Copy one Q&A comment: a question, or an answer under its thread's question.
	 *
	 * @param object $comment Masteriyo Q&A comment.
	 *
	 * @throws \RuntimeException When the comment cannot be saved.
	 *
	 * @return void
	 */
	public function migrate_qa( $comment ) {
		$source_id = (int) $comment->comment_ID;

		if ( null === $this->status( $comment->comment_approved ) ) {
			Helper::map()->set( self::QA_ENTITY, $source_id, 0, MigrationMap::STATUS_SKIPPED, 'spam or trash' );
			return;
		}

		$parent = 0;
		if ( (int) $comment->comment_parent > 0 ) {
			// Tutor threads have one level: a reply to a reply goes under the thread's question.
			$root = $this->thread_root( (int) $comment->comment_parent );
			$row  = Helper::map()->get( self::QA_ENTITY, $root );
			if ( ! $row || ! (int) $row->target_id ) {
				Helper::map()->set( self::QA_ENTITY, $source_id, 0, MigrationMap::STATUS_SKIPPED, 'question not migrated' );
				return;
			}
			$parent = (int) $row->target_id;
		}

		$qa_id = $this->insert( $comment, 'tutor_q_and_a', 'approved', $parent );
		if ( ! $parent ) {
			update_comment_meta( $qa_id, 'tutor_qna_read', 1 );
		}

		Helper::map()->set( self::QA_ENTITY, $source_id, $qa_id, MigrationMap::STATUS_MIGRATED );
	}

	/**
	 * The question at the top of a Masteriyo Q&A thread.
	 *
	 * @param int $comment_id Comment ID.
	 *
	 * @return int
	 */
	private function thread_root( int $comment_id ): int {
		$seen = array();
		while ( $comment_id && ! isset( $seen[ $comment_id ] ) ) {
			$seen[ $comment_id ] = true;
			$parent              = (int) get_comment( $comment_id )->comment_parent;
			if ( ! $parent ) {
				break;
			}
			$comment_id = $parent;
		}
		return $comment_id;
	}

	/**
	 * Tutor comment status for a Masteriyo one, or null to skip.
	 *
	 * @param string $approved comment_approved.
	 *
	 * @return string|null
	 */
	private function status( $approved ) {
		if ( '1' === (string) $approved || 'approved' === $approved ) {
			return 'approved';
		}
		if ( '0' === (string) $approved || 'hold' === $approved ) {
			return 'hold';
		}
		return null;
	}

	/**
	 * The user's Tutor review of a course, or 0.
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id   User ID.
	 *
	 * @return int
	 */
	private function existing_review( int $course_id, int $user_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT comment_ID FROM {$wpdb->comments} WHERE comment_type = 'tutor_course_rating' AND comment_post_ID = %d AND user_id = %d LIMIT 1",
				$course_id,
				$user_id
			)
		);
	}

	/**
	 * Insert a Tutor comment copied from a Masteriyo one, without comment hooks.
	 *
	 * @param object $comment  Source comment.
	 * @param string $type     Tutor comment type.
	 * @param string $approved Tutor status.
	 * @param int    $parent_id Parent comment ID.
	 *
	 * @throws \RuntimeException When the insert fails.
	 *
	 * @return int
	 */
	private function insert( $comment, string $type, string $approved, int $parent_id ): int {
		global $wpdb;

		$inserted = $wpdb->insert(
			$wpdb->comments,
			array(
				'comment_post_ID'      => (int) $comment->comment_post_ID,
				'comment_author'       => $comment->comment_author,
				'comment_author_email' => $comment->comment_author_email,
				'comment_author_url'   => $comment->comment_author_url,
				'comment_author_IP'    => $comment->comment_author_IP,
				'comment_date'         => $comment->comment_date,
				'comment_date_gmt'     => $comment->comment_date_gmt,
				'comment_content'      => $comment->comment_content,
				'comment_approved'     => $approved,
				'comment_agent'        => 'TutorLMSPlugin',
				'comment_type'         => $type,
				'comment_parent'       => $parent_id,
				'user_id'              => (int) $comment->user_id,
			)
		);
		if ( ! $inserted ) {
			throw new \RuntimeException( 'The comment could not be saved: ' . esc_html( $wpdb->last_error ) );
		}

		$id = (int) $wpdb->insert_id;
		clean_comment_cache( $id );
		wp_update_comment_count( (int) $comment->comment_post_ID );

		return $id;
	}

	/**
	 * Report review replies and skipped comments (once per run).
	 *
	 * @return void
	 */
	private static function report_skipped() {
		global $wpdb;

		$table   = MigrationMap::table();
		$skipped = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT entity, note, COUNT(id) AS n FROM {$table} WHERE lms = %s AND entity IN (%s, %s) AND status = %s AND note <> 'exists' GROUP BY entity, note", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				Helper::LMS,
				self::REVIEW_ENTITY,
				self::QA_ENTITY,
				MigrationMap::STATUS_SKIPPED
			)
		);
		foreach ( $skipped as $row ) {
			if ( self::REVIEW_ENTITY === $row->entity && 'reply' === $row->note ) {
				/* translators: %d: number of replies */
				$message = sprintf( _n( '%d reply to a course review was not migrated: Tutor LMS reviews have no replies.', '%d replies to course reviews were not migrated: Tutor LMS reviews have no replies.', (int) $row->n, 'tutor-lms-migration-tool' ), (int) $row->n );
			} else {
				/* translators: 1: number, 2: kind, 3: reason */
				$message = sprintf( __( '%1$d %2$s not migrated (%3$s).', 'tutor-lms-migration-tool' ), (int) $row->n, self::REVIEW_ENTITY === $row->entity ? __( 'course reviews', 'tutor-lms-migration-tool' ) : __( 'Q&A comments', 'tutor-lms-migration-tool' ), $row->note );
			}
			Helper::report( 'reviews', $message );
		}
	}
}
