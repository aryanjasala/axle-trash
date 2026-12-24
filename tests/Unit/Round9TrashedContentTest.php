<?php
/**
 * Content that was in WordPress's trash when its author was deleted goes back there.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash\Tests\Unit;

use AryanX\Axle\Trash\Status;
use AryanX\Axle\Trash\Trash;
use Brain\Monkey\Functions;

/**
 * A database that records status updates.
 */
final class TrashedContentWpdb {
	public $posts = 'wp_posts';
	/** @var array */
	public $updates = array();

	public function update( $table, $data, $where ) {
		$this->updates[] = array( $data, $where );
		return 1;
	}
}

/**
 * Unparking a member of a user's batch.
 */
final class Round9TrashedContentTest extends TestCase {

	/** @var array<string, mixed> */
	private array $meta = array();

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['wpdb'] = new TrashedContentWpdb();
		$this->meta      = array(
			Status::META_STATUS      => 'trash',
			'_wp_trash_meta_status' => 'publish',
			'_wp_trash_meta_time'   => '1700000000',
		);
		Functions\when( 'clean_post_cache' )->justReturn( null );
		Functions\when( 'get_post_status_object' )->justReturn( (object) array() );
		Functions\when( 'get_post_meta' )->alias( fn ( $id, $key ) => $this->meta[ $key ] ?? '' );
		Functions\when( 'delete_post_meta' )->alias(
			function ( $id, $key ) {
				unset( $this->meta[ $key ] );
				return true;
			}
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	private function post(): \WP_Post {
		return new \WP_Post( array( 'ID' => 7, 'post_type' => 'post', 'post_status' => Status::STATUS ) );
	}

	public function test_a_trashed_post_goes_back_to_the_wordpress_trash(): void {
		( new Trash() )->unpark( $this->post(), true );

		$this->assertSame( 'trash', $GLOBALS['wpdb']->updates[0][0]['post_status'] );
		$this->assertSame( 'publish', $this->meta['_wp_trash_meta_status'] );
		$this->assertArrayHasKey( '_wp_trash_meta_time', $this->meta );
		$this->assertArrayNotHasKey( Status::META_STATUS, $this->meta );
	}

	public function test_restoring_one_item_by_itself_still_makes_it_live(): void {
		( new Trash() )->unpark( $this->post() );

		$this->assertSame( 'publish', $GLOBALS['wpdb']->updates[0][0]['post_status'] );
		$this->assertArrayNotHasKey( '_wp_trash_meta_status', $this->meta );
	}
}
