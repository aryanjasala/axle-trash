<?php
/**
 * Plugin Name:       Axle Trash
 * Plugin URI:        https://wordpress.org/plugins/axle-trash/
 * Description:       Templates, template parts, patterns, navigation menus, fonts and deleted users with their content go to a trash instead of being deleted for good, and come back with their original ID. Network Admin user and site deletes are not covered.
 * Version:           1.3.1
 * Requires at least: 6.6
 * Requires PHP:      7.4
 * Author:            Aryan Jasala
 * Author URI:        https://profiles.wordpress.org/aryanjasala/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       axle-trash
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash;

defined( 'ABSPATH' ) || exit;

const VERSION     = '1.3.1';
const PLUGIN_FILE = __FILE__;

// PSR-4: AryanX\Axle\Trash\Foo\Bar lives in src/Foo/Bar.php.
spl_autoload_register(
	static function ( $class_name ) {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}

		$file = plugin_dir_path( __FILE__ ) . 'src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

register_activation_hook( __FILE__, array( Retention::class, 'schedule' ) );
register_deactivation_hook( __FILE__, array( Retention::class, 'unschedule' ) );

add_action( 'plugins_loaded', array( Plugin::class, 'boot' ) );
