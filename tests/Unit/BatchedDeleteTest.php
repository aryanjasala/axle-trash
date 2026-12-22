<?php
/**
 * A batched REST delete answers each request with its own item.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash\Tests\Unit;

use AryanX\Axle\Trash\Interceptor;
use AryanX\Axle\Trash\Items;
use AryanX\Axle\Trash\Settings;
use AryanX\Axle\Trash\Status;
use AryanX\Axle\Trash\Trash;
use AryanX\Axle\Trash\Usage;
use AryanX\Axle\Trash\Users;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

/**
 * A database that counts the queries it is asked.
 */
final class BatchedDeleteDb {
	public $posts    = 'wp_posts';
	public $postmeta = 'wp_postmeta';
	/** @var int */
	public $scans = 0;
	/** @var int */
	public $grouped = 0;
	/** @var int[] */
	public $ids = array();
	/** @var array */
	public $updates = array();

	/** @var array */
	public $last = array();

	public function prepare( $query, ...$args ) {
		$this->last = isset( $args[0] ) && is_array( $args[0] ) ? $args[0] : $args;
		return $query;
	}

	public function esc_like( $text ) {
		return $text;
	}

	public function get_col( $query ) {
		++$this->scans;
		return $this->ids;
	}

	public function get_results( $query, $output = null ) {
		++$this->grouped;
		$all = array(
			array( 'type' => 'wp_block', 'total' => 3 ),
			array( 'type' => 'wp_template', 'total' => 2 ),
			array( 'type' => 'axle_trash_user', 'total' => 1 ),
		);

		return array_values( array_filter( $all, fn ( $row ) => in_array( $row['type'], $this->last, true ) ) );
	}

	public function update( $table, $data, $where ) {
		$this->updates[] = array( $data, $where );
		return 1;
	}
}

/**
 * Cost and correctness fixes.
 */
final class BatchedDeleteTest extends TestCase {

	/** @var BatchedDeleteDb */
	private $db;

	/** @var string[] */
	private array $caps = array();

	protected function setUp(): void {
		parent::setUp();

		$this->db         = new BatchedDeleteDb();
		$GLOBALS['wpdb'] = $this->db;
		$this->caps      = array();

		Functions\when( 'wp_cache_get_last_changed' )->justReturn( '1' );
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'user_can' )->alias( fn ( $user, $cap ) => 'delete_post' === $cap || in_array( $cap, $this->caps, true ) );
		Functions\when( 'current_user_can' )->alias( fn ( $cap ) => in_array( $cap, $this->caps, true ) );
		Functions\when( 'has_filter' )->justReturn( false );
		Functions\when( 'get_post_type_object' )->justReturn(
			new \WP_Post_Type(
				array(
					'delete_posts'           => 'delete_posts',
					'delete_others_posts'    => 'delete_others_posts',
					'delete_published_posts' => 'delete_published_posts',
					'delete_private_posts'   => 'delete_private_posts',
				)
			)
		);
		Functions\when( '_n' )->alias( static fn ( $one, $many, $n ) => 1 === $n ? $one : $many );
		Functions\when( 'number_format_i18n' )->alias( static fn ( $n ) => (string) $n );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	public function test_a_batched_delete_answers_each_request_with_its_own_item(): void {
		Actions\expectDone( 'axle_trash_parked' )->twice();
		Functions\when( 'get_current_user_id' )->justReturn( 3 );
		Functions\when( 'clean_post_cache' )->justReturn( null );
		Functions\when( 'update_post_meta' )->justReturn( true );
		Functions\when( 'doing_action' )->justReturn( false );
		Functions\when( 'rest_url' )->alias( static fn ( $path ) => 'https://example.test/wp-json/' . $path );

		$a = new \WP_Post( array( 'ID' => 41, 'post_type' => 'wp_block', 'post_status' => 'publish' ) );
		$b = new \WP_Post( array( 'ID' => 42, 'post_type' => 'wp_block', 'post_status' => 'publish' ) );
		Functions\when( 'get_post' )->alias( static fn ( $id ) => 41 === $id ? $a : $b );

		$interceptor = new Interceptor( new Trash(), new Users() );
		$interceptor->pre_delete_post( null, $a, true );
		$interceptor->pre_delete_post( null, $b, true );

		$request = new class() extends \WP_REST_Request {
			public function get_method() {
				return 'DELETE';
			}
		};

		$first  = $interceptor->annotate_response( new \WP_REST_Response( array( 'deleted' => true, 'previous' => array( 'id' => 41 ) ) ), null, $request );
		$second = $interceptor->annotate_response( new \WP_REST_Response( array( 'deleted' => true, 'previous' => array( 'id' => 42 ) ) ), null, $request );

		$this->assertSame( 41, $first->get_data()['axle_trash']['id'] );
		$this->assertSame( 42, $second->get_data()['axle_trash']['id'] );
	}

	public function test_a_delete_that_was_not_parked_gets_no_restore_link(): void {
		Actions\expectDone( 'axle_trash_parked' )->once();
		Functions\when( 'get_current_user_id' )->justReturn( 3 );
		Functions\when( 'clean_post_cache' )->justReturn( null );
		Functions\when( 'update_post_meta' )->justReturn( true );
		Functions\when( 'doing_action' )->justReturn( false );
		Functions\when( 'rest_url' )->alias( static fn ( $path ) => 'https://example.test/wp-json/' . $path );

		$a = new \WP_Post( array( 'ID' => 41, 'post_type' => 'wp_block', 'post_status' => 'publish' ) );
		Functions\when( 'get_post' )->justReturn( $a );

		$interceptor = new Interceptor( new Trash(), new Users() );
		$interceptor->pre_delete_post( null, $a, true );

		$request = new class() extends \WP_REST_Request {
			public function get_method() {
				return 'DELETE';
			}
		};

		$other = $interceptor->annotate_response( new \WP_REST_Response( array( 'deleted' => true, 'previous' => array( 'id' => 99 ) ) ), null, $request );
		$own   = $interceptor->annotate_response( new \WP_REST_Response( array( 'deleted' => true, 'previous' => array( 'id' => 41 ) ) ), null, $request );

		$this->assertArrayNotHasKey( 'axle_trash', $other->get_data() );
		$this->assertSame( 41, $own->get_data()['axle_trash']['id'] );
	}
}
