<?php
/**
 * Removes everything Axle Trash stored. Runs when the plugin is deleted from wp-admin.
 *
 * Unless the "Keep the trash" setting is on, what people deleted on purpose and was waiting in the trash is deleted for good, the way
 * WordPress would have done it (font files and upload files included). Content that went to
 * WordPress's own trash stays there.
 *
 * @package AryanX\Axle\Trash
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Finishes the deletes on the current site and removes the plugin's data.
 */
function axle_trash_uninstall_site(): void {
	global $wpdb;

	// The person chose to keep the trash: leave every parked item, its meta and the settings as they are.
	$settings = get_option( 'axle_trash_settings', array() );

	if ( is_array( $settings ) && ! empty( $settings['keep'] ) ) {
		wp_unschedule_hook( 'axle_trash_purge' );
		wp_unschedule_hook( 'axle_trash_purge_more' );
		return;
	}

	// The plugin is not loaded here, so WordPress's own delete code runs unhindered.
	do {
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = %s ORDER BY ID ASC LIMIT 100", 'axle_trash' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup on uninstall.

		foreach ( $ids as $id ) {
			// Files an attachment held in the trash folder go with the folder. Core must not delete
			// whatever a newer upload now has at the old paths.
			$held = 'attachment' === get_post_type( (int) $id ) && '' !== (string) get_post_meta( (int) $id, '_axle_trash_files', true );

			if ( $held ) {
				add_filter( 'wp_delete_file', '__return_empty_string', PHP_INT_MAX );
			}

			wp_delete_post( (int) $id, true );

			if ( $held ) {
				remove_filter( 'wp_delete_file', '__return_empty_string', PHP_INT_MAX );
			}
		}
	} while ( ! empty( $ids ) );

	$axle_trash_uploads = wp_upload_dir( null, false );

	if ( empty( $axle_trash_uploads['error'] ) && is_dir( $axle_trash_uploads['basedir'] . '/axle-trash' ) ) {
		global $wp_filesystem;

		require_once ABSPATH . 'wp-admin/includes/file.php';

		if ( empty( $wp_filesystem ) ) {
			WP_Filesystem();
		}

		if ( ! empty( $wp_filesystem ) && 'direct' === $wp_filesystem->method ) {
			$wp_filesystem->delete( $axle_trash_uploads['basedir'] . '/axle-trash', true );
		}
	}

	delete_post_meta_by_key( '_axle_trash_batch' );
	delete_post_meta_by_key( '_axle_trash_status' );
	delete_post_meta_by_key( '_axle_trash_by' );
	delete_post_meta_by_key( '_axle_trash_at' );
	delete_post_meta_by_key( '_axle_trash_theme' );
	delete_post_meta_by_key( '_axle_trash_user' );
	delete_post_meta_by_key( '_axle_trash_widget' );
	delete_post_meta_by_key( '_axle_trash_menu' );
	delete_post_meta_by_key( '_axle_trash_email' );
	delete_post_meta_by_key( '_axle_trash_files' );
	delete_post_meta_by_key( '_axle_trash_moved' );
	delete_post_meta_by_key( '_axle_trash_moved_n' );

	delete_option( 'axle_trash_settings' );
	delete_option( 'axle_trash_notice' );
	delete_option( 'axle_trash_data_version' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup on uninstall.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_axle_trash_' ) . '%', $wpdb->esc_like( '_transient_timeout_axle_trash_' ) . '%' ) );

	wp_unschedule_hook( 'axle_trash_purge' );
	wp_unschedule_hook( 'axle_trash_purge_more' );
}

if ( is_multisite() ) {
	$axle_trash_offset = 0;
	do {
		$axle_trash_sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 100,
				'offset' => $axle_trash_offset,
			)
		);

		foreach ( $axle_trash_sites as $axle_trash_site ) {
			switch_to_blog( (int) $axle_trash_site );
			axle_trash_uninstall_site();
			restore_current_blog();
		}

		$axle_trash_offset += 100;
		$axle_trash_more    = count( $axle_trash_sites ) === 100;
	} while ( $axle_trash_more );
} else {
	axle_trash_uninstall_site();
}
