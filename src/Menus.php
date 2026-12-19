<?php
/**
 * Deleted classic menus: the snapshot, and bringing them back with the same term ID.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash;

defined( 'ABSPATH' ) || exit;

/**
 * Saves a classic menu (its term, term meta, theme locations and item IDs) when it is deleted,
 * parks its items with their meta, and puts the menu back with the same term ID.
 *
 * `wp_delete_nav_menu()` has no hook before it starts. It asks `get_objects_in_term()` for the
 * items, deletes each with `wp_delete_post()`, then deletes the term. The first of those
 * calls marks the menu as being deleted, the first item delete makes the snapshot and parks
 * the item, and `pre_delete_term` covers a menu with no items and any path that skips the items.
 */
final class Menus {

	/**
	 * The menu whose delete has started, or zero.
	 *
	 * @var int
	 */
	private int $pending = 0;

	/**
	 * Snapshots made in this request, by menu term ID.
	 *
	 * @var array<int, int>
	 */
	private array $snapshots = array();

	/**
	 * Set while the plugin asks for a menu's items, so that question is not mistaken for a delete.
	 *
	 * @var bool
	 */
	private bool $busy = false;

	/**
	 * Parking.
	 *
	 * @var Trash
	 */
	private Trash $trash;

	/**
	 * Sets up menus.
	 *
	 * @param Trash $trash Parking.
	 */
	public function __construct( Trash $trash ) {
		$this->trash = $trash;
	}

	/**
	 * Marks a menu as being deleted. Core asks for a menu's items first, with one menu and the
	 * `nav_menu` taxonomy.
	 *
	 * @param mixed $object_ids IDs of the objects in the term. Returned unchanged.
	 * @param mixed $term_ids   The term IDs asked about.
	 * @param mixed $taxonomies The taxonomies asked about.
	 * @return mixed
	 */
	public function mark( $object_ids, $term_ids = array(), $taxonomies = array() ) {
		if ( $this->busy ) {
			return $object_ids;
		}

		$terms = array_values( array_filter( array_map( 'intval', (array) $term_ids ) ) );
		$names = array_map( 'strval', (array) $taxonomies );

		$this->pending = array( 'nav_menu' ) === $names && 1 === count( $terms ) && Settings::keeps( Kinds::MENU ) ? $terms[0] : 0;

		return $object_ids;
	}

	/**
	 * Parks a menu item that core is deleting together with its menu.
	 *
	 * @param \WP_Post $post The menu item.
	 * @return bool True when the item is parked, so core must stop.
	 */
	public function park_item( \WP_Post $post ): bool {
		if ( $this->pending <= 0 || ! in_array( $post->post_status, array( 'publish', 'draft', 'private' ), true ) ) {
			return false;
		}

		$menus = wp_get_object_terms( $post->ID, 'nav_menu', array( 'fields' => 'ids' ) );

		if ( ! is_array( $menus ) || ! in_array( $this->pending, array_map( 'intval', $menus ), true ) ) {
			return false;
		}

		$snapshot = $this->snapshot( $this->pending );

		return $snapshot > 0 && $this->trash->park( $post, $snapshot );
	}

	/**
	 * Makes sure a menu that is about to lose its term is saved, and parks any items it still has.
	 *
	 * @param mixed $term     The term ID.
	 * @param mixed $taxonomy The taxonomy.
	 */
	public function before_term( $term, $taxonomy = '' ): void {
		if ( 'nav_menu' !== $taxonomy || ! Settings::keeps( Kinds::MENU ) ) {
			return;
		}

		$term_id  = (int) $term;
		$snapshot = $this->snapshot( $term_id );

		if ( $snapshot <= 0 ) {
			return;
		}

		foreach ( $this->items_of( $term_id ) as $item_id ) {
			$item = get_post( $item_id );

			if ( $item instanceof \WP_Post && Status::STATUS !== $item->post_status && 'nav_menu_item' === $item->post_type ) {
				$this->trash->park( $item, $snapshot );
			}
		}
	}

	/**
	 * Ends the menu delete.
	 */
	public function done(): void {
		$this->pending = 0;
	}

