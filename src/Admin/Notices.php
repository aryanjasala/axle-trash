<?php
/**
 * The "Moved to Tools > Trash" notice on the Users screen.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash\Admin;

use AryanX\Axle\Trash\Interceptor;
use AryanX\Axle\Trash\Items;
use AryanX\Axle\Trash\Service;
use AryanX\Axle\Trash\Status;
use AryanX\Axle\Trash\Users;

defined( 'ABSPATH' ) || exit;

/**
 * After Users > Delete, says where the account went and offers Undo.
 */
final class Notices implements Service {

	/**
	 * Hooks the notice.
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'users_notice' ) );
	}

	/**
	 * Prints the notice on the page core redirects to after a delete.
	 */
	public function users_notice(): void {
		global $pagenow;

		// Core's own flag on the page it redirects to after a delete.
		$update = Request::key( 'update' );

		if ( 'users.php' !== $pagenow || ! in_array( $update, array( 'del', 'del_many' ), true ) ) {
			return;
		}

		$uid  = get_current_user_id();
		$list = get_transient( Interceptor::RECENT . $uid );

		if ( ! is_array( $list ) || array() === $list ) {
			return;
		}

		delete_transient( Interceptor::RECENT . $uid );

		$links = array();
		$gave  = false;

		foreach ( $list as $id ) {
			$post = get_post( (int) $id );

			if ( ! $post instanceof \WP_Post || Status::STATUS !== $post->post_status || ! Items::can( $post ) ) {
				continue;
			}

			$row     = Items::describe( $post );
			$gave    = $gave || ( new Users() )->summary( (int) $post->ID )['moved'] > 0;
			$links[] = sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( Page::restore_url( (int) $post->ID ) ),
				esc_html(
					/* translators: %s: a user's name. */
					sprintf( __( 'Undo for %s', 'axle-trash' ), $row['title'] )
				)
			);
		}

		if ( array() === $links ) {
			return;
		}

		printf(
			'<div class="notice notice-info is-dismissible"><p>%1$s %2$s</p></div>',
			esc_html( $gave ? __( 'Moved to Tools > Trash. The account stays there until you restore it or the retention runs out. Restoring it also hands back the content you attributed to someone else, as long as it was not edited since.', 'axle-trash' ) : __( 'Moved to Tools > Trash. The account and what was deleted with it stay there until you restore it or the retention runs out.', 'axle-trash' ) ),
			wp_kses( implode( ' &middot; ', $links ), array( 'a' => array( 'href' => array() ) ) )
		);
	}
}
