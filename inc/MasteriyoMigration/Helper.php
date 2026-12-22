<?php
/**
 * Shared helpers for the Masteriyo to Tutor migration.
 *
 * @package TutorLMSMigrationTool\MasteriyoMigration
 * @author Themeum <support@themeum.com>
 * @link https://themeum.com
 * @since 2.8.0
 */

namespace Themeum\TutorLMSMigrationTool\MasteriyoMigration;

use Themeum\TutorLMSMigrationTool\ErrorHandler;
use Themeum\TutorLMSMigrationTool\MigrationMap;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Helper class.
 */
class Helper {

	/**
	 * Masteriyo post types.
	 */
	const COURSE       = 'mto-course';
	const SECTION      = 'mto-section';
	const LESSON       = 'mto-lesson';
	const QUIZ         = 'mto-quiz';
	const QUESTION     = 'mto-question';
	const ORDER        = 'mto-order';
	const EARNING      = 'mto-earning';
	const WITHDRAW     = 'mto-withdraw';
	const WISHLIST     = 'mto-wishlist-item';
	const ANNOUNCEMENT = 'mto-announcement';

	/**
	 * Masteriyo comment types.
	 */
	const REVIEW_COMMENT = 'mto_course_review';
	const QA_COMMENT     = 'mto_course_qa';

	/**
	 * Source LMS slug used in the migration map, history and option names.
	 */
	const LMS = 'masteriyo';

	/**
	 * Report option name.
	 */
	const REPORT_OPT = 'tlmt_masteriyo_report';

	/**
	 * Most report entries kept.
	 */
	const REPORT_LIMIT = 2000;

	/**
	 * Map instance.
	 *
	 * @var MigrationMap|null
	 */
	private static $map = null;

	/**
	 * The migration map for Masteriyo.
	 *
	 * @return MigrationMap
	 */
	public static function map(): MigrationMap {
		if ( null === self::$map ) {
			self::$map = new MigrationMap( self::LMS );
		}
		return self::$map;
	}

