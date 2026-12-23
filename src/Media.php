<?php
/**
 * Media files that wait in the trash: the files move out of the way and come back with the attachment.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash;

defined( 'ABSPATH' ) || exit;

/**
 * Moves an attachment's original and every generated size into `uploads/axle-trash/<id>/`
 * when the attachment is deleted for good, and back when it is restored.
 *
 * The attachment row stays, with its ID and all its meta, so the sizes, the alt text and every
 * reference by ID work again after a restore. Only files that exist in the site's own uploads
 * folder are moved. A file that lives somewhere else (a CDN or an offload plugin's bucket) is
 * never touched: core's delete hooks do not run for a parked attachment, so the remote copy stays.
 */
final class Media {

	/** The folder inside the uploads folder. */
	public const DIR = 'axle-trash';

	/** The meta key of the list of moved files, as JSON, relative to the uploads folder. */
	public const META_FILES = '_axle_trash_files';

	/** The probe file Site Health asks the web server for. */
	public const PROBE = 'probe.txt';

	/** The text inside the probe file. */
	public const PROBE_BODY = 'axle-trash-probe';

	/**
	 * Moves the files of an attachment into the trash folder.
	 *
	 * @param int $id The attachment ID.
	 * @return int How many files were moved. Zero when none could be, and the files stay where they are.
	 */
	public function hold( int $id ): int {
		$fs   = $this->filesystem();
		$base = $this->uploads();

		if ( null === $fs || '' === $base ) {
			return 0;
		}

		$target = $this->folder( $id );

		if ( '' === $target || ! wp_mkdir_p( $target ) ) {
			return 0;
		}

		$this->protect( $fs, dirname( $target ) );

		$moved = array();

		foreach ( $this->files( $id ) as $relative ) {
			$from = $base . '/' . $relative;
			$to   = $target . '/' . $relative;

			if ( ! $fs->is_file( $from ) ) {
				continue;
			}

			if ( ! wp_mkdir_p( dirname( $to ) ) || ! $fs->move( $from, $to, true ) ) {
				// Put back what already moved, so the attachment is never half in and half out.
				$this->move_all( $fs, $moved, $target, $base );
				$fs->delete( $target, true );

				return 0;
			}

			$moved[] = $relative;
		}

		if ( array() === $moved ) {
			$fs->delete( $target, true );

			return 0;
		}

		update_post_meta( $id, self::META_FILES, wp_slash( (string) wp_json_encode( $moved ) ) );

		return count( $moved );
	}

	/**
	 * Moves the files back to where they were. Nothing is moved unless every file can go back.
	 *
	 * @param int $id The attachment ID.
	 * @return true|\WP_Error
	 */
	public function release( int $id ) {
		$moved = $this->held( $id );

		if ( array() === $moved ) {
			return true;
		}

		$fs   = $this->filesystem();
		$base = $this->uploads();

		if ( null === $fs || '' === $base ) {
			return new \WP_Error( 'axle_trash_media_fs', __( 'The files could not be moved back, because this site does not allow WordPress to write to the uploads folder.', 'axle-trash' ), array( 'status' => 500 ) );
		}

		$target = $this->folder( $id );

		foreach ( $moved as $relative ) {
			if ( $fs->exists( $base . '/' . $relative ) ) {
				return new \WP_Error(
					'axle_trash_media_file_taken',
					/* translators: %s: a file path inside the uploads folder. */
					sprintf( __( 'A newer file already uses the name %s, so this one cannot come back. Delete or rename the newer file first.', 'axle-trash' ), $relative ),
					array( 'status' => 409 )
				);
			}
		}

		foreach ( $moved as $relative ) {
			if ( ! wp_mkdir_p( dirname( $base . '/' . $relative ) ) || ! $fs->move( $target . '/' . $relative, $base . '/' . $relative, false ) ) {
				// Send back to the trash folder what already returned, and say so.
				$back = array_slice( $moved, 0, (int) array_search( $relative, $moved, true ) );
				$this->move_all( $fs, $back, $base, $target );

				return new \WP_Error( 'axle_trash_media_move', __( 'The files could not be moved back.', 'axle-trash' ), array( 'status' => 500 ) );
			}
		}

		$fs->delete( $target, true );
		delete_post_meta( $id, self::META_FILES );

		return true;
	}

	/**
	 * Deletes the held files of an attachment for good. Does nothing for an attachment that holds none.
	 *
	 * @param int $id The attachment ID.
	 * @return bool True when the attachment held files, so the caller must keep core from deleting
	 *              whatever now lives at their old paths.
	 */
	public function discard( int $id ): bool {
		if ( array() === $this->held( $id ) ) {
			return false;
		}

		$fs     = $this->filesystem();
		$target = $this->folder( $id );

		if ( null !== $fs && '' !== $target && $fs->is_dir( $target ) ) {
			$fs->delete( $target, true );
		}

		delete_post_meta( $id, self::META_FILES );

		return true;
	}

