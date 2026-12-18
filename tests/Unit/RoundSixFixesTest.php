<?php
/**
 * Round 6 fixes: one scan per page, one pass per request, restore out of core's trash,
 * batched REST deletes, and the keep-the-trash setting.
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
final class CountingWpdb {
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
final class RoundSixFixesTest extends TestCase {

	/** @var CountingWpdb */
	private $db;

	/** @var string[] */
	private array $caps = array();

	protected function setUp(): void {
		parent::setUp();

		$this->db         = new CountingWpdb();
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

	public function test_a_person_who_may_delete_everything_is_read_with_sql_alone(): void {
		$this->caps = array( 'edit_theme_options', 'delete_users', 'delete_posts', 'delete_others_posts', 'delete_published_posts', 'delete_private_posts' );
		Functions\expect( 'get_posts' )->never();

		$counts = Items::counts();

		$this->assertSame( 1, $this->db->grouped );
		$this->assertSame( 6, $counts['all'] );
		$this->assertSame( 5, $counts['site-editor'] );
		$this->assertSame( 1, $counts['users'] );
		$this->assertSame( 0, $counts['fonts'] );
	}

	public function test_kinds_a_person_may_not_delete_are_not_counted(): void {
		$this->caps = array( 'edit_theme_options', 'delete_posts', 'delete_others_posts', 'delete_published_posts', 'delete_private_posts' );

		$counts = Items::counts();

		$this->assertSame( 5, $counts['all'] );
		$this->assertSame( 0, $counts['users'] );
	}

	public function test_an_author_falls_back_to_one_checked_pass_that_runs_once(): void {
		$this->caps = array( 'delete_posts' );
		$calls      = 0;
		Functions\when( 'get_posts' )->alias(
			static function () use ( &$calls ) {
				++$calls;
				return array();
			}
		);

		Items::counts();
		Items::page( '', 1, 20 );
		Items::visible();

		$this->assertSame( 1, $calls );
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

	public function test_keep_the_trash_is_saved_and_off_by_default(): void {
		$this->assertFalse( Settings::saved()['keep'] );

		Functions\when( 'sanitize_key' )->alias( static fn ( $key ) => strtolower( (string) $key ) );
		Settings::save( array( 'kinds' => array( 'pattern' ), 'retention' => 5, 'keep' => true ) );

		$this->assertTrue( Settings::saved()['keep'] );
	}
}
