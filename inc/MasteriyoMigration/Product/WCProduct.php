<?php
/**
 * Masteriyo course prices to a WooCommerce product, for WooCommerce monetization.
 *
 * @package TutorLMSMigrationTool\MasteriyoMigration
 * @author Themeum <support@themeum.com>
 * @link https://themeum.com
 * @since 2.8.0
 */

namespace Themeum\TutorLMSMigrationTool\MasteriyoMigration\Product;

use Themeum\TutorLMSMigrationTool\Interfaces\Product;
use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Helper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WCProduct class.
 */
class WCProduct implements Product {

	/**
	 * Link the course to the WooCommerce product Masteriyo sold it with, or create one.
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
			return;
		}

		$product_id = (int) get_post_meta( $course_id, '_wc_product_id', true );
		if ( $product_id <= 0 || 'product' !== get_post_type( $product_id ) ) {
			$product_id = (int) get_post_meta( $course_id, '_tutor_course_product_id', true );
		}
		if ( $product_id <= 0 || 'product' !== get_post_type( $product_id ) ) {
			$product_id = $this->create_product( $course_id, '' !== $course_title ? $course_title : get_the_title( $course_id ), $price );
		}
		if ( $product_id <= 0 ) {
			Helper::fail(
				'courses',
				sprintf(
					/* translators: %s: course */
					__( 'Course %s: no WooCommerce product could be linked or created, so it cannot be bought yet.', 'tutor-lms-migration-tool' ),
					Helper::label( $course_id )
				)
			);
			return;
		}

		update_post_meta( $course_id, '_tutor_course_product_id', $product_id );
		update_post_meta( $product_id, '_tutor_product', 'yes' );
	}

	/**
	 * Create a virtual product at the course's prices.
	 *
	 * @param int    $course_id Course ID.
	 * @param string $title     Product title.
	 * @param array  $price     Result of Pricing::read().
	 *
	 * @return int Product ID or 0.
	 */
	private function create_product( int $course_id, string $title, array $price ): int {
		if ( ! class_exists( '\WC_Product_Simple' ) ) {
			return 0;
		}

		$product = new \WC_Product_Simple();
		$product->set_name( $title );
		$product->set_status( 'publish' );
		$product->set_virtual( true );
		$product->set_sold_individually( true );
		$product->set_regular_price( (string) $price['regular'] );
		if ( $price['sale_active'] ) {
			$product->set_sale_price( (string) $price['sale'] );
		}
		$product->update_meta_data( '_tlmt_masteriyo_course_id', $course_id );

		return (int) $product->save();
	}
}
