<?php
/**
 * Reads a Masteriyo course's access mode and prices.
 *
 * @package TutorLMSMigrationTool\MasteriyoMigration
 * @author Themeum <support@themeum.com>
 * @link https://themeum.com
 * @since 2.8.0
 */

namespace Themeum\TutorLMSMigrationTool\MasteriyoMigration\Product;

use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Helper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pricing class.
 */
class Pricing {

	/**
	 * Masteriyo access modes.
	 */
	const OPEN              = 'open';
	const NEED_REGISTRATION = 'need_registration';
	const ONE_TIME          = 'one_time';
	const RECURRING         = 'recurring';
	const CLOSE             = 'close';

	/**
	 * Price data of a course.
	 *
	 * @param int $course_id Course ID.
	 *
	 * @return array{mode:string, paid:bool, regular:float, sale:float, sale_active:bool, sale_from:string, sale_to:string}
	 */
	public static function read( int $course_id ): array {
		$mode    = (string) get_post_meta( $course_id, '_access_mode', true );
		$mode    = '' === $mode ? self::OPEN : $mode;
		$regular = (float) get_post_meta( $course_id, '_regular_price', true );
		$sale    = (float) get_post_meta( $course_id, '_sale_price', true );

		$sale_from = Helper::date_meta_utc( $course_id, '_date_on_sale_from' );
		$sale_to   = Helper::date_meta_utc( $course_id, '_date_on_sale_to' );
		$now       = time();

		$sale_active = $sale > 0 && $sale < $regular
			&& ( '' === $sale_from || Helper::utc_to_timestamp( $sale_from ) <= $now )
			&& ( '' === $sale_to || Helper::utc_to_timestamp( $sale_to ) >= $now );

		$paid = in_array( $mode, array( self::ONE_TIME, self::RECURRING, self::CLOSE ), true ) && $regular > 0;

		return array(
			'mode'        => $mode,
			'paid'        => $paid,
			'regular'     => $regular,
			'sale'        => $sale,
			'sale_active' => $sale_active,
			'sale_from'   => $sale_from,
			'sale_to'     => $sale_to,
		);
	}

	/**
	 * Write the free/paid flags shared by every monetization, and report what changes.
	 *
	 * @param int   $course_id Course ID.
	 * @param array $price     Result of read().
	 *
	 * @return void
	 */
	public static function write_access( int $course_id, array $price ) {
		update_post_meta( $course_id, '_tutor_course_price_type', $price['paid'] ? 'paid' : 'free' );

		if ( self::OPEN === $price['mode'] ) {
			update_post_meta( $course_id, '_tutor_is_public_course', 'yes' );
		} else {
			delete_post_meta( $course_id, '_tutor_is_public_course' );
		}

		if ( self::RECURRING === $price['mode'] ) {
			Helper::report(
				'courses',
				sprintf(
					/* translators: %s: course */
					__( 'Course %s was sold as a subscription (a Masteriyo Pro feature). It was migrated as a one-time purchase at its regular price.', 'tutor-lms-migration-tool' ),
					Helper::label( $course_id )
				)
			);
		}

		if ( $price['paid'] && $price['sale'] > 0 && $price['sale'] < $price['regular'] && ! $price['sale_active'] ) {
			Helper::report(
				'courses',
				sprintf(
					/* translators: 1: course, 2: sale price */
					__( 'Course %1$s: sale price %2$s is outside its sale dates and was not migrated.', 'tutor-lms-migration-tool' ),
					Helper::label( $course_id ),
					$price['sale']
				)
			);
		}
	}
}
