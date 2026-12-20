<?php
/**
 * Undo for "Attribute all content to": the posts are recorded, then handed back only when safe.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash\Tests\Unit;

use AryanX\Axle\Trash\Status;
use AryanX\Axle\Trash\Users;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * A database with a fixed list of author rows that records the update it is asked to make.
 */
final class MovedWpdb {
	public $posts = 'wp_posts';
	/** @var int[] */
	public $authored = array();
	/** @var array */
	public $queries = array();
	/** @var array */
	public $args = array();
	/** @var int */
	public $affected = 0;

	public function prepare( $query, ...$args ) {
		$this->args = isset( $args[0] ) && is_array( $args[0] ) ? $args[0] : $args;
		return $query;
	}

	public function get_col( $query ) {
		// Pages by "ID > last": the third argument is the last ID read, the fourth the page size.
		$last  = (int) $this->args[1];
		$limit = (int) $this->args[3];
		return array_values( array_slice( array_filter( $this->authored, static fn ( $id ) => $id > $last ), 0, $limit ) );
	}

	public function query( $query ) {
		$this->queries[] = $this->args;
		return $this->affected;
	}
}

/**
 * Recording and returning moved content.
 */
final class ReturnedContentTest extends TestCase {

	/** @var MovedWpdb */
	private $db;

	/** @var array<string, array<int, string>> */
	private array $meta = array();

	protected function setUp(): void {
		parent::setUp();

		$this->db         = new MovedWpdb();
		$GLOBALS['wpdb'] = $this->db;
		$this->meta      = array();

		Functions\when( 'add_post_meta' )->alias(
			function ( $id, $key, $value ) {
				$this->meta[ $key ][] = $value;
				return true;
			}
		);
		Functions\when( 'update_post_meta' )->alias(
			function ( $id, $key, $value ) {
				$this->meta[ $key ] = array( $value );
				return true;
			}
		);
		Functions\when( 'get_post_meta' )->alias(
			function ( $id, $key, $single = false ) {
				$values = $this->meta[ $key ] ?? array();
				return $single ? ( $values[0] ?? '' ) : $values;
			}
		);
		Functions\when( 'clean_post_cache' )->justReturn( null );
		Functions\when( 'wp_delete_post' )->justReturn( true );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	private function record( int $count ): void {
		$this->db->authored = range( 1, $count );
		$method             = new \ReflectionMethod( Users::class, 'record_moved' );
		$method->setAccessible( true );
		$method->invoke( new Users(), 99, 5 );
	}

	public function test_the_moved_posts_are_recorded_in_batches_of_a_thousand(): void {
		$this->record( 2500 );

		$this->assertSame( array( 2500 ), $this->meta[ Status::META_MOVED_N ] );
		$this->assertCount( 3, $this->meta[ Status::META_MOVED ] );
		$this->assertSame( 1000, count( explode( ',', $this->meta[ Status::META_MOVED ][0] ) ) );
		$this->assertSame( 500, count( explode( ',', $this->meta[ Status::META_MOVED ][2] ) ) );
	}

	public function test_the_record_stops_at_the_limit(): void {
		Filters\expectApplied( 'axle_trash_moved_limit' )->once()->andReturn( 1200 );
		$this->record( 5000 );

		$this->assertSame( array( 1200 ), $this->meta[ Status::META_MOVED_N ] );
	}

	private function give_back( array $data ): void {
		$method = new \ReflectionMethod( Users::class, 'return_moved' );
		$method->setAccessible( true );
		$method->invoke( new Users(), 99, 5, $data );
	}

	public function test_only_posts_still_owned_by_the_target_and_unedited_go_back(): void {
		$this->meta[ Status::META_MOVED ] = array( '1,2,3,4' );
		$this->meta[ Status::META_AT ]    = array( 1700000000 );
		$this->db->affected               = 3;

		Actions\expectDone( 'axle_trash_content_returned' )->once()->with( 5, 3, 1 );
		$this->give_back( array( 'reassign' => 1 ) );

		$args = $this->db->queries[0];
		$this->assertSame( 5, $args[0] );
		$this->assertSame( array( 1, 2, 3, 4 ), array_slice( $args, 1, 4 ) );
		$this->assertSame( 1, $args[5] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', 1700000000 ), $args[6] );
		$this->assertSame( array( 'moved' => 3, 'skipped' => 1 ), Users::returned( 5 ) );
	}

	public function test_a_filter_can_keep_the_content_where_it_is(): void {
		$this->meta[ Status::META_MOVED ] = array( '1,2' );
		Filters\expectApplied( 'axle_trash_return_content' )->once()->andReturn( false );

		$this->give_back( array( 'reassign' => 1 ) );

		$this->assertSame( array(), $this->db->queries );
	}

	public function test_nothing_goes_back_without_a_recorded_target(): void {
		$this->meta[ Status::META_MOVED ] = array( '1,2' );

		$this->give_back( array( 'reassign' => null ) );

		$this->assertSame( array(), $this->db->queries );
	}
}
