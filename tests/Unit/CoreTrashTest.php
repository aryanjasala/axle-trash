<?php
/**
 * Restoring out of core's trash leaves core's delete clock behind.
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
final class CoreTrashDb {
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
final class CoreTrashTest extends TestCase {

	/** @var CoreTrashDb */
	private $db;

	/** @var string[] */
	private array $caps = array();

	protected function setUp(): void {
		parent::setUp();

		$this->db         = new CoreTrashDb();
		$GLOBALS['wpdb'] = $this->db;
		$this->caps      = array();

		Functions\when( 'wp_cache_get_last_changed' )->justReturn( '1' );
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'user_can' )->alias( fn ( $user, $cap ) => in_array( $cap, $this->caps, true ) );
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

	public function test_restoring_out_of_core_trash_does_not_go_back_to_trash(): void {
		$post = new \WP_Post( array( 'ID' => 8, 'post_type' => 'wp_block', 'post_status' => Status::STATUS ) );
		$meta = array(
			Status::META_STATUS => 'trash',
			'_wp_trash_meta_status' => 'publish',
		);
		$gone = array();

		Functions\when( 'get_post_meta' )->alias( static fn ( $id, $key ) => $meta[ $key ] ?? '' );
		Functions\when( 'delete_post_meta' )->alias(
			static function ( $id, $key ) use ( &$gone ) {
				$gone[] = $key;
				return true;
			}
		);
		Functions\when( 'get_post_status_object' )->justReturn( new \stdClass() );
		Functions\when( 'clean_post_cache' )->justReturn( null );

		( new Trash() )->unpark( $post );

		$this->assertSame( 'publish', $this->db->updates[0][0]['post_status'] );
		$this->assertContains( '_wp_trash_meta_time', $gone );
	}

	public function test_without_a_remembered_status_it_still_leaves_core_trash(): void {
		$post = new \WP_Post( array( 'ID' => 8, 'post_type' => 'wp_block', 'post_status' => Status::STATUS ) );

		Functions\when( 'get_post_meta' )->alias( static fn ( $id, $key ) => Status::META_STATUS === $key ? 'trash' : '' );
		Functions\when( 'delete_post_meta' )->justReturn( true );
		Functions\when( 'get_post_status_object' )->justReturn( new \stdClass() );
		Functions\when( 'clean_post_cache' )->justReturn( null );

		( new Trash() )->unpark( $post );

		$this->assertSame( 'publish', $this->db->updates[0][0]['post_status'] );
	}
}
