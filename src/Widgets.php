<?php
/**
 * Removed widgets: the snapshot, and putting them back in their widget area.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash;

defined( 'ABSPATH' ) || exit;

/**
 * Widgets are not posts: their settings live in one option per type and the widget
 * areas in another. Core fires `delete_widget` just before it removes one for good,
 * from the Widgets screen, the REST API and "Clear inactive widgets". The settings,
 * the area and the place in it are saved then.
 *
 * Moving a widget to another area or to Inactive widgets deletes nothing and is left alone.
 */
final class Widgets {

	/** The area core keeps unused widgets in. */
	private const INACTIVE = 'wp_inactive_widgets';

	/**
	 * Widgets already saved in this request.
	 *
	 * @var array<string, bool>
	 */
	private array $done = array();

	/**
	 * Saves a widget that is about to be removed.
	 *
	 * @param mixed $widget_id  Widget ID, such as block-3.
	 * @param mixed $sidebar_id The widget area it is in.
	 * @param mixed $id_base    The widget type.
	 */
	public function keep( $widget_id, $sidebar_id = '', $id_base = '' ): void {
		$widget_id  = (string) $widget_id;
		$sidebar_id = (string) $sidebar_id;
		$id_base    = (string) $id_base;

		if ( isset( $this->done[ $widget_id ] ) || '' === $id_base || ! Settings::keeps( Kinds::WIDGET ) || 1 !== preg_match( '/-(\d+)$/', $widget_id, $found ) ) {
			return;
		}

		$number   = (int) $found[1];
		$settings = get_option( 'widget_' . $id_base, array() );
		$instance = is_array( $settings ) && isset( $settings[ $number ] ) ? $settings[ $number ] : null;

		if ( ! is_array( $instance ) || array() === $instance ) {
			return;
		}

		/**
		 * Filters whether a widget about to be removed is kept in the trash.
		 *
		 * @param bool   $park      Whether to keep it. Default true.
		 * @param string $widget_id Widget ID.
		 * @param array  $instance  Its settings.
		 */
		if ( ! apply_filters( 'axle_trash_park_widget', true, $widget_id, $instance ) ) {
			return;
		}

		$sidebars = $this->sidebars();
		$position = array_search( $widget_id, array_values( (array) ( $sidebars[ $sidebar_id ] ?? array() ) ), true );
		$area     = $this->area_name( $sidebar_id );
		$title    = $this->title( $id_base, $instance );
		$json     = wp_json_encode(
			array(
				'id_base'  => $id_base,
				'number'   => $number,
				// Serialized, so types and nesting come back exactly.
				'instance' => maybe_serialize( $instance ),
				'sidebar'  => $sidebar_id,
				'area'     => $area,
				'position' => false === $position ? -1 : (int) $position,
			),
			JSON_INVALID_UTF8_SUBSTITUTE
		);

		if ( ! is_string( $json ) ) {
			return;
		}

		$id = wp_insert_post(
			array(
				'post_type'   => Status::WIDGET,
				'post_status' => Status::STATUS,
				'post_title'  => wp_slash( $title ),
				'post_name'   => 'widget-' . $widget_id,
				'post_author' => get_current_user_id(),
			),
			true
		);

		if ( is_wp_error( $id ) ) {
			return;
		}

		$id = (int) $id;

		update_post_meta( $id, Status::META_WIDGET, wp_slash( $json ) );
		update_post_meta( $id, Status::META_BY, get_current_user_id() );
		update_post_meta( $id, Status::META_AT, time() );

		$this->done[ $widget_id ] = true;

		/**
		 * Fires after a widget was saved in the trash, just before core removes it.
		 *
		 * @param int    $snapshot  The snapshot's post ID.
		 * @param string $widget_id Widget ID.
		 * @param string $sidebar_id The widget area it was in.
		 */
		do_action( 'axle_trash_widget_parked', $id, $widget_id, $sidebar_id );
	}

	/**
	 * Every widget area with the IDs of its widgets.
	 *
	 * @return array<string, mixed>
	 */
	private function sidebars(): array {
		$sidebars = get_option( 'sidebars_widgets', array() );
		$sidebars = is_array( $sidebars ) ? $sidebars : array();
		unset( $sidebars['array_version'] );

		return $sidebars;
	}

