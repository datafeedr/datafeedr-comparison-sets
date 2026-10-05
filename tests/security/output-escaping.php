<?php
/**
 * Security regression: escaping of merchant-controlled product data (audit CS-02 wrapper attributes, CS-03 front end, CS-04 admin).
 *
 * Run from the site root:
 *   wp eval-file wp-content/plugins/datafeedr-comparison-sets/tests/security/output-escaping.php 2>/dev/null | grep RESULT
 *
 * Expect every line to end in "ok". No API calls are made. A temporary comparison set row is inserted for the
 * admin search results test and deleted again ("no comparison set rows left behind").
 * The "live data" lines check that every product cached on this site keeps the same URLs after escaping.
 */

defined( 'ABSPATH' ) || exit;

global $wpdb, $compset, $dfrcs_product;
$table = $wpdb->prefix . DFRCS_TABLE;
$rows  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" );

function dfrcs_sec_result( $label, $pass ) { echo 'RESULT ' . $label . ' ' . ( $pass ? 'ok' : 'FAIL' ) . "\n"; }

// Returns a list of problems found in $html: event handlers (other than the logo's own onerror), injected elements, javascript: URLs.
function dfrcs_sec_problems( $html ) {
	$doc = new DOMDocument();
	libxml_use_internal_errors( true );
	$doc->loadHTML( '<html><body>' . $html . '</body></html>' );
	libxml_clear_errors();
	$problems = [];
	foreach ( $doc->getElementsByTagName( '*' ) as $el ) {
		if ( in_array( $el->nodeName, [ 'svg', 'script', 'iframe', 'b' ], true ) ) {
			$problems[] = 'element ' . $el->nodeName;
		}
		foreach ( $el->attributes as $attr ) {
			$name = strtolower( $attr->name );
			if ( 0 === strpos( $name, 'on' ) && ! ( 'onerror' === $name && false !== strpos( $attr->value, 'dfrcs_missing_logo' ) ) ) {
				$problems[] = 'attribute ' . $name;
			}
			if ( in_array( $name, [ 'href', 'src' ], true ) && preg_match( '/^\s*javascript:/i', $attr->value ) ) {
				$problems[] = 'javascript: in ' . $name;
			}
			if ( 'x' === $name ) {
				$problems[] = 'attribute breakout';
			}
		}
	}
	return $problems;
}

function dfrcs_sec_check( $label, $html ) {
	$p = dfrcs_sec_problems( $html );
	dfrcs_sec_result( $label . ( $p ? ' (' . implode( ', ', $p ) . ')' : '' ), empty( $p ) );
}

$evil = [
	'_id'         => '123" x="1',
	'name'        => 'Name <svg onload=alert(1)>',
	'brand'       => 'Brand <b onmouseover=alert(1)>b</b>',
	'merchant'    => 'Merchant <svg onload=alert(1)> \' x=\'1',
	'merchant_id' => "55' x='1",
	'source'      => 'Network <script>alert(1)</script>',
	'source_id'   => 1,
	'image'       => 'https://img.example.com/a.jpg" x="1" onerror="alert(1)',
	'url'         => 'javascript:alert(1)',
	'price'       => 1000,
	'finalprice'  => 1000,
	'currency'    => 'USD',
	'_display'    => 1,
];
$hostile_link = function () { return 'javascript:alert(document.domain)'; };
$quote_link   = function () { return 'https://shop.example.com/p?a=1&b=2" x="1'; };

// CS-03: front-end helpers, as a logged-out visitor.
wp_set_current_user( 0 );
dfrcs_sec_check( 'dfrcs_image', dfrcs_image( $evil ) );
dfrcs_sec_check( 'dfrcs_logo', dfrcs_logo( $evil ) );
dfrcs_sec_result( 'dfrcs_logo keeps logo URL', false !== strpos( dfrcs_logo( [ 'merchant' => 'A & B', 'merchant_id' => 12345 ] ), "src='https://images.datafeedr.com/m/12345.jpg'" ) );
add_filter( 'dfrcs_link', $hostile_link );
dfrcs_sec_result( 'dfrcs_url drops javascript:', false === stripos( dfrcs_url( $evil ), 'javascript' ) );
remove_filter( 'dfrcs_link', $hostile_link );
add_filter( 'dfrcs_link', $quote_link );
dfrcs_sec_result( 'dfrcs_url drops quotes, keeps raw &', false === strpos( dfrcs_url( $evil ), '"' ) && false !== strpos( dfrcs_url( $evil ), '?a=1&b=2' ) );
remove_filter( 'dfrcs_link', $quote_link );
dfrcs_sec_check( 'dfrcs_row_class', '<li class="' . dfrcs_row_class( $evil ) . '"></li>' );

