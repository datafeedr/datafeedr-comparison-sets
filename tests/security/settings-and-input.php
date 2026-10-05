<?php
/**
 * Security regression: settings, request input and stored data (audit CS-06, CS-07, CS-10, CS-11, CS-13).
 *
 * Run from the site root:
 *   wp eval-file wp-content/plugins/datafeedr-comparison-sets/tests/security/settings-and-input.php 2>/dev/null | grep RESULT
 *
 * Expect every line to end in "ok". No API calls are made and no settings are saved. A temporary comparison set row
 * is inserted for the stored-data test and deleted again ("no comparison set rows left behind").
 */

defined( 'ABSPATH' ) || exit;

function dfrcs_sec_result( $label, $pass ) { echo 'RESULT ' . $label . ' ' . ( $pass ? 'ok' : 'FAIL' ) . "\n"; }

global $wpdb;
$table = $wpdb->prefix . DFRCS_TABLE;
$rows  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" );

// Turns a saved option back into what the settings form would post.
function dfrcs_sec_option_to_form( array $options ): array {
	$form = $options;
	foreach ( [ 'debug_fields', 'exclude_duplicate_fields', 'barcode_fields', 'brand_name_stopwords', 'mandatory_keywords', 'product_name_stopwords' ] as $k ) {
		$form[ $k ] = implode( ', ', (array) $options[ $k ] );
	}
	return $form;
}

// CS-07: today's saved settings (and the defaults) validate to themselves, so saving the settings page changes nothing.
$saved = get_option( 'dfrcs_options' );
foreach ( [ 'saved settings' => $saved, 'default settings' => dfrcs_default_options() ] as $label => $options ) {
	$options = wp_parse_args( $options, dfrcs_default_options() );
	$after   = dfrcs_options_validate( dfrcs_sec_option_to_form( $options ) );
	$diff    = [];
	foreach ( $after as $k => $v ) {
		if ( $v != $options[ $k ] ) { $diff[] = $k; }
	}
	dfrcs_sec_result( $label . ' round-trip unchanged' . ( $diff ? ' (' . implode( ', ', $diff ) . ')' : '' ), empty( $diff ) );
}

// CS-06 / CS-07: hostile settings.
$evil = dfrcs_sec_option_to_form( wp_parse_args( $saved, dfrcs_default_options() ) );
$evil = array_merge( $evil, [
	'integrations'       => [ '../../../../wp-config', 'woocommerce', 'nope' ],
	'title'              => 'Compare <script>alert(1)</script>{num_products}',
	'link_text'          => '<span class="icon"></span> View <img src=x onerror=alert(1)>',
	'no_results_message' => 'None <strong>yet</strong><script>alert(1)</script>',
	'loading_text'       => 'Loading"; } body { display: none } .x { content: "<x>\\',
	'min_viewing_cap'    => 'edit_posts"><script>',
	'debug_fields'       => 'name, url, <b>x</b>, a"b',
	'keyword_accuracy'   => 'abc',
	'used_label'         => [ 'array' ],
	'amazon_disclaimer_message' => 'Prices <em>may</em> change <a href="javascript:alert(1)" onclick="x">info</a>',
] );
$clean = dfrcs_options_validate( $evil );
dfrcs_sec_result( 'integrations allow-list', $clean['integrations'] === [ 'woocommerce' ] );
dfrcs_sec_result( 'title tags stripped', false === strpos( $clean['title'], '<' ) && false !== strpos( $clean['title'], '{num_products}' ) );
dfrcs_sec_result( 'link_text keeps safe HTML, drops onerror', false !== strpos( $clean['link_text'], '<span class="icon">' ) && false === stripos( $clean['link_text'], 'onerror' ) );
dfrcs_sec_result( 'no_results_message keeps <strong>, drops <script>', false !== strpos( $clean['no_results_message'], '<strong>' ) && false === stripos( $clean['no_results_message'], '<script' ) );
dfrcs_sec_result( 'loading_text has no CSS metacharacters', ! preg_match( '/["{}<>\\\\]/', $clean['loading_text'] ) );
dfrcs_sec_result( 'min_viewing_cap rejects markup', '' === $clean['min_viewing_cap'] );
dfrcs_sec_result( 'debug_fields only field names', array_values( $clean['debug_fields'] ) === [ 'name', 'url' ] );
dfrcs_sec_result( 'keyword_accuracy falls back to default', $clean['keyword_accuracy'] == dfrcs_default_options( 'keyword_accuracy' ) );
dfrcs_sec_result( 'non-string used_label falls back to default', $clean['used_label'] === dfrcs_default_options( 'used_label' ) );
dfrcs_sec_result( 'amazon_disclaimer_message drops link attributes', false !== strpos( $clean['amazon_disclaimer_message'], '<em>may</em>' ) && false === stripos( $clean['amazon_disclaimer_message'], 'javascript' ) );
dfrcs_sec_result( 'validate survives non-array input', is_array( dfrcs_options_validate( 'x' ) ) );