	/**
	 * The files an attachment holds in the trash folder.
	 *
	 * @param int $id The attachment ID.
	 * @return string[] Paths relative to the uploads folder.
	 */
	public function held( int $id ): array {
		$json = get_post_meta( $id, self::META_FILES, true );
		$list = is_string( $json ) ? json_decode( $json, true ) : null;

		return is_array( $list ) ? array_values( array_filter( array_map( 'strval', $list ), array( $this, 'safe' ) ) ) : array();
	}

	/**
	 * How much disk the held files of an attachment use.
	 *
	 * @param int $id The attachment ID.
	 * @return int Bytes.
	 */
	public function size( int $id ): int {
		$target = $this->folder( $id );
		$bytes  = 0;

		foreach ( $this->held( $id ) as $relative ) {
			$size   = '' !== $target ? filesize( $target . '/' . $relative ) : false;
			$bytes += false === $size ? 0 : (int) $size;
		}

		return $bytes;
	}

	/**
	 * The attachment's saved image metadata, or an empty array.
	 *
	 * @param int $id The attachment ID.
	 * @return array<string, mixed>
	 */
	private function metadata( int $id ): array {
		$meta = wp_get_attachment_metadata( $id );

		return is_array( $meta ) ? $meta : array();
	}

	/**
	 * Every file of an attachment: the original, the scaled-from original, each generated size
	 * (and its other formats) and the backups made by the image editor.
	 *
	 * @param int $id The attachment ID.
	 * @return string[] Paths relative to the uploads folder, no duplicates, none that leave the folder.
	 */
	public function files( int $id ): array {
		$file  = (string) get_post_meta( $id, '_wp_attached_file', true );
		$meta  = $this->metadata( $id );
		$dir   = '' !== $file && false !== strpos( $file, '/' ) ? dirname( $file ) . '/' : '';
		$files = array();

		if ( '' !== $file ) {
			$files[] = $file;
		}

		if ( ! empty( $meta['file'] ) ) {
			$files[] = (string) $meta['file'];
		}

		if ( ! empty( $meta['original_image'] ) ) {
			$files[] = $dir . (string) $meta['original_image'];
		}

		foreach ( (array) ( $meta['sizes'] ?? array() ) as $size ) {
			if ( ! is_array( $size ) ) {
				continue;
			}

			if ( ! empty( $size['file'] ) ) {
				$files[] = $dir . (string) $size['file'];
			}

			foreach ( (array) ( $size['sources'] ?? array() ) as $source ) {
				if ( is_array( $source ) && ! empty( $source['file'] ) ) {
					$files[] = $dir . (string) $source['file'];
				}
			}
		}

		foreach ( (array) ( $meta['sources'] ?? array() ) as $source ) {
			if ( is_array( $source ) && ! empty( $source['file'] ) ) {
				$files[] = $dir . (string) $source['file'];
			}
		}

		foreach ( (array) get_post_meta( $id, '_wp_attachment_backup_sizes', true ) as $backup ) {
			if ( is_array( $backup ) && ! empty( $backup['file'] ) ) {
				$files[] = $dir . (string) $backup['file'];
			}
		}

		/**
		 * Filters the files that move into the trash folder with an attachment.
		 *
		 * @param string[] $files Paths relative to the uploads folder.
		 * @param int      $id    The attachment ID.
		 */
		$files = (array) apply_filters( 'axle_trash_media_files', $files, $id );

		return array_values( array_unique( array_filter( array_map( 'strval', $files ), array( $this, 'safe' ) ) ) );
	}

	/**
	 * Whether a path is a plain relative path that stays inside the uploads folder and outside the trash folder.
	 *
	 * @param string $relative A path relative to the uploads folder.
	 * @return bool
	 */
	private function safe( string $relative ): bool {
		return '' !== $relative
			&& 0 !== strpos( $relative, '/' )
			&& false === strpos( $relative, '..' )
			&& false === strpos( $relative, "\0" )
			&& false === strpos( $relative, '\\' )
			&& 0 !== strpos( $relative, self::DIR . '/' )
			&& 0 === validate_file( $relative );
	}

	/**
	 * Moves files from one folder to another, quietly. Used to undo a half-finished move.
	 *
	 * @param \WP_Filesystem_Base $fs    The filesystem.
	 * @param string[]            $files Relative paths.
	 * @param string              $from  The folder the files are in now.
	 * @param string              $to    The folder to move them to.
	 */
	private function move_all( $fs, array $files, string $from, string $to ): void {
		foreach ( $files as $relative ) {
			if ( $fs->is_file( $from . '/' . $relative ) ) {
				$fs->move( $from . '/' . $relative, $to . '/' . $relative, true );
			}
		}
	}

