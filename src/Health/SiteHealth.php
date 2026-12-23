<?php
/**
 * Site Health test.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash\Health;

use AryanX\Axle\Trash\Admin\Page;
use AryanX\Axle\Trash\Items;
use AryanX\Axle\Trash\Media;
use AryanX\Axle\Trash\Retention;
use AryanX\Axle\Trash\Service;
use AryanX\Axle\Trash\Settings;
use AryanX\Axle\Trash\Kinds;

defined( 'ABSPATH' ) || exit;

/**
 * Adds "The trash is emptied on time" to Tools > Site Health.
 */
final class SiteHealth implements Service {

	/**
	 * Registers the test.
	 */
	public function register(): void {
		add_filter( 'site_status_tests', array( $this, 'add_test' ) );
		add_action( 'wp_ajax_health-check-axle-trash-media-private', array( $this, 'ajax_media_private' ) );
	}

	/**
	 * Adds the test that checks the Axle trash is emptied on time.
	 *
	 * @param mixed $tests Tests.
	 * @return array<string, mixed>
	 */
	public function add_test( $tests ): array {
		$tests                         = (array) $tests;
		$tests['direct']['axle_trash'] = array(
			'label' => __( 'The Axle trash is emptied on time', 'axle-trash' ),
			'test'  => array( $this, 'run' ),
		);

		// The test name has no underscore: Site Health's script turns only the first one into a dash when it builds the ajax action.
		if ( Settings::keeps( Kinds::MEDIA ) ) {
			$tests['async']['axle-trash-media-private'] = array(
				'label'             => __( 'Files held by the Axle trash are private', 'axle-trash' ),
				'test'              => 'axle-trash-media-private',
				'has_rest'          => false,
				'async_direct_test' => array( $this, 'run_media_private' ),
			);
		}

		return $tests;
	}

	/**
	 * Answers the asynchronous Site Health request for the held files test.
	 */
	public function ajax_media_private(): void {
		check_ajax_referer( 'health-check-site-status' );

		if ( ! current_user_can( 'view_site_health_checks' ) ) {
			wp_send_json_error();
		}

		wp_send_json_success( $this->run_media_private() );
	}

	/**
	 * Recommended when the web server hands out the files that wait in the trash folder.
	 *
	 * @return array<string, mixed>
	 */
	public function run_media_private(): array {
		$media   = new Media();
		$exposed = $media->exposed();
		$result  = array(
			'label'       => __( 'Files held by the Axle trash are private', 'axle-trash' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Trash', 'axle-trash' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'The web server refuses to hand out the media files that wait in the trash folder.', 'axle-trash' ) . '</p>',
			'actions'     => '',
			'test'        => 'axle-trash-media-private',
		);

		if ( null === $exposed ) {
			$result['status']         = 'recommended';
			$result['label']          = __( 'Could not check whether files held by the Axle trash are private', 'axle-trash' );
			$result['description']    = '<p>' . esc_html__( 'This site could not ask its own web server for a file in the trash folder. If you use nginx, add the rule below, because nginx does not read the rule files placed next to the held files.', 'axle-trash' ) . '</p>';
			$result['actions']        = '<p><code>' . esc_html( $media->nginx_rule() ) . '</code></p>';
			$result['badge']['color'] = 'orange';

			return $result;
		}

		if ( ! $exposed ) {
			return $result;
		}

		$result['status']         = 'recommended';
		$result['label']          = __( 'Files held by the Axle trash can be opened from the web', 'axle-trash' );
		$result['description']    = '<p>' . esc_html__( 'Anyone who knows the address of a file that waits in the trash can open it. Deleted files should not be public. Apache and IIS follow the rule files the plugin writes. This web server does not, which is usual for nginx. Add this rule to the server configuration and reload it, or turn off Media file in the Trash settings.', 'axle-trash' ) . '</p>';
		$result['actions']        = '<p><code>' . esc_html( $media->nginx_rule() ) . '</code></p>';
		$result['badge']['color'] = 'orange';

		return $result;
	}

	/**
	 * Recommended when items older than the retention are still there: the daily job is not running.
	 *
	 * @return array<string, mixed>
	 */
	public function run(): array {
		$days   = Settings::retention_days();
		$late   = Items::expired( time() - ( $days + 1 ) * DAY_IN_SECONDS, 100 );
		$result = array(
			'label'       => __( 'The Axle trash is emptied on time', 'axle-trash' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Trash', 'axle-trash' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html(
				sprintf(
					/* translators: %d: number of days. */
					_n( 'Deleted items are kept for %d day, then removed for good.', 'Deleted items are kept for %d days, then removed for good.', $days, 'axle-trash' ),
					$days
				)
			) . '</p>',
			'actions'     => '',
			'test'        => 'axle_trash',
		);

		if ( array() === $late ) {
			return $result;
		}

		$result['status']      = 'recommended';
		$result['label']       = __( 'The Axle trash holds items past their retention', 'axle-trash' );
		$result['description'] = '<p>' . esc_html(
			sprintf(
				/* translators: 1: number of items, 2: number of days. */
				_n( '%1$d item has been in the trash for more than %2$d days. The daily job that removes old items is not running.', '%1$d items have been in the trash for more than %2$d days. The daily job that removes old items is not running.', count( $late ), 'axle-trash' ),
				count( $late ),
				$days + 1
			)
		) . '</p>';
		$result['actions']        = sprintf(
			'<p><a href="%1$s">%2$s</a></p><p>%3$s</p>',
			esc_url( Page::url() ),
			esc_html__( 'Open the trash', 'axle-trash' ),
			esc_html__( 'Check that WP-Cron runs, or run the job from the server: wp cron event run axle_trash_purge', 'axle-trash' )
		);
		$result['badge']['color'] = 'orange';

		return $result;
	}
}