// CS-07: values saved before this fix are escaped at output.
$old_saved = function ( $value, $options, $key ) {
	$raw = [ 'no_results_message' => 'None<script>alert(1)</script>', 'loading_text' => 'x"; } body { display:none } .y { content: "', 'integrations' => [ '../tests/security/does-not-exist' ] ];
	return $raw[ $key ] ?? $value;
};
add_filter( 'dfrcs_get_option', $old_saved, 10, 3 );
dfrcs_sec_result( 'no_results_message output escaped', false === stripos( dfrcs_no_results_message(), '<script' ) );
dfrcs_enqueue_scripts();
$css = implode( '', (array) wp_styles()->get_data( 'dfrcs_compsets_style', 'after' ) );
dfrcs_sec_result( 'loading_text CSS output escaped', 1 === preg_match( '/^\.dfrcs_loading:after \{ content: "[^"{}<>\\\\]*"; \}$/', $css ) );
dfrcs_include_integration_files(); // The original code fatals here (require_once of a missing file), so no RESULT line would follow.
dfrcs_sec_result( 'integration include ignores unknown values', true );
remove_filter( 'dfrcs_get_option', $old_saved, 10 );

global $compset;
$compset = new stdClass();
$compset->args = [ 'link_text' => 'Buy <img src=x onerror=alert(1)>' ];
dfrcs_sec_result( 'link_text output escaped', false === stripos( dfrcs_link_text( [ '_id' => 1 ] ), 'onerror' ) );

// CS-11: request helpers.
$_REQUEST = [ 'hash' => [ 'x' ], 'pid' => [ '1' ], 'status' => 'x' ];
dfrcs_sec_result( 'array hash/pid rejected', '' === dfrcs_request_hash() && '' === dfrcs_request_product_id() );
$_REQUEST = [ 'hash' => '#hash_' . str_repeat( 'a', 32 ), 'pid' => '8216057348792880878', 'status' => [ 'auto' => 'true', 'added' => 'false', 'removed' => '1' ] ];
dfrcs_sec_result( 'valid hash/pid accepted', str_repeat( 'a', 32 ) === dfrcs_request_hash() && '8216057348792880878' === dfrcs_request_product_id() );
$st = dfrcs_request_product_status();
dfrcs_sec_result( 'status flags', true === $st['auto'] && false === $st['added'] && true === $st['removed'] && false === $st['excluded'] );
$_REQUEST = [ 'pid' => 'B0FHKTNR6T' ];
dfrcs_sec_result( 'ASIN pid accepted', 'B0FHKTNR6T' === dfrcs_request_product_id() );
$_REQUEST = [ 'pid' => '1 OR 1=1' ];
dfrcs_sec_result( 'pid with spaces rejected', '' === dfrcs_request_product_id() );
$q = dfrcs_sanitize_query( [ [ 'field' => 'name', 'operator' => 'contain', 'value' => 'tent ' ], [ 'field' => [ 'x' ] ], 'x', [ 'field' => 'any', 'value' => '<b>x</b>', 'value2' => [ 1 ] ] ] );
dfrcs_sec_result( 'query sanitizer', $q === [ 0 => [ 'field' => 'name', 'operator' => 'contain', 'value' => 'tent ' ], 3 => [ 'field' => 'any', 'value' => 'x' ] ] );
$_REQUEST = [];

// CS-13: filters attribute.
$src = new Dfrcs_Source( [ 'name' => 'x' ] );
$src->build( [ 'name' => 'x', 'filters' => 'currency=USD&finalprice_min=30&finalprice_max=$1,000.50&amazon_locale[]=x&merchant_id=12 OR 1&source_id=3|4&onsale=1&image=0' ] );
ksort( $src->filters );
dfrcs_sec_result( 'filters keep valid values, drop the rest', $src->filters === [ 'currency' => 'USD', 'finalprice_max' => '$1,000.50', 'finalprice_min' => '30', 'image' => '0', 'onsale' => '1', 'source_id' => '3|4' ] );

// Hash stability: every cached set's original source still maps to the same row, so manual add/remove curation stays attached.
$checked = 0; $moved = 0;
foreach ( $wpdb->get_results( "SELECT hash, log FROM $table", ARRAY_A ) as $r ) {
	$log = unserialize( $r['log'], [ 'allowed_classes' => false ] );
	if ( ! isset( $log['original_source'] ) || ! is_array( $log['original_source'] ) ) { continue; }
	$checked++;
	if ( ( new Dfrcs_Source( $log['original_source'] ) )->hash !== $r['hash'] ) { $moved++; }
}
dfrcs_sec_result( "hash stability: $checked cached sets, $moved changed", $checked > 0 && 0 === $moved );

// CS-10: stored data never turns into objects.
$_SERVER['HTTP_USER_AGENT'] = 'Googlebot';
$source = [ 'name' => 'zz dfrcs unserialize probe ' . wp_generate_password( 8, false ) ];
$hash   = ( new Dfrcs_Source( $source ) )->hash;
$obj    = new ArrayObject( [ 1 ] );
$wpdb->insert( $table, [ 'hash' => $hash, 'products' => serialize( [] ), 'log' => serialize( [ 'x' => $obj ] ), 'removed' => serialize( $obj ), 'added' => serialize( $obj ), 'last_query' => serialize( $obj ), 'num_requests' => 0, 'created' => current_time( 'mysql' ), 'updated' => current_time( 'mysql' ) ] );
$c = new Dfrcs( $source );
dfrcs_sec_result( 'stored objects are not instantiated', ! ( $c->added instanceof ArrayObject ) && ! ( $c->removed instanceof ArrayObject ) && ! ( ( $c->log['x'] ?? null ) instanceof ArrayObject ) );
$wpdb->delete( $table, [ 'hash' => $hash ] );
dfrcs_sec_result( 'no comparison set rows left behind', (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" ) === $rows );
