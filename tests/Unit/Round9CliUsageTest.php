<?php
/**
 * WP-CLI says which templates are still in use.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash\Tests\Unit;

use AryanX\Axle\Trash\Usage;
use Brain\Monkey\Functions;

/**
 * A script has no signed-in user, and `current_user_can()` answers no to everything then.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class Round9CliUsageTest extends TestCase {

	public function test_a_template_in_use_is_counted_for_wp_cli(): void {
		define( 'WP_CLI', true );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'get_posts' )->justReturn( array( 5, 6 ) );
		Functions\when( 'number_format_i18n' )->returnArg();
		Functions\when( 'wp_cache_get_last_changed' )->justReturn( '1' );

		$template = new \WP_Post(
			array(
				'ID'        => 3,
				'post_type' => 'wp_template',
				'post_name' => 'wide',
			)
		);

		$this->assertSame( 'Used by 2 pages', ( new Usage() )->describe( $template ) );
	}
}
