<?php
/**
 * Creates a seeded administrator for browser checks of the migration screen.
 *
 * Usage: wp eval-file tests/masteriyo/make-admin.php
 * Writes the login and a generated password to tests/masteriyo/.test-admin (gitignored).
 * cleanup.php deletes the user with the rest of the seed.
 *
 * @package TutorLMSMigrationTool
 */

$file  = __DIR__ . '/.test-admin';
$login = 'tlmtseed_admin';
$user  = get_user_by( 'login', $login );
if ( $user ) {
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $user->ID );
}

$password = wp_generate_password( 24, false );
$user_id  = wp_insert_user(
	array(
		'user_login' => $login,
		'user_pass'  => $password,
		'user_email' => 'tlmtseed_admin@example.test',
		'role'       => 'administrator',
	)
);
if ( is_wp_error( $user_id ) ) {
	WP_CLI::error( $user_id->get_error_message() );
}
update_user_meta( $user_id, '_tlmt_seed', 1 );

file_put_contents( $file, $login . "\n" . $password . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
chmod( $file, 0600 );
WP_CLI::success( "Test admin #$user_id created; credentials in tests/masteriyo/.test-admin" );
