<?php
/**
 * Masteriyo course categories and tags to Tutor taxonomies.
 *
 * @package TutorLMSMigrationTool\MasteriyoMigration
 * @author Themeum <support@themeum.com>
 * @link https://themeum.com
 * @since 2.8.0
 */

namespace Themeum\TutorLMSMigrationTool\MasteriyoMigration;

use Tutor\Models\CourseModel;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CourseTaxonomies class.
 */
class CourseTaxonomies {

	/**
	 * Masteriyo taxonomies.
	 */
	const CATEGORY   = 'course_cat';
	const TAG        = 'course_tag';
	const DIFFICULTY = 'course_difficulty';
	const VISIBILITY = 'course_visibility';

	/**
	 * Source term ID → Tutor term ID, per source taxonomy.
	 *
	 * @var array
	 */
	private $term_id_map = array();

	/**
	 * Copy a course's categories and tags to Tutor's taxonomies.
	 *
	 * @param int $course_id Course ID.
	 *
	 * @return void
	 */
	public function migrate( int $course_id ) {
		$category_tax = class_exists( CourseModel::class ) ? CourseModel::COURSE_CATEGORY : 'course-category';
		$tag_tax      = class_exists( CourseModel::class ) ? CourseModel::COURSE_TAG : 'course-tag';

		$this->migrate_taxonomy( $course_id, self::CATEGORY, $category_tax, true );
		$this->migrate_taxonomy( $course_id, self::TAG, $tag_tax, false );
	}

	/**
	 * Terms of a course in a Masteriyo taxonomy, read with SQL so it works whether or not
	 * Masteriyo registered the taxonomy in this request.
	 *
	 * @param int    $course_id Course ID.
	 * @param string $taxonomy  Taxonomy.
	 *
	 * @return \WP_Term[]
	 */
	public static function get_terms( int $course_id, string $taxonomy ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.term_id, t.name, t.slug, tt.parent, tt.description, tt.taxonomy
				FROM {$wpdb->term_relationships} tr
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
				WHERE tr.object_id = %d AND tt.taxonomy = %s
				ORDER BY t.term_id",
				$course_id,
				$taxonomy
			)
		);

		return array_map(
			function ( $row ) {
				return new \WP_Term( $row );
			},
			(array) $rows
		);
	}

	/**
	 * A term of a Masteriyo taxonomy by ID, read with SQL.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 *
	 * @return \WP_Term|null
	 */
	private function get_term( int $term_id, string $taxonomy ) {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT t.term_id, t.name, t.slug, tt.parent, tt.description, tt.taxonomy
				FROM {$wpdb->terms} t
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
				WHERE t.term_id = %d AND tt.taxonomy = %s",
				$term_id,
				$taxonomy
			)
		);

		return $row ? new \WP_Term( $row ) : null;
	}

	/**
	 * Copy one taxonomy.
	 *
	 * @param int    $course_id       Course ID.
	 * @param string $source_tax      Masteriyo taxonomy.
	 * @param string $destination_tax Tutor taxonomy.
	 * @param bool   $hierarchical    Keep the parent hierarchy.
	 *
	 * @return void
	 */
	private function migrate_taxonomy( int $course_id, string $source_tax, string $destination_tax, bool $hierarchical ) {
		if ( ! taxonomy_exists( $destination_tax ) ) {
			return;
		}

		$terms = self::get_terms( $course_id, $source_tax );
		if ( empty( $terms ) ) {
			return;
		}

		$tutor_term_ids = array();
		foreach ( $terms as $term ) {
			$tutor_term_id = $this->ensure_tutor_term( $term, $source_tax, $destination_tax, $hierarchical );
			if ( $tutor_term_id > 0 ) {
				$tutor_term_ids[] = $tutor_term_id;
			}
		}

		if ( ! empty( $tutor_term_ids ) ) {
			wp_set_object_terms( $course_id, array_values( array_unique( $tutor_term_ids ) ), $destination_tax, false );
		}
	}

	/**
	 * Find or create the Tutor term for a Masteriyo term, reusing a Tutor term with the same slug.
	 *
	 * @param \WP_Term $term            Masteriyo term.
	 * @param string   $source_tax      Masteriyo taxonomy.
	 * @param string   $destination_tax Tutor taxonomy.
	 * @param bool     $hierarchical    Keep the parent hierarchy.
	 *
	 * @return int
	 */
	private function ensure_tutor_term( \WP_Term $term, string $source_tax, string $destination_tax, bool $hierarchical ): int {
		$source_term_id = (int) $term->term_id;

		if ( isset( $this->term_id_map[ $source_tax ][ $source_term_id ] ) ) {
			return $this->term_id_map[ $source_tax ][ $source_term_id ];
		}

		$parent_tutor_id = 0;
		if ( $hierarchical && (int) $term->parent > 0 ) {
			$parent_term = $this->get_term( (int) $term->parent, $source_tax );
			if ( $parent_term ) {
				$parent_tutor_id = $this->ensure_tutor_term( $parent_term, $source_tax, $destination_tax, true );
			}
		}

		$existing = term_exists( $term->slug, $destination_tax );
		if ( $existing ) {
			$tutor_term_id = (int) ( is_array( $existing ) ? $existing['term_id'] : $existing );
			if ( $hierarchical && $parent_tutor_id > 0 ) {
				$existing_term = get_term( $tutor_term_id, $destination_tax );
				if ( $existing_term instanceof \WP_Term && (int) $existing_term->parent !== $parent_tutor_id ) {
					wp_update_term( $tutor_term_id, $destination_tax, array( 'parent' => $parent_tutor_id ) );
				}
			}
			$this->term_id_map[ $source_tax ][ $source_term_id ] = $tutor_term_id;
			return $tutor_term_id;
		}

		$args = array(
			'slug'        => $term->slug,
			'description' => $term->description,
		);
		if ( $hierarchical ) {
			$args['parent'] = $parent_tutor_id;
		}

		$result = wp_insert_term( $term->name, $destination_tax, $args );
		if ( is_wp_error( $result ) ) {
			$by_name = term_exists( $term->name, $destination_tax );
			if ( ! $by_name ) {
				return 0;
			}
			$tutor_term_id = (int) ( is_array( $by_name ) ? $by_name['term_id'] : $by_name );
		} else {
			$tutor_term_id = (int) $result['term_id'];
		}

		$this->term_id_map[ $source_tax ][ $source_term_id ] = $tutor_term_id;
		return $tutor_term_id;
	}
}