	/**
	 * Saves a menu once per request.
	 *
	 * @param int $term_id The menu's term ID.
	 * @return int The snapshot's post ID, or zero when it could not be saved or someone vetoed it.
	 */
	private function snapshot( int $term_id ): int {
		if ( isset( $this->snapshots[ $term_id ] ) ) {
			return $this->snapshots[ $term_id ];
		}

		$term = get_term( $term_id, 'nav_menu' );

		if ( ! $term instanceof \WP_Term ) {
			return 0;
		}

		/**
		 * Filters whether a classic menu about to be deleted is kept in the trash.
		 *
		 * @param bool     $park Whether to keep the menu with its items. Default true.
		 * @param \WP_Term $term The menu.
		 */
		if ( ! apply_filters( 'axle_trash_park_menu', true, $term ) ) {
			$this->snapshots[ $term_id ] = 0;

			return 0;
		}

		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT term_taxonomy_id, description, parent, count FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = 'nav_menu'", $term_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The raw taxonomy row, so the menu comes back with the same IDs.

		$meta = array();

		foreach ( (array) get_term_meta( $term_id ) as $key => $values ) {
			foreach ( (array) $values as $value ) {
				$meta[] = array( (string) $key, (string) maybe_serialize( $value ) );
			}
		}

		$items = $this->items_of( $term_id );
		$auto  = (array) ( get_option( 'nav_menu_options', array() )['auto_add'] ?? array() );
		$data  = array(
			'term'      => array(
				'term_id'    => (int) $term->term_id,
				'name'       => (string) $term->name,
				'slug'       => (string) $term->slug,
				'term_group' => (int) $term->term_group,
			),
			'taxonomy'  => is_array( $row ) ? $row : array(),
			'meta'      => $meta,
			'locations' => $this->locations_of( $term_id ),
			'auto_add'  => in_array( $term_id, array_map( 'intval', $auto ), true ),
			'items'     => $items,
		);

		$json = wp_json_encode( $data, JSON_INVALID_UTF8_SUBSTITUTE );

		if ( ! is_string( $json ) ) {
			return 0;
		}

		$id = wp_insert_post(
			array(
				'post_type'   => Status::MENU,
				'post_status' => Status::STATUS,
				'post_title'  => (string) $term->name,
				'post_name'   => 'menu-' . $term_id,
				'post_author' => get_current_user_id(),
			),
			true
		);

		if ( is_wp_error( $id ) ) {
			return 0;
		}

		$id = (int) $id;

		update_post_meta( $id, Status::META_MENU, wp_slash( $json ) );
		update_post_meta( $id, Status::META_BY, get_current_user_id() );
		update_post_meta( $id, Status::META_AT, time() );

		$this->snapshots[ $term_id ] = $id;

		/**
		 * Fires after a classic menu was saved in the trash, just before core deletes it.
		 *
		 * @param int      $snapshot The snapshot's post ID.
		 * @param \WP_Term $term     The menu.
		 * @param int      $items    How many items it had.
		 */
		do_action( 'axle_trash_menu_parked', $id, $term, count( $items ) );

		return $id;
	}

	/**
	 * The IDs of a menu's items, in order.
	 *
	 * @param int $term_id The menu's term ID.
	 * @return int[]
	 */
	private function items_of( int $term_id ): array {
		$this->busy = true;
		$ids        = get_objects_in_term( $term_id, 'nav_menu' );
		$this->busy = false;

		return is_array( $ids ) ? array_values( array_map( 'intval', $ids ) ) : array();
	}

	/**
	 * The theme locations a menu is assigned to, in the active theme.
	 *
	 * @param int $term_id The menu's term ID.
	 * @return string[] Location keys.
	 */
	private function locations_of( int $term_id ): array {
		if ( ! function_exists( 'get_nav_menu_locations' ) ) {
			return array();
		}

		$found = array();

		foreach ( (array) get_nav_menu_locations() as $location => $menu_id ) {
			if ( (int) $menu_id === $term_id ) {
				$found[] = (string) $location;
			}
		}

		return $found;
	}

	/**
	 * What a snapshot remembers, for the list.
	 *
	 * @param int $snapshot_id Snapshot post ID.
	 * @return array{name: string, term_id: int, items: int, locations: string[]}
	 */
	public function summary( int $snapshot_id ): array {
		$data = $this->data( $snapshot_id );
		$term = isset( $data['term'] ) && is_array( $data['term'] ) ? $data['term'] : array();

		return array(
			'name'      => isset( $term['name'] ) ? (string) $term['name'] : '',
			'term_id'   => isset( $term['term_id'] ) ? (int) $term['term_id'] : 0,
			'items'     => isset( $data['items'] ) && is_array( $data['items'] ) ? count( $data['items'] ) : 0,
			'locations' => isset( $data['locations'] ) && is_array( $data['locations'] ) ? array_map( 'strval', $data['locations'] ) : array(),
		);
	}

