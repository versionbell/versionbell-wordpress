<?php
/**
 * Unit checks of the plugin's pure parts, run with the plain PHP CLI (7.4 and 8.4, see lint.sh): a few WordPress
 * functions are stubbed, the plugin file is loaded, and the inventory, the parsers and the HTTP client are exercised.
 * The end-to-end test (e2e.py) covers the rest inside a real WordPress.
 *
 *   php tests/unit.php
 *
 * @package VersionBell_Reporter
 */

// phpcs:ignoreFile -- test harness with WordPress stubs.

error_reporting( E_ALL );
set_error_handler(
	function ( $no, $str, $file, $line ) {
		throw new ErrorException( $str, 0, $no, $file, $line );
	}
);

$tmp = sys_get_temp_dir() . '/versionbell-unit-' . getmypid();
@mkdir( $tmp . '/wp-includes', 0777, true );
@mkdir( $tmp . '/wp-content/themes/child', 0777, true );
@mkdir( $tmp . '/wp-content/themes/parent', 0777, true );
@mkdir( $tmp . '/wp-content/themes/not-a-theme', 0777, true );
@mkdir( $tmp . '/wp-content/themes/old', 0777, true );
// A directory for the templates of pages (page-folder); a template of its own, one further down and a name that begins otherwise.
@mkdir( $tmp . '/wp-content/themes/parent/page-secret-name', 0777, true );
@mkdir( $tmp . '/wp-content/themes/old/templates/page-wide', 0777, true );
@mkdir( $tmp . '/wp-content/themes/old/pages', 0777, true );
file_put_contents( $tmp . '/wp-content/themes/old/page-about.php', "<?php\n" );
@mkdir( $tmp . '/wp-content/mu-plugins/sso', 0777, true );
@mkdir( $tmp . '/wp-content/mu-plugins/system', 0777, true );
file_put_contents( $tmp . '/wp-includes/version.php', "<?php\n\$wp_version = '6.7.1';\n\$wp_db_version = 58975;\n" );
file_put_contents( $tmp . '/wp-content/themes/child/style.css', "/*\nTheme Name: Child Theme\nTemplate: parent\nVersion: 1.0 (beta)\n*/\n" );
file_put_contents( $tmp . '/wp-content/themes/parent/style.css', "/*\nTheme Name: Parent Theme\nVersion: 2.3.4\n*/\n" );
file_put_contents( $tmp . '/wp-content/themes/not-a-theme/style.css', "/* just css */\nbody{}\n" );
file_put_contents( $tmp . '/wp-content/themes/old/style.css', "/*\nTheme Name: Old Theme\nVersion: 0.9\n*/\n" );
// Must-use plugins: files that WordPress loads by itself, directories that only a loader file loads.
file_put_contents( $tmp . '/wp-content/mu-plugins/akismet.php', "<?php\n/* Plugin Name: Akismet MU */\n" );
file_put_contents( $tmp . '/wp-content/mu-plugins/loader.php', "<?php\nrequire __DIR__ . '/sso/sso.php';\n" );
file_put_contents( $tmp . '/wp-content/mu-plugins/index.php', "<?php // Silence is golden.\n" );
file_put_contents( $tmp . '/wp-content/mu-plugins/notes.txt', "Plugin Name: Not PHP\n" );
file_put_contents( $tmp . '/wp-content/mu-plugins/sso/a.php', "<?php // no header\n" );
file_put_contents( $tmp . '/wp-content/mu-plugins/sso/sso.php', "<?php\n/**\n * Plugin Name: SSO\n * Version: 2.1\n */\n" );
file_put_contents( $tmp . '/wp-content/mu-plugins/system.php', "<?php\n/* Plugin Name: System Loader */\nrequire __DIR__ . '/system/main.php';\n" );
file_put_contents( $tmp . '/wp-content/mu-plugins/system/main.php', "<?php\n/*\nPlugin Name: System Plugin\nVersion: 4.1\n*/\n" );

define( 'ABSPATH', $tmp . '/' );
define( 'WPINC', 'wp-includes' );
define( 'WPMU_PLUGIN_DIR', $tmp . '/wp-content/mu-plugins' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'ARRAY_A', 'ARRAY_A' );

$GLOBALS['stub_options'] = array(
	'home'           => 'https://Example.com:443/blog/',
	'active_plugins' => array( 'akismet/akismet.php', 'multi/second.php' ),
	'stylesheet'     => 'child',
	'template'       => 'parent',
	'date_format'    => 'Y-m-d',
	'time_format'    => 'H:i',
);
$GLOBALS['stub_site_options'] = array();
$GLOBALS['stub_http']         = null;
$GLOBALS['stub_multisite']    = false;
$GLOBALS['stub_sites']        = array();
$GLOBALS['stub_tables']       = array();