	/**
	 * Keeps a silent index file and a deny rule in the trash folder, so a directory listing shows nothing and Apache does not serve the files.
	 *
	 * @param \WP_Filesystem_Base $fs  The filesystem.
	 * @param string              $dir The trash folder.
	 */
	private function protect( $fs, string $dir ): void {
		if ( ! $fs->exists( $dir . '/index.php' ) ) {
			$fs->put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
		}

		// Held files are deleted content: a web server that reads .htaccess must not serve them.
		if ( ! $fs->exists( $dir . '/.htaccess' ) ) {
			$fs->put_contents( $dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
		}

		// IIS reads web.config. Nginx reads neither file: see exposed() and the Site Health test.
		if ( ! $fs->exists( $dir . '/web.config' ) ) {
			$fs->put_contents( $dir . '/web.config', "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n\t<system.webServer>\n\t\t<authorization>\n\t\t\t<deny users=\"*\" />\n\t\t</authorization>\n\t</system.webServer>\n</configuration>\n" );
		}
	}

	/**
	 * Whether a web server hands out the held files to anyone who knows the address.
	 *
	 * Apache and IIS obey the rule files written next to the files. Nginx does not read them, and a
	 * host can ignore them too. This asks the web server for a small probe file in the trash folder.
	 *
	 * @return bool|null True when the probe is served, false when the web server refuses it, null when
	 *                   the site could not be asked.
	 */
	public function exposed(): ?bool {
		$exposed = $this->probe();

		/**
		 * Filters whether the held media files can be fetched from the web.
		 *
		 * @param bool|null $exposed True when the web server serves them, null when unknown.
		 */
		$filtered = apply_filters( 'axle_trash_media_exposed', $exposed );

		return null === $filtered ? null : (bool) $filtered;
	}

	/**
	 * Asks the web server for the probe file.
	 *
	 * @return bool|null True when it is served, false when it is refused, null when the site could not be asked.
	 */
	private function probe(): ?bool {
		$fs      = $this->filesystem();
		$base    = $this->uploads();
		$uploads = wp_upload_dir( null, false );

		if ( null === $fs || '' === $base || empty( $uploads['baseurl'] ) ) {
			return null;
		}

		$dir = $base . '/' . self::DIR;

		if ( ! wp_mkdir_p( $dir ) ) {
			return null;
		}

		$this->protect( $fs, $dir );

		if ( ! $fs->exists( $dir . '/' . self::PROBE ) ) {
			$fs->put_contents( $dir . '/' . self::PROBE, self::PROBE_BODY );
		}

		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_remote_get_wp_remote_get -- A request to this site's own uploads folder, run only from Site Health.
		$response = wp_remote_get(
			trailingslashit( (string) $uploads['baseurl'] ) . self::DIR . '/' . self::PROBE,
			array(
				'timeout'   => 3,
				'sslverify' => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own filter for loopback requests.
			)
		);

		if ( is_wp_error( $response ) ) {
			return null;
		}

		return 200 === (int) wp_remote_retrieve_response_code( $response ) && false !== strpos( wp_remote_retrieve_body( $response ), self::PROBE_BODY );
	}

	/**
	 * The nginx rule that keeps the trash folder private, with this site's own uploads path.
	 *
	 * @return string One `location` block.
	 */
	public function nginx_rule(): string {
		$uploads = wp_upload_dir( null, false );
		$path    = (string) wp_parse_url( (string) $uploads['baseurl'], PHP_URL_PATH );
		$path    = '/' . trim( '' === $path ? 'wp-content/uploads' : $path, '/' ) . '/' . self::DIR . '/';

		return 'location ^~ ' . $path . ' { deny all; return 403; }';
	}

	/**
	 * The uploads folder of this site.
	 *
	 * @return string The path, or an empty string when WordPress has none.
	 */
	private function uploads(): string {
		$dir = wp_upload_dir( null, false );

		return empty( $dir['error'] ) && ! empty( $dir['basedir'] ) ? untrailingslashit( (string) $dir['basedir'] ) : '';
	}

	/**
	 * The folder one attachment's files wait in.
	 *
	 * @param int $id The attachment ID.
	 * @return string The path, or an empty string.
	 */
	private function folder( int $id ): string {
		$base = $this->uploads();

		return '' === $base || $id <= 0 ? '' : $base . '/' . self::DIR . '/' . $id;
	}

	/**
	 * The direct filesystem, or null when WordPress would ask for credentials. Files are only ever moved
	 * when the web server may write to the uploads folder itself.
	 *
	 * @return \WP_Filesystem_Base|null
	 */
	private function filesystem() {
		global $wp_filesystem;

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		if ( empty( $wp_filesystem ) ) {
			WP_Filesystem();
		}

		return ! empty( $wp_filesystem ) && 'direct' === $wp_filesystem->method ? $wp_filesystem : null;
	}
}
