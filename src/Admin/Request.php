<?php
/**
 * Read-only query arguments of the screens.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Reads query arguments that only choose what a screen shows: the view, which
 * confirm step to open and for which item, which result notice to print, and
 * core's own flag after a delete on the Users screen. They never change data,
 * so they carry no nonce. Every handler that changes data checks its own nonce
 * with check_admin_referer() and then the capability instead, and does not use this.
 */
final class Request {

	/**
	 * A query argument as plain text, unslashed and sanitized.
	 *
	 * @param string $key Argument name.
	 * @return string An empty string when it is missing or not a string.
	 */
	public static function text( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view state, see the class comment.
		if ( ! isset( $_GET[ $key ] ) || ! is_string( $_GET[ $key ] ) ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view state, see the class comment.
		return sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
	}

	/**
	 * A query argument as a key: lowercase letters, digits, dashes and underscores.
	 *
	 * @param string $key Argument name.
	 * @return string
	 */
	public static function key( string $key ): string {
		return sanitize_key( self::text( $key ) );
	}

	/**
	 * A query argument as a whole number of 0 or more.
	 *
	 * @param string $key Argument name.
	 * @return int
	 */
	public static function int( string $key ): int {
		return absint( self::text( $key ) );
	}
}
