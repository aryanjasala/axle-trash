<?php
/**
 * The held media files stay private, and Site Health says when they are not.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash\Tests\Unit;

use AryanX\Axle\Trash\Health\SiteHealth;
use AryanX\Axle\Trash\Media;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * The nginx rule and when the Site Health test is offered.
 */
final class HeldFilesPrivateTest extends TestCase {

	/**
	 * Stubs the uploads folder URL.
	 *
	 * @param string $url The uploads base URL.
	 */
	private function uploads( string $url ): void {
		Functions\when( 'wp_upload_dir' )->justReturn(
			array(
				'baseurl' => $url,
				'basedir' => '/var/www/wp-content/uploads',
				'error'   => false,
			)
		);
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
	}

	public function test_the_nginx_rule_uses_the_sites_own_uploads_path(): void {
		$this->uploads( 'https://example.test/wp-content/uploads' );

		$this->assertSame( 'location ^~ /wp-content/uploads/axle-trash/ { deny all; return 403; }', ( new Media() )->nginx_rule() );
	}

	public function test_the_nginx_rule_follows_a_moved_uploads_folder_and_a_site_in_a_folder(): void {
		$this->uploads( 'https://example.test/blog/files/sites/2/' );

		$this->assertSame( 'location ^~ /blog/files/sites/2/axle-trash/ { deny all; return 403; }', ( new Media() )->nginx_rule() );
	}

	public function test_the_nginx_rule_falls_back_when_the_url_has_no_path(): void {
		$this->uploads( 'https://cdn.example.test' );

		$this->assertSame( 'location ^~ /wp-content/uploads/axle-trash/ { deny all; return 403; }', ( new Media() )->nginx_rule() );
	}

	public function test_the_site_health_test_is_only_offered_when_media_is_kept(): void {
		$health = new SiteHealth();

		$this->options['axle_trash_settings'] = array( 'kinds' => array( 'template' ) );
		$this->assertArrayNotHasKey( 'async', $health->add_test( array() ) );

		$this->options['axle_trash_settings'] = array( 'kinds' => array( 'template', 'media' ) );
		$tests                                = $health->add_test( array() );
		$this->assertSame( 'axle-trash-media-private', $tests['async']['axle-trash-media-private']['test'] );
	}

	public function test_the_exposed_filter_decides_when_the_site_cannot_ask_itself(): void {
		$this->uploads( '' );
		Functions\when( 'WP_Filesystem' )->justReturn( false );
		Functions\when( 'untrailingslashit' )->alias( fn( $path ) => rtrim( $path, '/' ) );

		$this->assertNull( ( new Media() )->exposed() );

		Filters\expectApplied( 'axle_trash_media_exposed' )->twice()->with( null )->andReturn( false, true );
		$this->assertFalse( ( new Media() )->exposed() );
		$this->assertTrue( ( new Media() )->exposed() );
	}
}
