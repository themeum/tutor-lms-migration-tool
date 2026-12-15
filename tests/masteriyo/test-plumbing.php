<?php
/**
 * Tests the Masteriyo AJAX plumbing: Tools page entry, nonce and access checks, step router,
 * history handler vendor check, report endpoint.
 *
 * Usage: wp eval-file tests/masteriyo/test-plumbing.php
 * Runs no migration step on real data.
 *
 * @package TutorLMSMigrationTool
 */

use Themeum\TutorLMSMigrationTool\MasteriyoMigration\Helper;

require __DIR__ . '/bootstrap.php';

global $wpdb;

// Make wp_send_json()/wp_die() return control instead of exiting.
add_filter( 'wp_doing_ajax', '__return_true' );
add_filter(
	'wp_die_ajax_handler',
	function () {
		return function () {
			throw new RuntimeException( 'wp_die' );
		};
	}
);

/**
 * Call an AJAX action and return the decoded JSON (or null when nothing was sent).
 */
function tlmt_ajax( $action, array $post ) {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST    = $post;
	$_REQUEST = $post;
	ob_start();
	try {
		do_action( 'wp_ajax_' . $action );
	} catch ( RuntimeException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
	}
	$out = ob_get_clean();
	$_POST    = array();
	$_REQUEST = array();
	return '' === $out ? null : json_decode( $out, true );
}

$admin = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
);
wp_set_current_user( (int) $admin[0] );

$nonce_key = tutor()->nonce;
$nonce     = wp_create_nonce( tutor()->nonce_action );

// Tools page.
$pages = apply_filters( 'tutor_tool_pages', array() );
tlmt_check( isset( $pages['migration_masteriyo'] ), 'Tools page registered while Masteriyo is active' );
tlmt_check( file_exists( $pages['migration_masteriyo']['view_path'] . $pages['migration_masteriyo']['template'] . '.php' ), 'view file exists' );

// Bad nonce.
$res = tlmt_ajax(
	'masteriyo_migrate_all_data_to_tutor',
	array(
		$nonce_key     => 'bad',
		'migrate_type' => 'courses',
	)
);
tlmt_eq( false, $res['success'] ?? null, 'bad nonce refused' );

// Unknown step.
$res = tlmt_ajax(
	'masteriyo_migrate_all_data_to_tutor',
	array(
		$nonce_key     => $nonce,
		'migrate_type' => 'nope',
	)
);
tlmt_eq( false, $res['success'] ?? null, 'unknown step refused' );
tlmt_eq( 'Unknown migration type.', $res['data']['message'] ?? '', 'unknown step message (nonce accepted)' );

// No access.
$subscriber = wp_insert_user(
	array(
		'user_login' => 'tlmtseed_plumbing_sub',
		'user_pass'  => wp_generate_password(),
		'role'       => 'subscriber',
	)
);
wp_set_current_user( $subscriber );
$res = tlmt_ajax(
	'masteriyo_migrate_all_data_to_tutor',
	array(
		$nonce_key     => wp_create_nonce( tutor()->nonce_action ),
		'migrate_type' => 'courses',
	)
);
tlmt_eq( false, $res['success'] ?? null, 'non-admin refused' );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $subscriber );
wp_set_current_user( (int) $admin[0] );

// History handler writes one row, and only for Masteriyo. The LearnPress and LearnDash handlers
// on the same shared action write a row for every vendor (known, deferred), so only the
// Masteriyo handler is left on the action here.
global $wp_filter;
$saved_history_hook = $wp_filter['wp_ajax_insert_tutor_migration_data'] ?? null;
remove_all_actions( 'wp_ajax_insert_tutor_migration_data' );
add_action( 'wp_ajax_insert_tutor_migration_data', array( new MasteriyoToTutorMigration(), 'insert_tutor_migration_data' ) );
$history = function () use ( $wpdb ) {
	return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tutor_migration WHERE migration_vendor = 'masteriyo'" );
};
$before_all = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tutor_migration" );
tlmt_ajax(
	'insert_tutor_migration_data',
	array(
		$nonce_key         => $nonce,
		'migration_type'   => 'Imported',
		'migration_vendor' => 'sensei',
	)
);
tlmt_eq( $before_all, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tutor_migration" ), 'other vendor: Masteriyo handler writes nothing' );

$before = $history();
tlmt_ajax(
	'insert_tutor_migration_data',
	array(
		$nonce_key         => $nonce,
		'migration_type'   => 'Imported',
		'migration_vendor' => 'masteriyo',
	)
);
tlmt_eq( $before + 1, $history(), 'one history row per finished run' );
$wpdb->query( "DELETE FROM {$wpdb->prefix}tutor_migration WHERE migration_vendor = 'masteriyo' ORDER BY id DESC LIMIT 1" );
$wp_filter['wp_ajax_insert_tutor_migration_data'] = $saved_history_hook; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

// Report endpoint.
Helper::clear_report();
Helper::report( 'courses', 'Plumbing test entry' );
$res = tlmt_ajax( 'tlmt_masteriyo_migration_report', array( $nonce_key => $nonce ) );
tlmt_eq( array( 'Plumbing test entry' ), wp_list_pluck( $res['data']['entries'] ?? array(), 'message' ), 'report endpoint returns entries' );
Helper::clear_report();

// Live progress.
update_option( '_tutor_migrated_items_count', 3 );
$res = tlmt_ajax( '_get_masteriyo_live_progress_course_migrating_info', array( $nonce_key => $nonce ) );
tlmt_eq( 3, $res['data']['migrated_count'] ?? null, 'live progress count' );
delete_option( '_tutor_migrated_items_count' );

tlmt_done();
