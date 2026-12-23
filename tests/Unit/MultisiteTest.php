<?php
/**
 * Multisite: a delete that walks other sites is left to core.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash\Tests\Unit;

use AryanX\Axle\Trash\Interceptor;
use AryanX\Axle\Trash\Trash;
use AryanX\Axle\Trash\Users;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * The user delete while another site is switched in.
 */
final class MultisiteTest extends TestCase {

	private Interceptor $interceptor;

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['wpdb'] = new class() {
			public $posts   = 'wp_posts';
			public $updates = array();
		};
		Functions\when( 'doing_action' )->justReturn( false );
		$this->interceptor = new Interceptor( new Trash(), new Users() );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	public function test_a_delete_while_another_site_is_switched_in_is_not_parked(): void {
		Functions\when( 'ms_is_switched' )->justReturn( true );
		Filters\expectApplied( 'axle_trash_park_user' )->never();

		$this->interceptor->before_user_delete( 9, null, null );

		$this->assertSame( array(), $GLOBALS['wpdb']->updates );
	}

	public function test_a_delete_on_the_current_site_still_reaches_the_park_filter(): void {
		Functions\when( 'ms_is_switched' )->justReturn( false );
		Filters\expectApplied( 'axle_trash_park_user' )->once()->andReturn( false );

		$this->interceptor->before_user_delete( 9, null, null );
	}
}
