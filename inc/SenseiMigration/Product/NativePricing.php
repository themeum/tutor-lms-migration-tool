<?php
/**
 * Sensei Native Pricing Linkage.
 *
 * @package TutorLMSMigrationTool
 * @author Themeum <support@themeum.com>
 * @link https://themeum.com
 * @since 2.3.0
 */

namespace Themeum\TutorLMSMigrationTool\SenseiMigration\Product;

use Themeum\TutorLMSMigrationTool\ErrorHandler;
use Themeum\TutorLMSMigrationTool\Interfaces\Product;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles Tutor native monetization pricing when WooCommerce is not used.
 */
class NativePricing implements Product {

	/**
	 * Product migration method conforming to Product interface.
	 *
	 * @param int    $course_id    Course post ID.
	 * @param string $course_title Course title.
	 * @return void
	 */
	public function migrate( int $course_id, string $course_title = '' ) {
		$this->attach( $course_id );
	}

	/**
	 * Attach or configure native pricing for a course.
	 *
	 * @param int $course_id Course post ID.
	 * @return int 1 if paid pricing configured, 0 otherwise.
	 */
	public function attach( int $course_id ): int {
		if ( $course_id <= 0 ) {
			return 0;
		}

		// Open-access courses are migrated as free public courses; skip product linkage.
		if ( 'yes' === get_post_meta( $course_id, '_tutor_is_public_course', true ) ) {
			return 0;
		}

		// Sensei can link several products to a course; the first one with a usable price wins.
		$product_ids = array_filter( array_map( 'intval', (array) get_post_meta( $course_id, '_course_woocommerce_product', false ) ) );

		foreach ( $product_ids as $product_id ) {
			$prices = $this->get_product_prices( $product_id );
			if ( null === $prices ) {
				continue;
			}

			update_post_meta( $course_id, self::meta( 'COURSE_PRICE_TYPE_META', '_tutor_course_price_type' ), 'paid' );
			update_post_meta( $course_id, self::meta( 'COURSE_PRICE_META', 'tutor_course_price' ), $prices['regular'] );
			update_post_meta( $course_id, self::meta( 'COURSE_SALE_PRICE_META', 'tutor_course_sale_price' ), $prices['sale'] );

			$selling_option_key = self::meta( 'COURSE_SELLING_OPTION_META', 'tutor_course_selling_option' );
			if ( '' === (string) get_post_meta( $course_id, $selling_option_key, true ) ) {
				update_post_meta( $course_id, $selling_option_key, 'one_time' );
			}

			return 1;
		}

		// CourseMeta marks a course with a linked product as paid; with no price to sell it for
		// in Tutor's own checkout it has to be free.
		update_post_meta( $course_id, self::meta( 'COURSE_PRICE_TYPE_META', '_tutor_course_price_type' ), 'free' );

		if ( ! empty( $product_ids ) ) {
			ErrorHandler::set_error(
				'course',
				sprintf(
					/* translators: 1: course ID, 2: product IDs */
					__( 'Course #%1$d was migrated as free: its WooCommerce product (#%2$s) has no price.', 'tutor-lms-migration-tool' ),
					$course_id,
					implode( ', #', $product_ids )
				)
			);
		}

		return 0;
	}

	/**
	 * Regular and sale price of a WooCommerce product, as Tutor's native pricing stores them.
	 *
	 * @param int $product_id Product post ID.
	 * @return array{regular: float, sale: float}|null Null when the product has no price above 0.
	 */
	private function get_product_prices( int $product_id ): ?array {
		if ( $product_id <= 0 || 'product' !== get_post_type( $product_id ) ) {
			return null;
		}

		$regular = get_post_meta( $product_id, '_regular_price', true );
		$sale    = get_post_meta( $product_id, '_sale_price', true );
		$price   = get_post_meta( $product_id, '_price', true );

		// Variable products keep their prices on the variations.
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		if ( $product && $product->is_type( 'variable' ) ) {
			$regular = $product->get_variation_regular_price( 'min' );
			$sale    = $product->get_variation_sale_price( 'min' );
			$price   = $product->get_variation_price( 'min' );
		}

		$regular = is_numeric( $regular ) && (float) $regular > 0 ? (float) $regular : ( is_numeric( $price ) ? (float) $price : 0.0 );
		if ( $regular <= 0 ) {
			return null;
		}

		// Tutor sells at the sale price only when it is above 0 and below the regular price.
		$sale = is_numeric( $sale ) && (float) $sale > 0 && (float) $sale < $regular ? (float) $sale : 0.0;

		return array(
			'regular' => $regular,
			'sale'    => $sale,
		);
	}

	/**
	 * Tutor's meta key for a course price field, from its Course class when available.
	 *
	 * @param string $constant Constant name on \TUTOR\Course.
	 * @param string $fallback Key used by Tutor 3 and later.
	 * @return string
	 */
	private static function meta( string $constant, string $fallback ): string {
		$name = 'TUTOR\\Course::' . $constant;
		return defined( $name ) ? (string) constant( $name ) : $fallback;
	}
}
