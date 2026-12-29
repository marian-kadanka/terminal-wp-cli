<?php
/**
 * Stand-ins for the WordPress functions the plugin calls. What they return is set by the tests
 * in $GLOBALS['wp'], which starts as wp_defaults().
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

/** A single site with an administrator logged in, and no connection to other servers. */
function wp_defaults() {
	return [
		'multisite'    => false,
		'logged_in'    => true,
		'super_admin'  => false,
		'roles'        => [ 'administrator' ],
		'capabilities' => [ 'manage_options', 'install_plugins' ],
		'scheduled'    => [],
		'transients'   => [],
		'download'     => null,
		'checksum'     => [ 'code' => 200, 'body' => '' ],
	];
}
$GLOBALS['wp'] = wp_defaults();

/** Thrown where WordPress would send a response and end the request. */
class Response extends Exception {

	/** @var mixed Data sent as JSON, null for wp_die(). */
	public $data;

	/**
	 * @param string $message Text for the visitor, '' for JSON.
	 * @param int    $status  HTTP status.
	 * @param mixed  $data    Data sent as JSON.
	 */
	public function __construct( $message, $status, $data = null ) {
		parent::__construct( $message, $status );
		$this->data = $data;
	}
}

class WP_Error {

	/** @var string */
	private $message;

	/**
	 * @param string $code    Error code, unused here.
	 * @param string $message Text for the user.
	 */
	public function __construct( $code = '', $message = '' ) {
		$this->message = $message;
	}

	public function get_error_message() {
		return $this->message;
	}
}

class Test_User {

	/** @var string */
	public $user_login = 'admin';

	/** @var int */
	public $ID = 1;

	/** @var string[] */
	public $roles;

	/**
	 * @param string[] $roles Names of the user's roles.
	 */
	public function __construct( array $roles ) {
		$this->roles = $roles;
	}

	public function exists() {
		return true;
	}
}

// Hooks and the schedule.
function add_action() {}
function add_filter() {}
function wp_next_scheduled( $hook ) {
	return isset( $GLOBALS['wp']['scheduled'][ $hook ] ) ? $GLOBALS['wp']['scheduled'][ $hook ] : false;
}
function wp_schedule_single_event( $time, $hook ) {
	$GLOBALS['wp']['scheduled'][ $hook ] = $time;
}
function wp_clear_scheduled_hook( $hook ) {
	unset( $GLOBALS['wp']['scheduled'][ $hook ] );
}

// Users and nonces.
function is_multisite() {
	return $GLOBALS['wp']['multisite'];
}
function is_main_site() {
	return true;
}
function is_user_logged_in() {
	return $GLOBALS['wp']['logged_in'];
}
function is_super_admin() {
	return $GLOBALS['wp']['super_admin'];
}
function wp_get_current_user() {
	return new Test_User( $GLOBALS['wp']['roles'] );
}
function current_user_can( $capability ) {
	return in_array( $capability, $GLOBALS['wp']['capabilities'], true );
}
function wp_create_nonce( $action ) {
	return 'nonce-' . $action;
}
function wp_verify_nonce( $nonce, $action ) {
	return 'nonce-' . $action === $nonce;
}

// Responses.
function wp_die( $message, $status ) {
	throw new Response( $message, $status );
}
function wp_send_json_success( $data = null ) {
	throw new Response( '', 200, $data );
}
function wp_send_json_error( $data = null, $status = 200 ) {
	throw new Response( $data['message'], $status, $data );
}

// Folders, stored values and addresses.
function get_temp_dir() {
	return SANDBOX . '/tmp/';
}
function wp_upload_dir() {
	return [ 'basedir' => ABSPATH . 'wp-content/uploads' ];
}
function wp_mkdir_p( $dir ) {
	return is_dir( $dir ) || mkdir( $dir, 0755, true );
}
function wp_hash( $text ) {
	return md5( $text );
}
function get_site_transient( $name ) {
	return isset( $GLOBALS['wp']['transients'][ $name ] ) ? $GLOBALS['wp']['transients'][ $name ] : false;
}
function set_site_transient( $name, $value ) {
	$GLOBALS['wp']['transients'][ $name ] = $value;
}
function home_url() {
	return 'https://example.com';
}
function admin_url( $path = '' ) {
	return 'https://example.com/wp-admin/' . $path;
}

// Requests to other servers.
function download_url() {
	if ( null === $GLOBALS['wp']['download'] ) {
		return new WP_Error( 'http', 'No connection' );
	}
	$file = SANDBOX . '/tmp/download-' . bin2hex( random_bytes( 4 ) );
	file_put_contents( $file, $GLOBALS['wp']['download'] );
	return $file;
}
function wp_safe_remote_get() {
	return $GLOBALS['wp']['checksum'];
}
function wp_remote_retrieve_body( $response ) {
	return $response['body'];
}
function wp_remote_retrieve_response_code( $response ) {
	return $response['code'];
}
function is_wp_error( $value ) {
	return $value instanceof WP_Error;
}

// Text and HTML.
function wp_unslash( $text ) {
	return stripslashes( $text );
}
function wp_json_encode( $value, $flags = 0 ) {
	return json_encode( $value, $flags );
}
function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function esc_url( $url ) {
	return htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' );
}
function add_query_arg( array $args, $url ) {
	$pairs = [];
	foreach ( $args as $name => $value ) {
		$pairs[] = $name . '=' . $value;   // Values are not encoded, as in WordPress.
	}
	return $url . '?' . implode( '&', $pairs );
}
function wp_nonce_url( $url, $action ) {
	return $url . '&_wpnonce=' . wp_create_nonce( $action );
}
function wp_nonce_field( $action ) {
	echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( $action ) ) . '">';
}
function submit_button( $text ) {
	echo '<input type="submit" value="' . esc_attr( $text ) . '">';
}
function size_format( $bytes ) {
	return $bytes . ' B';
}
function wp_date( $format, $time ) {
	return gmdate( $format, $time );
}
