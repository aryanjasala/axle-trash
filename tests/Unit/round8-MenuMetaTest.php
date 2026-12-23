<?php
/**
 * A menu's term meta comes back as it was.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash\Tests\Unit;

use AryanX\Axle\Trash\Menus;
use AryanX\Axle\Trash\Status;
use AryanX\Axle\Trash\Trash;
use Brain\Monkey\Functions;

/**
 * Array values and backslashes survive delete and restore.
 */
final class Round8_MenuMetaTest extends TestCase {

	public function test_term_meta_is_the_same_after_delete_and_restore(): void {
		$original = array(
			'colours' => array( 'red', 'blue' ),
			'pattern' => '^\d+\\\\$',
		);
		// As WordPress stores it, and as get_term_meta() without a key returns it.
		$stored  = array(
			'colours' => array( serialize( $original['colours'] ) ),
			'pattern' => array( $original['pattern'] ),
		);
		$meta    = array();
		$written = array();

		$maybe_serialize = static function ( $v ) {
			// Core serialises arrays, and serialises an already serialised string a second time.
			return is_array( $v ) || ( is_string( $v ) && false !== @unserialize( $v ) ) ? serialize( $v ) : $v;
		};
		$unserialize     = static function ( $v ) {
			$out = is_string( $v ) ? @unserialize( $v ) : false;
			return false === $out ? $v : $out;
		};

		$GLOBALS['wpdb'] = new class() {
			public $terms         = 'wp_terms';
			public $term_taxonomy = 'wp_term_taxonomy';
			public function prepare( $query ) {
				return $query;
			}
			public function get_row() {
				return array();
			}
			public function insert() {
				return 1;
			}
		};

		Functions\when( 'get_term' )->alias(
			static function ( $id, $taxonomy = '' ) {
				return '' === $taxonomy ? null : new \WP_Term( array( 'term_id' => 9, 'name' => 'Main', 'slug' => 'main', 'term_group' => 0 ) );
			}
		);
		Functions\when( 'get_term_meta' )->justReturn( $stored );
		Functions\when( 'get_term_by' )->justReturn( false );
		Functions\when( 'maybe_serialize' )->alias( $maybe_serialize );
		Functions\when( 'maybe_unserialize' )->alias( $unserialize );
		Functions\when( 'wp_slash' )->alias( static fn ( $v ) => is_array( $v ) ? array_map( 'addslashes', $v ) : ( is_string( $v ) ? addslashes( $v ) : $v ) );
		Functions\when( 'add_term_meta' )->alias(
			static function ( $id, $key, $value ) use ( &$written, $maybe_serialize, $unserialize ) {
				// add_metadata() unslashes, then stores.
				$value           = is_array( $value ) ? array_map( 'stripslashes', $value ) : stripslashes( $value );
				$written[ $key ] = $unserialize( $maybe_serialize( $value ) );
				return 1;
			}
		);
		Functions\when( 'get_objects_in_term' )->justReturn( array() );
		Functions\when( 'get_nav_menu_locations' )->justReturn( array() );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'wp_json_encode' )->alias( static fn ( $v, $f = 0 ) => json_encode( $v, $f ) );
		Functions\when( 'wp_insert_post' )->justReturn( 500 );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'update_post_meta' )->alias(
			static function ( $id, $key, $value ) use ( &$meta ) {
				$meta[ $key ] = stripslashes( (string) $value );
				return true;
			}
		);
		Functions\when( 'get_post_meta' )->alias(
			static function ( $id, $key ) use ( &$meta ) {
				return $meta[ $key ] ?? '';
			}
		);
		Functions\when( 'clean_term_cache' )->justReturn( null );
		Functions\when( 'get_posts' )->justReturn( array() );
		Functions\when( 'get_post_types' )->justReturn( array() );
		Functions\when( 'wp_delete_post' )->justReturn( true );

		$this->options['axle_trash_settings'] = array( 'kinds' => array( 'menu' ), 'retention' => 30 );

		$menus = new Menus( new Trash() );
		$menus->before_term( 9, 'nav_menu' );
		$this->assertTrue( $menus->restore( 500 ) );

		$this->assertSame( $original, $written );

		unset( $GLOBALS['wpdb'] );
	}
}
