<?php
/**
 * What is in the trash, and who may see it.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash;

defined( 'ABSPATH' ) || exit;

/**
 * Lists parked items. Every list is cut down to the items the person could have deleted
 * before anything is counted, shown or returned: nothing about other items leaks.
 */
final class Items {

	/**
	 * The slow-path list, for the current user and until a post changes.
	 *
	 * @var array<string, \WP_Post[]>
	 */
	private static array $memo = array();

	/**
	 * Whether the person may see and act on an item. Every kind needs the check core makes for a
	 * delete, against the item itself. A kind whose capability is not `delete_post` needs that
	 * capability as well, so the kind's capability can narrow the item's rule but never widen it.
	 *
	 * @param \WP_Post $post       The parked post.
	 * @param int|null $user_id    The user. Null means the current user.
	 * @param bool     $check_caps False for WP-CLI, which runs with full rights.
	 * @return bool
	 */
	public static function can( \WP_Post $post, ?int $user_id = null, bool $check_caps = true ): bool {
		$kind = Status::SNAPSHOT === $post->post_type ? Kinds::USER : Kinds::for_post_type( $post->post_type );

		if ( '' === $kind ) {
			return false;
		}

		$user_id = null === $user_id ? get_current_user_id() : $user_id;
		$allowed = true;

		if ( $check_caps ) {
			$cap     = Kinds::capability( $kind );
			$allowed = self::could_delete( $post, $user_id ) && ( 'delete_post' === $cap || user_can( $user_id, $cap ) );
		}

		/**
		 * Filters whether a person may see, restore and delete one parked item.
		 *
		 * @param bool     $allowed Whether they may. Default: the item's own delete check, plus the kind's capability when that is a plain one.
		 * @param \WP_Post $post    The parked post.
		 * @param string   $kind    Kind key.
		 * @param int      $user_id The user's ID. Zero for WP-CLI.
		 */
		return (bool) apply_filters( 'axle_trash_can', $allowed, $post, $kind, $user_id );
	}

