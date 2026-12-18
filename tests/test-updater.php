<?php
/**
 * Run: php tests/test-updater.php
 */

require __DIR__ . '/bootstrap.php';

/*
 * Stand-ins for the updater: transients, capabilities and HTTP. Tests map a
 * URL to a response in $GLOBALS['ecs_test_http'] (the array shape
 * wp_remote_get() returns); any other URL fails as WP_Error. Every request is
 * logged in $GLOBALS['ecs_test_requests'].
 */
define( 'HOUR_IN_SECONDS', 3600 );
define( 'ECS_VERSION', '1.0.0' );

$GLOBALS['ecs_test_transients'] = array();
$GLOBALS['ecs_test_is_admin']   = false;
$GLOBALS['ecs_test_caps']       = array();
$GLOBALS['ecs_test_http']       = array();
$GLOBALS['ecs_test_requests']   = array();

class WP_Error {}

function add_filter( $hook, $callback, $priority = 10, $args = 1 ) { return true; }
function add_action( $hook, $callback, $priority = 10, $args = 1 ) { return true; }
function untrailingslashit( $value ) { return rtrim( (string) $value, '/\\' ); }
function get_bloginfo( $show = '' ) { return 'version' === $show ? '6.9' : ''; }
function wp_doing_cron() { return false; }
function is_admin() { return $GLOBALS['ecs_test_is_admin']; }
function current_user_can( $capability ) { return in_array( $capability, $GLOBALS['ecs_test_caps'], true ); }

function get_site_transient( $key ) { return $GLOBALS['ecs_test_transients'][ $key ] ?? false; }
function set_site_transient( $key, $value, $expiration = 0 ) {
	$GLOBALS['ecs_test_transients'][ $key ] = $value;
	return true;
}
function delete_site_transient( $key ) {
	unset( $GLOBALS['ecs_test_transients'][ $key ] );
	return true;
}

function wp_remote_get( $url, $args = array() ) {
	$GLOBALS['ecs_test_requests'][] = $url;
	return $GLOBALS['ecs_test_http'][ $url ] ?? new WP_Error();
}
function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
function wp_remote_retrieve_response_code( $response ) { return is_array( $response ) ? $response['response']['code'] : ''; }
function wp_remote_retrieve_body( $response ) { return is_array( $response ) ? $response['body'] : ''; }
require ECS_PLUGIN_DIR . 'includes/class-ecs-updater.php';

const API_URL      = 'https://api.github.com/repos/Rubberplants-Digital-Agency/employer-credit-shop/releases/latest';
const DOWNLOAD_URL = 'https://github.com/Rubberplants-Digital-Agency/employer-credit-shop/releases/download/v2.0.0/';
const RELEASE_URL  = 'https://github.com/Rubberplants-Digital-Agency/employer-credit-shop/releases/tag/v2.0.0';
const UPDATE_URI   = 'https://github.com/Rubberplants-Digital-Agency/employer-credit-shop';

/**
 * A 200 response with a JSON body, as wp_remote_get() returns it.
 */
function json_response( array $body ): array {
	return array(
		'response' => array( 'code' => 200 ),
		'body'     => json_encode( $body ),
	);
}

/**
 * A fresh site whose GitHub serves release v2.0.0, its assets uploaded by the
 * release workflow, with the given html_url (left out when null).
 */
function serve_release( $html_url = RELEASE_URL ): void {
	$uploader = array( 'login' => 'github-actions[bot]' );
	$release  = array(
		'tag_name'     => 'v2.0.0',
		'published_at' => '2026-12-01T10:00:00Z',
		'assets'       => array(
			array( 'name' => 'employer-credit-shop.zip', 'browser_download_url' => DOWNLOAD_URL . 'employer-credit-shop.zip', 'uploader' => $uploader ),
			array( 'name' => 'info.json', 'browser_download_url' => DOWNLOAD_URL . 'info.json', 'uploader' => $uploader ),
		),
	);
	if ( null !== $html_url ) {
		$release['html_url'] = $html_url;
	}

	$GLOBALS['ecs_test_transients'] = array();
	$GLOBALS['ecs_test_requests']   = array();
	$GLOBALS['ecs_test_is_admin']   = false;
	$GLOBALS['ecs_test_caps']       = array();
	$GLOBALS['ecs_test_http']       = array(
		API_URL                    => json_response( $release ),
		DOWNLOAD_URL . 'info.json' => json_response(
			array(
				'version'      => '2.0.0',
				'requires'     => '6.0',
				'requires_php' => '7.4',
				'tested'       => '6.9',
				'changelog'    => "= 2.0.0 =\n* New.",
			)
		),
	);
	unset( $_GET['force-check'] );
}

