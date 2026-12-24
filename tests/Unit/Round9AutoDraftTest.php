<?php
/**
 * Core's cleanup of auto-drafts is left alone.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash\Tests\Unit;

use AryanX\Axle\Trash\Interceptor;
use AryanX\Axle\Trash\Trash;
use AryanX\Axle\Trash\Users;

/**
 * An auto-draft pattern or template that core deletes must not reach the trash.
 */
final class Round9AutoDraftTest extends TestCase {

	public function test_an_auto_draft_is_deleted_by_core(): void {
		$post = new \WP_Post(
			array(
				'ID'          => 12,
				'post_type'   => 'wp_block',
				'post_status' => 'auto-draft',
			)
		);

		$this->assertNull( ( new Interceptor( new Trash(), new Users() ) )->pre_delete_post( null, $post, true ) );
	}
}
