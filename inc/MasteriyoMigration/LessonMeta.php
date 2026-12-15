<?php
/**
 * Masteriyo lesson settings to Tutor lesson meta.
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
 * LessonMeta class.
 */
class LessonMeta implements PostMeta {

	/**
	 * Migrate a lesson's video, preview and attachments.
	 *
	 * The lesson's course (`_tutor_course_id_for_lesson`) is written by the course walk.
	 *
	 * @param int $post_id Lesson ID.
	 *
	 * @return void
	 */
	public function migrate( int $post_id ) {
		$this->migrate_video( $post_id );
		$this->migrate_preview( $post_id );
		$this->migrate_attachments( $post_id );
	}

	/**
	 * Video by source. A lesson without a video keeps no `_video` meta, so Tutor shows it as a
	 * text lesson.
	 *
	 * @param int $post_id Lesson ID.
	 *
	 * @return void
	 */
	private function migrate_video( int $post_id ) {
		$source  = (string) get_post_meta( $post_id, '_video_source', true );
		$url     = (string) get_post_meta( $post_id, '_video_source_url', true );
		$seconds = (int) get_post_meta( $post_id, '_video_playback_time', true );
		$reason  = '';
		$video   = Helper::tutor_video( $source, $url, $seconds, $reason );

		if ( $video ) {
			tutor_utils()->update_video( $post_id, $video );
			return;
		}

		delete_post_meta( $post_id, '_video' );

		if ( '' !== $reason ) {
			Helper::report(
				'courses',
				/* translators: 1: lesson, 2: reason */
				sprintf( __( 'Lesson %1$s: video not migrated, %2$s. Its text content was migrated.', 'tutor-lms-migration-tool' ), Helper::label( $post_id ), $reason )
			);
		}
	}

	/**
	 * Preview flag.
	 *
	 * @param int $post_id Lesson ID.
	 *
	 * @return void
	 */
	private function migrate_preview( int $post_id ) {
		if ( Helper::to_bool( get_post_meta( $post_id, '_enable_preview', true ) ) ) {
			update_post_meta( $post_id, '_is_preview', 1 );
		} else {
			delete_post_meta( $post_id, '_is_preview' );
		}
	}

	/**
	 * Download materials, PDF and audio files → Tutor lesson attachments.
	 *
	 * @param int $post_id Lesson ID.
	 *
	 * @return void
	 */
	private function migrate_attachments( int $post_id ) {
		$materials = Helper::attachment_ids( get_post_meta( $post_id, '_download_materials', true ) );
		$pdf       = Helper::attachment_ids( get_post_meta( $post_id, '_pdf', true ) );
		$audio     = Helper::attachment_ids( get_post_meta( $post_id, '_audio_source_files', true ) );

		// Uploaded audio is in _audio_source_files; _audio_source_url holds an external URL.
		$audio_url = trim( (string) get_post_meta( $post_id, '_audio_source_url', true ) );

		$ids = array_values( array_unique( array_merge( $materials, $pdf, $audio ) ) );
		if ( ! empty( $ids ) ) {
			$existing = (array) get_post_meta( $post_id, '_tutor_attachments', true );
			$existing = array_filter( array_map( 'intval', $existing ) );
			update_post_meta( $post_id, '_tutor_attachments', array_values( array_unique( array_merge( $existing, $ids ) ) ) );
		}

		if ( ! empty( $audio ) ) {
			Helper::report(
				'courses',
				sprintf(
					/* translators: %s: lesson */
					__( 'Lesson %s: its audio file is listed as an attachment, because Tutor has no audio lessons.', 'tutor-lms-migration-tool' ),
					Helper::label( $post_id )
				)
			);
		} elseif ( '' !== $audio_url && ! is_numeric( $audio_url ) ) {
			Helper::report(
				'courses',
				sprintf(
					/* translators: 1: lesson, 2: audio URL */
					__( 'Lesson %1$s: external audio %2$s was not migrated, because Tutor has no audio lessons.', 'tutor-lms-migration-tool' ),
					Helper::label( $post_id ),
					wp_strip_all_tags( $audio_url )
				)
			);
		}
	}
}
