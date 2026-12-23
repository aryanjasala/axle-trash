<?php
/**
 * A delete another plugin blocks keeps the held files.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash\Tests\Unit;

use AryanX\Axle\Trash\Media;
use AryanX\Axle\Trash\Status;
use AryanX\Axle\Trash\Trash;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

/**
 * The files go only after the attachment is really gone.
 */
final class Round8_BlockedDeleteTest extends TestCase {

	public function test_a_blocked_delete_keeps_the_files_and_reports_it(): void {
		$post = new \WP_Post( array( 'ID' => 12, 'post_type' => 'attachment', 'post_status' => Status::STATUS ) );
		$fs   = new class() {
			public $method  = 'direct';
			public $deleted = array();
			public function is_dir() {
				return true;
			}
			public function delete( $path ) {
				$this->deleted[] = $path;
				return true;
			}
		};

		$GLOBALS['wp_filesystem'] = $fs;

		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'get_post_types' )->justReturn( array() );
		Functions\when( 'get_posts' )->justReturn( array() );
		Functions\when( 'get_post_meta' )->alias( static fn ( $id, $key ) => Media::META_FILES === $key ? '["2026/07/a.jpg"]' : '' );
		Functions\when( 'validate_file' )->justReturn( 0 );
		Functions\when( 'wp_upload_dir' )->justReturn( array( 'basedir' => '/up', 'error' => false ) );
		Functions\when( 'untrailingslashit' )->returnArg();
		Functions\when( 'WP_Filesystem' )->justReturn( true );
		Functions\when( 'delete_post_meta' )->justReturn( true );
		// Another plugin's pre_delete_attachment filter says no.
		Functions\when( 'wp_delete_post' )->justReturn( false );
		Actions\expectDone( 'axle_trash_deleted' )->never();

		$result = ( new Trash() )->purge( 12 );

		unset( $GLOBALS['wp_filesystem'] );

		$this->assertSame( array(), $fs->deleted );
		$this->assertInstanceOf( \WP_Error::class, $result );
	}
}
