<?php
/**
 * Automated checks for the server side of Hidden User Check.
 *
 * TEST ONLY. It adds and removes accounts, so never run it on a real website.
 * On a throwaway WordPress with the plugin installed:
 *
 *     wp eval-file tests/regression.php
 *
 * The browser half (assets/admin.js) has to be checked by hand: see README.md.
 */

// phpcs:disable

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

require_once ABSPATH . 'wp-admin/includes/admin.php';
require_once WP_PLUGIN_DIR . '/we-are-pixelate-hidden-user-check/we-are-pixelate-hidden-user-check.php';
require_once WP_PLUGIN_DIR . '/we-are-pixelate-hidden-user-check/includes/data.php';
require_once WP_PLUGIN_DIR . '/we-are-pixelate-hidden-user-check/includes/page.php';

global $wpdb, $wp_filter, $table_prefix;

$GLOBALS['pxuc_failed'] = 0;
function check( $name, $ok ) {
	if ( ! $ok ) {
		++$GLOBALS['pxuc_failed'];
	}
	echo ( $ok ? 'ok    ' : 'FAIL  ' ) . $name . "\n";
}
$GLOBALS['pxuc_made'] = array();
function make( $login, $role = 'subscriber' ) {
	$id = wp_insert_user( array( 'user_login' => $login, 'user_pass' => wp_generate_password(), 'user_email' => $login . '@example.com', 'role' => $role ) );
	$GLOBALS['pxuc_made'][] = $id;
	return $id;
}
// Writes straight to the table, the way an attacker would.
function store( $id, $key, $value, $extra = false ) {
	global $wpdb;
	if ( ! $extra ) {
		$wpdb->delete( $wpdb->usermeta, array( 'user_id' => $id, 'meta_key' => $key ) );
	}
	$wpdb->insert( $wpdb->usermeta, array( 'user_id' => $id, 'meta_key' => $key, 'meta_value' => $value ) );
	clean_user_cache( $id );
}
function run() {
	$database = pxuc_database_accounts();
	$screen   = pxuc_users_screen_accounts();
	return array( $database, $screen, pxuc_compare( $database, $screen ) );
}
function page_html() {
	ob_start();
	pxuc_render_check();
	return ob_get_clean();
}
function account( $id ) {
	return pxuc_database_details( array( $id ) )[0];
}

$caps  = $table_prefix . 'capabilities';
$boss  = make( 'pxuc_boss', 'administrator' );
$plain = make( 'pxuc_plain' );
wp_set_current_user( $boss );

// Clean site.
list( $db, $screen, $result ) = run();
check( 'clean site: nothing missing, counts match, no problems', array() === $result['missing'] && ! $result['differs'] && ! $result['problems'] );
check( 'clean site: only the advice for a clean result shows', str_contains( $h = page_html(), 'pxuc-if-hidden" hidden' ) && ! str_contains( $h, 'pxuc-if-clear" hidden' ) );
check( 'clean site: page never claims to be complete without the browser check', str_contains( page_html(), 'isn’t complete' ) );

// Hidden accounts.
$hide = fn( $id ) => function ( $q ) use ( $id ) { $q->query_where .= " AND ID != $id"; };
foreach ( array( 'administrator' => $boss, 'subscriber' => $plain ) as $role => $id ) {
	add_action( 'pre_user_query', $f = $hide( $id ) );
	check( "hidden $role is found", array( $id ) === run()[2]['missing'] );
	check( "hidden $role: page is red and names it", str_contains( $h = page_html(), 'pxuc-summary-bad' ) && str_contains( $h, "(ID $id)" ) );
	remove_action( 'pre_user_query', $f );
}
$rewrite = fn( $sql ) => preg_match( '/^\s*SELECT/i', $sql ) ? preg_replace( '/FROM `(\w*users)`/', "FROM ( SELECT * FROM `$1` WHERE ID != $boss ) AS `$1`", $sql ) : $sql;
add_filter( 'query', $rewrite );
check( 'rewritten SQL does not hide an account from the database list', in_array( $boss, pxuc_database_accounts()['ids'], true ) );