	/**
	 * A name for the list: the widget's own title, the start of its text, or its type.
	 *
	 * @param string $id_base  Widget type.
	 * @param array  $instance Settings.
	 * @return string
	 */
	private function title( string $id_base, array $instance ): string {
		foreach ( array( 'title', 'content', 'text' ) as $key ) {
			$text = isset( $instance[ $key ] ) && is_string( $instance[ $key ] ) ? trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $instance[ $key ] ) ) ) : '';

			if ( '' !== $text ) {
				return wp_html_excerpt( $text, 80, '…' );
			}
		}

		return $id_base;
	}

	/**
	 * The name of a widget area.
	 *
	 * @param string $sidebar_id Widget area ID.
	 * @return string
	 */
	private function area_name( string $sidebar_id ): string {
		global $wp_registered_sidebars;

		if ( self::INACTIVE === $sidebar_id ) {
			return __( 'Inactive widgets', 'axle-trash' );
		}

		return isset( $wp_registered_sidebars[ $sidebar_id ]['name'] ) ? (string) $wp_registered_sidebars[ $sidebar_id ]['name'] : $sidebar_id;
	}

	/**
	 * What a snapshot remembers, for the list.
	 *
	 * @param int $snapshot_id Snapshot post ID.
	 * @return array{area: string}
	 */
	public function summary( int $snapshot_id ): array {
		return array( 'area' => (string) ( $this->data( $snapshot_id )['area'] ?? '' ) );
	}

	/**
	 * Puts a widget back where it was. When its number was given to a newer widget it gets
	 * the next free one, and when its area is gone it goes to Inactive widgets.
	 *
	 * @param int $snapshot_id Snapshot post ID.
	 * @return true|\WP_Error
	 */
	public function restore( int $snapshot_id ) {
		$data     = $this->data( $snapshot_id );
		$instance = isset( $data['instance'] ) ? maybe_unserialize( (string) $data['instance'] ) : null;

		if ( empty( $data['id_base'] ) || ! isset( $data['number'] ) || ! is_array( $instance ) ) {
			return new \WP_Error( 'axle_trash_widget_data', __( 'This snapshot has no saved widget, so it cannot be restored.', 'axle-trash' ), array( 'status' => 410 ) );
		}

		$id_base  = (string) $data['id_base'];
		$number   = (int) $data['number'];
		$settings = get_option( 'widget_' . $id_base, array() );
		$settings = is_array( $settings ) ? $settings : array();

		if ( isset( $settings[ $number ] ) ) {
			$number = max( array_merge( array( 1 ), array_filter( array_keys( $settings ), 'is_int' ) ) ) + 1;
		}

		$settings[ $number ]      = $instance;
		$settings['_multiwidget'] = 1;
		update_option( 'widget_' . $id_base, $settings );

		$widget_id = $id_base . '-' . $number;
		$sidebars  = $this->sidebars();
		$sidebar   = (string) ( $data['sidebar'] ?? '' );
		$position  = (int) ( $data['position'] ?? -1 );

		if ( ! isset( $sidebars[ $sidebar ] ) ) {
			$sidebar  = self::INACTIVE;
			$position = -1;
		}

		$widgets = array_values( array_diff( (array) ( $sidebars[ $sidebar ] ?? array() ), array( $widget_id ) ) );
		array_splice( $widgets, $position < 0 ? count( $widgets ) : min( $position, count( $widgets ) ), 0, array( $widget_id ) );
		$sidebars[ $sidebar ] = $widgets;
		wp_set_sidebars_widgets( $sidebars );

		wp_delete_post( $snapshot_id, true );

		/** This action is documented in src/Trash.php. For a widget, the ID is the snapshot's. */
		do_action( 'axle_trash_restored', $snapshot_id, Kinds::WIDGET, null, false );

		return true;
	}

	/**
	 * The decoded snapshot.
	 *
	 * @param int $snapshot_id Snapshot post ID.
	 * @return array<string, mixed>
	 */
	private function data( int $snapshot_id ): array {
		$json = get_post_meta( $snapshot_id, Status::META_WIDGET, true );
		$data = is_string( $json ) ? json_decode( $json, true ) : null;

		return is_array( $data ) ? $data : array();
	}
}