// CS-03: the shipped template with a hostile product (logged out, so no admin actions/debug).
$_SERVER['HTTP_USER_AGENT'] = 'Googlebot'; // No API calls.
$compset = new Dfrcs( [ 'name' => 'zz dfrcs escaping probe', 'context' => 'escaping_probe' ] );
$compset->products     = [ 'id_123' => $evil ];
$compset->num_products = 99;
add_filter( 'dfrcs_link', $hostile_link );
ob_start();
include DFRCS_PATH . 'templates/default.php';
$template = ob_get_clean();
remove_filter( 'dfrcs_link', $hostile_link );
dfrcs_sec_check( 'template default.php', $template );

// CS-02: the wrapper with a hostile dfrcs_class filter value.
$bad_class = function () { return "dfrcs_x' x='1' onmouseover='alert(1)"; };
add_filter( 'dfrcs_class', $bad_class );
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';
dfrcs_sec_check( 'wrapper with hostile dfrcs_class', do_shortcode( '[dfrcs name="zz dfrcs escaping probe"]' ) );
remove_filter( 'dfrcs_class', $bad_class );
dfrcs_sec_result( 'wrapper keeps normal classes', false !== strpos( do_shortcode( '[dfrcs name="zz dfrcs escaping probe"]' ), "class='dfrcs_inner dfrcs_ajax dfrcs_shortcode'" ) );

// CS-04: admin views.
wp_set_current_user( get_users( [ 'role' => 'administrator', 'number' => 1 ] )[0]->ID );
dfrcs_sec_check( 'dfrcs_product_debug', dfrcs_product_debug( [ 'image' => "https://img.example.com/a.jpg' x='1" ] + $evil ) );
dfrcs_sec_check( 'dfrcs_product_actions', dfrcs_product_actions( $evil + [ '_auto' => 1 ] ) );
$hash = md5( 'dfrcs-security-test-' . wp_generate_password( 12, false ) );
$wpdb->insert( $table, [ 'hash' => $hash, 'products' => serialize( [] ), 'log' => serialize( [] ), 'removed' => serialize( [] ), 'added' => serialize( [] ), 'last_query' => '', 'num_requests' => 0 ] );
dfrcs_sec_check( 'dfrcs_display_search_results', dfrcs_display_search_results( [ $evil ], $hash ) );
$wpdb->delete( $table, [ 'hash' => $hash ] );
dfrcs_sec_result( 'no comparison set rows left behind', (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" ) === $rows );

// Backward compatibility: URLs of every product cached on this site come through unchanged.
$checked = 0; $changed = [];
foreach ( $wpdb->get_col( "SELECT products FROM $table" ) as $serialized ) {
	foreach ( (array) unserialize( $serialized, [ 'allowed_classes' => false ] ) as $p ) {
		if ( ! is_array( $p ) || empty( $p['_id'] ) ) { continue; }
		$checked++;
		$raw = dfrapi_url( $p );
		if ( dfrcs_url( $p ) !== $raw || html_entity_decode( esc_url( dfrcs_url( $p ) ) ) !== $raw ) { $changed[] = 'url ' . $p['_id']; }
		if ( ! empty( $p['image'] ) && html_entity_decode( esc_url( trim( $p['image'] ) ) ) !== trim( $p['image'] ) ) { $changed[] = 'image ' . $p['_id']; }
	}
}
dfrcs_sec_result( "live data: $checked cached products, URLs unchanged" . ( $changed ? ' (' . implode( ', ', $changed ) . ')' : '' ), $checked > 0 && empty( $changed ) );