	/**
	 * Whether the person could have deleted the post, judged as it was before it was parked.
	 *
	 * Two checks, and both must pass. First core's own `delete_post` meta capability on the item,
	 * so every per-item rule a site adds through `map_meta_cap` or `user_has_cap` still applies.
	 * Core reads the post's current status, though, and a parked post has the internal one, so that
	 * check alone would ignore "published" and let a person without the right to delete published
	 * items see and restore one. The second check runs core's steps again with the old status.
	 *
	 * @param \WP_Post $post    The parked post.
	 * @param int      $user_id The user.
	 * @return bool
	 */
	public static function could_delete( \WP_Post $post, int $user_id ): bool {
		$type = get_post_type_object( $post->post_type );

		if ( ! $type instanceof \WP_Post_Type ) {
			return false;
		}

		if ( ! user_can( $user_id, 'delete_post', $post->ID ) ) {
			return false;
		}

		$caps = $type->cap;
		$was  = (string) get_post_meta( $post->ID, Status::META_STATUS, true );
		$need = array();

		// Core's trash remembers the status an item had before, and its map_meta_cap() reads that one.
		if ( 'trash' === $was ) {
			$was = (string) get_post_meta( $post->ID, '_wp_trash_meta_status', true );
		}

		// The same steps as core's map_meta_cap() for `delete_post`, with the status the post had.
		if ( $user_id > 0 && (int) $post->post_author === $user_id ) {
			$need[] = in_array( $was, array( 'publish', 'future' ), true ) ? (string) $caps->delete_published_posts : (string) $caps->delete_posts;
		} else {
			$need[] = (string) $caps->delete_others_posts;

			if ( in_array( $was, array( 'publish', 'future' ), true ) ) {
				$need[] = (string) $caps->delete_published_posts;
			} elseif ( 'private' === $was ) {
				$need[] = (string) $caps->delete_private_posts;
			}
		}

		// The Media Library asks for this too.
		if ( 'attachment' === $post->post_type ) {
			$need[] = 'upload_files';
		}

		foreach ( array_unique( array_filter( $need ) ) as $cap ) {
			if ( ! user_can( $user_id, $cap ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the person may move a live item to the trash, as a restore with "replace" does to the
	 * newer item that holds the name. The item has its real status, so core's own check is the right one.
	 *
	 * @param \WP_Post $live    The live post.
	 * @param int|null $user_id The user. Null means the current user.
	 * @return bool
	 */
	public static function can_replace( \WP_Post $live, ?int $user_id = null ): bool {
		$kind = Kinds::for_post_type( $live->post_type );

		if ( '' === $kind ) {
			return false;
		}

		$user_id = null === $user_id ? get_current_user_id() : $user_id;
		$cap     = Kinds::capability( $kind );

		if ( 'delete_post' !== $cap && ! user_can( $user_id, $cap ) ) {
			return false;
		}

		return user_can( $user_id, 'delete_post', $live->ID );
	}

	/**
	 * Whether the person could see anything in the trash at all. Decides the menu item.
	 *
	 * @return bool
	 */
	public static function can_use(): bool {
		foreach ( array_keys( Kinds::all() ) as $kind ) {
			$cap = Kinds::capability( (string) $kind );
			if ( 'delete_post' === $cap ? current_user_can( 'delete_posts' ) : current_user_can( $cap ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * How the person's rights reach each post type: `all` (every item of the type), `none` or `item`
	 * (decided one item at a time). Items of an `item` type, an `axle_trash_can` filter and any site
	 * rule on `map_meta_cap` or `user_has_cap` make the list a per-item pass, which runs once per request.
	 *
	 * @param int  $uid        The user.
	 * @param bool $check_caps False for WP-CLI.
	 * @return array{fast: bool, types: string[]} `fast` is true when SQL alone can list and count; `types` are the post types the person may see then.
	 */
	private static function plan( int $uid, bool $check_caps ): array {
		$fast  = ! has_filter( 'axle_trash_can' ) && ! ( $check_caps && self::has_item_rules() );
		$types = array();

		foreach ( Kinds::all() as $key => $kind ) {
			$cap = $check_caps ? Kinds::capability( (string) $key ) : '';

			foreach ( $kind['types'] as $type ) {
				$mode = 'all';

				if ( $check_caps ) {
					$mode = 'delete_post' !== $cap && ! user_can( $uid, $cap ) ? 'none' : self::type_mode( (string) $type, $uid );
				}

				if ( 'item' === $mode ) {
					$fast = false;
				}

				if ( 'none' !== $mode ) {
					$types[] = (string) $type;
				}
			}
		}

		return array(
			'fast'  => $fast,
			'types' => $types,
		);
	}

	/**
	 * Whether a site hooks the per-item capability checks, so a whole-type answer from SQL could show an item the person may not delete.
	 * Core's own callbacks on `user_has_cap` grant site-wide capabilities and do not count.
	 *
	 * @return bool
	 */
	private static function has_item_rules(): bool {
		if ( has_filter( 'map_meta_cap' ) ) {
			return true;
		}

		$hook = $GLOBALS['wp_filter']['user_has_cap'] ?? null;
		$core = array( 'wp_maybe_grant_install_languages_cap', 'wp_maybe_grant_resume_extensions_caps', 'wp_maybe_grant_site_health_caps' );

		if ( ! is_object( $hook ) || ! isset( $hook->callbacks ) ) {
			return false;
		}

		foreach ( (array) $hook->callbacks as $callbacks ) {
			foreach ( (array) $callbacks as $callback ) {
				$function = is_array( $callback ) ? ( $callback['function'] ?? null ) : null;

				if ( ! is_string( $function ) || ! in_array( $function, $core, true ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether a person may delete every post of a type (`all`), none (`none`) or it depends on the post (`item`).
	 *
	 * @param string $type Post type.
	 * @param int    $uid  The user.
	 * @return string
	 */
	private static function type_mode( string $type, int $uid ): string {
		$object = get_post_type_object( $type );

		if ( ! $object instanceof \WP_Post_Type ) {
			return 'none';
		}

		if ( ! user_can( $uid, (string) $object->cap->delete_posts ) ) {
			return 'none';
		}

		foreach ( array( 'delete_others_posts', 'delete_published_posts', 'delete_private_posts' ) as $cap ) {
			if ( ! user_can( $uid, (string) $object->cap->$cap ) ) {
				return 'item';
			}
		}

		return 'all';
	}

	/**
	 * The post types of a view, or of every kind for an empty view.
	 *
	 * @param string $view A view key, or an empty string for all.
	 * @return string[]
	 */
	private static function view_types( string $view ): array {
		if ( '' === $view ) {
			return Kinds::post_types();
		}

		$types = array();

		foreach ( Kinds::in_view( $view ) as $kind ) {
			$types = array_merge( $types, Kinds::all()[ $kind ]['types'] );
		}

		return $types;
	}

	/**
	 * Every top-level parked post, newest deletion first, as the slow path finds it: each one
	 * checked against the person's rights. Read once per request and kept until a post changes.
	 *
	 * @param bool $check_caps False for WP-CLI.
	 * @return \WP_Post[]
	 */
	private static function checked( bool $check_caps ): array {
		$key = ( $check_caps ? get_current_user_id() : 0 ) . '|' . (string) wp_cache_get_last_changed( 'posts' );

		if ( isset( self::$memo[ $key ] ) ) {
			return self::$memo[ $key ];
		}

		$found = array();
		$paged = 1;

		do {
			$page  = get_posts(
				array(
					'post_type'              => Kinds::post_types(),
					'post_status'            => Status::STATUS,
					'posts_per_page'         => 100,
					'paged'                  => $paged,
					'orderby'                => 'ID',
					'order'                  => 'DESC',
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
					'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Top-level items only.
						array(
							'key'     => Status::META_BATCH,
							'compare' => 'NOT EXISTS',
						),
					),
				)
			);
			$found = array_merge( $found, $page );
			++$paged;
			$more = count( $page ) >= 100;
		} while ( $more );

		$items = array();

		foreach ( $found as $post ) {
			if ( self::can( $post, null, $check_caps ) ) {
				$items[] = $post;
			}
		}

		usort(
			$items,
			static fn ( \WP_Post $a, \WP_Post $b ) => self::parked_at( $b->ID ) <=> self::parked_at( $a->ID )
		);

		self::$memo = array( $key => $items );

		return $items;
	}

	/**
	 * IDs of top-level parked posts of some types, newest deletion first, straight from the database.
	 *
	 * @param string[] $types  Post types.
	 * @param int      $limit  The most to return.
	 * @param int      $offset How many to skip.
	 * @return int[]
	 */
	private static function rows( array $types, int $limit, int $offset ): array {
		global $wpdb;

		if ( array() === $types ) {
			return array();
		}

		$in   = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$args = array_merge( array( Status::META_AT, Status::STATUS ), $types, array( Status::META_BATCH, $limit, $offset ) );

		// The only variable is a list of placeholders, one per post type.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders -- A paged list of top-level parked items. The only interpolation is a list of placeholders.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} a ON a.post_id = p.ID AND a.meta_key = %s WHERE p.post_status = %s AND p.post_type IN ( {$in} ) AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} b WHERE b.post_id = p.ID AND b.meta_key = %s ) ORDER BY CAST( a.meta_value AS UNSIGNED ) DESC, p.ID DESC LIMIT %d OFFSET %d",
				$args
			)
		);
		// phpcs:enable

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * How many top-level parked posts there are of each type, straight from the database.
	 *
	 * @param string[] $types Post types.
	 * @return array<string, int> Post type => count.
	 */
	private static function type_counts( array $types ): array {
		global $wpdb;

		if ( array() === $types ) {
			return array();
		}

		$in   = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$args = array_merge( array( Status::STATUS ), $types, array( Status::META_BATCH ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders -- One grouped count. The only interpolation is a list of placeholders.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.post_type AS type, COUNT(*) AS total FROM {$wpdb->posts} p WHERE p.post_status = %s AND p.post_type IN ( {$in} ) AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} b WHERE b.post_id = p.ID AND b.meta_key = %s ) GROUP BY p.post_type",
				$args
			),
			ARRAY_A
		);
		// phpcs:enable

		$counts = array();

		foreach ( (array) $rows as $row ) {
			$counts[ (string) $row['type'] ] = (int) $row['total'];
		}

		return $counts;
	}

	/**
	 * One page of the trash for a view, with the total, cut down to what the person may see.
	 * When their rights cover whole kinds, only that page is read from the database.
	 *
	 * @param string $view       A view key, or an empty string for all.
	 * @param int    $page       Page number, from 1.
	 * @param int    $per_page   Rows per page.
	 * @param bool   $check_caps False for WP-CLI.
	 * @return array{posts: \WP_Post[], total: int}
	 */
	public static function page( string $view, int $page, int $per_page, bool $check_caps = true ): array {
		$page   = max( 1, $page );
		$offset = ( $page - 1 ) * $per_page;
		$plan   = self::plan( get_current_user_id(), $check_caps );
		$types  = array_values( array_intersect( self::view_types( $view ), $plan['types'] ) );

		if ( ! $plan['fast'] ) {
			$all = array_values(
				array_filter(
					self::checked( $check_caps ),
					static fn ( \WP_Post $post ) => in_array( $post->post_type, $types, true )
				)
			);

			return array(
				'posts' => array_slice( $all, $offset, $per_page ),
				'total' => count( $all ),
			);
		}

		$ids = self::rows( $types, $per_page, $offset );

		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $ids, false, true );
		}

		$posts = array();

		foreach ( $ids as $id ) {
			$post = get_post( $id );

			if ( $post instanceof \WP_Post ) {
				$posts[] = $post;
			}
		}

		return array(
			'posts' => $posts,
			'total' => array_sum( self::type_counts( $types ) ),
		);
	}

	/**
	 * Every top-level parked post, newest deletion first, cut down to what the person may see.
	 * Meant for actions that need the whole list. The screen uses page().
	 *
	 * @param string $view       A view key, or an empty string for all.
	 * @param bool   $check_caps False for WP-CLI.
	 * @return \WP_Post[]
	 */
	public static function visible( string $view = '', bool $check_caps = true ): array {
		$plan  = self::plan( get_current_user_id(), $check_caps );
		$types = array_values( array_intersect( self::view_types( $view ), $plan['types'] ) );

		if ( array() === $types ) {
			return array();
		}

		if ( ! $plan['fast'] ) {
			return array_values(
				array_filter(
					self::checked( $check_caps ),
					static fn ( \WP_Post $post ) => in_array( $post->post_type, $types, true )
				)
			);
		}

		$posts  = array();
		$offset = 0;

		do {
			$ids = self::rows( $types, 500, $offset );

			if ( function_exists( '_prime_post_caches' ) ) {
				_prime_post_caches( $ids, false, true );
			}

			foreach ( $ids as $id ) {
				$post = get_post( $id );

				if ( $post instanceof \WP_Post ) {
					$posts[] = $post;
				}
			}

			$offset += 500;
			$more    = count( $ids ) >= 500;
		} while ( $more );

		return $posts;
	}

	/**
	 * Counts for the views, from what the person may see.
	 *
	 * @param bool $check_caps False for WP-CLI.
	 * @return array<string, int> `all` plus one entry per view.
	 */
	public static function counts( bool $check_caps = true ): array {
		$counts = array( 'all' => 0 );

		foreach ( array_keys( Kinds::views() ) as $view ) {
			$counts[ $view ] = 0;
		}

		$plan = self::plan( get_current_user_id(), $check_caps );

		if ( $plan['fast'] ) {
			$by_type = self::type_counts( $plan['types'] );
		} else {
			$by_type = array();

			foreach ( self::checked( $check_caps ) as $post ) {
				$by_type[ $post->post_type ] = ( $by_type[ $post->post_type ] ?? 0 ) + 1;
			}
		}

		foreach ( $by_type as $type => $total ) {
			$kind = Kinds::for_post_type( (string) $type );

			if ( '' === $kind ) {
				continue;
			}

			$counts['all']                           += $total;
			$counts[ Kinds::all()[ $kind ]['view'] ] += $total;
		}

		return $counts;
	}

	/**
	 * Every parked post the daily job may delete, whoever may see it.
	 *
	 * @param int $older_than Only items parked before this Unix time. Zero for all.
	 * @param int $limit      The most to return.
	 * @return int[] IDs, oldest first.
	 */
	public static function expired( int $older_than = 0, int $limit = 50 ): array {
		$meta = array(
			array(
				'key'     => Status::META_BATCH,
				'compare' => 'NOT EXISTS',
			),
		);

		if ( $older_than > 0 ) {
			$meta[] = array(
				'key'     => Status::META_AT,
				'value'   => $older_than,
				'type'    => 'NUMERIC',
				'compare' => '<',
			);
		}

		$ids = get_posts(
			array(
				'post_type'              => Kinds::post_types(),
				'post_status'            => Status::STATUS,
				'posts_per_page'         => $limit,
				'fields'                 => 'ids',
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'meta_query'             => $meta, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Finds expired items by their parked time.
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * When an item was parked.
	 *
	 * @param int $post_id Post ID.
	 * @return int Unix time, or zero.
	 */
	public static function parked_at( int $post_id ): int {
		return (int) get_post_meta( $post_id, Status::META_AT, true );
	}

	/**
	 * A row for the screen and the CLI: plain data about one parked post.
	 *
	 * @param \WP_Post $post The parked post.
	 * @return array{id: int, kind: string, kind_label: string, title: string, deleted_by: int, deleted_by_name: string, deleted_at: int, details: string}
	 */
	public static function describe( \WP_Post $post ): array {
		$is_user = Status::SNAPSHOT === $post->post_type;
		$kind    = $is_user ? Kinds::USER : Kinds::for_post_type( $post->post_type );
		$all     = Kinds::all();
		$label   = isset( $all[ $kind ] ) ? $all[ $kind ]['label'] : '';
		$by      = (int) get_post_meta( $post->ID, Status::META_BY, true );
		$by_user = $by > 0 ? get_userdata( $by ) : false;
		$title   = $post->post_title;
		$details = '';

		if ( $is_user ) {
			$summary = ( new Users() )->summary( $post->ID );
			$title   = '' !== $summary['name'] ? $summary['name'] : $summary['login'];
			$details = $summary['login'];
		} elseif ( Status::MENU === $post->post_type ) {
			$summary = ( new Menus( new Trash() ) )->summary( $post->ID );
			$title   = '' !== $summary['name'] ? $summary['name'] : $title;
			/* translators: %s: a number of menu items. */
			$details = sprintf( _n( '%s item', '%s items', $summary['items'], 'axle-trash' ), number_format_i18n( $summary['items'] ) );
		} elseif ( Status::WIDGET === $post->post_type ) {
			$area = ( new Widgets() )->summary( $post->ID )['area'];
			/* translators: %s: widget area name. */
			$details = '' !== $area ? sprintf( __( 'From %s', 'axle-trash' ), $area ) : '';
		} elseif ( 'attachment' === $post->post_type ) {
			$file    = (string) get_post_meta( $post->ID, '_wp_attached_file', true );
			$details = '' !== $file ? basename( $file ) : '';
		} elseif ( 'wp_font_face' === $post->post_type ) {
			$family = $post->post_parent > 0 ? get_post( $post->post_parent ) : null;
			$title  = $family instanceof \WP_Post ? $family->post_title . ' ' . $title : $title;
			$label  = __( 'Font face', 'axle-trash' );
		} elseif ( 'wp_font_family' === $post->post_type ) {
			$label = __( 'Font family', 'axle-trash' );
		}

		if ( '' === trim( $title ) ) {
			$title = $post->post_name;
		}

		return array(
			'id'              => (int) $post->ID,
			'kind'            => $kind,
			'kind_label'      => $label,
			'title'           => $title,
			'deleted_by'      => $by,
			'deleted_by_name' => $by_user instanceof \WP_User ? $by_user->display_name : '',
			'deleted_at'      => self::parked_at( $post->ID ),
			'details'         => $details,
		);
	}
}
