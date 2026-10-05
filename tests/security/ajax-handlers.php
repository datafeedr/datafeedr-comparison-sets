<?php
/**
 * Security regression: AJAX handler authorization and input handling (audit CS-10, CS-11). Each scenario runs in its
 * own process because the handlers end in die().
 *
 * Run from the site root, once per scenario (zsh: write each command out in full; a variable is not word-split):
 *   wp eval-file wp-content/plugins/datafeedr-comparison-sets/tests/security/ajax-handlers.php <scenario> 2>/dev/null | grep RESULT
 *
 * Scenarios and expected output:
 *   no-cap          output="Permission denied" (logged out, valid nonce, remove/restore/add/refresh/search)
 *   bad-nonce       output="-1"
 *   add             added=["8216057348792880878"]
 *   remove-auto     removed=["8216057348792880878"]
 *   remove-added    added=[] (product was manually added, then removed)
 *   restore         removed=[] added=["8216057348792880878"] (auto product that was removed and excluded)
 *   array-input     output="" for each handler ("Missing hash" for dfrcs_ajax_get_products), no fatal error
 *   bad-pid         added=[] (pid "1 OR 1=1" is rejected)
 *   no-signature    output="Invalid signature" (public handler; signature missing)
 *   bad-signature   output="Invalid signature"
 *   search-array    output="" (query sent as an array; no API call)
 *
 * Every scenario also prints "row deleted=yes": the temporary comparison set row is removed on exit.
 */

defined( 'ABSPATH' ) || exit;

global $wpdb;
$scenario = $args[0] ?? '';
$table    = $wpdb->prefix . DFRCS_TABLE;
$hash     = md5( 'dfrcs-ajax-test-' . wp_generate_password( 12, false ) );
$pid      = '8216057348792880878';
$admin    = get_users( [ 'role' => 'administrator', 'number' => 1 ] )[0]->ID;

$wpdb->insert( $table, [ 'hash' => $hash, 'products' => serialize( [] ), 'log' => serialize( [] ), 'removed' => serialize( 'remove-added' === $scenario ? [] : ( 'restore' === $scenario ? [ $pid ] : [] ) ), 'added' => serialize( 'remove-added' === $scenario ? [ $pid ] : [] ), 'last_query' => '', 'num_requests' => 0, 'created' => current_time( 'mysql' ), 'updated' => current_time( 'mysql' ) ] );

