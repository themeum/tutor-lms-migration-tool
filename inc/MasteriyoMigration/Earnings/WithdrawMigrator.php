<?php
/**
 * Masteriyo withdrawals and saved payout methods to Tutor.
 *
 * A Masteriyo withdrawal is an `mto-withdraw` post (author = instructor, status pending /
 * approved / rejected) with `_withdraw_amount`, `_withdraw_method` (an array: `method` plus its
 * fields) and `_rejection_detail`. An instructor's saved payout method is the
 * `_withdraw_method_preference` user meta, in the same format.
 *
 * @package TutorLMSMigrationTool\MasteriyoMigration\Earnings
 * @author Themeum <support@themeum.com>
 * @link https://themeum.com
 * @since 2.8.0
 */

namespace Themeum\TutorLMSMigrationTool\MasteriyoMigration\Earnings;

use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Helper;
use Themeum\TutorLMSMigrationTool\MigrationMap;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WithdrawMigrator class.
 */
class WithdrawMigrator {

	/**
	 * Map entities.
	 */
	const ENTITY        = 'withdraw';
	const PAYOUT_ENTITY = 'payout_method';

	/**
	 * Masteriyo method → Tutor method key and fields (Masteriyo field => Tutor field).
	 *
	 * @return array
	 */
	public static function methods(): array {
		return array(
			'paypal'        => array(
				'key'    => 'paypal_withdraw',
				'name'   => __( 'PayPal', 'tutor-lms-migration-tool' ),
				'fields' => array(
					'paypal_email' => array( 'paypal_email', __( 'PayPal E-Mail Address', 'tutor-lms-migration-tool' ), 'email' ),
				),
			),
			'bank_transfer' => array(
				'key'    => 'bank_transfer_withdraw',
				'name'   => __( 'Bank Transfer', 'tutor-lms-migration-tool' ),
				'fields' => array(
					'account_name'   => array( 'account_name', __( 'Account Name', 'tutor-lms-migration-tool' ), 'text' ),
					'account_number' => array( 'account_number', __( 'Account Number', 'tutor-lms-migration-tool' ), 'text' ),
					'bank_name'      => array( 'bank_name', __( 'Bank Name', 'tutor-lms-migration-tool' ), 'text' ),
					'iban'           => array( 'iban', __( 'IBAN', 'tutor-lms-migration-tool' ), 'text' ),
					'swift_code'     => array( 'swift', __( 'BIC / SWIFT', 'tutor-lms-migration-tool' ), 'text' ),
				),
			),
			'e_check'       => array(
				'key'    => 'echeck_withdraw',
				'name'   => __( 'E-Check', 'tutor-lms-migration-tool' ),
				'fields' => array(
					'physical_address' => array( 'physical_address', __( 'Your Physical Address', 'tutor-lms-migration-tool' ), 'text' ),
				),
			),
		);
	}

