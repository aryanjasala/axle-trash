<?php
/**
 * Classic menus in the trash: when a delete is a menu delete, and when it is not.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash\Tests\Unit;

use AryanX\Axle\Trash\Interceptor;
use AryanX\Axle\Trash\Kinds;
use AryanX\Axle\Trash\Menus;
use AryanX\Axle\Trash\Status;
use AryanX\Axle\Trash\Trash;
use AryanX\Axle\Trash\Users;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * A database that records the status update and returns a taxonomy row.
 */
final class MenusWpdb {
	public $posts         = 'wp_posts';
	public $term_taxonomy = 'wp_term_taxonomy';
	/** @var array */
	public $updates = array();

	public function update( $table, $data, $where ) {
		$this->updates[] = array( $data, $where );
		return 1;
	}

	public function prepare( $query ) {
		return $query;
	}

	public function get_row() {
		return array( 'term_taxonomy_id' => 33, 'description' => '', 'parent' => 0, 'count' => 2 );
	}
}

/**
 * The menu delete detection and the snapshot.
 */
final class MenusTest extends TestCase {

	private Menus $menus;

	/** @var array<string, mixed> */
	private array $meta = array();

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['wpdb'] = new MenusWpdb();
		$this->menus     = new Menus( new Trash() );
		$this->meta      = array();

		Functions\when( 'get_current_user_id' )->justReturn( 3 );
		Functions\when( 'clean_post_cache' )->justReturn( null );
		Functions\when( 'update_post_meta' )->alias(
			function ( $id, $key, $value ) {
				$this->meta[ $id ][ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_slash' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( static fn ( $v, $f = 0 ) => json_encode( $v, $f ) );
		Functions\when( 'get_term_meta' )->justReturn( array( 'color' => array( 'red' ) ) );
		Functions\when( 'maybe_serialize' )->returnArg();
		Functions\when( 'get_objects_in_term' )->justReturn( array( 71, 72 ) );
		Functions\when( 'get_nav_menu_locations' )->justReturn( array( 'primary' => 9, 'footer' => 4 ) );
		Functions\when( 'get_option' )->justReturn( array( 'auto_add' => array( 9 ) ) );
		Functions\when( 'wp_insert_post' )->justReturn( 500 );
		Functions\when( 'wp_debug_backtrace_summary' )->justReturn( array( 'wp_delete_nav_menu', 'wp_delete_post' ) );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	private function item( int $id = 71, string $type = 'nav_menu_item' ): \WP_Post {
		return new \WP_Post( array( 'ID' => $id, 'post_type' => $type, 'post_status' => 'publish', 'post_author' => 2 ) );
	}

	private function term(): \WP_Term {
		return new \WP_Term( array( 'term_id' => 9, 'name' => 'Main menu', 'slug' => 'main-menu', 'term_group' => 0 ) );
	}

	public function test_a_single_item_removed_from_a_menu_is_not_parked(): void {
		$this->options['axle_trash_settings'] = array( 'kinds' => array( 'menu' ), 'retention' => 30 );
		Functions\expect( 'wp_get_object_terms' )->never();

		$this->assertFalse( $this->menus->park_item( $this->item(), true ) );
	}

	public function test_an_item_removed_by_saving_the_menu_is_not_parked(): void {
		$this->options['axle_trash_settings'] = array( 'kinds' => array( 'menu' ), 'retention' => 30 );
		Functions\when( 'wp_get_object_terms' )->justReturn( array( 9 ) );
		Functions\when( 'get_term' )->justReturn( $this->term() );
		// Appearance > Menus removes an item with the same call core uses to delete a menu.
		Functions\when( 'wp_debug_backtrace_summary' )->justReturn( array( 'wp_nav_menu_update_menu_items', 'wp_delete_post' ) );
		Actions\expectDone( 'axle_trash_menu_parked' )->never();

		$this->assertFalse( $this->menus->park_item( $this->item() ) );
	}

	public function test_an_item_in_two_menus_is_not_a_menu_delete(): void {
		$this->options['axle_trash_settings'] = array( 'kinds' => array( 'menu' ), 'retention' => 30 );
		Functions\when( 'wp_get_object_terms' )->justReturn( array( 9, 10 ) );

		$this->assertFalse( $this->menus->park_item( $this->item() ) );
	}

	public function test_an_item_deleted_with_its_menu_is_parked_with_a_snapshot(): void {
		$this->options['axle_trash_settings'] = array( 'kinds' => array( 'menu' ), 'retention' => 30 );
		Functions\when( 'wp_get_object_terms' )->justReturn( array( 9 ) );
		Functions\when( 'get_term' )->justReturn( $this->term() );
		Functions\when( 'wp_get_theme' )->justReturn( null );
		Actions\expectDone( 'axle_trash_menu_parked' )->once();
		Actions\expectDone( 'axle_trash_parked' )->twice();

		$this->assertTrue( $this->menus->park_item( $this->item( 71 ) ) );
		$this->assertTrue( $this->menus->park_item( $this->item( 72 ) ) );

		$saved = json_decode( $this->meta[500][ Status::META_MENU ], true );
		$this->assertSame( 'Main menu', $saved['term']['name'] );
		$this->assertSame( array( 'primary' ), $saved['locations'] );
		$this->assertTrue( $saved['auto_add'] );
		$this->assertSame( array( 71, 72 ), $saved['items'] );
		$this->assertSame( array( array( 'color', 'red' ) ), $saved['meta'] );
		$this->assertSame( 33, $saved['taxonomy']['term_taxonomy_id'] );
		$this->assertSame( 'publish', $this->meta[71][ Status::META_STATUS ] );
	}

	public function test_a_filter_can_keep_a_menu_out_of_the_trash(): void {
		$this->options['axle_trash_settings'] = array( 'kinds' => array( 'menu' ), 'retention' => 30 );
		Functions\when( 'wp_get_object_terms' )->justReturn( array( 9 ) );
		Functions\when( 'get_term' )->justReturn( $this->term() );
		Filters\expectApplied( 'axle_trash_park_menu' )->once()->andReturn( false );

		$this->assertFalse( $this->menus->park_item( $this->item() ) );
	}

	public function test_the_interceptor_hands_menu_items_to_the_menu_code(): void {
		$this->options['axle_trash_settings'] = array( 'kinds' => array( 'menu' ), 'retention' => 30 );
		Functions\when( 'wp_get_object_terms' )->justReturn( array( 9 ) );
		Functions\when( 'get_term' )->justReturn( $this->term() );
		Functions\when( 'doing_action' )->justReturn( false );
		Actions\expectDone( 'axle_trash_menu_parked' )->once();
		Actions\expectDone( 'axle_trash_parked' )->once();

		$interceptor = new Interceptor( new Trash(), new Users() );
		$post        = $this->item();

		$this->assertSame( $post, $interceptor->pre_delete_post( null, $post, false ) );
		$this->assertSame( 'axle_trash', $GLOBALS['wpdb']->updates[0][0]['post_status'] );
	}

	public function test_the_menu_kind_has_its_own_view_and_the_theme_capability(): void {
		$this->assertSame( 'menus', Kinds::all()['menu']['view'] );
		$this->assertSame( 'edit_theme_options', Kinds::all()['menu']['cap'] );
		$this->assertSame( 'menu', Kinds::for_post_type( Status::MENU ) );
	}
}
