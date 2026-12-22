<?php
/**
 * Removes Masteriyo blocks and shortcodes from migrated content.
 *
 * Once Masteriyo is deactivated its blocks and shortcodes show as raw text, so they are
 * removed from course, lesson and quiz content. H5P shortcodes and every other plugin's
 * markup are kept.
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
 * ContentCleaner class.
 */
class ContentCleaner {

	/**
	 * Remove Masteriyo markup from a string.
	 *
	 * @param string $content Content.
	 * @param array  $removed Receives the names of the removed blocks and shortcodes.
	 *
	 * @return string
	 */
	public static function clean( string $content, array &$removed = array() ): string {
		if ( false === strpos( $content, 'masteriyo' ) ) {
			return $content;
		}

		// Paired blocks: <!-- wp:masteriyo/name {...} --> ... <!-- /wp:masteriyo/name -->.
		$content = preg_replace_callback(
			'#<!--\s+wp:masteriyo/([a-z0-9-]+)(?:\s[^>]*?)?\s*-->.*?<!--\s+/wp:masteriyo/\1\s+-->#s',
			function ( $m ) use ( &$removed ) {
				$removed[] = 'masteriyo/' . $m[1];
				return '';
			},
			$content
		);

		// Self-closing blocks: <!-- wp:masteriyo/name {...} /-->.
		$content = preg_replace_callback(
			'#<!--\s+wp:masteriyo/([a-z0-9-]+)(?:\s[^>]*?)?\s*/-->#s',
			function ( $m ) use ( &$removed ) {
				$removed[] = 'masteriyo/' . $m[1];
				return '';
			},
			$content
		);

		// Shortcodes whose tag starts with masteriyo_, enclosing or not.
		$content = preg_replace_callback(
			'#\[(masteriyo_[a-z0-9_]+)\b[^\]]*\](?:(.*?)\[/\1\])?#s',
			function ( $m ) use ( &$removed ) {
				$removed[] = '[' . $m[1] . ']';
				return '';
			},
			$content
		);

		$removed = array_values( array_unique( $removed ) );

		// Drop paragraphs left empty by a removed shortcode.
		return preg_replace( '#<p>\s*</p>#', '', $content );
	}

	/**
	 * Clean a post's content in place and report what was removed.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $step    Report step.
	 *
	 * @return void
	 */
	public static function clean_post( int $post_id, string $step = 'courses' ) {
		global $wpdb;

		$content = (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $post_id ) );
		$removed = array();
		$clean   = self::clean( $content, $removed );

		if ( $clean === $content ) {
			return;
		}

		$wpdb->update( $wpdb->posts, array( 'post_content' => $clean ), array( 'ID' => $post_id ), array( '%s' ), array( '%d' ) );
		clean_post_cache( $post_id );

		Helper::report(
			$step,
			sprintf(
				/* translators: 1: post label, 2: removed blocks and shortcodes */
				__( 'Removed Masteriyo markup from %1$s: %2$s', 'tutor-lms-migration-tool' ),
				Helper::label( $post_id ),
				implode( ', ', $removed )
			)
		);
	}
}
