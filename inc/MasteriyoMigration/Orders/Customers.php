<?php
/**
 * Masteriyo billing details to Tutor customer records.
 *
 * Masteriyo keeps a user's billing details in `_billing_*` user meta. Tutor's checkout reads
 * `tutor_customers` (one row per user). Existing Tutor rows are never overwritten.
 *
 * @package TutorLMSMigrationTool\MasteriyoMigration\Orders
 * @author Themeum <support@themeum.com>
 * @link https://themeum.com
 * @since 2.8.0
 */

namespace Themeum\TutorLMSMigrationTool\MasteriyoMigration\Orders;

use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Helper;
use Themeum\TutorLMSMigrationTool\MigrationMap;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Customers class.
 */
class Customers {

	/**
	 * Map entity.
	 */
	const ENTITY = 'customer';

	/**
	 * Billing meta keys that mark a Masteriyo buyer.
	 */
	const KEYS = array( '_billing_first_name', '_billing_last_name', '_billing_email', '_billing_phone', '_billing_address_1', '_billing_city', '_billing_postcode', '_billing_country' );

	/**
	 * SQL list of the billing keys.
	 *
	 * @return string
	 */
	private static function keys_sql(): string {
		return "'" . implode( "','", self::KEYS ) . "'";
	}

	/**
	 * Users with Masteriyo billing details still to process.
	 *
	 * @param int $limit Most to return.
	 *
	 * @return array User IDs.
	 */
	public static function pending( int $limit ): array {
		global $wpdb;

		$not_done = Helper::map()->not_exists_sql( self::ENTITY, 'um.user_id' );
		$keys     = self::keys_sql();

		return array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT um.user_id FROM {$wpdb->usermeta} um INNER JOIN {$wpdb->users} u ON u.ID = um.user_id WHERE um.meta_key IN ({$keys}) AND um.meta_value <> '' AND {$not_done} ORDER BY um.user_id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$limit
				)
			)
		);
	}

	/**
	 * Users with Masteriyo billing details.
	 *
	 * @return int
	 */
	public static function count_total(): int {
		global $wpdb;

		$keys = self::keys_sql();
		return (int) $wpdb->get_var( "SELECT COUNT(DISTINCT um.user_id) FROM {$wpdb->usermeta} um INNER JOIN {$wpdb->users} u ON u.ID = um.user_id WHERE um.meta_key IN ({$keys}) AND um.meta_value <> ''" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Create the user's Tutor customer record unless one exists.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return void
	 */
	public function migrate( int $user_id ) {
		global $wpdb;

		$table    = $wpdb->prefix . 'tutor_customers';
		$existing = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE user_id = %d LIMIT 1", $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $existing ) {
			Helper::map()->set( self::ENTITY, $user_id, $existing, MigrationMap::STATUS_SKIPPED, 'exists' );
			return;
		}

		$get  = function ( $field ) use ( $user_id ) {
			return sanitize_text_field( (string) get_user_meta( $user_id, '_billing_' . $field, true ) );
		};
		$user = get_userdata( $user_id );

		$wpdb->insert(
			$table,
			array(
				'user_id'            => $user_id,
				'billing_first_name' => '' !== $get( 'first_name' ) ? $get( 'first_name' ) : (string) $user->first_name,
				'billing_last_name'  => '' !== $get( 'last_name' ) ? $get( 'last_name' ) : (string) $user->last_name,
				'billing_email'      => '' !== sanitize_email( $get( 'email' ) ) ? sanitize_email( $get( 'email' ) ) : (string) $user->user_email,
				'billing_phone'      => $get( 'phone' ),
				'billing_zip_code'   => $get( 'postcode' ),
				'billing_address'    => trim( $get( 'address_1' ) . ' ' . $get( 'address_2' ) ),
				'billing_country'    => $get( 'country' ),
				'billing_state'      => $get( 'state' ),
				'billing_city'       => $get( 'city' ),
			)
		);

		Helper::map()->set( self::ENTITY, $user_id, (int) $wpdb->insert_id, MigrationMap::STATUS_MIGRATED );
	}
}