add_filter( 'wp_doing_ajax', '__return_true' );
$GLOBALS['dfrcs_sec_out'] = '';
ob_start( function ( $buffer ) { $GLOBALS['dfrcs_sec_out'] .= $buffer; return ''; } );
register_shutdown_function( function () use ( $wpdb, $table, $hash ) {
	while ( ob_get_level() ) { ob_end_flush(); }
	$out = $GLOBALS['dfrcs_sec_out'];
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT added, removed FROM $table WHERE hash = %s", $hash ), ARRAY_A );
	echo 'RESULT output=' . json_encode( trim( (string) $out ) ) . "\n";
	echo 'RESULT added=' . json_encode( array_values( (array) unserialize( $row['added'], [ 'allowed_classes' => false ] ) ) ) . ' removed=' . json_encode( array_values( (array) unserialize( $row['removed'], [ 'allowed_classes' => false ] ) ) ) . "\n";
	$wpdb->delete( $table, [ 'hash' => $hash ] );
	echo 'RESULT row deleted=' . ( null === $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE hash = %s", $hash ) ) ? 'yes' : 'NO' ) . "\n";
} );

// Runs a handler with the given request. Handlers end in die(), so this is the last thing a scenario does.
function dfrcs_sec_call( $handler, $request ) {
	$_REQUEST = $_POST = $request;
	$handler();
}

$nonce = wp_create_nonce( 'dfrcs_ajax_nonce' );

switch ( $scenario ) {
	case 'no-cap':
		wp_set_current_user( 0 );
		dfrcs_sec_call( $args[1] ?? 'dfrcs_remove_product', [ 'dfrcs_security' => wp_create_nonce( 'dfrcs_ajax_nonce' ), 'hash' => $hash, 'pid' => $pid, 'status' => [ 'auto' => 'true' ] ] );
		break;
	case 'bad-nonce':
		wp_set_current_user( $admin );
		dfrcs_sec_call( 'dfrcs_add_product', [ 'dfrcs_security' => 'bad', 'hash' => $hash, 'pid' => $pid ] );
		break;
	case 'add':
		wp_set_current_user( $admin );
		dfrcs_sec_call( 'dfrcs_add_product', [ 'dfrcs_security' => wp_create_nonce( 'dfrcs_ajax_nonce' ), 'hash' => '#hash_' . $hash, 'pid' => $pid ] );
		break;
	case 'remove-auto':
		wp_set_current_user( $admin );
		dfrcs_sec_call( 'dfrcs_remove_product', [ 'dfrcs_security' => wp_create_nonce( 'dfrcs_ajax_nonce' ), 'hash' => '#hash_' . $hash, 'pid' => $pid, 'status' => [ 'auto' => 'true', 'added' => 'false', 'removed' => 'false', 'excluded' => 'false', 'display' => 'true' ] ] );
		break;
	case 'remove-added':
		wp_set_current_user( $admin );
		dfrcs_sec_call( 'dfrcs_remove_product', [ 'dfrcs_security' => wp_create_nonce( 'dfrcs_ajax_nonce' ), 'hash' => '#hash_' . $hash, 'pid' => $pid, 'status' => [ 'auto' => 'false', 'added' => 'true', 'removed' => 'false', 'excluded' => 'false', 'display' => 'true' ] ] );
		break;
	case 'restore':
		wp_set_current_user( $admin );
		dfrcs_sec_call( 'dfrcs_restore_product', [ 'dfrcs_security' => wp_create_nonce( 'dfrcs_ajax_nonce' ), 'hash' => '#hash_' . $hash, 'pid' => $pid, 'status' => [ 'auto' => 'true', 'added' => 'false', 'removed' => 'true', 'excluded' => 'true', 'display' => 'false' ] ] );
		break;
	case 'array-input':
		wp_set_current_user( $admin );
		dfrcs_sec_call( $args[1] ?? 'dfrcs_remove_product', [ 'dfrcs_security' => wp_create_nonce( 'dfrcs_ajax_nonce' ), 'hash' => [ $hash ], 'pid' => [ $pid ], 'status' => 'x', 'source' => [ 'x' ], 'query' => [ 'x' ] ] );
		break;
	case 'bad-pid':
		wp_set_current_user( $admin );
		dfrcs_sec_call( 'dfrcs_add_product', [ 'dfrcs_security' => wp_create_nonce( 'dfrcs_ajax_nonce' ), 'hash' => $hash, 'pid' => '1 OR 1=1' ] );
		break;
	case 'no-signature':
		wp_set_current_user( 0 );
		dfrcs_sec_call( 'dfrcs_output_compset_ajax', [ 'dfrcs_security' => wp_create_nonce( 'dfrcs_ajax_nonce' ), 'source' => base64_encode( serialize( [ 'name' => 'x' ] ) ) ] );
		break;
	case 'bad-signature':
		wp_set_current_user( 0 );
		dfrcs_sec_call( 'dfrcs_output_compset_ajax', [ 'dfrcs_security' => wp_create_nonce( 'dfrcs_ajax_nonce' ), 'source' => base64_encode( serialize( [ 'name' => 'x', 'signature' => str_repeat( 'a', 64 ) ] ) ) ] );
		break;
	case 'search-array':
		wp_set_current_user( $admin );
		dfrcs_sec_call( 'dfrcs_ajax_get_products', [ 'dfrcs_security' => wp_create_nonce( 'dfrcs_ajax_nonce' ), 'hash' => $hash, 'query' => [ '_dfrcs_query' => 'x' ] ] );
		break;
	default:
		echo 'unknown scenario';
}
