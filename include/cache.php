<?php
/**
 * Cache Content
 *
 * This file is loaded when there's a chance the request content should be
 * saved to cache.
 *
 * @package Surge
 */

namespace Surge;

if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
	return;
}

if ( is_admin() ) {
      return;
}

include_once( __DIR__ . '/common.php' );

/**
 * Whether a fatal error occurred during this request.
 *
 * The result is sticky: once a fatal error has been seen, later errors
 * (which replace the one returned by error_get_last) do not reset it.
 *
 * @return bool True if a fatal error occurred.
 */
function fatal() {
	static $fatal = false;

	if ( $fatal ) {
		return true;
	}

	$error = error_get_last();
	$types = [
		E_ERROR,
		E_PARSE,
		E_CORE_ERROR,
		E_COMPILE_ERROR,
		E_USER_ERROR,
		E_RECOVERABLE_ERROR,
	];

	if ( isset( $error['type'] ) && in_array( $error['type'], $types, true ) ) {
		$fatal = true;
	}

	return $fatal;
}

// Record a fatal error before other shutdown functions can overwrite it.
register_shutdown_function( __NAMESPACE__ . '\fatal' );

/**
 * The main output buffer callback.
 *
 * @param string $contents The buffer contents.
 *
 * @return string Contents.
 */
$ob_callback = function( $contents ) {
	$ttl = config( 'ttl' );

	if ( $ttl < 1 ) {
		header( 'X-Cache: bypass' );
		status( 'bypass' );
		return $contents;
	}

	$skip = false;
	$headers = [];

	foreach ( headers_list() as $header ) {
		list( $name, $value ) = array_map( 'trim', explode( ':', $header, 2 ) );

		// Do not store or vary on these headers.
		if ( in_array( strtolower( $name ), ['x-cache', 'x-powered-by'] ) ) {
			continue;
		}

		$headers[ $name ][] = $value;

		if ( strtolower( $name ) == 'set-cookie' ) {
			$skip = true;
			break;
		}

		if ( strtolower( $name ) == 'cache-control' ) {
			if (
				stripos( $value, 'no-cache' ) !== false ||
				stripos( $value, 'no-store' ) !== false ||
				stripos( $value, 'private' ) !== false ||
				stripos( $value, 'max-age=0' ) !== false
			) {
				$skip = true;
				break;
			}
		}
	}

	if ( ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
		$skip = true;
	}

	if ( ! in_array( strtoupper( $_SERVER['REQUEST_METHOD'] ), [ 'GET', 'HEAD' ] ) ) {
		$skip = true;
	}

	if ( isset( $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ) ) {
		$skip = true;
	}

	if ( ! empty( $_SERVER['CONTENT_LENGTH'] ) || isset( $_SERVER['HTTP_TRANSFER_ENCODING'] ) ) {
		$skip = true;
	}

	if ( ! in_array( http_response_code(), [ 200, 301, 302, 404 ] ) ) {
		$skip = true;
	}

	if ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) {
		$skip = true;
	}

	if ( fatal() ) {
		$skip = true;
	}

	if ( $skip ) {
		header( 'X-Cache: bypass' );
		status( 'bypass' );
		return $contents;
	}

	$key = key();

	$meta = [
		'code' => http_response_code(),
		'headers' => $headers,
		'created' => time(),
		'expires' => time() + $ttl,
		'flags' => array_unique( flag() ),
		'path' => $key['path'],
	];

	$meta_json = json_encode( $meta );
	$cache_key = md5( serialize( $key ) );
	$level = substr( $cache_key, -2 );

	if ( ! wp_mkdir_p( CACHE_DIR . "/{$level}/" ) ) {
		return $contents;
	}

	// Open a new cache file.
	$hash = wp_generate_password( 6, false );
	$f = fopen( CACHE_DIR . "/{$level}/{$cache_key}.{$hash}.php", 'xb' );

	// Could not create file.
	if ( false === $f ) {
		header( 'X-Cache: bypass' );
		status( 'bypass' );
		return $contents;
	}

	fwrite( $f, '<?php exit; ?>' );
	fwrite( $f, pack( 'L', strlen( $meta_json ) ) );
	fwrite( $f, $meta_json );
	fwrite( $f, $contents );

	// Close the file.
	fclose( $f );

	// Atomic (hopefully) rename.
	if ( ! rename( CACHE_DIR . "/{$level}/{$cache_key}.{$hash}.php",
		CACHE_DIR . "/{$level}/{$cache_key}.php" )
	) {
		unlink( CACHE_DIR . "/{$level}/{$cache_key}.{$hash}.php" );
	}

	event( 'request', [ 'meta' => $meta, 'status' => status() ] );
	return $contents;
};

// Attach to main output buffer.
ob_start( $ob_callback );
