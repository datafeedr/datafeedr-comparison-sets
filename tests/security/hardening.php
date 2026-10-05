<?php
/**
 * Security regression: exception output, file guards and misc hardening (audit CS-08, CS-12, CS-14).
 *
 * Run from the site root:
 *   wp eval-file wp-content/plugins/datafeedr-comparison-sets/tests/security/hardening.php 2>/dev/null | grep RESULT
 *
 * Expect every line to end in "ok". No API calls are made: the API error comes from a fake transport with fake keys.
 */

defined( 'ABSPATH' ) || exit;

function dfrcs_sec_result( $label, $pass ) { echo 'RESULT ' . $label . ' ' . ( $pass ? 'ok' : 'FAIL' ) . "\n"; }

// CS-08: an API error thrown by the Datafeedr library carries the API keys in its stack trace.
require_once DFRAPI_PATH . 'libraries/datafeedr.php';
$transport = function () { return array( 200, '{"error":1,"type":"x","message":"Bad <script>alert(1)</script> request"}' ); };
$api       = new DatafeedrApi( 'FAKE_ACCESS_ID_123', 'FAKE_SECRET_KEY_456', array( 'transport' => $transport, 'https' => true, 'retry' => 0 ) );
try {
	$api->apiCall( 'search', array() );
} catch ( DatafeedrError $e ) {
	$exception = $e;
}
dfrcs_sec_result( 'fake API error carries the secret in its trace (test precondition)', isset( $exception ) && false !== strpos( print_r( $exception, true ), 'FAKE_SECRET_KEY_456' ) );

$summary = dfrcs_exception_summary( $exception );
dfrcs_sec_result( 'exception summary has the message, not the keys', false !== strpos( $summary, 'DatafeedrError: Bad' ) && false === strpos( $summary, 'FAKE_' ) );

wp_set_current_user( get_users( [ 'role' => 'administrator', 'number' => 1 ] )[0]->ID );
$_SERVER['HTTP_USER_AGENT'] = 'Googlebot'; // No API calls.
$compset         = new Dfrcs( [ 'name' => 'zz dfrcs exception probe' ] );
$compset->errors = array( $exception );
$html            = $compset->display();
dfrcs_sec_result( 'admin error output has no keys and is escaped', false !== strpos( $html, 'DatafeedrError: Bad &lt;script&gt;' ) && false === strpos( $html, 'FAKE_' ) && false === strpos( $html, '<script>' ) );

// CS-12: every PHP file except the "Silence is golden" index.php files has a direct-access guard.
$missing = array();
$it      = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( DFRCS_PATH, FilesystemIterator::SKIP_DOTS ) );
foreach ( $it as $file ) {
	$path = str_replace( DFRCS_PATH, '', $file->getPathname() );
	if ( 'php' !== $file->getExtension() || 'index.php' === $file->getFilename() || 0 === strpos( $path, '.git' ) ) {
		continue;
	}
	if ( false === strpos( file_get_contents( $file->getPathname() ), "defined( 'ABSPATH' )" ) ) {
		$missing[] = $path;
	}
}
dfrcs_sec_result( 'ABSPATH guards' . ( $missing ? ' (missing: ' . implode( ', ', $missing ) . ')' : '' ), empty( $missing ) );

// CS-14.
dfrcs_sec_result( 'do_compset() no longer hooked', false === has_action( 'mycode_single_content', 'do_compset' ) );
add_filter( 'dfrcs_load_google_fonts', '__return_false' );
dfrcs_enqueue_scripts();
dfrcs_sec_result( 'dfrcs_load_google_fonts filter', ! wp_style_is( 'dfrcs_google_fonts', 'enqueued' ) && wp_style_is( 'dfrcs_compsets_style', 'enqueued' ) );
dfrcs_sec_result( 'compsets.js no longer uses $.browser', false === strpos( file_get_contents( DFRCS_PATH . 'js/compsets.js' ), '$.browser' ) );

// Release: the version is the same everywhere.
$header = get_file_data( DFRCS_PLUGIN_FILE, array( 'v' => 'Version' ) )['v'];
$stable = get_file_data( DFRCS_PATH . 'readme.txt', array( 'v' => 'Stable tag' ) )['v'];
dfrcs_sec_result( "version $header / " . DFRCS_VERSION . " / $stable consistent", $header === DFRCS_VERSION && $stable === DFRCS_VERSION && false !== strpos( file_get_contents( DFRCS_PATH . 'readme.txt' ), '= ' . DFRCS_VERSION . ' - ' ) );
