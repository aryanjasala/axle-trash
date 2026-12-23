<?php
/**
 * Per-item rights: a site rule on one item is respected for every kind, and so is the right to
 * move the newer item to the trash when a restore replaces it.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash\Tests\Unit;

use AryanX\Axle\Trash\Items;
use AryanX\Axle\Trash\Rest\Controller;
use AryanX\Axle\Trash\Status;
use AryanX\Axle\Trash\Trash;
use Brain\Monkey\Functions;

/**
 * A database that records the updates it is asked to make.
 */
final class ItemPermissionsDb {
	public $posts = 'wp_posts';

	/** @var array */
	public $updates = array();

	public function update( $table, $data, $where ) {
		$this->updates[] = array( $data, $where );
		return 1;
	}
}

/**
 * Every kind needs the item's own `delete_post` check, and "replace" needs it on the live item too.
 */
final class ItemPermissionsTest extends TestCase {

	/**
	 * Capabilities the fake person holds.
	 *
	 * @var string[]
	 */
	private array $caps = array();

	/**
	 * Item IDs a site rule denies `delete_post` on.
	 *
	 * @var int[]
	 */
	private array $denied = array();

	/**
	 * The database.
	 *
	 * @var ItemPermissionsDb
	 */
	private $db;

	/**
	 * Post meta by post ID, then key.
	 *
	 * @var array<int, array<string, string>>
	 */
	private array $meta = array();

	protected function setUp(): void {
		parent::setUp();

		$this->caps   = array( 'edit_theme_options', 'delete_users', 'delete_posts', 'delete_others_posts', 'delete_published_posts', 'delete_private_posts' );
		$this->denied = array();
		$this->meta   = array();
		$this->db     = new ItemPermissionsDb();

		$GLOBALS['wpdb'] = $this->db;

		$this->stub_post_types();
		Functions\when( 'user_can' )->alias( fn ( $user, $cap, $id = 0 ) => 'delete_post' === $cap ? ! in_array( $id, $this->denied, true ) : in_array( $cap, $this->caps, true ) );
		Functions\when( 'current_user_can' )->alias( fn ( $cap ) => in_array( $cap, $this->caps, true ) );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'get_post_meta' )->alias( fn ( $id, $key ) => $this->meta[ $id ][ $key ] ?? '' );
		Functions\when( 'rest_authorization_required_code' )->justReturn( 403 );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	private function parked( string $type, int $id = 20, string $was = 'publish' ): \WP_Post {
		$this->meta[ $id ][ Status::META_STATUS ] = $was;

		return new \WP_Post(
			array(
				'ID'          => $id,
				'post_type'   => $type,
				'post_name'   => 'home',
				'post_status' => Status::STATUS,
				'post_author' => 3,
			)
		);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function kinds(): array {
		return array(
			'template'      => array( 'wp_template' ),
			'template part' => array( 'wp_template_part' ),
			'navigation'    => array( 'wp_navigation' ),
			'font family'   => array( 'wp_font_family' ),
			'classic menu'  => array( Status::MENU ),
			'widget'        => array( Status::WIDGET ),
			'user snapshot' => array( Status::SNAPSHOT ),
		);
	}

	/**
	 * @dataProvider kinds
	 */
	public function test_a_site_rule_on_the_item_is_respected_for_every_kind( string $type ): void {
		$post = $this->parked( $type );

		$this->assertTrue( Items::can( $post ) );

		$this->denied = array( 20 );

		$this->assertFalse( Items::can( $post ) );
	}

	/**
	 * @dataProvider kinds
	 */
	public function test_the_rest_route_respects_the_same_rule_for_every_kind( string $type ): void {
		$post       = $this->parked( $type );
		$controller = new Controller( new Trash() );
		$request    = new \WP_REST_Request( array( 'id' => 20 ) );
		Functions\when( 'get_post' )->justReturn( $post );

		$this->assertTrue( $controller->can_restore( $request ) );

		$this->denied = array( 20 );

		$this->assertInstanceOf( \WP_Error::class, $controller->can_restore( $request ) );
	}

	public function test_the_kind_capability_still_applies_on_top_of_the_item_rule(): void {
		$this->caps = array( 'delete_posts', 'delete_others_posts' );

		$this->assertFalse( Items::can( $this->parked( 'wp_template' ) ) );
	}

	public function test_an_item_that_came_out_of_core_trash_published_needs_the_published_right(): void {
		$post                                    = $this->parked( 'wp_block', 20, 'trash' );
		$this->meta[20]['_wp_trash_meta_status'] = 'publish';
		$this->caps                              = array( 'delete_posts', 'delete_others_posts' );

		$this->assertFalse( Items::can( $post ) );

		$this->caps[] = 'delete_published_posts';

		$this->assertTrue( Items::can( $post ) );
	}

	public function test_a_draft_that_came_out_of_core_trash_does_not_need_it(): void {
		$post                                    = $this->parked( 'wp_block', 20, 'trash' );
		$this->meta[20]['_wp_trash_meta_status'] = 'draft';
		$this->caps                              = array( 'delete_posts', 'delete_others_posts' );

		$this->assertTrue( Items::can( $post ) );
	}

	public function test_can_replace_checks_the_live_item_and_the_kind_capability(): void {
		$live = new \WP_Post( array( 'ID' => 30, 'post_type' => 'wp_template', 'post_status' => 'publish' ) );

		$this->assertTrue( Items::can_replace( $live ) );

		$this->denied = array( 30 );
		$this->assertFalse( Items::can_replace( $live ) );

		$this->denied = array();
		$this->caps   = array( 'delete_posts' );
		$this->assertFalse( Items::can_replace( $live ) );

		$this->assertFalse( Items::can_replace( new \WP_Post( array( 'ID' => 31, 'post_type' => 'axle_book' ) ) ) );
	}

	/**
	 * A parked template (20) with a live one (30) that took its name.
	 */
	private function with_a_conflict(): void {
		$parked = $this->parked( 'wp_template' );
		$live   = new \WP_Post( array( 'ID' => 30, 'post_type' => 'wp_template', 'post_name' => 'home', 'post_status' => 'publish' ) );

		Functions\when( 'get_post' )->alias( static fn ( $id ) => 20 === (int) $id ? $parked : $live );
		Functions\when( 'get_posts' )->justReturn( array( $live ) );
		Functions\when( 'delete_post_meta' )->justReturn( true );
		Functions\when( 'update_post_meta' )->justReturn( true );
		Functions\when( 'add_post_meta' )->justReturn( true );
		Functions\when( 'clean_post_cache' )->justReturn( null );
		Functions\when( 'get_post_status_object' )->justReturn( new \stdClass() );
		Functions\when( 'wp_get_object_terms' )->justReturn( array() );
	}

	public function test_replace_is_refused_when_the_live_item_cannot_be_moved_to_the_trash(): void {
		$this->with_a_conflict();
		$this->denied = array( 30 );

		$result = ( new Trash() )->restore( 20, true );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'axle_trash_conflict_denied', $result->get_error_code() );
		$this->assertSame( array( 'status' => 403 ), $result->get_error_data() );
		$this->assertSame( array(), $this->db->updates );
	}