	/**
	 * Withdrawals still to process.
	 *
	 * @param int $limit Most to return.
	 *
	 * @return array Withdrawal post IDs.
	 */
	public static function pending( int $limit ): array {
		global $wpdb;

		$not_done = Helper::map()->not_exists_sql( self::ENTITY, 'p.ID' );
		return array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = %s AND p.post_status <> 'trash' AND {$not_done} ORDER BY p.ID ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					Helper::WITHDRAW,
					$limit
				)
			)
		);
	}

	/**
	 * All Masteriyo withdrawals.
	 *
	 * @return int
	 */
	public static function count_total(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_type = %s AND post_status <> 'trash'", Helper::WITHDRAW ) );
	}

	/**
	 * Instructors with a saved Masteriyo payout method still to process.
	 *
	 * @param int $limit Most to return.
	 *
	 * @return array User IDs.
	 */
	public static function pending_payout_methods( int $limit ): array {
		global $wpdb;

		$not_done = Helper::map()->not_exists_sql( self::PAYOUT_ENTITY, 'um.user_id' );
		return array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT um.user_id FROM {$wpdb->usermeta} um INNER JOIN {$wpdb->users} u ON u.ID = um.user_id WHERE um.meta_key = '_withdraw_method_preference' AND {$not_done} ORDER BY um.user_id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$limit
				)
			)
		);
	}

	/**
	 * Instructors with a saved Masteriyo payout method.
	 *
	 * @return int
	 */
	public static function count_payout_methods(): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(um.user_id) FROM {$wpdb->usermeta} um INNER JOIN {$wpdb->users} u ON u.ID = um.user_id WHERE um.meta_key = '_withdraw_method_preference'" );
	}

	/**
	 * Tutor `method_data` for a Masteriyo method array.
	 *
	 * @param mixed  $source  Masteriyo method (array, or a serialized/JSON string).
	 * @param string $context Report context (who and which withdrawal).
	 *
	 * @return array Tutor method data, empty when there is no method.
	 */
	public static function method_data( $source, string $context ): array {
		if ( is_string( $source ) ) {
			$decoded = json_decode( $source, true );
			$source  = is_array( $decoded ) ? $decoded : maybe_unserialize( $source );
		}
		$source = is_object( $source ) ? (array) $source : $source;
		if ( ! is_array( $source ) || empty( $source['method'] ) || ! is_scalar( $source['method'] ) ) {
			return array();
		}

		$method  = sanitize_key( (string) $source['method'] );
		$methods = self::methods();

		if ( ! isset( $methods[ $method ] ) ) {
			Helper::report(
				'orders',
				sprintf(
					/* translators: 1: method name, 2: context */
					__( 'Payout method "%1$s" (%2$s) has no Tutor LMS equivalent; only its name was kept.', 'tutor-lms-migration-tool' ),
					$method,
					$context
				)
			);
			return array(
				'withdraw_method_key'  => 'masteriyo_' . $method,
				'withdraw_method_name' => ucwords( str_replace( array( '_', '-' ), ' ', $method ) ),
			);
		}

		$data = array(
			'withdraw_method_key'  => $methods[ $method ]['key'],
			'withdraw_method_name' => $methods[ $method ]['name'],
		);
		foreach ( $methods[ $method ]['fields'] as $from => $field ) {
			list( $to, $label, $type ) = $field;
			$raw                       = $source[ $from ] ?? '';
			if ( ! is_scalar( $raw ) || '' === trim( (string) $raw ) ) {
				continue;
			}
			$value = 'email' === $type ? sanitize_email( (string) $raw ) : sanitize_text_field( (string) $raw );
			if ( '' === $value || self::is_unsafe( $value ) ) {
				Helper::report(
					'orders',
					sprintf(
						/* translators: 1: field label, 2: context */
						__( 'Payout field "%1$s" (%2$s) held an invalid value and was left empty.', 'tutor-lms-migration-tool' ),
						$label,
						$context
					)
				);
				continue;
			}
			$data[ $to ] = array(
				'value' => $value,
				'label' => $label,
			);
		}

		return $data;
	}

	/**
	 * Whether a payout value looks like markup, JSON or a file path (as Tutor rejects them).
	 *
	 * @param string $value Sanitized value.
	 *
	 * @return bool
	 */
	private static function is_unsafe( string $value ): bool {
		$decoded = html_entity_decode( $value, ENT_QUOTES, 'UTF-8' );
		$trimmed = trim( wp_kses( $decoded, array() ) );

		return (bool) preg_match( '/<[a-z!?\/]/i', $decoded )
			|| '' === $trimmed
			|| 0 === strpos( $trimmed, '{' )
			|| 0 === strpos( $trimmed, '[' )
			|| (bool) preg_match( '#(^[/\\\\]|\.{1,2}[/\\\\]|[/\\\\]\.\.)#', $trimmed );
	}

	/**
	 * Migrate one withdrawal.
	 *
	 * @param int $withdraw_id Withdrawal post ID.
	 *
	 * @throws \RuntimeException When the row cannot be inserted.
	 *
	 * @return void
	 */
	public function migrate( int $withdraw_id ) {
		global $wpdb;

		$post    = get_post( $withdraw_id );
		$user_id = (int) $post->post_author;
		$amount  = (float) get_post_meta( $withdraw_id, '_withdraw_amount', true );
		$status  = in_array( $post->post_status, array( 'pending', 'approved', 'rejected' ), true ) ? $post->post_status : 'pending';
		$context = sprintf(
			/* translators: 1: withdrawal ID, 2: user ID */
			__( 'withdrawal #%1$d of user #%2$d', 'tutor-lms-migration-tool' ),
			$withdraw_id,
			$user_id
		);

		if ( ! get_userdata( $user_id ) ) {
			Helper::map()->set( self::ENTITY, $withdraw_id, 0, MigrationMap::STATUS_SKIPPED, 'no user' );
			/* translators: %s: withdrawal description */
			Helper::report( 'orders', sprintf( __( 'The %s was not migrated: the user no longer exists.', 'tutor-lms-migration-tool' ), $context ) );
			return;
		}

		$method = self::method_data( get_post_meta( $withdraw_id, '_withdraw_method', true ), $context );

		$inserted = $wpdb->insert(
			$wpdb->prefix . 'tutor_withdraws',
			array(
				'user_id'     => $user_id,
				'amount'      => $amount,
				'method_data' => maybe_serialize( $method ),
				'status'      => $status,
				'created_at'  => $post->post_date,
				'updated_at'  => $post->post_modified,
			)
		);
		if ( ! $inserted ) {
			throw new \RuntimeException( 'The withdrawal could not be saved: ' . esc_html( $wpdb->last_error ) );
		}

		$reason = trim( wp_strip_all_tags( (string) get_post_meta( $withdraw_id, '_rejection_detail', true ) ) );
		if ( 'rejected' === $status && '' !== $reason ) {
			$user = get_userdata( $user_id );
			Helper::report(
				'orders',
				sprintf(
					/* translators: 1: instructor, 2: amount, 3: reason */
					__( 'Rejected withdrawal of %2$s by %1$s: "%3$s" (Tutor LMS has no field for the reason).', 'tutor-lms-migration-tool' ),
					$user->display_name,
					wp_strip_all_tags( number_format_i18n( $amount, 2 ) ),
					$reason
				)
			);
		}

		Helper::map()->set( self::ENTITY, $withdraw_id, (int) $wpdb->insert_id, MigrationMap::STATUS_MIGRATED );
	}

	/**
	 * Save an instructor's Masteriyo payout method as their Tutor withdrawal method.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return void
	 */
	public function migrate_payout_method( int $user_id ) {
		$context = sprintf(
			/* translators: %d: user ID */
			__( 'saved payout method of user #%d', 'tutor-lms-migration-tool' ),
			$user_id
		);

		if ( get_user_meta( $user_id, '_tutor_withdraw_method_data', true ) ) {
			Helper::map()->set( self::PAYOUT_ENTITY, $user_id, 0, MigrationMap::STATUS_SKIPPED, 'exists' );
			return;
		}

		$data = self::method_data( get_user_meta( $user_id, '_withdraw_method_preference', true ), $context );
		if ( count( $data ) <= 2 || 0 === strpos( $data['withdraw_method_key'], 'masteriyo_' ) ) {
			Helper::map()->set( self::PAYOUT_ENTITY, $user_id, 0, MigrationMap::STATUS_SKIPPED, 'not mapped' );
			return;
		}

		$key = $data['withdraw_method_key'];
		update_user_meta( $user_id, '_tutor_withdraw_method_data', $data );
		update_user_meta( $user_id, '_tutor_withdraw_selected_method', $key );
		update_user_meta( $user_id, '_tutor_withdraw_method_data_' . $key, $data );

		Helper::map()->set( self::PAYOUT_ENTITY, $user_id, $user_id, MigrationMap::STATUS_MIGRATED );
	}
}
