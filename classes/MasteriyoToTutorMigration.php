<?php
/**
 * Manage Masteriyo LMS to Tutor LMS migration.
 *
 * @package TutorLMSMigrationTool
 * @author Themeum <support@themeum.com>
 * @link https://themeum.com
 * @since 2.8.0
 */

use Themeum\TutorLMSMigrationTool\MasteriyoMigration\CourseMigrator;
use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Enrollments;
use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Helper;
use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Orders\SalesStep;
use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Reviews;
use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Users;
use Themeum\TutorLMSMigrationTool\MigrationMap;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'MasteriyoToTutorMigration' ) ) {
	/**
	 * Masteriyo LMS to Tutor LMS migration class.
	 */
	class MasteriyoToTutorMigration {

		/**
		 * Vendor slug used by the admin screen and the history table.
		 */
		const VENDOR = 'masteriyo';

		/**
		 * Option holding the live progress count.
		 */
		const PROGRESS_OPT = '_tutor_migrated_items_count';

		/**
		 * Constructor.
		 */
		public function __construct() {
			add_filter( 'tutor_tool_pages', array( $this, 'tutor_tool_pages' ) );
			// Its own action: the shared insert_tutor_migration_data also runs other migrations' handlers,
			// some of which write a row for any vendor.
			add_action( 'wp_ajax_masteriyo_insert_tutor_migration_data', array( $this, 'insert_tutor_migration_data' ) );
			add_action( 'wp_ajax_masteriyo_migrate_all_data_to_tutor', array( $this, 'masteriyo_migrate_all_data_to_tutor' ) );
			add_action( 'wp_ajax_tlmt_reset_migrated_items_count', array( $this, 'tlmt_reset_migrated_items_count' ) );
			add_action( 'wp_ajax__get_masteriyo_live_progress_course_migrating_info', array( $this, 'live_progress' ) );
			add_action( 'wp_ajax_tlmt_masteriyo_migration_report', array( $this, 'migration_report' ) );
		}

		/**
		 * Register the Masteriyo migration page in Tutor → Tools.
		 *
		 * @param array $pages Tool pages.
		 *
		 * @return array
		 */
		public function tutor_tool_pages( $pages ) {
			if ( Helper::is_masteriyo_active() ) {
				$pages['migration_masteriyo'] = array(
					'label'     => __( 'Masteriyo LMS Migration', 'tutor-lms-migration-tool' ),
					'slug'      => 'migration_masteriyo',
					'desc'      => __( 'Masteriyo LMS Migration', 'tutor-lms-migration-tool' ),
					'template'  => 'migration_masteriyo',
					'view_path' => TLMT_PATH . 'views/',
					'icon'      => 'tutor-icon-export',
					'blocks'    => array(
						'block' => array(),
					),
				);
			}

			return $pages;
		}

		/**
		 * Record a finished run in history (Masteriyo runs only) and convert instructors.
		 *
		 * @return void
		 */
		public function insert_tutor_migration_data() {
			global $wpdb;

			tutor_utils()->checking_nonce();
			Utils::check_course_access();

			$migration_vendor = isset( $_POST['migration_vendor'] ) ? sanitize_text_field( wp_unslash( $_POST['migration_vendor'] ) ) : '';
			if ( self::VENDOR !== $migration_vendor ) {
				return;
			}

			$migration_type = isset( $_POST['migration_type'] ) ? sanitize_text_field( wp_unslash( $_POST['migration_type'] ) ) : '';

			$wpdb->insert(
				$wpdb->prefix . 'tutor_migration',
				array(
					'migration_type'   => $migration_type,
					'migration_vendor' => $migration_vendor,
					'created_by'       => get_current_user_id(),
					'created_at'       => current_time( 'mysql' ),
				)
			);

			Users::convert_all_instructors();
		}

		/**
		 * Reset the live progress count.
		 *
		 * @return void
		 */
		public function tlmt_reset_migrated_items_count() {
			tutor_utils()->checking_nonce();
			Utils::check_course_access();

			delete_option( self::PROGRESS_OPT );
		}

		/**
		 * Live progress count.
		 *
		 * @return void
		 */
		public function live_progress() {
			tutor_utils()->checking_nonce();
			Utils::check_course_access();

			wp_send_json_success( array( 'migrated_count' => (int) get_option( self::PROGRESS_OPT, 0 ) ) );
		}

		/**
		 * Report entries of the last run.
		 *
		 * @return void
		 */
		public function migration_report() {
			tutor_utils()->checking_nonce();
			Utils::check_course_access();

			wp_send_json_success( array( 'entries' => Helper::get_report() ) );
		}

		/**
		 * AJAX router for the migration steps.
		 *
		 * @return void
		 */
		public function masteriyo_migrate_all_data_to_tutor() {
			tutor_utils()->checking_nonce();
			Utils::check_course_access();

			$migrate_type = isset( $_POST['migrate_type'] ) ? sanitize_text_field( wp_unslash( $_POST['migrate_type'] ) ) : '';

			Helper::raise_limits();

			switch ( $migrate_type ) {
				case 'courses':
					wp_send_json_success( $this->migrate_courses( $this->is_first_batch( 'course' ) ) );
					break;
				case 'enrollments':
					if ( ! $this->courses_migrated() ) {
						wp_send_json_error( array( 'message' => __( 'Migrate the courses first: enrollments can only be added to migrated courses.', 'tutor-lms-migration-tool' ) ) );
					}
					wp_send_json_success( $this->migrate_enrollments( $this->is_first_batch( 'enrollment' ) ) );
					break;
				case 'orders':
					if ( ! $this->courses_migrated() ) {
						wp_send_json_error( array( 'message' => __( 'Migrate the courses first: orders can only be added for migrated courses.', 'tutor-lms-migration-tool' ) ) );
					}
					wp_send_json_success( $this->migrate_orders( $this->is_first_batch( 'order' ) ) );
					break;
				case 'reviews':
					if ( ! $this->courses_migrated() ) {
						wp_send_json_error( array( 'message' => __( 'Migrate the courses first: reviews can only be added to migrated courses.', 'tutor-lms-migration-tool' ) ) );
					}
					wp_send_json_success( $this->migrate_reviews( $this->is_first_batch( 'review' ) ) );
					break;
				default:
					wp_send_json_error( array( 'message' => __( 'Unknown migration type.', 'tutor-lms-migration-tool' ) ) );
					break;
			}
		}

		/**
		 * Whether the request starts a step.
		 *
		 * @param string $step Step name used in the start flag: course, enrollment, order, review.
		 *
		 * @return bool
		 */
		private function is_first_batch( string $step ): bool {
			$key = self::VENDOR . "_{$step}_migration_start";
			return ! empty( $_POST[ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in the router.
		}

		/**
		 * Whether at least one Masteriyo course has been migrated.
		 *
		 * @return bool
		 */
		private function courses_migrated(): bool {
			return Helper::map()->count( CourseMigrator::ENTITY, MigrationMap::STATUS_MIGRATED ) > 0;
		}

		/**
		 * Enrollments step: enrollments with each student's progress and quiz attempts.
		 *
		 * @param bool $first_batch Whether this batch starts the step.
		 *
		 * @return array
		 */
		public function migrate_enrollments( bool $first_batch ): array {
			if ( $first_batch ) {
				delete_option( self::PROGRESS_OPT );
				delete_option( Enrollments::ROLE_ONLY_DONE_OPT );
				delete_option( 'tlmt_masteriyo_guests_reported' );
				Helper::map()->clear( Enrollments::ENTITY, MigrationMap::STATUS_FAILED );
			}

			$result = Enrollments::run_batch( Helper::batch_size( 'enrollment', 20 ) );
			update_option( self::PROGRESS_OPT, $result['migrated'], false );

			return $result;
		}

		/**
		 * Orders step: orders, customer records, earnings, withdrawals and payout methods.
		 *
		 * Under WooCommerce monetization nothing is migrated: Masteriyo's native orders can only
		 * become Tutor native orders.
		 *
		 * @param bool $first_batch Whether this batch starts the step.
		 *
		 * @return array
		 */
		public function migrate_orders( bool $first_batch ): array {
			if ( $first_batch ) {
				SalesStep::report_pro_data();
			}

			if ( 'tutor' !== tutor_utils()->get_option( 'monetize_by' ) ) {
				$message = __( 'Masteriyo orders were not migrated because Tutor LMS sells courses through WooCommerce. Switch Tutor LMS to its native monetization and run the migration again to migrate them. Courses sold through WooCommerce keep their WooCommerce products and orders.', 'tutor-lms-migration-tool' );
				if ( $first_batch ) {
					Helper::report( 'orders', $message );
				}
				return array(
					'has_more'   => false,
					'migrated'   => 0,
					'failed'     => 0,
					'total'      => 0,
					'remaining'  => 0,
					'batch_size' => 0,
					'message'    => $message,
				);
			}

			if ( $first_batch ) {
				delete_option( self::PROGRESS_OPT );
				SalesStep::start();
			}

			$result = SalesStep::run_batch( Helper::batch_size( 'order', 20 ) );
			update_option( self::PROGRESS_OPT, $result['migrated'], false );

			return $result;
		}

		/**
		 * Reviews step: course reviews, then Q&A.
		 *
		 * @param bool $first_batch Whether this batch starts the step.
		 *
		 * @return array
		 */
		public function migrate_reviews( bool $first_batch ): array {
			if ( $first_batch ) {
				delete_option( self::PROGRESS_OPT );
				Reviews::start();
			}

			$result = Reviews::run_batch( Helper::batch_size( 'review', 50 ) );
			update_option( self::PROGRESS_OPT, $result['migrated'], false );

			return $result;
		}

		/**
		 * Courses step.
		 *
		 * @param bool $first_batch Whether this batch starts the step.
		 *
		 * @return array
		 */
		public function migrate_courses( bool $first_batch ): array {
			if ( $first_batch ) {
				Helper::clear_report();
				delete_option( Users::MANAGERS_REPORTED_OPT );
				delete_option( self::PROGRESS_OPT );
				Helper::map()->clear( CourseMigrator::ENTITY, MigrationMap::STATUS_FAILED );
				Users::convert_all_instructors();
				Users::report_managers();
			}

			$result = CourseMigrator::run_batch( Helper::batch_size( 'course', 5 ) );
			update_option( self::PROGRESS_OPT, $result['migrated'], false );

			$result['migrated_count']     = $result['migrated'];
			$result['total_course_count'] = $result['total'];

			return $result;
		}
	}
}
