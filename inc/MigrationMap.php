<?php
/**
 * Plugin-owned map of migrated source records.
 *
 * Records every source record a migration has processed (migrated, skipped or
 * failed) with the Tutor record it became, so steps can find pending work with
 * a NOT EXISTS query, re-runs create nothing new, and nothing is written into
 * the source LMS's own tables.
 *
 * @package TutorLMSMigrationTool
 * @author Themeum <support@themeum.com>
 * @link https://themeum.com
 * @since 2.8.0
 */

namespace Themeum\TutorLMSMigrationTool;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * MigrationMap class.
 */
class MigrationMap {

	/**
	 * Table name without the WordPress prefix.
	 */
	const TABLE = 'tlmt_migration_map';

	/**
	 * Record statuses.
	 */
	const STATUS_MIGRATED = 'migrated';
	const STATUS_SKIPPED  = 'skipped';
	const STATUS_FAILED   = 'failed';

	/**
	 * Table schema version, stored in an option to create the table once.
	 */
	const DB_VERSION     = '1';
	const DB_VERSION_OPT = 'tlmt_migration_map_db_version';

	/**
	 * Source LMS slug, e.g. masteriyo.
	 *
	 * @var string
	 */
	private $lms;

	/**
	 * Constructor.
	 *
	 * @param string $lms Source LMS slug.
	 */
	public function __construct( string $lms ) {
		$this->lms = $lms;
		self::maybe_create_table();
	}

	/**
	 * Full table name.
	 *
	 * @return string
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Create the table when it does not exist yet.
	 *
	 * @return void
	 */
	public static function maybe_create_table() {
		global $wpdb;

		if ( self::DB_VERSION === get_option( self::DB_VERSION_OPT ) ) {
			return;
		}

		$table           = self::table();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			lms varchar(40) NOT NULL,
			entity varchar(40) NOT NULL,
			source_id bigint(20) unsigned NOT NULL,
			source_key varchar(100) NOT NULL DEFAULT '',
			target_id bigint(20) unsigned NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'migrated',
			note text NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY source (lms,entity,source_id,source_key),
			KEY target (lms,entity,target_id)
		) {$charset_collate};";

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		dbDelta( $sql );

		update_option( self::DB_VERSION_OPT, self::DB_VERSION, false );
	}

	/**
	 * Record a processed source record. A second call for the same record updates it.
	 *
	 * @param string $entity     Entity name (course, enrollment, order...).
	 * @param int    $source_id  Source record ID.
	 * @param int    $target_id  Tutor record ID (0 when none).
	 * @param string $status     One of the STATUS_* constants.
	 * @param string $note       Reason or detail.
	 * @param string $source_key Extra key when one source record maps to several targets.
	 *
	 * @return void
	 */
	public function set( string $entity, int $source_id, int $target_id = 0, string $status = self::STATUS_MIGRATED, string $note = '', string $source_key = '' ) {
		global $wpdb;

		$table = self::table();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (lms, entity, source_id, source_key, target_id, status, note, created_at) VALUES (%s, %s, %d, %s, %d, %s, %s, %s)
				ON DUPLICATE KEY UPDATE target_id = VALUES(target_id), status = VALUES(status), note = VALUES(note)",
				$this->lms,
				$entity,
				$source_id,
				$source_key,
				$target_id,
				$status,
				$note,
				current_time( 'mysql', true )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Get a map row.
	 *
	 * @param string $entity     Entity name.
	 * @param int    $source_id  Source record ID.
	 * @param string $source_key Extra key.
	 *
	 * @return object|null
	 */
	public function get( string $entity, int $source_id, string $source_key = '' ) {
		global $wpdb;

		$table = self::table();
		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE lms = %s AND entity = %s AND source_id = %d AND source_key = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$this->lms,
				$entity,
				$source_id,
				$source_key
			)
		);
	}

	/**
	 * Tutor ID a source record was migrated to, or 0.
	 *
	 * @param string $entity     Entity name.
	 * @param int    $source_id  Source record ID.
	 * @param string $source_key Extra key.
	 *
	 * @return int
	 */
	public function get_target( string $entity, int $source_id, string $source_key = '' ): int {
		$row = $this->get( $entity, $source_id, $source_key );
		return ( $row && self::STATUS_MIGRATED === $row->status ) ? (int) $row->target_id : 0;
	}

	/**
	 * Whether a source record has a row (any status).
	 *
	 * @param string $entity     Entity name.
	 * @param int    $source_id  Source record ID.
	 * @param string $source_key Extra key.
	 *
	 * @return bool
	 */
	public function has( string $entity, int $source_id, string $source_key = '' ): bool {
		return null !== $this->get( $entity, $source_id, $source_key );
	}

	/**
	 * Delete rows of an entity with a status, e.g. to retry failed records.
	 *
	 * @param string $entity Entity name.
	 * @param string $status Status.
	 *
	 * @return int Rows deleted.
	 */
	public function clear( string $entity, string $status ): int {
		global $wpdb;
		return (int) $wpdb->delete(
			self::table(),
			array(
				'lms'    => $this->lms,
				'entity' => $entity,
				'status' => $status,
			)
		);
	}

	/**
	 * Count rows of an entity, optionally by status.
	 *
	 * @param string $entity Entity name.
	 * @param string $status Status, or '' for all.
	 *
	 * @return int
	 */
	public function count( string $entity, string $status = '' ): int {
		global $wpdb;

		$table = self::table();
		$sql   = $wpdb->prepare( "SELECT COUNT(id) FROM {$table} WHERE lms = %s AND entity = %s", $this->lms, $entity ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( '' !== $status ) {
			$sql .= $wpdb->prepare( ' AND status = %s', $status );
		}
		return (int) $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * SQL condition: no map row exists for the source ID column given.
	 *
	 * @param string $entity       Entity name.
	 * @param string $source_column Column holding the source ID, e.g. p.ID.
	 *
	 * @return string
	 */
	public function not_exists_sql( string $entity, string $source_column ): string {
		global $wpdb;

		$table = self::table();
		return $wpdb->prepare(
			"NOT EXISTS (SELECT 1 FROM {$table} tlmt_map WHERE tlmt_map.lms = %s AND tlmt_map.entity = %s AND tlmt_map.source_id = {$source_column} AND tlmt_map.source_key = '')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$this->lms,
			$entity
		);
	}

	/**
	 * SQL condition: a migrated map row exists for the source ID column given.
	 *
	 * @param string $entity        Entity name.
	 * @param string $source_column Column holding the source ID.
	 *
	 * @return string
	 */
	public function migrated_sql( string $entity, string $source_column ): string {
		global $wpdb;

		$table = self::table();
		return $wpdb->prepare(
			"EXISTS (SELECT 1 FROM {$table} tlmt_mig WHERE tlmt_mig.lms = %s AND tlmt_mig.entity = %s AND tlmt_mig.source_id = {$source_column} AND tlmt_mig.source_key = '' AND tlmt_mig.status = %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$this->lms,
			$entity,
			self::STATUS_MIGRATED
		);
	}
}
