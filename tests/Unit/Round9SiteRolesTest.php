<?php
/**
 * A user who was removed from one site of a network gets every role back.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash\Tests\Unit;

use AryanX\Axle\Trash\Status;
use AryanX\Axle\Trash\Users;
use Brain\Monkey\Functions;

/**
 * The account still exists on the network, so only the site membership comes back.
 */
final class Round9SiteRolesTest extends TestCase {

	public function test_every_role_comes_back(): void {
		$given = array();
		$user  = new class( $given ) extends \WP_User {
			/** @var array */
			public $given;
			public function __construct( array &$given ) {
				$this->given = &$given;
			}
			public function add_role( $role ) {
				$this->given[] = $role;
			}
		};

		Functions\when( 'get_post_meta' )->alias(
			static fn ( $id, $key ) => Status::META_USER === $key ? json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
				array(
					'row'   => array(
						'ID'         => 9,
						'user_login' => 'dana',
					),
					'roles' => array( 'editor', 'shop_manager' ),
				)
			) : ( Status::META_MOVED === $key ? array() : '' )
		);
		Functions\when( 'get_userdata' )->justReturn( $user );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'get_current_blog_id' )->justReturn( 2 );
		Functions\when( 'add_user_to_blog' )->alias(
			static function ( $blog, $id, $role ) use ( &$given ) {
				$given = array( $role );
				return true;
			}
		);
		Functions\when( 'get_post_types' )->justReturn( array( 'post' ) );
		Functions\when( 'get_posts' )->justReturn( array() );
		Functions\when( 'wp_delete_post' )->justReturn( true );

		$this->assertTrue( ( new Users() )->restore( 55 ) );
		$this->assertSame( array( 'editor', 'shop_manager' ), $given );
	}
}
