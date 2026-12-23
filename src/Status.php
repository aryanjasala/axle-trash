<?php
/**
 * The internal post status and the record type the plugin uses.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the `axle_trash` post status and the `axle_trash_user` record type.
 *
 * A parked post keeps its ID, its terms, its meta, its comments and its
 * children. Only its status changes, to one nothing on the site queries for:
 * the status is internal and excluded from search, and WordPress reads block
 * templates, synced patterns, navigation menus and fonts by status. Because the
 * row still exists, its ID stays reserved and every `ref` that points at it
 * resolves again after a restore.
 */
final class Status implements Service {

	/** The post status of everything parked. */
	public const STATUS = 'axle_trash';

	/** The post type of a deleted user's snapshot (at most 20 characters). */
	public const SNAPSHOT = 'axle_trash_user';

	/** The post type of a deleted classic menu's snapshot (at most 20 characters). */
	public const MENU = 'axle_trash_menu';

	/** A menu snapshot's saved term, theme locations and item IDs, as JSON. */
	public const META_MENU = '_axle_trash_menu';

	/** The post type of a removed widget's snapshot (at most 20 characters). */
	public const WIDGET = 'axle_trash_widget';

	/** A widget snapshot's saved settings, widget area and place, as JSON. */
	public const META_WIDGET = '_axle_trash_widget';

	/** The status the item had before it was parked. */
	public const META_STATUS = '_axle_trash_status';

	/** The user ID that deleted it (0 for WP-CLI, cron or unknown). */
	public const META_BY = '_axle_trash_by';

	/** When it was parked, as a Unix timestamp. */
	public const META_AT = '_axle_trash_at';

	/** The theme a template or part belonged to. */
	public const META_THEME = '_axle_trash_theme';

	/** The ID of the snapshot or font family this item travels with. */
	public const META_BATCH = '_axle_trash_batch';

	/** Post IDs a deleted user's content was handed to someone else: one row per 1000, comma separated. */
	public const META_MOVED = '_axle_trash_moved';

	/** How many post IDs were recorded in `META_MOVED`. */
	public const META_MOVED_N = '_axle_trash_moved_n';

	/** A snapshot's account email, lower case, so the privacy tools can find it. */
	public const META_EMAIL = '_axle_trash_email';

	/** A snapshot's saved user row, user meta and the "Delete all content" choice, as JSON. */
	public const META_USER = '_axle_trash_user';

	/**
	 * Hooks the registrations.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'registrations' ), 0 );
	}

	/**
	 * Registers the status and the record type.
	 */
	public function registrations(): void {
		register_post_status(
			self::STATUS,
			array(
				'label'                     => _x( 'Axle trash', 'post status', 'axle-trash' ),
				'public'                    => false,
				'private'                   => false,
				'protected'                 => false,
				'internal'                  => true,
				'exclude_from_search'       => true,
				'show_in_admin_all_list'    => false,
				'show_in_admin_status_list' => false,
			)
		);

		register_post_type(
			self::MENU,
			array(
				'label'               => __( 'Deleted menus', 'axle-trash' ),
				'public'              => false,
				'publicly_queryable'  => false,
				'show_ui'             => false,
				'show_in_rest'        => false,
				'exclude_from_search' => true,
				'rewrite'             => false,
				'query_var'           => false,
				'supports'            => array( 'title' ),
				'can_export'          => false,
				'delete_with_user'    => false,
				'map_meta_cap'        => true,
				'capabilities'        => self::capabilities( 'edit_theme_options' ),
			)
		);

		register_post_type(
			self::WIDGET,
			array(
				'label'               => __( 'Removed widgets', 'axle-trash' ),
				'public'              => false,
				'publicly_queryable'  => false,
				'show_ui'             => false,
				'show_in_rest'        => false,
				'exclude_from_search' => true,
				'rewrite'             => false,
				'query_var'           => false,
				'supports'            => array( 'title' ),
				'can_export'          => false,
				'delete_with_user'    => false,
				'map_meta_cap'        => true,
				'capabilities'        => self::capabilities( 'edit_theme_options' ),
			)
		);

		register_post_type(
			self::SNAPSHOT,
			array(
				'label'               => __( 'Deleted users', 'axle-trash' ),
				'public'              => false,
				'publicly_queryable'  => false,
				'show_ui'             => false,
				'show_in_rest'        => false,
				'exclude_from_search' => true,
				'rewrite'             => false,
				'query_var'           => false,
				'supports'            => array( 'title' ),
				'can_export'          => false,
				'delete_with_user'    => false,
				'map_meta_cap'        => true,
				'capabilities'        => self::capabilities( 'delete_users' ),
			)
		);
	}

	/**
	 * The capabilities of a snapshot type, all mapped to one. With `map_meta_cap` on, core's
	 * `delete_post` check on a snapshot reduces to this capability and any site rule on top.
	 *
	 * @param string $cap The capability that stands for the snapshot.
	 * @return array<string, string>
	 */
	private static function capabilities( string $cap ): array {
		$keys = array(
			'create_posts',
			'delete_posts',
			'delete_others_posts',
			'delete_private_posts',
			'delete_published_posts',
			'edit_posts',
			'edit_others_posts',
			'edit_private_posts',
			'edit_published_posts',
			'publish_posts',
			'read_private_posts',
		);

		return array_fill_keys( $keys, $cap );
	}
}