// --- WordPress stubs -----------------------------------------------------------------------------------------------
function add_action() {}
function add_filter() {}
function register_activation_hook() {}
function register_deactivation_hook() {}
function is_admin() { return false; }
function is_multisite() { return $GLOBALS['stub_multisite']; }
function get_main_site_id() { return 1; }
function get_current_network_id() { return 1; }
function get_blog_option( $id, $name ) { return get_option( $name ); }
function get_sites( $args ) { return array_slice( $GLOBALS['stub_sites'], 0, $args['number'] ); }
function maybe_unserialize( $v ) { return is_string( $v ) && preg_match( '/^a:\d+:\{/', $v ) ? unserialize( $v ) : $v; }
function apply_filters( $tag, $value ) { return $value; }
function wp_normalize_path( $p ) { return str_replace( '\\', '/', $p ); }
function trailingslashit( $s ) { return rtrim( $s, '/\\' ) . '/'; }
function untrailingslashit( $s ) { return rtrim( $s, '/\\' ); }
function plugin_basename( $f ) { return basename( dirname( $f ) ) . '/' . basename( $f ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function get_option( $name, $default = false ) { return array_key_exists( $name, $GLOBALS['stub_options'] ) ? $GLOBALS['stub_options'][ $name ] : $default; }
function get_site_option( $name, $default = false ) { return array_key_exists( $name, $GLOBALS['stub_site_options'] ) ? $GLOBALS['stub_site_options'][ $name ] : $default; }
function update_site_option( $name, $value ) { $GLOBALS['stub_site_options'][ $name ] = $value; return true; }
$GLOBALS['stub_cron'] = array();
function wp_doing_cron() { return true; }
function wp_next_scheduled( $hook ) { return isset( $GLOBALS['stub_cron'][ $hook ] ) ? $GLOBALS['stub_cron'][ $hook ] : false; }
function wp_schedule_event( $at, $recurrence, $hook ) { $GLOBALS['stub_cron'][ $hook ] = $at; return true; }
function wp_schedule_single_event( $at, $hook ) { $GLOBALS['stub_cron'][ $hook ] = $at; return true; }
function wp_clear_scheduled_hook( $hook ) { unset( $GLOBALS['stub_cron'][ $hook ] ); return 1; }
function wp_rand( $min ) { return $min; }
function get_bloginfo() { return 'filtered'; }
function wp_json_encode( $data, $options = 0 ) { return json_encode( $data, $options ); }
function wp_strip_all_tags( $s ) { return trim( strip_tags( $s ) ); }
function wp_salt() { return 'unit-test-salt'; }
function __( $text ) { return $text; }
function _n( $single, $plural, $n ) { return 1 === (int) $n ? $single : $plural; }
function wp_date( $format, $ts ) { return gmdate( $format, $ts ); }
function human_time_diff( $a, $b ) { return abs( $b - $a ) . ' secs'; }
function wp_list_pluck( $list, $field ) { return array_map( function ( $x ) use ( $field ) { return $x[ $field ]; }, $list ); }
function get_plugins() {
	return array(
		'akismet/akismet.php' => array( 'Name' => 'Akismet Anti-spam', 'Version' => '5.3.5' ),
		'hello.php'           => array( 'Name' => 'Hello Dolly', 'Version' => '1.7.2' ),
		'multi/first.php'     => array( 'Name' => 'Multi Add-on', 'Version' => '9.9' ),
		'multi/multi.php'     => array( 'Name' => 'Multi', 'Version' => '1.0.0 build 7' ),
		'multi/second.php'    => array( 'Name' => 'Multi Second', 'Version' => '1.0.0' ),
		'Upper/Upper.php'     => array( 'Name' => "  Spaced\n Name ", 'Version' => '' ),
		'123/123.php'         => array( 'Name' => 'Numeric', 'Version' => '3' ),
	);
}
function get_file_data( $file, $headers ) {
	$data = file_get_contents( $file, false, null, 0, 8192 );
	$out  = array();
	foreach ( $headers as $k => $h ) {
		$out[ $k ] = preg_match( '/^(?:[ \t]*<\?php)?[ \t\/*#@]*' . preg_quote( $h, '/' ) . ':(.*)$/mi', $data, $m ) ? trim( preg_replace( '/\s*(?:\*\/|\?>).*/', '', $m[1] ) ) : '';
	}
	return $out;
}
class Stub_Theme {
	public $dir;
	public function __construct( $dir ) { $this->dir = $dir; }
	public function get_stylesheet_directory() { return $this->dir; }
}
function wp_get_themes() {
	$root = ABSPATH . 'wp-content/themes/';
	return array( 'parent' => new Stub_Theme( $root . 'parent' ), 'child' => new Stub_Theme( $root . 'child' ), 'not-a-theme' => new Stub_Theme( $root . 'not-a-theme' ), 'gone' => new Stub_Theme( $root . 'gone' ), 'old' => new Stub_Theme( $root . 'old' ) );
}
class Stub_WPDB {
	public $info    = '5.5.5-10.11.6-MariaDB-0+deb12u1';
	public $options = 'wp_options';
	public function db_server_info() { return $this->info; }
	public function prepare( $sql ) { return $sql; }
	public function query() { return 1; } // the send lock is always free
	public function get_var() { return '8.0.36-0ubuntu0.22.04.1'; }
	public function get_blog_prefix( $id ) { return 1 === (int) $id ? 'wp_' : 'wp_' . (int) $id . '_'; }
	public function get_results( $sql ) { // the rows of $GLOBALS['stub_tables'][<the table in FROM>]
		return preg_match( '/ FROM (\S+) /', $sql, $m ) && isset( $GLOBALS['stub_tables'][ $m[1] ] ) ? $GLOBALS['stub_tables'][ $m[1] ] : array();
	}
}
$GLOBALS['wpdb'] = new Stub_WPDB();
class WP_Error {
	public $message;
	public function __construct( $code, $message ) { $this->message = $message; }
	public function get_error_message() { return $this->message; }
}
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function wp_remote_post( $url, $args ) { // $GLOBALS['stub_http']: the answer, or a function that gives it for a URL
	$GLOBALS['stub_request']    = array( 'url' => $url, 'args' => $args );
	$GLOBALS['stub_requests'][] = $GLOBALS['stub_request'];
	return $GLOBALS['stub_http'] instanceof Closure ? $GLOBALS['stub_http']( $url ) : $GLOBALS['stub_http'];
}
function wp_remote_retrieve_response_code( $r ) { return $r['response']['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }
function wp_remote_retrieve_header( $r, $name ) { return isset( $r['headers'][ $name ] ) ? $r['headers'][ $name ] : ''; }
// The admin's side: user 7, whose rights are $GLOBALS['stub_can']. A redirect and wp_die() end the request: here they throw.
$GLOBALS['stub_can']        = true;
$GLOBALS['stub_transients'] = array();
$GLOBALS['stub_requests']   = array();
class Stub_Stop extends Exception {}
function current_user_can() { return $GLOBALS['stub_can']; }
function get_current_user_id() { return 7; }
function check_admin_referer( $action ) {
	if ( ! isset( $_REQUEST['_wpnonce'] ) || 'nonce of ' . $action !== $_REQUEST['_wpnonce'] ) {
		throw new Stub_Stop( 'expired link' );
	}
}
function wp_die() { throw new Stub_Stop( 'not allowed' ); }
function wp_redirect( $url ) { throw new Stub_Stop( 'to ' . $url ); }
function wp_safe_redirect( $url ) { throw new Stub_Stop( 'here ' . $url ); }
function wp_unslash( $v ) { return stripslashes( $v ); }
function home_url( $path ) { return untrailingslashit( get_option( 'home' ) ) . $path; }
function admin_url( $path ) { return home_url( '/wp-admin/' . $path ); }
function esc_html__( $text ) { return $text; }
function esc_html( $text ) { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $url ) { return esc_html( $url ); }
function wp_nonce_field( $action ) { echo '<input type="hidden" name="_wpnonce">'; }
function submit_button( $text ) { echo '<input type="submit" value="' . esc_html( $text ) . '">'; }
function set_site_transient( $name, $value, $seconds ) { $GLOBALS['stub_transients'][ $name ] = array( $value, $seconds ); return true; }
function get_site_transient( $name ) { return isset( $GLOBALS['stub_transients'][ $name ] ) ? $GLOBALS['stub_transients'][ $name ][0] : false; }
function delete_site_transient( $name ) { unset( $GLOBALS['stub_transients'][ $name ] ); return true; }

// --- the plugin ----------------------------------------------------------------------------------------------------
require __DIR__ . '/../versionbell-reporter/versionbell-reporter.php';
require __DIR__ . '/../versionbell-reporter/versionbell-reporter.php'; // a second copy must be a no-op

$failed = 0;
$passed = 0;
function check( $what, $got, $want ) {
	global $failed, $passed;
	if ( $got === $want ) {
		$passed++;
		return;
	}
	$failed++;
	fwrite( STDERR, "FAIL: $what\n  got:  " . var_export( $got, true ) . "\n  want: " . var_export( $want, true ) . "\n" );
}
function component( $body, $id ) {
	foreach ( $body['components'] as $c ) {
		if ( $c['externalId'] === $id ) {
			return $c;
		}
	}
	return null;
}

// Database server strings.
$db = VersionBell_Reporter_Inventory::parse_db( '5.5.5-10.11.6-MariaDB-0+deb12u1' );
check( 'MariaDB with the 5.5.5- prefix', array( $db['vendor'], $db['product'], $db['version'] ), array( 'mariadb', 'mariadb', '10.11.6' ) );
$db = VersionBell_Reporter_Inventory::parse_db( '11.4.2-MariaDB-ubu2404' );
check( 'MariaDB 11 without prefix', array( $db['name'], $db['version'] ), array( 'MariaDB', '11.4.2' ) );
$db = VersionBell_Reporter_Inventory::parse_db( '8.0.36-0ubuntu0.22.04.1' );
check( 'MySQL from Ubuntu', array( $db['vendor'], $db['product'], $db['version'] ), array( 'oracle', 'mysql', '8.0.36' ) );
$db = VersionBell_Reporter_Inventory::parse_db( '5.7.44-log' );
check( 'MySQL 5.7 -log', $db['version'], '5.7.44' );
check( 'TiDB is not MySQL', VersionBell_Reporter_Inventory::parse_db( '8.0.11-TiDB-v7.5.1' ), null );
check( 'garbage', VersionBell_Reporter_Inventory::parse_db( 'unknown' ), null );

// URLs, keys, names.
check( 'normalize: trailing slash and API path', VersionBell_Reporter::normalize_url( ' https://app.example.org/api/v1/inventory/ ' ), 'https://app.example.org' );
check( 'normalize: sub-path kept', VersionBell_Reporter::normalize_url( 'https://example.org/vb/' ), 'https://example.org/vb' );
check( 'url_error: ftp', VersionBell_Reporter::url_error( 'ftp://service.test' ), 'scheme' );
check( 'url_error: credentials', VersionBell_Reporter::url_error( 'https://u:p@service.test' ), 'credentials' );
check( 'url_error: query', VersionBell_Reporter::url_error( 'https://service.test/?a=1' ), 'query' );
check( 'url_error: no host', VersionBell_Reporter::url_error( 'service.test' ), 'invalid' );
check( 'url_error: ok', VersionBell_Reporter::url_error( 'http://mock:8080' ), '' );
check( 'placeholder', array( VersionBell_Reporter::is_placeholder_url( 'https://app.example.com' ), VersionBell_Reporter::is_placeholder_url( 'https://notexample.com' ) ), array( true, false ) );
check( 'hint', array( VersionBell_Reporter::hint( 'vb_abcdefghijklmnop' ), VersionBell_Reporter::hint( 'short' ) ), array( 'mnop', '' ) );
check( 'name token', VersionBell_Reporter::name_token(), 'versionbell' );
check( 'fit: ASCII', VersionBell_Reporter_Inventory::fit( str_repeat( 'a', 10 ), 4 ), 'aaaa' );
check( 'fit: emoji counts as 2', VersionBell_Reporter_Inventory::fit( 'ab' . "\u{1F600}" . 'c', 3 ), 'ab' );
check( 'fit: accents count as 1', VersionBell_Reporter_Inventory::fit( 'àèìòù', 3 ), 'àèì' );
check( 'project: host, path, default port dropped', VersionBell_Reporter_Inventory::project( 'https://Example.com:443/blog' ), 'example.com/blog' );
check( 'project: other port kept', VersionBell_Reporter_Inventory::project( 'http://localhost:8080' ), 'localhost:8080' );
check( 'php version', (bool) preg_match( '/^\d+\.\d+\.\d+$/', VersionBell_Reporter_Inventory::php_version() ), true );
check( 'core version from version.php, not the filtered one', VersionBell_Reporter_Inventory::core_version(), '6.7.1' );
check( 'retry-after seconds', VersionBell_Reporter_Client::retry_after( '120' ), 120 );
check( 'retry-after missing', VersionBell_Reporter_Client::retry_after( '' ), 900 );
$date = gmdate( 'D, d M Y H:i:s', time() + 600 ) . ' GMT';
check( 'retry-after date', abs( VersionBell_Reporter_Client::retry_after( $date ) - 600 ) <= 2, true );
check( 'user agent', (bool) preg_match( '#^versionbell-reporter/\d+\.\d+\.\d+; WordPress/6\.7\.1$#', VersionBell_Reporter_Client::user_agent() ), true );

// API key encryption.
$sealed = VersionBell_Reporter::seal( 'vb_secret_value_123' );
check( 'sealed is encrypted', 0 === strpos( $sealed, 'enc1:' ) && false === strpos( $sealed, 'secret' ), true );
check( 'unseal', VersionBell_Reporter::unseal( $sealed ), 'vb_secret_value_123' );
check( 'unseal tampered', VersionBell_Reporter::unseal( substr( $sealed, 0, -2 ) . 'AA' ), null );
check( 'unseal garbage', VersionBell_Reporter::unseal( 'nonsense' ), null );

// The inventory.
$body = VersionBell_Reporter_Inventory::build();
check( 'project', $body['project'], 'example.com/blog' );
check( 'source and prune', array( $body['source'], $body['prune'] ), array( 'wp-plugin', true ) );
$core = component( $body, 'example.com/blog/wp/site/core' );
check( 'core', array( $core['kind'], $core['version'], $core['keys'][0]['ecosystem'], $core['keys'][0]['package'], $core['tags'], $core['eol'] ), array( 'wordpress', '6.7.1', 'wordpress-core', 'wordpress', array( 'wordpress' ), array( 'product' => 'wordpress', 'cycle' => '6.7' ) ) );
check( 'location is the home URL', $core['location'], 'https://Example.com:443/blog' );
$p = component( $body, 'example.com/blog/wp/site/plugin/akismet' );
check( 'active plugin', array( $p['name'], $p['version'], $p['tags'], $p['keys'][0] ), array( 'Akismet Anti-spam', '5.3.5', array( 'wordpress', 'wp-plugin' ), array( 'kind' => 'wordpress', 'ecosystem' => 'wordpress-plugin', 'package' => 'akismet' ) ) );
$p = component( $body, 'example.com/blog/wp/site/plugin/hello' );
check( 'single-file plugin, inactive', array( $p['name'], $p['tags'] ), array( 'Hello Dolly', array( 'wordpress', 'wp-plugin', 'inactive' ) ) );
$p = component( $body, 'example.com/blog/wp/site/plugin/multi' );
check( 'directory with several plugin files: main file, active through another file', array( $p['name'], $p['version'], $p['tags'] ), array( 'Multi', '1.0.0', array( 'wordpress', 'wp-plugin' ) ) );
$p = component( $body, 'example.com/blog/wp/site/plugin/Upper' );
check( 'slug keeps its case in the id, lowercase in the key; no version', array( $p['name'], $p['version'], $p['keys'][0]['package'] ), array( 'Spaced Name', null, 'upper' ) );
check( 'numeric slug', component( $body, 'example.com/blog/wp/site/plugin/123' )['keys'][0]['package'], '123' );
$p = component( $body, 'example.com/blog/wp/site/mu-plugin/akismet' );
check( 'mu-plugin with its own path', array( $p['name'], $p['tags'], $p['version'] ), array( 'Akismet MU', array( 'wordpress', 'wp-plugin', 'mu-plugin' ), null ) );
$p = component( $body, 'example.com/blog/wp/site/mu-plugin/sso' );
check( 'mu-plugin in a sub-directory, by its first file with a header; never inactive', array( $p['name'], $p['version'], $p['tags'], $p['keys'][0]['package'] ), array( 'SSO', '2.1', array( 'wordpress', 'wp-plugin', 'mu-plugin' ), 'sso' ) );
$p = component( $body, 'example.com/blog/wp/site/mu-plugin/system' );
check( 'a loader and its directory share a slug: the directory, as in the collector', array( $p['name'], $p['version'] ), array( 'System Plugin', '4.1' ) );
check( 'files without a Plugin Name header are not mu-plugins', array( component( $body, 'example.com/blog/wp/site/mu-plugin/loader' ), component( $body, 'example.com/blog/wp/site/mu-plugin/index' ), component( $body, 'example.com/blog/wp/site/mu-plugin/notes' ) ), array( null, null, null ) );
$t = component( $body, 'example.com/blog/wp/site/theme/child' );
check( 'active child theme', array( $t['name'], $t['version'], $t['tags'], $t['keys'][0]['ecosystem'] ), array( 'Child Theme', '1.0', array( 'wordpress', 'wp-theme' ), 'wordpress-theme' ) );
check( 'parent of the active theme is active; a theme with a directory page-...', component( $body, 'example.com/blog/wp/site/theme/parent' )['tags'], array( 'wordpress', 'wp-theme', 'page-folder' ) );
check( 'inactive theme; none of its own directories is a page-...', component( $body, 'example.com/blog/wp/site/theme/old' )['tags'], array( 'wordpress', 'wp-theme', 'inactive' ) );
check( 'the name of the directory is not sent', strpos( json_encode( $body ), 'secret-name' ), false );
$folder = new ReflectionMethod( 'VersionBell_Reporter_Inventory', 'page_folder' );
if ( PHP_VERSION_ID < 80100 ) {
	$folder->setAccessible( true );
}
check( 'a theme whose directory cannot be listed', $folder->invoke( null, $tmp . '/wp-content/themes/closed' ), array( 'page-folder-unknown' ) );
check( 'no Theme Name header: not a theme', component( $body, 'example.com/blog/wp/site/theme/not-a-theme' ), null );
check( 'missing directory: skipped', component( $body, 'example.com/blog/wp/site/theme/gone' ), null );
$php = component( $body, 'example.com/blog/runtime/php' );
check( 'php', array( $php['name'], $php['kind'], $php['keys'], $php['tags'], $php['eol']['product'] ), array( 'PHP', 'product', array( array( 'kind' => 'product', 'vendor' => 'php', 'product' => 'php' ) ), array( 'runtime' ), 'php' ) );
$db = component( $body, 'example.com/blog/runtime/db' );
check( 'db', array( $db['name'], $db['version'], $db['keys'][0]['vendor'], $db['eol'] ), array( 'MariaDB', '10.11.6', 'mariadb', array( 'product' => 'mariadb', 'cycle' => '10.11' ) ) );
$GLOBALS['wpdb']->info = '';
check( 'db: SELECT VERSION() when the server info says nothing', component( VersionBell_Reporter_Inventory::build(), 'example.com/blog/runtime/db' )['version'], '8.0.36' );
check( 'component count', count( $body['components'] ), 14 );
$ids = array_map( function ( $c ) { return $c['externalId']; }, $body['components'] );
check( 'ids unique', count( array_unique( $ids ) ), count( $ids ) );

// A network: a plugin or theme is active when any site uses it, network-activated plugins included; with more sites
// than can be checked, nothing is tagged inactive.
$GLOBALS['stub_multisite'] = true;
$GLOBALS['stub_site_options']['active_sitewide_plugins'] = array( 'multi/second.php' => 1700000000 );
$GLOBALS['stub_sites']  = array( 1, 2 );
$GLOBALS['stub_tables'] = array(
	'wp_options'   => array(
		array( 'option_name' => 'active_plugins', 'option_value' => serialize( array( 'Upper/Upper.php' ) ) ),
		array( 'option_name' => 'stylesheet', 'option_value' => 'parent' ),
		array( 'option_name' => 'template', 'option_value' => 'parent' ),
	),
	'wp_2_options' => array(
		array( 'option_name' => 'active_plugins', 'option_value' => serialize( array( 'hello.php' ) ) ),
		array( 'option_name' => 'stylesheet', 'option_value' => 'old' ),
		array( 'option_name' => 'template', 'option_value' => 'old' ),
	),
);
$net  = VersionBell_Reporter_Inventory::build();
$tags = function ( $path ) use ( $net ) {
	$c = component( $net, 'example.com/blog/wp/site/' . $path );
	return $c ? in_array( 'inactive', $c['tags'], true ) : 'missing';
};
check( 'network: active on one site, on another, network-activated; themes of two sites', array( $tags( 'plugin/Upper' ), $tags( 'plugin/hello' ), $tags( 'plugin/multi' ), $tags( 'theme/parent' ), $tags( 'theme/old' ) ), array( false, false, false, false, false ) );
check( 'network: used by no site', array( $tags( 'plugin/akismet' ), $tags( 'plugin/123' ), $tags( 'theme/child' ), $tags( 'mu-plugin/sso' ) ), array( true, true, true, false ) );
$GLOBALS['stub_sites'] = range( 1, 1001 );
$net = VersionBell_Reporter_Inventory::build();
check( 'network with more sites than can be checked: nothing tagged inactive', count( array_filter( $net['components'], function ( $c ) { return in_array( 'inactive', $c['tags'], true ); } ) ), 0 );
$GLOBALS['stub_multisite']    = false;
$GLOBALS['stub_site_options'] = array();

// The HTTP client.
$GLOBALS['stub_http'] = array( 'response' => array( 'code' => 200 ), 'body' => '{"importId":"i","projectId":"p","status":"done","created":3}', 'headers' => array() );
$r = VersionBell_Reporter_Client::post( 'https://vb.example.org', 'vb_key', $body );
check( 'success', array( $r['ok'], $r['data']['created'] ), array( true, 3 ) );
$req = $GLOBALS['stub_request'];
check( 'request', array( $req['url'], $req['args']['headers']['Authorization'], $req['args']['timeout'], $req['args']['sslverify'], $req['args']['redirection'] ), array( 'https://vb.example.org/api/v1/inventory', 'Bearer vb_key', 20, true, 0 ) );
check( 'body is the inventory', json_decode( $req['args']['body'], true ), $body );
$GLOBALS['stub_http'] = array( 'response' => array( 'code' => 402 ), 'body' => '{"error":{"code":"plan_limit","message":"Your plan allows 25 components. Remove some or upgrade."}}', 'headers' => array() );
$r = VersionBell_Reporter_Client::post( 'https://vb.example.org', 'vb_key', $body );
check( '402 nested error', array( $r['ok'], $r['status'], $r['code'], $r['detail'] ), array( false, 402, 'plan_limit', 'Your plan allows 25 components. Remove some or upgrade.' ) );
$GLOBALS['stub_http'] = array( 'response' => array( 'code' => 403 ), 'body' => '{"error":"forbidden","message":"needs <b>write</b>"}', 'headers' => array() );
$r = VersionBell_Reporter_Client::post( 'https://vb.example.org', 'vb_key', $body );
check( 'flat error, tags stripped', array( $r['code'], $r['detail'] ), array( 'forbidden', 'needs write' ) );
$GLOBALS['stub_http'] = array( 'response' => array( 'code' => 403 ), 'body' => '{"error":{"code":"key_for_another_server","message":"This key only sends the inventory of \"a.example\", and this list is for \"b.example\"."}}', 'headers' => array() );
$r = VersionBell_Reporter_Client::post( 'https://vb.example.org', 'vb_key', $body );
check( '403 sentence: the service says why', VersionBell_Reporter_Admin::describe( $r ), 'The service does not take this site\'s inventory with this API key: This key only sends the inventory of "a.example", and this list is for "b.example".' );
$GLOBALS['stub_http'] = array( 'response' => array( 'code' => 429 ), 'body' => '{"error":{"code":"rate_limited","message":"Rate limit exceeded, retry in 2 minutes"}}', 'headers' => array( 'retry-after' => '120' ) );
$r = VersionBell_Reporter_Client::post( 'https://vb.example.org', 'vb_key', $body );
check( '429 retry-after', array( $r['status'], $r['retry_after'] ), array( 429, 120 ) );
$GLOBALS['stub_http'] = array( 'response' => array( 'code' => 400 ), 'body' => '{"error":{"code":"validation_error","message":"Some fields are not valid","details":[{"path":"/components/0/version","message":"Too big"}]}}', 'headers' => array() );
$r = VersionBell_Reporter_Client::post( 'https://vb.example.org', 'vb_key', $body );
check( '400 details', $r['details'], array( '/components/0/version: Too big' ) );
check( '400 sentence', VersionBell_Reporter_Admin::describe( $r ), 'The service rejected the inventory: Some fields are not valid (/components/0/version: Too big).' );
$GLOBALS['stub_http'] = array( 'response' => array( 'code' => 301 ), 'body' => '', 'headers' => array( 'location' => 'https://elsewhere.example.org/api/v1/inventory' ) );
$r = VersionBell_Reporter_Client::post( 'http://vb.example.org', 'vb_key', $body );
check( 'redirect not followed', array( $r['code'], $r['detail'] ), array( 'redirect', 'https://elsewhere.example.org/api/v1/inventory' ) );
$GLOBALS['stub_http'] = array( 'response' => array( 'code' => 200 ), 'body' => '<html>captive portal</html>', 'headers' => array() );
check( '200 that is not an inventory result', VersionBell_Reporter_Client::post( 'https://vb.example.org', 'vb_key', $body )['code'], 'unexpected' );
$GLOBALS['stub_http'] = new WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host: vb.example.org' );
$r = VersionBell_Reporter_Client::post( 'https://vb.example.org', 'vb_key', $body );
check( 'network error', array( $r['status'], $r['code'] ), array( 0, 'network' ) );
check( 'network sentence', VersionBell_Reporter_Admin::describe( $r ), 'Could not connect to the service: cURL error 6: Could not resolve host: vb.example.org.' );
check( '401 sentence', VersionBell_Reporter_Admin::describe( array( 'status' => 401, 'code' => 'unauthorized', 'detail' => 'Invalid or revoked API key' ) ), 'The API key was refused (Invalid or revoked API key). Check it, or create a new one.' );
$s = VersionBell_Reporter_Admin::describe( array( 'status' => 503, 'code' => 'unavailable', 'detail' => 'Service temporarily unavailable', 'retry_at' => time() + 900 ) );
check( '5xx sentence, period before the next try', 0 === strpos( $s, 'The service had a problem: Service temporarily unavailable. Next try: ' ), true );

// Configuration from the settings.
$GLOBALS['stub_site_options']['versionbell_reporter_settings'] = array( 'url' => '', 'api_key' => VersionBell_Reporter::seal( 'vb_0123456789abcdef' ), 'api_key_hint' => 'cdef' );
$c = VersionBell_Reporter::config( true );
check( 'no URL saved: the hosted service, ready with a key', array( $c['ready'], $c['url'] ), array( true, 'https://versionbell.com' ) );
$GLOBALS['stub_site_options']['versionbell_reporter_settings']['url'] = 'https://app.example.com';
$c = VersionBell_Reporter::config( true );
check( 'an example.com URL is a placeholder', array( $c['ready'], $c['problem'] ), array( false, 'placeholder_url' ) );
$GLOBALS['stub_site_options']['versionbell_reporter_settings']['url'] = 'https://vb.example.org/';
$c = VersionBell_Reporter::config( true );
check( 'ready', array( $c['ready'], $c['url'], $c['key'], $c['key_hint'] ), array( true, 'https://vb.example.org', 'vb_0123456789abcdef', 'cdef' ) );
$GLOBALS['stub_site_options']['versionbell_reporter_settings']['api_key'] = 'enc1:' . base64_encode( str_repeat( 'x', 60 ) );
check( 'unreadable key', VersionBell_Reporter::config( true )['problem'], 'key_unreadable' );

// A must-use copy has no activation: the first cron, admin or WP-CLI request schedules its reports.
$GLOBALS['stub_site_options'] = array( 'versionbell_reporter_settings' => array( 'url' => '', 'api_key' => VersionBell_Reporter::seal( 'vb_0123456789abcdef' ), 'api_key_hint' => 'cdef' ) );
$c = VersionBell_Reporter::config( true );
check( 'a key sealed by the plugin is read back by it', array( $c['ready'], $c['key'] ), array( true, 'vb_0123456789abcdef' ) );
VersionBell_Reporter::boot( WPMU_PLUGIN_DIR . '/versionbell-reporter.php' );
VersionBell_Reporter::init();
check( 'a must-use copy without activation schedules the daily and the first report', array( VersionBell_Reporter::is_mu(), isset( $GLOBALS['stub_cron'][ VersionBell_Reporter::HOOK_DAILY ] ), isset( $GLOBALS['stub_cron'][ VersionBell_Reporter::HOOK_SEND ] ) ), array( true, true, true ) );

// Connect: to the service and back, on a site in a folder with an accent that has a key already.
function leave( $handler ) {
	try {
		call_user_func( array( 'VersionBell_Reporter_Admin', $handler ) );
	} catch ( Stub_Stop $e ) {
		return $e->getMessage();
	}
	return 'stayed';
}
function connect_start() { // the query of the address that the browser is sent to
	$_REQUEST = array( '_wpnonce' => 'nonce of versionbell_reporter_connect' );
	parse_str( (string) parse_url( leave( 'handle_connect' ), PHP_URL_QUERY ), $query );
	return $query;
}
function connect_back( $state, $code = 'vb_site_code_1' ) {
	$GLOBALS['stub_requests'] = array();
	$_GET                     = array( 'page' => 'versionbell-reporter', 'versionbell_code' => $code, 'versionbell_state' => $state );
	return leave( 'handle_answer' );
}
function connect_said() {
	$flash = get_site_transient( 'versionbell_reporter_flash_7' );
	delete_site_transient( 'versionbell_reporter_flash_7' );
	return $flash;
}
function connect_shown() { // what the page says to a site that has a key
	$render = new ReflectionMethod( 'VersionBell_Reporter_Admin', 'render_connected' );
	$render->setAccessible( true );
	ob_start();
	$render->invoke( null, VersionBell_Reporter::config( true ) );
	return ob_get_clean();
}
function http_answer( $status, $body ) {
	return array( 'response' => array( 'code' => $status ), 'body' => $body, 'headers' => array() );
}
$connect_page = 'https://example.com/caffè/wp-admin/options-general.php?page=versionbell-reporter';
$old_key      = 'vb_old_key_0123456789';
$not_yours    = array( 'errors' => array( 'This answer does not belong to your request. Press Connect again.' ) );
$ended        = array( 'errors' => array( 'The permission has ended or was used already. Press Connect again.' ) );
$not_reached  = array( 'errors' => array( 'VersionBell could not be reached from this site. Try again in a few minutes.' ) );
$connect_kept = 'versionbell_reporter_connect_7';

$GLOBALS['stub_options']['home'] = 'https://example.com/caffè';
$GLOBALS['stub_site_options']    = array( 'versionbell_reporter_settings' => array( 'url' => 'https://vb.example.org', 'api_key' => VersionBell_Reporter::seal( $old_key ), 'api_key_hint' => '6789' ) );
$GLOBALS['stub_http']            = http_answer( 500, '' );

check( 'challenge of RFC 7636', VersionBell_Reporter_Admin::challenge( 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk' ), 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM' );
check(
	'connect address: every value encoded',
	VersionBell_Reporter_Admin::connect_url( array( 'origin' => 'https://vb.example.org', 'site' => 'https://example.com/caffè/', 'state' => 'st-_1', 'verifier' => 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk' ), $connect_page ),
	'https://vb.example.org/connect/site?site=https%3A%2F%2Fexample.com%2Fcaff%C3%A8%2F'
		. '&back=https%3A%2F%2Fexample.com%2Fcaff%C3%A8%2Fwp-admin%2Foptions-general.php%3Fpage%3Dversionbell-reporter'
		. '&state=st-_1&challenge=E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM'
);

$_REQUEST = array();
check( 'connect without the nonce', array( leave( 'handle_connect' ), get_site_transient( $connect_kept ) ), array( 'expired link', false ) );
$_REQUEST = array( '_wpnonce' => 'nonce of versionbell_reporter_connect' );
check( 'connect goes to the service', strpos( leave( 'handle_connect' ), 'to https://vb.example.org/connect/site?site=' ), 0 );
$first = $GLOBALS['stub_transients'][ $connect_kept ];
$query = connect_start();
$kept  = get_site_transient( $connect_kept );
check( 'connect: site, back and state', array( $query['site'], $query['back'], $query['state'] ), array( 'https://example.com/caffè/', $connect_page, $kept['state'] ) );
check( 'connect: the challenge is the one of the kept verifier', $query['challenge'], VersionBell_Reporter_Admin::challenge( $kept['verifier'] ) );
check( 'connect: state and verifier are 32 bytes in base64url', array( preg_match( '/^[\w-]{43}$/', $kept['state'] ), preg_match( '/^[\w-]{43}$/', $kept['verifier'] ) ), array( 1, 1 ) );
check( 'connect: the verifier stays here', strpos( implode( ' ', $query ), $kept['verifier'] ), false );
check( 'connect: new values each time, kept for 30 minutes', array( $first[0]['state'] !== $kept['state'], $first[0]['verifier'] !== $kept['verifier'], $first[1] ), array( true, true, 1800 ) );

$_GET = array( 'page' => 'versionbell-reporter' );
check( 'the page without an answer in the address', array( leave( 'handle_answer' ), get_site_transient( $connect_kept ) ), array( 'stayed', $kept ) );
$GLOBALS['stub_can'] = false;
check( 'an answer for somebody without the right to save', array( connect_back( $query['state'] ), $GLOBALS['stub_requests'], VersionBell_Reporter::config( true )['key'] ), array( 'not allowed', array(), $old_key ) );
check( 'connect without the right to save', leave( 'handle_connect' ), 'not allowed' );
$GLOBALS['stub_can'] = true;

check( 'a wrong state', array( connect_back( $query['state'] . 'x' ), connect_said(), $GLOBALS['stub_requests'] ), array( 'here ' . $connect_page, $not_yours, array() ) );
check( 'a wrong state uses the request up', array( connect_back( $query['state'] ), connect_said(), $GLOBALS['stub_requests'] ), array( 'here ' . $connect_page, $not_yours, array() ) );
$GLOBALS['stub_transients'] = array();
check( 'no transient, no state', array( connect_back( '' ), connect_said(), $GLOBALS['stub_requests'] ), array( 'here ' . $connect_page, $not_yours, array() ) );
$query = connect_start();
$_GET  = array( 'page' => 'versionbell-reporter', 'versionbell_code' => array( 'x' ), 'versionbell_state' => array( 'y' ) );
check( 'lists in the address', array( leave( 'handle_answer' ), connect_said() ), array( 'here ' . $connect_page, $not_yours ) );
$query = connect_start();
$GLOBALS['stub_site_options']['versionbell_reporter_settings']['url'] = 'https://other.example.org';
check( 'another service was saved in the meantime', array( connect_back( $query['state'] ), connect_said(), $GLOBALS['stub_requests'] ), array( 'here ' . $connect_page, $not_yours, array() ) );
$GLOBALS['stub_site_options']['versionbell_reporter_settings']['url'] = 'https://vb.example.org';

$exchange_fails = array(
	'400'               => array( http_answer( 400, '{"error":{"code":"validation_error","message":"no"}}' ), $ended ),
	'403'               => array( http_answer( 403, '{"error":{"code":"site_code_invalid","message":"no"}}' ), $ended ),
	'500'               => array( http_answer( 500, '' ), $not_reached ),
	'302'               => array( http_answer( 302, '{"name":"Shop","key":"vb_elsewhere_0123456789"}' ), $not_reached ),
	'nothing'           => array( new WP_Error( 'http_request_failed', 'cURL error 28 at vb_site_code_1' ), $not_reached ),
	'200 without a key' => array( http_answer( 200, '<html>captive portal</html>' ), $not_reached ),
);
foreach ( $exchange_fails as $name => $case ) {
	$query                = connect_start();
	$GLOBALS['stub_http'] = $case[0];
	check( "exchange answers $name", array( connect_back( $query['state'] ), connect_said(), count( $GLOBALS['stub_requests'] ) ), array( 'here ' . $connect_page, $case[1], 1 ) );
	check( "exchange answers $name: the old key is still there", VersionBell_Reporter::config( true )['key'], $old_key );
}

$new_key              = 'vb_new_key_abcdefghWXYZ';
$GLOBALS['stub_http'] = function ( $url ) use ( $new_key ) {
	return false !== strpos( $url, '/site-connect/' )
		? http_answer( 200, json_encode( array( 'name' => 'Caffè & Co', 'key' => $new_key ) ) )
		: http_answer( 200, '{"importId":"i","projectId":"p","status":"done","created":3}' );
};
$query    = connect_start();
$verifier = get_site_transient( $connect_kept )['verifier'];
check( 'a good answer: a clean address', connect_back( $query['state'] ), 'here ' . $connect_page );
$said     = connect_said();
$requests = $GLOBALS['stub_requests'];
$stored   = get_site_option( 'versionbell_reporter_settings' );
check( 'a good answer: the message', $said, array( 'messages' => array( 'Connected. The first list has been sent.' ) ) );
$args = $requests[0]['args'];
check( 'exchange: the request', array( $requests[0]['url'], json_decode( $args['body'], true ) ), array( 'https://vb.example.org/api/v1/site-connect/exchange', array( 'code' => 'vb_site_code_1', 'verifier' => $verifier, 'site' => 'https://example.com/caffè/' ) ) );
check( 'exchange: certificate, redirects, time, and not the old key', array( $args['sslverify'], $args['redirection'], $args['timeout'], strpos( serialize( $args ), $old_key ) ), array( true, 0, 15, false ) );
check( 'the first list goes with the new key', array( count( $requests ), $requests[1]['url'], $requests[1]['args']['headers']['Authorization'] ), array( 2, 'https://vb.example.org/api/v1/inventory', 'Bearer ' . $new_key ) );
check( 'the key is saved encrypted', array( strpos( $stored['api_key'], 'enc1:' ), VersionBell_Reporter::unseal( $stored['api_key'] ), $stored['api_key_hint'], $stored['connected_as'] ), array( 0, $new_key, 'WXYZ', 'Caffè & Co' ) );
$shown = connect_shown();
check( 'the page shows the name as text, and Connect again', array( false !== strpos( $shown, '<strong>Connected as Caffè &amp; Co.</strong>' ), false !== strpos( $shown, 'value="Connect again"' ) ), array( true, true ) );
$left = $shown . serialize( array( $said, $GLOBALS['stub_site_options'], $GLOBALS['stub_transients'] ) );
check( 'code, verifier and key are nowhere in the clear', array( strpos( $left, 'vb_site_code_1' ), strpos( $left, $verifier ), strpos( $left, $new_key ) ), array( false, false, false ) );
check( 'the same answer twice', array( connect_back( $query['state'] ), connect_said(), $GLOBALS['stub_requests'], VersionBell_Reporter::config( true )['key'] ), array( 'here ' . $connect_page, $not_yours, array(), $new_key ) );

$GLOBALS['stub_http'] = function ( $url ) use ( $old_key ) {
	return false !== strpos( $url, '/site-connect/' ) ? http_answer( 200, json_encode( array( 'name' => 'Shop', 'key' => $old_key ) ) ) : http_answer( 503, '' );
};
$query = connect_start();
connect_back( $query['state'] );
check( 'the first list fails: connected all the same', array( connect_said(), VersionBell_Reporter::config( true )['key'] ), array( array( 'messages' => array( 'Connected. The first list could not be sent yet; the site tries again by itself.' ) ), $old_key ) );

define( 'VERSIONBELL_API_KEY', ' vb_from_wp_config_0000 ' );
define( 'VERSIONBELL_URL', 'http://mock:8080/' );
$c = VersionBell_Reporter::config( true );
check( 'constants win and lock', array( $c['ready'], $c['url'], $c['url_locked'], $c['key'], $c['key_locked'] ), array( true, 'http://mock:8080', true, 'vb_from_wp_config_0000', true ) );
check( 'the constants are named', array( $c['url_constant'], $c['key_constant'] ), array( 'VERSIONBELL_URL', 'VERSIONBELL_API_KEY' ) );

@unlink( $tmp . '/wp-includes/version.php' );
echo sprintf( "PHP %s: %d passed, %d failed\n", PHP_VERSION, $passed, $failed );
exit( $failed ? 1 : 0 );