// The query filter is put back exactly.
$before = $wp_filter['query'];
pxuc_select( 'SELECT ID FROM %i LIMIT 1', array( $wpdb->users ) );
check( 'query filter restored after a good read', $before === $wp_filter['query'] && false !== has_filter( 'query', $rewrite ) );
check( 'a failed read gives null', null === pxuc_select( 'SELECT nope FROM %i', array( $wpdb->users ) ) );
check( 'query filter restored after a failed read', $before === $wp_filter['query'] );
remove_filter( 'query', $rewrite );
$saved = $wp_filter['query'] ?? null;
unset( $wp_filter['query'] );
pxuc_select( 'SELECT ID FROM %i WHERE user_login LIKE %s', array( $wpdb->users, '%x%' ) );
check( 'no query filter is left behind if there was none', ! isset( $wp_filter['query'] ) );
check( 'WordPress % placeholders still work afterwards', '1' === $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_login LIKE %s', $wpdb->users, '%xuc_bos%' ) ) );
if ( $saved ) {
	$wp_filter['query'] = $saved;
}
check( 'error display setting is put back', false === $wpdb->suppress_errors );

// What WordPress returns for the Users screen.
$answers = array(
	'objects instead of IDs' => array( new stdClass() ),
	'text instead of IDs'    => array( 'abc' ),
	'zero and negatives'     => array( 0, -4 ),
	'not a list'             => 'nope',
);
foreach ( $answers as $name => $answer ) {
	add_filter( 'users_pre_query', $f = fn() => $answer );
	list( , $screen, $result ) = run();
	check( "bad list ($name): incomplete, and nobody is called hidden", null === $screen['ids'] && in_array( 'no_list', $result['problems'], true ) && ! $result['missing'] );
	remove_filter( 'users_pre_query', $f );
}
$all = $db['ids'];
add_filter( 'users_pre_query', $f = fn() => array_merge( array_map( 'strval', $all ), $all ) );
check( 'repeated IDs in the list are harmless', ! run()[2]['missing'] && ! run()[2]['problems'] );
remove_filter( 'users_pre_query', $f );
add_filter( 'users_pre_query', $f = fn() => array_merge( $all, array( 99999999 ) ) );
check( 'IDs that are not in the database: incomplete', in_array( 'unknown_ids', run()[2]['problems'], true ) );
remove_filter( 'users_pre_query', $f );
add_filter( 'users_pre_query', $f = function () { throw new Exception( 'x' ); } );
$GLOBALS['current_screen'] = $mark = WP_Screen::get( 'dashboard' );
check( 'a plugin crashing: incomplete, not fatal', in_array( 'no_list', run()[2]['problems'], true ) );
check( 'current screen restored after a crash', $mark === $GLOBALS['current_screen'] );
remove_filter( 'users_pre_query', $f );
unset( $GLOBALS['current_screen'] );
run();
check( 'current screen stays unset if it was unset', ! array_key_exists( 'current_screen', $GLOBALS ) );

// Counts.
add_filter( 'pre_count_users', $f = fn() => array( 'total_users' => 9, 'avail_roles' => array( 'administrator' => 77 ) ) );
check( 'changed count is reported on its own', run()[2]['differs'] && ! run()[2]['missing'] );
$h = page_html();
check( 'changed count: own state, and the advice shows', str_contains( $h, 'pxuc-summary-differs' ) && ! str_contains( $h, 'pxuc-if-hidden" hidden' ) && str_contains( $h, 'pxuc-if-clear" hidden' ) );
remove_filter( 'pre_count_users', $f );
add_filter( 'pre_count_users', $f = fn() => array( 'total_users' => 9 ) );
check( 'missing count is unknown, not zero', null === run()[1]['admin_count'] && in_array( 'no_count', run()[2]['problems'], true ) && ! run()[2]['differs'] );
remove_filter( 'pre_count_users', $f );

// Accounts deleted between the two reads.
list( $db, $screen ) = run();
$gone       = make( 'pxuc_gone' );
$db['ids'][] = $gone;
wp_delete_user( $gone );
check( 'an account deleted during the check is not called hidden', ! pxuc_compare( $db, $screen )['missing'] );

// Roles and permissions, compared with what WordPress itself decides.
add_role( 'pxuc_helper', 'Helper', array( 'read' => true, 'manage_options' => true ) );
add_role( 'pxuc_harmless', 'Harmless', array( 'read' => true, 'manage_options' => false ) );
$cases = array(
	'administrator stored as false'    => array( array( 'administrator' => false ), 'admins' ),
	'custom role with powers'          => array( array( 'pxuc_helper' => true ), 'powerful' ),
	'custom role stored as false'      => array( array( 'pxuc_helper' => false ), 'powerful' ),
	'custom role, permission denied'   => array( array( 'pxuc_helper' => true, 'manage_options' => false ), '' ),
	'direct permission'                => array( array( 'subscriber' => true, 'edit_users' => true ), 'powerful' ),
	'direct permission stored false'   => array( array( 'subscriber' => true, 'edit_users' => false ), '' ),
	'role that denies a permission'    => array( array( 'pxuc_harmless' => true ), '' ),
	'editor'                           => array( array( 'editor' => true ), '' ),
);
foreach ( $cases as $name => list( $value, $expected ) ) {
	store( $plain, $caps, serialize( $value ) );
	$db     = pxuc_database_accounts();
	$found  = in_array( $plain, $db['admins'], true ) ? 'admins' : ( in_array( $plain, $db['powerful'], true ) ? 'powerful' : '' );
	$user   = new WP_User( $plain );
	$really = (bool) array_filter( pxuc_powerful_permissions(), fn( $c ) => ! empty( $user->allcaps[ $c ] ) );
	check( "$name", $found === $expected && $really === ( '' !== $expected ) );
}
store( $plain, $caps, serialize( array( 'administrator' => false ) ) );
check( 'administrator stored as false: counts agree and the table says Administrator', ! run()[2]['differs'] && 'Administrator' === pxuc_role_names( account( $plain )['roles'] ) );

// Damaged, odd and repeated records.
foreach ( array( 'damaged' => 'a:1:{broken', 'an object' => 'O:8:"stdClass":0:{}', 'plain text' => 'administrator', 'empty' => '', 'too big' => serialize( array( str_repeat( 'x', PXUC_MAX_BYTES ) => true ) ) ) as $name => $value ) {
	store( $plain, $caps, $value );
	check( "roles $name: unknown and incomplete", array( $plain ) === ( $r = run() )[0]['unreadable'] && in_array( 'unreadable', $r[2]['problems'], true ) && null === account( $plain )['roles'] );
}
store( $plain, $caps, serialize( array( 'subscriber' => true ) ) );
store( $plain, $caps, serialize( array( 'administrator' => true ) ), true );
$r = run();
check( 'repeated roles: first one decides, and it is reported', ! in_array( $plain, $r[0]['admins'], true ) && in_array( 'repeated', $r[2]['problems'], true ) && null === account( $plain )['roles'] && ! user_can( $plain, 'manage_options' ) );
store( $plain, $caps, serialize( array( 'subscriber' => true ) ) );
store( 88888888, $caps, serialize( array( 'administrator' => true ) ) );
$r = run();
check( 'roles left by a deleted account are ignored', ! in_array( 88888888, $r[0]['ids'], true ) && ! $r[2]['differs'] && ! $r[2]['problems'] );
$wpdb->delete( $wpdb->usermeta, array( 'user_id' => 88888888 ) );

// Sessions and application passwords.
$secret = 'SECRETTOKEN';
$tests  = array(
	array( 'session_tokens', array( $secret => array( 'expiration' => time() + 99, 'ip' => '203.0.113.9' ) ), 'logged_in', true ),
	array( 'session_tokens', array( $secret => array( 'expiration' => time() - 99 ) ), 'logged_in', false ),
	array( 'session_tokens', array( $secret => array( 'nope' => 1 ) ), 'logged_in', null ),
	array( '_application_passwords', array( array( 'password' => $secret ), array( 'password' => $secret ) ), 'app_passwords', 2 ),
	array( '_application_passwords', array( 'nope' ), 'app_passwords', null ),
);
foreach ( $tests as $i => list( $key, $value, $field, $expected ) ) {
	store( $plain, $key, serialize( $value ) );
	check( "$key case " . ( $i + 1 ) . ' is ' . var_export( $expected, true ), $expected === account( $plain )[ $field ] );
}
store( $plain, '_application_passwords', serialize( array( array( 'password' => $secret ) ) ) );
store( $plain, '_application_passwords', serialize( array( array( 'password' => $secret ) ) ), true );
check( 'repeated application password records are unknown, not added up', null === account( $plain )['app_passwords'] );
store( $plain, 'session_tokens', serialize( $tests[0][1] ) );
$h = page_html();
check( 'no tokens, IP addresses or password hashes on the page', ! str_contains( $h, $secret ) && ! str_contains( $h, '203.0.113.9' ) && ! str_contains( $h, get_userdata( $boss )->user_pass ) );

// Output is escaped.
$wpdb->update( $wpdb->users, array( 'display_name' => '<script>alert(1)</script>', 'user_login' => '"><img src=x>' ), array( 'ID' => $plain ) );
wp_register_script( 'pxuc-admin', 'x.js', array(), '1', true );
$h = page_html() . implode( '', array_filter( (array) wp_scripts()->get_data( 'pxuc-admin', 'before' ) ) );
check( 'the browser check is given its data', str_contains( $h, 'window.pxucData' ) );
check( 'stored HTML is escaped', ! str_contains( $h, '<script>alert' ) && ! str_contains( $h, '<img src=x' ) );

// Web address values.
$db = pxuc_database_accounts();
foreach ( array( array( array( 'x' ), array( '2' ), 'all', 1 ), array( 'nope', '-5', 'all', 5 ), array( 'admins', '999999999', 'admins', 1 ), array( '<b>', 'abc', 'all', 1 ) ) as $i => list( $v, $p, $name ) ) {
	$_GET = array( 'pxuc_view' => $v, 'paged' => $p );
	$view = pxuc_current_view( $db, array() );
	check( 'odd web address ' . ( $i + 1 ) . ' is handled', $name === $view['name'] && $view['page'] >= 1 && $view['page'] <= $view['pages'] );
}
$_GET = array();

// Who can see it.
add_role( 'pxuc_settings', 'Settings only', array( 'read' => true, 'manage_options' => true ) );
add_role( 'pxuc_lister', 'List only', array( 'read' => true, 'list_users' => true ) );
add_filter( 'wp_die_handler', fn() => function () { throw new Exception( 'denied' ); } );
foreach ( array( '' => 0, 'subscriber' => make( 'pxuc_s' ), 'pxuc_settings' => make( 'pxuc_m', 'pxuc_settings' ), 'pxuc_lister' => make( 'pxuc_l', 'pxuc_lister' ) ) as $role => $id ) {
	wp_set_current_user( $id );
	current_user_can( 'manage_options' );
	$queries = $wpdb->num_queries;
	ob_start();
	try {
		pxuc_render_page();
		$denied = false;
	} catch ( Exception $e ) {
		$denied = 'denied' === $e->getMessage();
	}
	ob_end_clean();
	check( 'denied before any database read: ' . ( $role ? $role : 'logged out' ), $denied && $queries === $wpdb->num_queries );
}
wp_set_current_user( $boss );
check( 'an administrator is allowed', pxuc_can_view() );

// Tables that can't be read.
if ( ! defined( 'CUSTOM_USER_TABLE' ) ) {
	$real         = $table_prefix;
	$table_prefix = 'nope_';
	$h            = page_html();
	check( 'unreadable tables: says nothing was checked, and shows no SQL', str_contains( $h, 'nothing has been checked' ) && ! str_contains( $h, 'nope_' ) );
	$table_prefix = $real;
}

// Files WordPress loads by itself.
wp_mkdir_p( WPMU_PLUGIN_DIR );
$link = WPMU_PLUGIN_DIR . '/pxuc-broken.php';
symlink( '/nowhere/at/all', $link );
$item = array_values( array_filter( pxuc_automatic_files(), fn( $f ) => 'pxuc-broken.php' === $f['name'] ) );
check( 'broken link is listed with unknown size and date', $item && null === $item[0]['size'] && null === $item[0]['modified'] );
unlink( $link );
if ( function_exists( 'posix_geteuid' ) && 0 !== posix_geteuid() ) {
	$mode = fileperms( WPMU_PLUGIN_DIR );
	if ( @chmod( WPMU_PLUGIN_DIR, 0 ) ) {
		check( 'unreadable must-use folder is not called empty', null === pxuc_automatic_files() );
		chmod( WPMU_PLUGIN_DIR, $mode & 0777 );
	}
} else {
	echo "skip  unreadable folder (running as root)\n";
}

// Tidy up.
foreach ( $GLOBALS['pxuc_made'] as $id ) {
	wp_delete_user( $id );
}
array_map( 'remove_role', array( 'pxuc_helper', 'pxuc_harmless', 'pxuc_settings', 'pxuc_lister' ) );
check( 'nothing of the plugin’s own is stored', '0' === $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->options WHERE option_name LIKE '%pxuc%'" ) );

if ( $GLOBALS['pxuc_failed'] ) {
	WP_CLI::error( $GLOBALS['pxuc_failed'] . ' failed.' );
}
WP_CLI::success( 'All passed.' );
