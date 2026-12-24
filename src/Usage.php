<?php
/**
 * What still points at a parked item.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash;

defined( 'ABSPATH' ) || exit;

/**
 * Counts the posts that use a parked pattern, navigation menu or template. It reads posts only: theme template files are not scanned, so a zero means "not found in posts". Only
 * posts the person could edit are counted, so the number never reveals a post they cannot see.
 */
final class Usage {

	/** The most posts the person can edit that one count reaches before it shows "+". */
	private const LIMIT = 300;

	/** The most pages of LIMIT posts read for one count, so a count never runs unbounded. */
	private const ROUNDS = 10;

	/** The object cache group for the posts that hold a reference. */
	private const CACHE_GROUP = 'axle_trash_usage';

	/**
	 * A short description of what uses one item, or an empty string.
	 *
	 * @param \WP_Post $post The parked post.
	 * @return string Already translated, plain text.
	 */
	public function describe( \WP_Post $post ): string {
		return $this->describe_many( array( $post ) )[ $post->ID ] ?? '';
	}

	/**
	 * Descriptions for many items at once. Posts are scanned once per kind of block for the whole
	 * set, not once per item, so a page of patterns costs one scan.
	 *
	 * @param \WP_Post[] $posts The parked posts.
	 * @return array<int, string> Post ID => text. Items nothing uses have an empty string.
	 */
	public function describe_many( array $posts ): array {
		$refs = array(
			'core/block'      => array(),
			'core/navigation' => array(),
		);

		foreach ( $posts as $post ) {
			if ( 'wp_block' === $post->post_type ) {
				$refs['core/block'][] = (int) $post->ID;
			} elseif ( 'wp_navigation' === $post->post_type ) {
				$refs['core/navigation'][] = (int) $post->ID;
			}
		}

		$found = array(
			'core/block'      => $this->references( 'core/block', 'wp:block', $refs['core/block'] ),
			'core/navigation' => $this->references( 'core/navigation', 'wp:navigation', $refs['core/navigation'] ),
		);
		$out   = array();

		foreach ( $posts as $post ) {
			$out[ (int) $post->ID ] = $this->one( $post, $found );
		}

		return $out;
	}

	/**
	 * The text for one item.
	 *
	 * @param \WP_Post                                                 $post  The parked post.
	 * @param array<string, array<int, array{ids: int[], more: bool}>> $found Scan results by block name and ref.
	 * @return string
	 */
	private function one( \WP_Post $post, array $found ): string {
		switch ( $post->post_type ) {
			case 'wp_block':
				$count = $this->visible_count( $found['core/block'][ $post->ID ] ?? array() );
				/* translators: %s: a number of posts. */
				return $this->phrase( $count, __( 'Used in %s post', 'axle-trash' ), __( 'Used in %s posts', 'axle-trash' ) );
			case 'wp_navigation':
				$count = $this->visible_count( $found['core/navigation'][ $post->ID ] ?? array() );
				/* translators: %s: a number of templates, parts and posts. */
				return $this->phrase( $count, __( 'Used in %s place', 'axle-trash' ), __( 'Used in %s places', 'axle-trash' ) );
			case 'wp_template':
				$count = $this->pages_using( $post->post_name );
				/* translators: %s: a number of pages. */
				return $this->phrase( $count, __( 'Used by %s page', 'axle-trash' ), __( 'Used by %s pages', 'axle-trash' ) );
			case Status::MENU:
				$locations = ( new Menus( new Trash() ) )->summary( $post->ID )['locations'];

				/* translators: %s: theme location keys, separated by commas. */
				return array() === $locations ? '' : sprintf( __( 'Was shown in: %s', 'axle-trash' ), implode( ', ', $locations ) );
			case Status::SNAPSHOT:
				$users = new Users();
				$moved = $users->summary( $post->ID )['moved'];

				if ( $moved > 0 ) {
					/* translators: %s: a number of items. */
					return $this->phrase( array( $moved, false ), __( '%s item was given to someone else and can go back', 'axle-trash' ), __( '%s items were given to someone else and can go back', 'axle-trash' ) );
				}

				$count = $users->content_count( $post->ID );
				/* translators: %s: a number of items. */
				return $this->phrase( array( $count, false ), __( 'Authored %s item', 'axle-trash' ), __( 'Authored %s items', 'axle-trash' ) );
			default:
				return '';
		}
	}