	/**
	 * Brings a menu back with the same term ID, its items, its term meta and its theme locations.
	 *
	 * @param int $snapshot_id Snapshot post ID.
	 * @return true|\WP_Error
	 */
	public function restore( int $snapshot_id ) {
		global $wpdb;

		$data = $this->data( $snapshot_id );
		$term = isset( $data['term'] ) && is_array( $data['term'] ) ? $data['term'] : array();

		if ( empty( $term['term_id'] ) || ! isset( $term['name'], $term['slug'] ) ) {
			return new \WP_Error( 'axle_trash_menu_data', __( 'This snapshot has no saved menu, so it cannot be restored.', 'axle-trash' ), array( 'status' => 410 ) );
		}

		$term_id = (int) $term['term_id'];

		if ( get_term( $term_id ) instanceof \WP_Term ) {
			return new \WP_Error( 'axle_trash_menu_id_taken', __( 'Something else has this menu ID now, so the menu cannot come back with it.', 'axle-trash' ), array( 'status' => 409 ) );
		}

		$name_taken = get_term_by( 'slug', (string) $term['slug'], 'nav_menu' ) || get_term_by( 'name', (string) $term['name'], 'nav_menu' );

		if ( $name_taken ) {
			return new \WP_Error( 'axle_trash_menu_name_taken', __( 'A menu with this name exists now. Rename or delete it first, then restore this one.', 'axle-trash' ), array( 'status' => 409 ) );
		}

		$tax   = isset( $data['taxonomy'] ) && is_array( $data['taxonomy'] ) ? $data['taxonomy'] : array();
		$tt_id = isset( $tax['term_taxonomy_id'] ) ? (int) $tax['term_taxonomy_id'] : 0;

		$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core has no API that inserts a term with a chosen ID.
			$wpdb->terms,
			array(
				'term_id'    => $term_id,
				'name'       => (string) $term['name'],
				'slug'       => (string) $term['slug'],
				'term_group' => isset( $term['term_group'] ) ? (int) $term['term_group'] : 0,
			)
		);

		if ( false === $inserted ) {
			return new \WP_Error( 'axle_trash_menu_insert', __( 'The database refused the menu.', 'axle-trash' ), array( 'status' => 500 ) );
		}

		$row = array(
			'term_id'     => $term_id,
			'taxonomy'    => 'nav_menu',
			'description' => isset( $tax['description'] ) ? (string) $tax['description'] : '',
			'parent'      => 0,
			'count'       => 0,
		);

		// The same term taxonomy ID when it is free, so nothing that stored it breaks.
		if ( $tt_id > 0 && ! $wpdb->get_var( $wpdb->prepare( "SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id = %d", $tt_id ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Checks the ID is free.
			$row['term_taxonomy_id'] = $tt_id;
		}

		$wpdb->insert( $wpdb->term_taxonomy, $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Same reason.

		foreach ( (array) ( $data['meta'] ?? array() ) as $pair ) {
			if ( is_array( $pair ) && isset( $pair[0], $pair[1] ) ) {
				add_term_meta( $term_id, (string) $pair[0], maybe_unserialize( (string) $pair[1] ) );
			}
		}

		clean_term_cache( $term_id, 'nav_menu' );

		$wanted = isset( $data['items'] ) && is_array( $data['items'] ) ? array_map( 'intval', $data['items'] ) : array();

		foreach ( $this->trash->batch_members( $snapshot_id ) as $member ) {
			if ( Status::STATUS === $member->post_status ) {
				$this->trash->unpark( $member );
			}
		}

		// Items keep their order, parents and links in their own meta. Only the menu link is rebuilt.
		foreach ( $wanted as $item_id ) {
			$item = get_post( $item_id );

			if ( $item instanceof \WP_Post && 'nav_menu_item' === $item->post_type ) {
				wp_set_object_terms( $item_id, array( $term_id ), 'nav_menu' );
			}
		}

		$this->restore_places( $term_id, $data );

		wp_delete_post( $snapshot_id, true );

		/** This action is documented in src/Trash.php. For a menu, the ID is the menu's term ID. */
		do_action( 'axle_trash_restored', $term_id, Kinds::MENU, null, false );

		return true;
	}

	/**
	 * Puts the menu back in the theme locations it had and in "automatically add new top-level pages",
	 * but only where nothing took its place meanwhile.
	 *
	 * @param int                  $term_id The restored menu's term ID.
	 * @param array<string, mixed> $data    The decoded snapshot.
	 */
	private function restore_places( int $term_id, array $data ): void {
		$saved = isset( $data['locations'] ) && is_array( $data['locations'] ) ? array_map( 'strval', $data['locations'] ) : array();

		if ( array() !== $saved && function_exists( 'get_registered_nav_menus' ) && function_exists( 'get_nav_menu_locations' ) ) {
			$known     = get_registered_nav_menus();
			$locations = (array) get_nav_menu_locations();
			$changed   = false;

			foreach ( $saved as $location ) {
				if ( isset( $known[ $location ] ) && empty( $locations[ $location ] ) ) {
					$locations[ $location ] = $term_id;
					$changed                = true;
				}
			}

			if ( $changed ) {
				set_theme_mod( 'nav_menu_locations', $locations );
			}
		}

		if ( ! empty( $data['auto_add'] ) ) {
			$options             = (array) get_option( 'nav_menu_options', array() );
			$auto                = array_map( 'intval', (array) ( $options['auto_add'] ?? array() ) );
			$auto[]              = $term_id;
			$options['auto_add'] = array_values( array_unique( $auto ) );
			update_option( 'nav_menu_options', $options );
		}
	}

	/**
	 * The decoded snapshot.
	 *
	 * @param int $snapshot_id Snapshot post ID.
	 * @return array<string, mixed>
	 */
	private function data( int $snapshot_id ): array {
		$json = get_post_meta( $snapshot_id, Status::META_MENU, true );
		$data = is_string( $json ) ? json_decode( $json, true ) : null;

		return is_array( $data ) ? $data : array();
	}
}
