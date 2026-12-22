<?php
/**
 * A page of rows costs one scan of post content.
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
final class UsageScanDb {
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
final class UsageScanTest extends TestCase {

	/** @var UsageScanDb */
	private $db;

	/** @var string[] */
	private array $caps = array();

	protected function setUp(): void {
		parent::setUp();

		$this->db         = new UsageScanDb();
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

	public function test_a_page_of_patterns_costs_one_scan(): void {
		$this->db->ids = array( 100 );
		$this->caps    = array( 'edit_post' );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_post' )->alias(
			static fn ( $id ) => new \WP_Post(
				array(
					'ID'           => $id,
					'post_content' => '<!-- wp:group {"lock":{"move":true}} --><!-- wp:block {"lock":{"move":true},"ref":12} /--><!-- /wp:group -->',
				)
			)
		);

		$posts = array();
		foreach ( range( 11, 30 ) as $id ) {
			$posts[] = new \WP_Post( array( 'ID' => $id, 'post_type' => 'wp_block', 'post_status' => Status::STATUS ) );
		}

		$text = ( new Usage() )->describe_many( $posts );

		$this->assertSame( 1, $this->db->scans );
		$this->assertSame( 'Used in 1 post', $text[12] );
		$this->assertSame( '', $text[13] );
	}
}
