<?php
/**
 * Media files that wait in the trash.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash\Tests\Unit;

use AryanX\Axle\Trash\Kinds;
use AryanX\Axle\Trash\Media;
use AryanX\Axle\Trash\Settings;
use Brain\Monkey\Functions;

/**
 * Which files move, and the media kind being opt in.
 */
final class MediaTest extends TestCase {

	/**
	 * Stubs the attachment's meta.
	 *
	 * @param array<string, mixed> $meta   Image metadata.
	 * @param array<int, mixed>    $backup Backup sizes.
	 */
	private function attachment( array $meta, array $backup = array() ): void {
		Functions\when( 'get_post_meta' )->alias(
			static function ( $id, $key ) use ( $backup ) {
				if ( '_wp_attached_file' === $key ) {
					return '2026/12/photo.jpg';
				}

				return '_wp_attachment_backup_sizes' === $key ? $backup : '';
			}
		);
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( $meta );
		Functions\when( 'validate_file' )->alias( static fn ( $file ) => false !== strpos( (string) $file, '..' ) ? 1 : 0 );
	}

	public function test_every_generated_size_and_backup_moves_with_the_original(): void {
		$this->attachment(
			array(
				'file'           => '2026/12/photo.jpg',
				'original_image' => 'photo-original.jpg',
				'sizes'          => array(
					'thumbnail' => array( 'file' => 'photo-150x150.jpg' ),
					'medium'    => array(
						'file'    => 'photo-300x200.jpg',
						'sources' => array( 'image/webp' => array( 'file' => 'photo-300x200.webp' ) ),
					),
				),
			),
			array( 'full-orig' => array( 'file' => 'photo-edited.jpg' ) )
		);

		$this->assertSame(
			array(
				'2026/12/photo.jpg',
				'2026/12/photo-original.jpg',
				'2026/12/photo-150x150.jpg',
				'2026/12/photo-300x200.jpg',
				'2026/12/photo-300x200.webp',
				'2026/12/photo-edited.jpg',
			),
			( new Media() )->files( 12 )
		);
	}

	public function test_a_path_that_leaves_the_uploads_folder_is_never_moved(): void {
		$this->attachment( array( 'sizes' => array( 'x' => array( 'file' => '../../wp-config.php' ) ) ) );

		$this->assertSame( array( '2026/12/photo.jpg' ), ( new Media() )->files( 12 ) );
	}

	public function test_the_trash_folder_itself_is_never_moved(): void {
		$this->attachment( array( 'file' => 'axle-trash/3/photo.jpg' ) );

		$this->assertSame( array( '2026/12/photo.jpg' ), ( new Media() )->files( 12 ) );
	}

	public function test_the_media_kind_is_off_until_it_is_ticked(): void {
		$this->assertNotContains( Kinds::MEDIA, Settings::saved()['kinds'] );
	}
}