	public function test_a_plain_restore_is_refused_the_same_way_and_does_not_name_the_item(): void {
		$this->with_a_conflict();
		$this->denied = array( 30 );

		$result = ( new Trash() )->restore( 20 );

		$this->assertSame( 'axle_trash_conflict_denied', $result->get_error_code() );
		$this->assertArrayNotHasKey( 'conflict', $result->get_error_data() );
	}

	public function test_replace_goes_ahead_when_both_items_are_allowed(): void {
		$this->with_a_conflict();

		$this->assertTrue( ( new Trash() )->restore( 20, true ) );
		$this->assertCount( 2, $this->db->updates );
	}

	public function test_without_replace_a_permitted_conflict_still_asks(): void {
		$this->with_a_conflict();

		$result = ( new Trash() )->restore( 20 );

		$this->assertSame( 'axle_trash_conflict', $result->get_error_code() );
		$this->assertSame( array(), $this->db->updates );
	}

	public function test_wp_cli_is_not_blocked(): void {
		$this->with_a_conflict();
		$this->denied = array( 30 );

		$this->assertTrue( ( new Trash() )->restore( 20, true, false ) );
	}

	public function test_the_rest_route_refuses_replace_before_anything_runs(): void {
		$this->with_a_conflict();
		$this->denied = array( 30 );
		$controller   = new Controller( new Trash() );

		$denied = $controller->can_restore( new \WP_REST_Request( array( 'id' => 20, 'replace' => true ) ) );

		$this->assertInstanceOf( \WP_Error::class, $denied );
		$this->assertSame( 'axle_trash_conflict_denied', $denied->get_error_code() );
		$this->assertSame( 403, $denied->get_error_data()['status'] );

		$this->assertTrue( $controller->can_restore( new \WP_REST_Request( array( 'id' => 20 ) ) ) );

		$this->denied = array();

		$this->assertTrue( $controller->can_restore( new \WP_REST_Request( array( 'id' => 20, 'replace' => true ) ) ) );
	}
}
