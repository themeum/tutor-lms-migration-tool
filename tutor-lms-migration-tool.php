<?php
/**
 * Plugin Name: Tutor LMS - Migration Tool
 * Plugin URI: https://www.themeum.com/
 * Description: A migration toolkit that allows you to migrate data from other LMS platforms to Tutor LMS.
 * Author: Themeum
 * Version: 2.7.0
 * Author URI: http://themeum.com
 * Requires at least: 5.3
 * Tested up to: 7.1
 * Requires PHP: 7.4
 * License: GPLv2 or later
 * Text Domain: tutor-lms-migration-tool
 * Requires Plugins: tutor
 *
 * @package TutorLMSMigrationTool
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/vendor/autoload.php';

use Themeum\TutorLMSMigrationTool\Init;

/**
 * Defining Constant
 *
 * @since v.1.0.0
 */

define( 'TLMT_VERSION', '2.7.0' );
define( 'TLMT_FILE', __FILE__ );
define( 'TLMT_PATH', plugin_dir_path( TLMT_FILE ) );
define( 'TLMT_URL', plugin_dir_url( TLMT_FILE ) );
define( 'TLMT_BASENAME', plugin_basename( TLMT_FILE ) );
define( 'TLMT_PLUGIN_NAME', 'Tutor LMS - Migration Tool' );
define( 'TLMT_TUTOR_CORE_REQ_VERSION', '3.6.0' );
define( 'TLMT_TUTOR_CORE_LATEST_VERSION', '3.6.0' );

register_activation_hook( __FILE__, 'tutor_migration_tool_activate' );

/**
 * On plugin activation
 *
 * @return void
 */
function tutor_migration_tool_activate() {
	global $wpdb;

	$charset_collate = $wpdb->get_charset_collate();

	$schema = "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}tutor_migration` (
		`id` int(11) unsigned NOT NULL AUTO_INCREMENT,
		`migration_type` varchar(48) NOT NULL DEFAULT '',
		`migration_vendor` varchar(48) NOT NULL DEFAULT '',
		`created_by` bigint(20) unsigned NOT NULL,
		`created_at` datetime NOT NULL,
		PRIMARY KEY (`id`)
	) $charset_collate";

	if ( ! function_exists( 'dbDelta' ) ) {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	}

	dbDelta( $schema );
}

/**
 * On plugin uninstall
 *
 * @return void
 */
function tutor_migration_tool_deleted() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'tutor_migration';
		$query      = "DROP TABLE IF EXISTS {$table_name}";
		$wpdb->query( $query ); //phpcs:ignore
}

register_uninstall_hook( __FILE__, 'tutor_migration_tool_deleted' );

TutorLMSMigrationTool::instance();

// Init.
add_action(
	'plugins_loaded',
	function () {
		new Init();
	}
);

if ( is_plugin_active( 'tutor/tutor.php' ) ) {

	$utils = new Utils();

	// Migrate Learndash Instructor to Tutor Instructor.
	$ld_migration_history = $utils->fetch_history( 'ld' );

	if ( count( $ld_migration_history ) ) {
		add_action(
			'wp_login',
			function ( $user_login, $user ) {
				// We want $user.
				if ( in_array( 'wdm_instructor', (array) $user->roles, true ) ) {
					$user->set_role( 'tutor_instructor' );
				}
			},
			10,
			2
		);
	}

	// Migrate Learnpress Instructor to Tutor Instructor.
	$lp_migration_history = $utils->fetch_history( 'lp' );

	if ( count( $lp_migration_history ) ) {
		add_action(
			'wp_login',
			function ( $user_login, $user ) {
				Utils::convert_lp_teacher_to_tutor_instructor( $user );
			},
			10,
			2
		);
	}

	// Migrate Lifter Instructor to Tutor Instructor.
	$lifter_migration_history = $utils->fetch_history( 'lif' );

	if ( count( $lifter_migration_history ) ) {
		add_action(
			'wp_login',
			function ( $user_login, $user ) {
				// We want $user .
				if ( in_array( 'instructor', (array) $user->roles, true ) ) {
					$user->set_role( 'tutor_instructor' );
				}
			},
			10,
			2
		);
	}

	// Migrate Sensei Teacher to Tutor Instructor.
	$sensei_migration_history = $utils->fetch_history( 'sensei' );

	if ( count( $sensei_migration_history ) ) {
		add_action(
			'wp_login',
			function ( $user_login, $user ) {
				// We want $user.
				if ( in_array( 'teacher', (array) $user->roles, true ) ) {
					Utils::convert_sensei_teacher_to_tutor_instructor( $user );
				}
			},
			10,
			2
		);
	}

	// Migrate Masteriyo instructors to Tutor instructors.
	if ( count( $utils->fetch_history( 'masteriyo' ) ) ) {
		add_action(
			'wp_login',
			function ( $user_login, $user ) {
				if ( in_array( \Themeum\TutorLMSMigrationTool\MasteriyoMigration\Users::INSTRUCTOR_ROLE, (array) $user->roles, true ) ) {
					$status = \Themeum\TutorLMSMigrationTool\MasteriyoMigration\Users::instructor_status( $user );
					\Themeum\TutorLMSMigrationTool\MasteriyoMigration\Users::make_instructor( (int) $user->ID, '' === $status ? 'approved' : $status );
				}
			},
			10,
			2
		);
	}
}
