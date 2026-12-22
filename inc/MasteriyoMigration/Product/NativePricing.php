<?php
/**
 * Masteriyo course prices to Tutor's native monetization.
 *
 * @package TutorLMSMigrationTool\MasteriyoMigration
 * @author Themeum <support@themeum.com>
 * @link https://themeum.com
 * @since 2.8.0
 */

namespace Themeum\TutorLMSMigrationTool\MasteriyoMigration\Product;

use Themeum\TutorLMSMigrationTool\Interfaces\Product;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * NativePricing class.
 */
class NativePricing implements Product {

	/**
	 * Write the course's price meta.
	 *
	 * @param int    $course_id    Course ID.
	 * @param string $course_title Course title.
	 *
	 * @return void
	 */
	public function migrate( int $course_id, string $course_title = '' ) {
		$price = Pricing::read( $course_id );
		Pricing::write_access( $course_id, $price );

		if ( ! $price['paid'] ) {
			delete_post_meta( $course_id, 'tutor_course_price' );
			delete_post_meta( $course_id, 'tutor_course_sale_price' );
			return;
		}

		update_post_meta( $course_id, 'tutor_course_price', $price['regular'] );
		if ( $price['sale_active'] ) {
			update_post_meta( $course_id, 'tutor_course_sale_price', $price['sale'] );
		} else {
			delete_post_meta( $course_id, 'tutor_course_sale_price' );
		}
		update_post_meta( $course_id, 'tutor_course_selling_option', 'one_time' );
	}
}
