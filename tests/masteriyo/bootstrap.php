<?php
/**
 * Shared helpers for the Masteriyo WP-CLI test scripts.
 *
 * @package TutorLMSMigrationTool
 */

$GLOBALS['tlmt_failures'] = 0;
$GLOBALS['tlmt_checks']   = 0;

/**
 * Assert a condition.
 *
 * @param bool   $ok      Condition.
 * @param string $message What is checked.
 * @param mixed  $actual  Value shown on failure.
 */
function tlmt_check( $ok, $message, $actual = null ) {
	++$GLOBALS['tlmt_checks'];
	if ( $ok ) {
		WP_CLI::log( "  ok   $message" );
		return;
	}
	++$GLOBALS['tlmt_failures'];
	WP_CLI::warning( "FAIL $message" . ( null !== $actual ? ' — got ' . wp_json_encode( $actual ) : '' ) );
}

/**
 * Assert equality.
 */
function tlmt_eq( $expected, $actual, $message ) {
	tlmt_check( $expected == $actual, $message . ' (expected ' . wp_json_encode( $expected ) . ')', $actual ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
}

/**
 * Finish a test script.
 */
function tlmt_done() {
	$f = $GLOBALS['tlmt_failures'];
	$c = $GLOBALS['tlmt_checks'];
	if ( $f ) {
		WP_CLI::error( "$f of $c checks failed." );
	}
	WP_CLI::success( "All $c checks passed." );
}

/**
 * The seed, or stop.
 */
function tlmt_seed() {
	$seed = get_option( 'tlmt_masteriyo_seed' );
	if ( ! $seed ) {
		WP_CLI::error( 'Run tests/masteriyo/seed.php first.' );
	}
	return $seed;
}

/**
 * Limit migration runs to seeded courses, so the site's own content is never touched.
 */
function tlmt_only_seeded_courses() {
	add_filter(
		'tlmt_masteriyo_course_where',
		function () {
			global $wpdb;
			return " AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} tlmt_s WHERE tlmt_s.post_id = p.ID AND tlmt_s.meta_key = '_tlmt_seed')";
		}
	);
}

/**
 * Run a step's batches until it is done.
 *
 * @param callable $step Callback taking $first_batch and returning the batch result.
 *
 * @return array Last result plus batches and failed count.
 */
function tlmt_run_step( callable $step ) {
	$first   = true;
	$batches = 0;
	$failed  = 0;
	do {
		$result = $step( $first );
		$first  = false;
		++$batches;
		$failed += (int) ( $result['failed'] ?? 0 );
		if ( $batches > 200 ) {
			WP_CLI::error( 'Step did not finish in 200 batches.' );
		}
	} while ( ! empty( $result['has_more'] ) );

	$result['batches']      = $batches;
	$result['failed_total'] = $failed;
	return $result;
}

/**
 * Report entries containing a text.
 */
function tlmt_report_has( $text ) {
	$entries = array_merge( $GLOBALS['tlmt_saved_report'] ?? array(), \Themeum\TutorLMSMigrationTool\MasteriyoMigration\Helper::get_report() );
	foreach ( $entries as $entry ) {
		if ( false !== strpos( $entry['message'], $text ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Let AJAX handlers return control instead of exiting, and act as an administrator.
 *
 * @return int Administrator user ID.
 */
function tlmt_ajax_setup() {
	add_filter( 'wp_doing_ajax', '__return_true' );
	add_filter(
		'wp_die_ajax_handler',
		function () {
			return function () {
				throw new RuntimeException( 'wp_die' );
			};
		}
	);
	$admin = get_users(
		array(
			'role'   => 'administrator',
			'number' => 1,
			'fields' => 'ID',
		)
	);
	wp_set_current_user( (int) $admin[0] );
	return (int) $admin[0];
}

/**
 * Call an AJAX action with a valid Tutor nonce unless one is given; return the decoded JSON.
 *
 * @param string $action AJAX action.
 * @param array  $post   POST data.
 *
 * @return array|null
 */
function tlmt_ajax( $action, array $post ) {
	if ( ! isset( $post[ tutor()->nonce ] ) ) {
		$post[ tutor()->nonce ] = wp_create_nonce( tutor()->nonce_action );
	}
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST                     = $post;
	$_REQUEST                  = $post;
	ob_start();
	try {
		do_action( 'wp_ajax_' . $action );
	} catch ( RuntimeException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
	}
	$out      = ob_get_clean();
	$_POST    = array();
	$_REQUEST = array();
	return '' === $out ? null : json_decode( $out, true );
}
