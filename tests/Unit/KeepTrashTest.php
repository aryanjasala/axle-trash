<?php
/**
 * The "Keep the trash" setting is saved and off by default.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash\Tests\Unit;

use AryanX\Axle\Trash\Settings;
use Brain\Monkey\Functions;

/**
 * Keep the trash on uninstall.
 */
final class KeepTrashTest extends TestCase {

	public function test_keep_the_trash_is_off_by_default(): void {
		$this->assertFalse( Settings::saved()['keep'] );
	}

	public function test_keep_the_trash_is_saved(): void {
		Functions\when( 'sanitize_key' )->alias( static fn ( $key ) => strtolower( (string) $key ) );
		Settings::save(
			array(
				'kinds'     => array( 'pattern' ),
				'retention' => 5,
				'keep'      => true,
			)
		);

		$this->assertTrue( Settings::saved()['keep'] );
	}
}
