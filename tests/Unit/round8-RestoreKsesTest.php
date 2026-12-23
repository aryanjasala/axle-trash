<?php
/**
 * Restoring a deleted user's posts keeps their HTML, also with no signed-in user.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash\Tests\Unit;

use AryanX\Axle\Trash\Users;
use Brain\Monkey\Functions;

/**
 * Core's untrash runs the content through the save filters.
 */
final class Round8_RestoreKsesTest extends TestCase {

	public function test_untrash_does_not_strip_html_and_puts_the_filters_back(): void {
		$kses    = true;
		$content = '<p>Video</p><iframe src="https://example.test/v"></iframe>';

		Functions\when( 'has_filter' )->alias(
			static function () use ( &$kses ) {
				return $kses ? 10 : false;
			}
		);
		Functions\when( 'kses_remove_filters' )->alias(
			static function () use ( &$kses ) {
				$kses = false;
			}
		);
		Functions\when( 'kses_init_filters' )->alias(
			static function () use ( &$kses ) {
				$kses = true;
			}
		);
		Functions\when( 'get_post_meta' )->justReturn( 'publish' );
		Functions\when( 'wp_untrash_post' )->alias(
			static function () use ( &$kses, &$content ) {
				if ( $kses ) {
					$content = preg_replace( '#<iframe.*?</iframe>#', '', $content );
				}
			}
		);

		$method = new \ReflectionMethod( Users::class, 'untrash' );
		$method->setAccessible( true );
		$method->invoke( new Users(), new \WP_Post( array( 'ID' => 5, 'post_type' => 'post', 'post_status' => 'trash' ) ) );

		$this->assertStringContainsString( '<iframe', $content );
		$this->assertTrue( $kses );
	}
}
