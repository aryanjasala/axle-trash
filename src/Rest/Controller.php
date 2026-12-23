<?php
/**
 * REST route that restores an item. The editor's Undo uses it.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash\Rest;

use AryanX\Axle\Trash\Items;
use AryanX\Axle\Trash\Service;
use AryanX\Axle\Trash\Status;
use AryanX\Axle\Trash\Trash;
use AryanX\Axle\Trash\Users;

defined( 'ABSPATH' ) || exit;

/**
 * POST /axle-trash/v1/items/{id}/restore. The check is the item's own delete check plus its kind's capability. Core's REST
 * nonce (or an application password) authenticates the caller; the permission callback decides.
 */
final class Controller implements Service {

	/**
	 * Parking and restoring.
	 *
	 * @var Trash
	 */
	private Trash $trash;

	/**
	 * Sets up the controller.
	 *
	 * @param Trash $trash Parking and restoring.
	 */
	public function __construct( Trash $trash ) {
		$this->trash = $trash;
	}

	/**
	 * Hooks the route.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Registers the route.
	 */
	public function routes(): void {
		register_rest_route(
			'axle-trash/v1',
			'/items/(?P<id>\d+)/restore',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'restore' ),
				'permission_callback' => array( $this, 'can_restore' ),
				'args'                => array(
					'id'      => array(
						'type'              => 'integer',
						'required'          => true,
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
					),
					'replace' => array(
						'type'              => 'boolean',
						'default'           => false,
						'sanitize_callback' => 'rest_sanitize_boolean',
					),
				),
			)
		);
	}

	/**
	 * Whether the person may restore this item. Two checks: the item's own delete check plus its
	 * kind's capability, and, for a restore that replaces a newer item, the right to move that item
	 * to the trash. A missing item answers the same way as a forbidden one. Trash::restore() makes
	 * the second check again, for every caller.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return bool|\WP_Error
	 */
	public function can_restore( \WP_REST_Request $request ) {
		$post = get_post( (int) $request->get_param( 'id' ) );

		if ( $post instanceof \WP_Post && Status::STATUS === $post->post_status && Items::can( $post ) ) {
			$conflict = (bool) $request->get_param( 'replace' ) ? $this->trash->conflict( $post ) : null;

			if ( $conflict instanceof \WP_Post && ! Items::can_replace( $conflict ) ) {
				return new \WP_Error( 'axle_trash_conflict_denied', $this->trash->message( 'conflict_denied' ), array( 'status' => 403 ) );
			}

			return true;
		}

		return new \WP_Error( 'rest_forbidden', __( 'You cannot restore this item.', 'axle-trash' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Restores the item.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function restore( \WP_REST_Request $request ) {
		$id    = (int) $request->get_param( 'id' );
		$users = new Users();
		$reset = $users->needs_reset( $id );
		$owner = $reset > 0 ? $reset : $users->summary( $id )['id'];

		$result = $this->trash->restore( $id, (bool) $request->get_param( 'replace' ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$data = array(
			'restored' => true,
			'id'       => $id,
		);

		if ( $reset > 0 ) {
			// The account came back with a new random password. Nothing is sent: the caller decides.
			$data['user_id']                 = $reset;
			$data['password_reset_required'] = true;
		}

		$returned = Users::returned( $owner );

		if ( null !== $returned ) {
			// Content that "Attribute all content to" had given away, handed back.
			$data['content_returned'] = $returned;
		}

		return new \WP_REST_Response( $data );
	}
}
