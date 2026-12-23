<?php
/**
 * A WP_CLI that records what a command prints.
 *
 * @package AryanX\Axle\Trash
 */

/**
 * Records each call as array( type, message ).
 */
class WP_CLI {
	/** @var array */
	public static $calls = array();

	public static function confirm() {}

	public static function warning( $message ) {
		self::$calls[] = array( 'warning', $message );
	}

	public static function error( $message ) {
		self::$calls[] = array( 'error', $message );
		// The real one exits with code 1.
		throw new \RuntimeException( $message );
	}

	public static function success( $message ) {
		self::$calls[] = array( 'success', $message );
	}
}