	/**
	 * How many of the posts that hold a reference the person can edit.
	 *
	 * @param array{ids?: int[], more?: bool} $hit Post IDs that hold the reference, and whether the scan stopped early.
	 * @return array{0: int, 1: bool}
	 */
	private function visible_count( array $hit ): array {
		$count = 0;

		// WP-CLI runs with no signed-in person and lists everything, so it sees every post.
		$cli = defined( 'WP_CLI' ) && WP_CLI && 0 === get_current_user_id();

		foreach ( $hit['ids'] ?? array() as $post_id ) {
			if ( $cli || current_user_can( 'edit_post', (int) $post_id ) ) {
				++$count;

				if ( $count >= self::LIMIT ) {
					return array( $count, true );
				}
			}
		}

		return array( $count, ! empty( $hit['more'] ) );
	}

	/**
	 * Builds "Used in 34 posts" from a count and its capped flag.
	 *
	 * @param array{0: int, 1: bool} $count  Count and whether more may exist.
	 * @param string                 $one    Singular format.
	 * @param string                 $many   Plural format.
	 * @return string
	 */
	private function phrase( array $count, string $one, string $many ): string {
		if ( $count[0] <= 0 ) {
			return '';
		}

		$number = number_format_i18n( $count[0] ) . ( $count[1] ? '+' : '' );

		// Both formats are translated by their callers; this only picks one.
		return sprintf( 1 === $count[0] && ! $count[1] ? $one : $many, $number );
	}

