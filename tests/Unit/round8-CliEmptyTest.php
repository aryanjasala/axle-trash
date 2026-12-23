<?php
/**
 * `wp axle-trash empty` fails when something stays.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash\Tests\Unit;

use AryanX\Axle\Trash\Cli\Command;
use AryanX\Axle\Trash\Status;
use AryanX\Axle\Trash\Trash;
use Brain\Monkey\Functions;

/**
 * A script reads the exit code.
 */
final class Round8_CliEmptyTest extends TestCase {

	public function test_empty_ends_in_an_error_when_an_item_could_not_be_deleted(): void {
		if ( ! class_exists( 'WP_CLI' ) ) {
			require dirname( __DIR__ ) . '/Stubs/round8-wp-cli.php';
		}

		\WP_CLI::$calls = array();

		Functions\when( 'get_posts' )->alias( static fn ( $args ) => isset( $args['fields'] ) ? array( 31 ) : array() );
		// Not in the trash any more by the time it is looked at: the delete cannot happen.
		Functions\when( 'get_post' )->justReturn( null );

		try {
			( new Command( new Trash() ) )->empty( array(), array( 'yes' => true ) );
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}

		$types = array_column( \WP_CLI::$calls, 0 );
		$this->assertContains( 'error', $types );
		$this->assertNotContains( 'success', $types );
	}
}