/**
 * How often the GitHub API was asked for the latest release.
 */
function api_requests(): int {
	return count( array_keys( $GLOBALS['ecs_test_requests'], API_URL, true ) );
}

/**
 * The release link the update check offers when the API answers with this
 * html_url (left out when null).
 */
function release_link( $html_url ): string {
	serve_release( $html_url );
	$update = ( new ECS_Updater() )->check( false, array( 'UpdateURI' => UPDATE_URI ), 'employer-credit-shop/employer-credit-shop.php' );
	return is_array( $update ) ? (string) $update['url'] : '(no update)';
}

// "Check again" skips the cache only for users who can update plugins:
// anyone else adding ?force-check to an admin URL must not spend the site's
// GitHub API allowance.
serve_release();
ECS_Updater::latest_release();
$GLOBALS['ecs_test_is_admin'] = true;
$_GET['force-check']          = '1';
ECS_Updater::latest_release();
check( 'force-check without update_plugins uses the cache', 1 === api_requests(), api_requests() . ' API requests' );

serve_release();
ECS_Updater::latest_release();
$GLOBALS['ecs_test_is_admin'] = true;
$GLOBALS['ecs_test_caps']     = array( 'update_plugins' );
$_GET['force-check']          = '1';
ECS_Updater::latest_release();
check( 'force-check with update_plugins skips the cache', 2 === api_requests(), api_requests() . ' API requests' );

// The release page link from the API is used when it points into this
// repository on https://github.com/; the owner and name match regardless of
// case, as on GitHub. (RELEASE_URL is also the fallback, so these links
// differ from it.)
$link = release_link( UPDATE_URI );
check( 'release link to the repo itself is used', UPDATE_URI === $link, $link );
$fragment = RELEASE_URL . '#assets';
$link     = release_link( $fragment );
check( 'release link into this repo is used', $fragment === $link, $link );
$lower = 'https://github.com/rubberplants-digital-agency/Employer-Credit-Shop/releases/tag/v2.0.0';
$link  = release_link( $lower );
check( 'release link matches the repo case-insensitively', $lower === $link, $link );

// Anything else falls back to the release page built from the repository.
$rejected = array(
	'no html_url'           => null,
	'not a string'          => array( RELEASE_URL ),
	'http'                  => 'http://github.com/Rubberplants-Digital-Agency/employer-credit-shop/releases/tag/v2.0.0',
	'other host'            => 'https://evil.example/Rubberplants-Digital-Agency/employer-credit-shop/releases/tag/v2.0.0',
	'lookalike host'        => 'https://github.com.evil.example/Rubberplants-Digital-Agency/employer-credit-shop/releases/tag/v2.0.0',
	'user info before host' => 'https://github.com@evil.example/Rubberplants-Digital-Agency/employer-credit-shop/releases/tag/v2.0.0',
	'backslash before host' => 'https://evil.example\\@github.com/Rubberplants-Digital-Agency/employer-credit-shop/releases/tag/v2.0.0',
	'port'                  => 'https://github.com:8443/Rubberplants-Digital-Agency/employer-credit-shop/releases/tag/v2.0.0',
	'other owner'           => 'https://github.com/someone-else/employer-credit-shop/releases/tag/v2.0.0',
	'repo name prefix'      => 'https://github.com/Rubberplants-Digital-Agency/employer-credit-shop-fork/releases/tag/v2.0.0',
	'dot segments'          => 'https://github.com/Rubberplants-Digital-Agency/employer-credit-shop/../../someone-else/repo',
	'encoded dot segments'  => 'https://github.com/Rubberplants-Digital-Agency/employer-credit-shop/%2e%2e/%2E%2E/someone-else/repo',
	'protocol-relative'     => '//evil.example/Rubberplants-Digital-Agency/employer-credit-shop',
	'javascript'            => 'javascript:alert(1)//github.com/Rubberplants-Digital-Agency/employer-credit-shop',
);
foreach ( $rejected as $case => $html_url ) {
	$link = release_link( $html_url );
	check( "release link falls back: $case", RELEASE_URL === $link, $link );
}

finish();