	/**
	 * The posts whose content holds a block that points at each ID. One scan for all the IDs,
	 * and the answer is kept per ID until a post changes, so the raw list never depends on who asks.
	 *
	 * @param string $name   The block name, such as `core/block`.
	 * @param string $marker The block's comment marker without the brackets, such as `wp:block`.
	 * @param int[]  $refs   The referenced post IDs.
	 * @return array<int, array{ids: int[], more: bool}> Post IDs that hold each reference, and whether the scan stopped early.
	 */
	private function references( string $name, string $marker, array $refs ): array {
		global $wpdb;

		$refs = array_values( array_unique( array_filter( $refs ) ) );
		$out  = array();
		$miss = array();
		$last = (string) wp_cache_get_last_changed( 'posts' );

		foreach ( $refs as $ref ) {
			$cached = wp_cache_get( $name . ':' . $ref . ':' . $last, self::CACHE_GROUP );

			if ( is_array( $cached ) ) {
				$out[ $ref ] = $cached;
			} else {
				$miss[] = $ref;
			}
		}

		if ( array() === $miss ) {
			return $out;
		}

		$args = array( '%' . $wpdb->esc_like( '<!-- ' . $marker . ' {' ) . '%' );
		$ors  = array();

		foreach ( $miss as $ref ) {
			$ors[]  = 'post_content LIKE %s';
			$args[] = '%' . $wpdb->esc_like( '"ref":' . $ref ) . '%';
		}

		array_push( $args, Status::STATUS, self::LIMIT * self::ROUNDS );
		$or = implode( ' OR ', $ors );

		// A bounded scan of post content: core has no index for block references. One scan covers
		// every ID on the page. The only interpolation is a list of placeholders.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders -- See above.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_content LIKE %s AND ( {$or} ) AND post_status NOT IN ( 'auto-draft', 'inherit', 'trash', %s ) AND post_type <> 'revision' ORDER BY ID ASC LIMIT %d",
				$args
			)
		);
		// phpcs:enable

		$ids  = array_map( 'intval', (array) $ids );
		$more = count( $ids ) >= self::LIMIT * self::ROUNDS;
		$hits = array_fill_keys( $miss, array() );

		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $ids, false, false );
		}

		foreach ( $ids as $post_id ) {
			$post = get_post( $post_id );

			if ( ! $post instanceof \WP_Post ) {
				continue;
			}

			foreach ( $this->refs_in( (string) $post->post_content, $name, $marker, $miss ) as $ref ) {
				$hits[ $ref ][] = $post_id;
			}
		}

		foreach ( $miss as $ref ) {
			$out[ $ref ] = array(
				'ids'  => $hits[ $ref ],
				'more' => $more,
			);
			wp_cache_set( $name . ':' . $ref . ':' . $last, $out[ $ref ], self::CACHE_GROUP, HOUR_IN_SECONDS );
		}

		return $out;
	}

	/**
	 * Which of the wanted IDs a post's blocks point at, found by reading the blocks, so a
	 * reference after a nested attribute (`{"lock":{"move":true},"ref":12}`) counts.
	 *
	 * @param string $content The post content.
	 * @param string $name    The block name.
	 * @param string $marker  The comment marker without the brackets.
	 * @param int[]  $wanted  The IDs to look for.
	 * @return int[] The wanted IDs the post points at.
	 */
	private function refs_in( string $content, string $name, string $marker, array $wanted ): array {
		$found = array();

		if ( function_exists( 'parse_blocks' ) ) {
			$this->walk( parse_blocks( $content ), $name, $wanted, $found );

			return array_values( array_unique( $found ) );
		}

		// Without the block parser (unit tests), read the comment's JSON up to its closing marker.
		foreach ( $wanted as $ref ) {
			if ( 1 === preg_match( '/<!-- ' . preg_quote( $marker, '/' ) . ' \{.*?"ref":' . (int) $ref . '\b/s', $content ) ) {
				$found[] = $ref;
			}
		}

		return $found;
	}

	/**
	 * Walks parsed blocks, inner blocks too.
	 *
	 * @param array<int, mixed> $blocks Parsed blocks.
	 * @param string            $name   The block name.
	 * @param int[]             $wanted The IDs to look for.
	 * @param int[]             $found  Collects the IDs the blocks point at.
	 */
	private function walk( array $blocks, string $name, array $wanted, array &$found ): void {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			if ( ( $block['blockName'] ?? '' ) === $name && isset( $block['attrs']['ref'] ) && in_array( (int) $block['attrs']['ref'], $wanted, true ) ) {
				$found[] = (int) $block['attrs']['ref'];
			}

			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$this->walk( $block['innerBlocks'], $name, $wanted, $found );
			}
		}
	}

	/**
	 * Posts that use a page template.
	 *
	 * @param string $slug The template's slug.
	 * @return array{0: int, 1: bool} Count of posts the person can edit, and whether more of them may exist.
	 */
	private function pages_using( string $slug ): array {
		$count = 0;
		// WP-CLI with no user has full rights, as in visible_count().
		$cli = defined( 'WP_CLI' ) && WP_CLI && 0 === get_current_user_id();

		for ( $round = 1; $round <= self::ROUNDS; $round++ ) {
			$ids = get_posts(
				array(
					'post_type'              => 'any',
					'post_status'            => array( 'publish', 'draft', 'pending', 'private', 'future' ),
					'posts_per_page'         => self::LIMIT,
					'paged'                  => $round,
					'orderby'                => 'ID',
					'order'                  => 'ASC',
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
					'meta_key'               => '_wp_page_template', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- The only place a page's template is stored.
					'meta_value'             => $slug, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Same lookup.
				)
			);

			foreach ( $ids as $post_id ) {
				if ( $cli || current_user_can( 'edit_post', (int) $post_id ) ) {
					++$count;

					if ( $count >= self::LIMIT ) {
						return array( $count, true );
					}
				}
			}

			if ( count( $ids ) < self::LIMIT ) {
				break;
			}
		}

		return array( $count, false );
	}
}
