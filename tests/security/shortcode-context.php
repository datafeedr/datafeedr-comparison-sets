<?php
/**
 * Security regression: shortcode "context" attribute (audit CS-01 template path traversal, CS-02 attribute breakout).
 *
 * Run from the site root:
 *   wp eval-file wp-content/plugins/datafeedr-comparison-sets/tests/security/shortcode-context.php 2>/dev/null | grep RESULT
 *
 * Expect every line to end in "ok". No API calls are made (bot user agent) and no comparison set rows are written.
 * A scratch theme directory with a dfrcs-templates/ folder is created in the system temp dir and removed on exit.
 */

defined( 'ABSPATH' ) || exit;

$tmp   = trailingslashit( get_temp_dir() ) . 'dfrcs-sec-' . wp_generate_password( 8, false );
$theme = $tmp . '/theme';
wp_mkdir_p( $theme . '/dfrcs-templates' );
file_put_contents( $tmp . '/target.php', '<?php echo "DFRCS_TRAVERSAL_INCLUDED";' );
file_put_contents( $theme . '/dfrcs-templates/my_Custom-ctx.php', '<?php echo "DFRCS_CUSTOM_TEMPLATE";' );
file_put_contents( $theme . '/dfrcs-templates/wc_single_product_page.php', '<?php echo "DFRCS_WC_TEMPLATE";' );
register_shutdown_function( function () use ( $tmp ) {
	foreach ( [ '/theme/dfrcs-templates/my_Custom-ctx.php', '/theme/dfrcs-templates/wc_single_product_page.php', '/target.php' ] as $f ) { @unlink( $tmp . $f ); }
	@rmdir( $tmp . '/theme/dfrcs-templates' ); @rmdir( $tmp . '/theme' ); @rmdir( $tmp );
} );

add_filter( 'stylesheet_directory', function () use ( $theme ) { return $theme; } );
$_SERVER['HTTP_USER_AGENT'] = 'Googlebot'; // create() returns before any API query.

global $wpdb;
$table = $wpdb->prefix . DFRCS_TABLE;
$rows  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" );

function dfrcs_sec_render( $atts ) {
	$sc = '[dfrcs name="zz dfrcs security probe"';
	foreach ( $atts as $k => $v ) { $sc .= ' ' . $k . '="' . $v . '"'; }
	return do_shortcode( $sc . ']' );
}

function dfrcs_sec_has_attr( $html, $attr ) {
	$doc = new DOMDocument();
	libxml_use_internal_errors( true );
	$doc->loadHTML( '<html><body>' . $html . '</body></html>' );
	libxml_clear_errors();
	foreach ( $doc->getElementsByTagName( '*' ) as $el ) { if ( $el->hasAttribute( $attr ) ) { return true; } }
	return false;
}

function dfrcs_sec_result( $label, $pass ) { echo 'RESULT ' . $label . ' ' . ( $pass ? 'ok' : 'FAIL' ) . "\n"; }

// CS-01: traversal must not include files outside dfrcs-templates/ (admin, so display() renders the template).
wp_set_current_user( get_users( [ 'role' => 'administrator', 'number' => 1 ] )[0]->ID );
foreach ( [ '../../target', '..\\..\\target', './../../target', 'x/../../../target' ] as $ctx ) {
	$out = dfrcs_sec_render( [ 'display_method' => 'php', 'context' => $ctx ] );
	dfrcs_sec_result( 'traversal context=' . $ctx, false === strpos( $out, 'DFRCS_TRAVERSAL_INCLUDED' ) );
}

// Backward compatibility: valid contexts still find the theme template of the same name (case preserved).
$out = dfrcs_sec_render( [ 'display_method' => 'php', 'context' => 'my_Custom-ctx' ] );
dfrcs_sec_result( 'custom context template still used', false !== strpos( $out, 'DFRCS_CUSTOM_TEMPLATE' ) );
$out = do_shortcode( '[dfrcs name="zz dfrcs security probe" display_method="php" context="wc_single_product_page"]' );
dfrcs_sec_result( 'wc_single_product_page template still used', false !== strpos( $out, 'DFRCS_WC_TEMPLATE' ) );

// The dfrcs_context filter is code, so it is trusted, but a traversal value from it is still refused.
add_filter( 'dfrcs_context', $f = function () { return '../../target'; } );
$out = dfrcs_sec_render( [ 'display_method' => 'php' ] );
dfrcs_sec_result( 'traversal via dfrcs_context filter', false === strpos( $out, 'DFRCS_TRAVERSAL_INCLUDED' ) );
remove_filter( 'dfrcs_context', $f );

// CS-02: attribute breakout, rendered for a logged-out visitor with the default display method.
wp_set_current_user( 0 );
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';
$out = dfrcs_sec_render( [ 'context' => "x' onmouseover='alert(1)' data-x='" ] );
dfrcs_sec_result( 'context attribute breakout', ! dfrcs_sec_has_attr( $out, 'onmouseover' ) && false !== strpos( $out, 'dfrcs_default' ) );

dfrcs_sec_result( 'no comparison set rows written', (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" ) === $rows );