	/**
	 * Whether Masteriyo is active.
	 *
	 * @return bool
	 */
	public static function is_masteriyo_active(): bool {
		if ( defined( 'MASTERIYO_VERSION' ) || function_exists( 'masteriyo' ) ) {
			return true;
		}
		if ( ! function_exists( 'is_plugin_active' ) ) {
			include_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return is_plugin_active( 'learning-management-system/lms.php' );
	}

	/**
	 * Add a report entry: data that was not migrated, or a note about how it was migrated.
	 *
	 * @param string $step    Step name: courses, enrollments, orders, reviews.
	 * @param string $message Message naming the record.
	 *
	 * @return void
	 */
	public static function report( string $step, string $message ) {
		$report = get_option( self::REPORT_OPT, array() );
		$report = is_array( $report ) ? $report : array();

		if ( count( $report ) >= self::REPORT_LIMIT ) {
			return;
		}

		$entry = array(
			'step'    => $step,
			'message' => $message,
		);
		// A step run again (alone) must not repeat its notes.
		if ( in_array( $entry, $report, true ) ) {
			return;
		}

		$report[] = $entry;
		update_option( self::REPORT_OPT, $report, false );
	}

	/**
	 * Record a failure: in the report and in the plugin's error log.
	 *
	 * @param string $step    Step name.
	 * @param string $message Message naming the record and the reason.
	 *
	 * @return void
	 */
	public static function fail( string $step, string $message ) {
		self::report( $step, $message );
		ErrorHandler::set_error( 'masteriyo_' . $step, $message );
	}

	/**
	 * Get report entries.
	 *
	 * @return array
	 */
	public static function get_report(): array {
		$report = get_option( self::REPORT_OPT, array() );
		return is_array( $report ) ? $report : array();
	}

	/**
	 * Clear the report.
	 *
	 * @return void
	 */
	public static function clear_report() {
		delete_option( self::REPORT_OPT );
	}

	/**
	 * Convert a UTC MySQL datetime to site time. Empty or zero dates give ''.
	 *
	 * @param string|null $utc UTC datetime.
	 *
	 * @return string
	 */
	public static function utc_to_site( $utc ): string {
		$utc = (string) $utc;
		if ( '' === $utc || 0 === strpos( $utc, '0000-00-00' ) ) {
			return '';
		}
		return get_date_from_gmt( $utc );
	}

	/**
	 * Raw meta value read with SQL, so serialized Masteriyo objects are not unserialized.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 *
	 * @return string
	 */
	public static function raw_meta( int $post_id, string $key ): string {
		global $wpdb;
		return (string) $wpdb->get_var(
			$wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s LIMIT 1", $post_id, $key )
		);
	}

	/**
	 * A Masteriyo date meta value as a UTC MySQL datetime, or '' when not set.
	 *
	 * Masteriyo stores date props as serialized Masteriyo\DateTime objects (date and
	 * timezone); older data may hold a Unix time or a date string in site time. The value
	 * is parsed without unserializing, so Masteriyo does not need to be loaded.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 *
	 * @return string
	 */
	public static function date_meta_utc( int $post_id, string $key ): string {
		$raw = trim( self::raw_meta( $post_id, $key ) );
		if ( '' === $raw ) {
			return '';
		}

		try {
			if ( preg_match( '/"date";s:\d+:"([^"]+)"/', $raw, $date ) ) {
				$zone = wp_timezone();
				if ( preg_match( '/"timezone";s:\d+:"([^"]+)"/', $raw, $tz ) ) {
					$zone = new \DateTimeZone( $tz[1] );
				}
				$datetime = new \DateTime( $date[1], $zone );
			} elseif ( is_numeric( $raw ) ) {
				$datetime = new \DateTime( '@' . (int) $raw );
			} else {
				$datetime = new \DateTime( $raw, wp_timezone() );
			}
		} catch ( \Exception $e ) {
			return '';
		}

		$datetime->setTimezone( new \DateTimeZone( 'UTC' ) );
		return $datetime->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Masteriyo boolean meta ('1', 'yes', 'true', 'on') as a bool.
	 *
	 * @param mixed $value Meta value.
	 *
	 * @return bool
	 */
	public static function to_bool( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		return in_array( strtolower( trim( (string) $value ) ), array( '1', 'yes', 'true', 'on' ), true );
	}

	/**
	 * Whether Tutor's Bunny.net integration plugin is active.
	 *
	 * @return bool
	 */
	public static function has_tutor_bunnynet(): bool {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			include_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return is_plugin_active( 'tutor-lms-bunnynet-integration/tutor-lms-bunnynet-integration.php' );
	}

	/**
	 * Build Tutor's `_video` meta from a Masteriyo video source.
	 *
	 * @param string $source  Masteriyo source: self-hosted, youtube, vimeo, external, embed-video, bunny-net, live-stream.
	 * @param string $url     Source URL, embed code, or attachment ID for self-hosted.
	 * @param int    $seconds Playback time in seconds.
	 * @param string $reason  Receives why no video was built.
	 *
	 * @return array|null Video meta, or null when the source has no Tutor video.
	 */
	public static function tutor_video( string $source, string $url, int $seconds, string &$reason = '' ) {
		$url = trim( $url );
		if ( '' === $url || '' === $source ) {
			$reason = '';
			return null;
		}

		$video = array(
			'source'              => '',
			'source_video_id'     => '',
			'poster'              => '',
			'poster_url'          => '',
			'source_html5'        => '',
			'source_external_url' => '',
			'source_youtube'      => '',
			'source_vimeo'        => '',
			'source_embedded'     => '',
			'source_shortcode'    => '',
			'runtime'             => array(
				'hours'   => (int) floor( $seconds / HOUR_IN_SECONDS ),
				'minutes' => (int) floor( ( $seconds % HOUR_IN_SECONDS ) / MINUTE_IN_SECONDS ),
				'seconds' => (int) ( $seconds % MINUTE_IN_SECONDS ),
			),
			'duration_sec'        => max( 0, $seconds ),
		);

		switch ( $source ) {
			case 'self-hosted':
				if ( is_numeric( $url ) && 'attachment' === get_post_type( (int) $url ) ) {
					$video['source']          = 'html5';
					$video['source_video_id'] = (int) $url;
					$video['source_html5']    = (string) wp_get_attachment_url( (int) $url );
				} elseif ( filter_var( $url, FILTER_VALIDATE_URL ) ) {
					$video['source']              = 'external_url';
					$video['source_external_url'] = esc_url_raw( $url );
				} else {
					$reason = __( 'the self-hosted video file no longer exists', 'tutor-lms-migration-tool' );
					return null;
				}
				break;
			case 'youtube':
				$video['source']         = 'youtube';
				$video['source_youtube'] = esc_url_raw( $url );
				break;
			case 'vimeo':
				$video['source']       = 'vimeo';
				$video['source_vimeo'] = esc_url_raw( $url );
				break;
			case 'external':
				$video['source']              = 'external_url';
				$video['source_external_url'] = esc_url_raw( $url );
				break;
			case 'embed-video':
				$video['source']          = 'embedded';
				$video['source_embedded'] = wp_kses(
					$url,
					array(
						'iframe' => array(
							'src'             => true,
							'width'           => true,
							'height'          => true,
							'frameborder'     => true,
							'allow'           => true,
							'allowfullscreen' => true,
							'title'           => true,
							'style'           => true,
						),
						'video'  => array(
							'src'      => true,
							'controls' => true,
							'width'    => true,
							'height'   => true,
							'poster'   => true,
						),
						'source' => array(
							'src'  => true,
							'type' => true,
						),
					)
				);
				if ( '' === trim( $video['source_embedded'] ) ) {
					$reason = __( 'the embed code has no playable video', 'tutor-lms-migration-tool' );
					return null;
				}
				break;
			case 'bunny-net':
				if ( ! self::has_tutor_bunnynet() ) {
					/* translators: %s: video URL */
					$reason = sprintf( __( 'Bunny.net video %s needs the Tutor LMS Bunny.net integration plugin', 'tutor-lms-migration-tool' ), $url );
					return null;
				}
				$video['source']          = 'bunnynet';
				$video['source_bunnynet'] = esc_url_raw( $url );
				break;
			case 'live-stream':
				$reason = __( 'live streams are not migrated', 'tutor-lms-migration-tool' );
				return null;
			default:
				/* translators: %s: video source */
				$reason = sprintf( __( 'video source "%s" is not supported', 'tutor-lms-migration-tool' ), $source );
				return null;
		}

		return $video;
	}

	/**
	 * Attachment IDs found in a meta value: an ID, a list of IDs, or objects with an id.
	 *
	 * @param mixed $value Meta value.
	 *
	 * @return int[]
	 */
	public static function attachment_ids( $value ): array {
		$value = maybe_unserialize( $value );
		$ids   = array();

		if ( is_numeric( $value ) ) {
			$ids[] = (int) $value;
		} elseif ( is_array( $value ) || is_object( $value ) ) {
			$value = (array) $value;
			if ( isset( $value['id'] ) ) {
				// One object: only its id counts, not other numeric fields such as a size.
				$ids[] = (int) $value['id'];
			} else {
				foreach ( $value as $item ) {
					$ids = array_merge( $ids, self::attachment_ids( $item ) );
				}
			}
		}

		return array_values(
			array_unique(
				array_filter(
					$ids,
					function ( $id ) {
						return $id > 0 && 'attachment' === get_post_type( $id );
					}
				)
			)
		);
	}

	/**
	 * Unix time of a UTC MySQL datetime, or 0.
	 *
	 * @param string|null $utc UTC datetime.
	 *
	 * @return int
	 */
	public static function utc_to_timestamp( $utc ): int {
		$utc = (string) $utc;
		if ( '' === $utc || 0 === strpos( $utc, '0000-00-00' ) ) {
			return 0;
		}
		$time = strtotime( $utc . ' UTC' );
		return $time ? (int) $time : 0;
	}

	/**
	 * Whether a Masteriyo user ID column value is a registered user (not a guest session key).
	 *
	 * @param mixed $user_id Value of a CHAR(32) user_id column.
	 *
	 * @return bool
	 */
	public static function is_registered_user( $user_id ): bool {
		return is_numeric( $user_id ) && (int) $user_id > 0 && (string) (int) $user_id === (string) $user_id;
	}

	/**
	 * Whether a Tutor Pro add-on is enabled.
	 *
	 * @param string $basename Add-on basename, e.g. tutor-pro/addons/content-drip/content-drip.php.
	 *
	 * @return bool
	 */
	public static function is_tutor_addon_enabled( string $basename ): bool {
		return function_exists( 'tutor_utils' ) && tutor_utils()->is_addon_enabled( $basename );
	}

	/**
	 * Course title for messages.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return string
	 */
	public static function label( int $post_id ): string {
		$title = get_the_title( $post_id );
		/* translators: 1: post title, 2: post ID */
		return sprintf( __( '"%1$s" (#%2$d)', 'tutor-lms-migration-tool' ), $title, $post_id );
	}

	/**
	 * Counts of Masteriyo data still to migrate, for the admin screen.
	 *
	 * @return array{courses:int, enrollments:int, orders:int, reviews:int}
	 */
	public static function counts(): array {
		global $wpdb;

		$post_count = function ( string $type ) use ( $wpdb ) {
			return (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ('trash', 'auto-draft')", $type )
			);
		};

		$items_table = $wpdb->prefix . 'masteriyo_user_items';
		$enrollments = 0;
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $items_table ) ) === $items_table ) {
			$enrollments = (int) $wpdb->get_var( "SELECT COUNT(id) FROM {$items_table} WHERE item_type = 'user_course'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		$reviews = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(comment_ID) FROM {$wpdb->comments} WHERE comment_type IN (%s, %s)",
				self::REVIEW_COMMENT,
				self::QA_COMMENT
			)
		);

		return array(
			'courses'     => $post_count( self::COURSE ),
			'enrollments' => $enrollments,
			'orders'      => $post_count( self::ORDER ),
			'reviews'     => $reviews,
		);
	}

	/**
	 * Raise PHP limits for a batch.
	 *
	 * @return void
	 */
	public static function raise_limits() {
		if ( function_exists( 'raise_migration_resource_limits' ) ) {
			raise_migration_resource_limits();
			return;
		}
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
	}

	/**
	 * Batch size for a step, filterable.
	 *
	 * @param string $step     Step name.
	 * @param int    $fallback Default size.
	 *
	 * @return int
	 */
	public static function batch_size( string $step, int $fallback ): int {
		return max( 1, (int) apply_filters( "tlmt_masteriyo_{$step}_migration_batch_size", $fallback ) );
	}
}
