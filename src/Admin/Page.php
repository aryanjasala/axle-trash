<?php
/**
 * Tools > Trash.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash\Admin;

use AryanX\Axle\Trash\Items;
use AryanX\Axle\Trash\Kinds;
use AryanX\Axle\Trash\Service;
use AryanX\Axle\Trash\Settings;
use AryanX\Axle\Trash\Status;
use AryanX\Axle\Trash\Trash;
use AryanX\Axle\Trash\Users;
use const AryanX\Axle\Trash\PLUGIN_FILE;
use const AryanX\Axle\Trash\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * The screen: a list of what was deleted with Restore and Delete permanently, an
 * "Empty the trash" step, and a settings card. Every change is a nonce-checked
 * request, and every item is checked against what the person could have deleted.
 */
final class Page implements Service {

	public const SLUG = 'axle-trash';

	/**
	 * Parking and restoring.
	 *
	 * @var Trash
	 */
	private Trash $trash;

	/**
	 * The screen's hook suffix.
	 *
	 * @var string
	 */
	private string $hook = '';

	/**
	 * The table, once built.
	 *
	 * @var ItemsTable|null
	 */
	private ?ItemsTable $table = null;

	/**
	 * Sets up the screen.
	 *
	 * @param Trash $trash Parking and restoring.
	 */
	public function __construct( Trash $trash ) {
		$this->trash = $trash;
	}

	/**
	 * Hooks the menu, assets and handlers.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_post_axle_trash_save_settings', array( $this, 'save_settings' ) );
		add_action( 'admin_post_axle_trash_restore', array( $this, 'handle_restore' ) );
		add_action( 'admin_post_axle_trash_delete', array( $this, 'handle_delete' ) );
		add_action( 'admin_post_axle_trash_empty', array( $this, 'handle_empty' ) );
		add_action( 'admin_post_axle_trash_send_reset', array( $this, 'handle_send_reset' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PLUGIN_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * The screen URL.
	 *
	 * @param array $args Query arguments.
	 * @return string
	 */
	public static function url( array $args = array() ): string {
		return add_query_arg( $args, admin_url( 'tools.php?page=' . self::SLUG ) );
	}

	/**
	 * The Restore link for one item: admin-post.php with a nonce for that item.
	 *
	 * @param int $id The parked post ID.
	 * @return string The raw URL. Escape it where it is printed.
	 */
	public static function restore_url( int $id ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'          => 'axle_trash_restore',
					'axle_trash_item' => $id,
				),
				admin_url( 'admin-post.php' )
			),
			'axle_trash_restore_' . $id
		);
	}

	/**
	 * Adds Tools > Trash for anyone who could have deleted something that ends up here.
	 */
	public function menu(): void {
		if ( ! Items::can_use() ) {
			return;
		}

		$this->hook = (string) add_management_page( __( 'Trash', 'axle-trash' ), __( 'Trash', 'axle-trash' ), 'read', self::SLUG, array( $this, 'render' ) );

		if ( '' !== $this->hook ) {
			add_action( 'load-' . $this->hook, array( $this, 'load' ) );
		}
	}

	/**
	 * A link on the Plugins screen.
	 *
	 * @param mixed $links Links.
	 * @return array<int|string, string>
	 */
	public function action_links( $links ): array {
		$links = (array) $links;

		if ( Items::can_use() ) {
			array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Open the trash', 'axle-trash' ) . '</a>' );
		}

		return $links;
	}

	/**
	 * Loads the stylesheet on the screen.
	 *
	 * @param string $hook_suffix The current screen.
	 */
	public function assets( $hook_suffix ): void {
		if ( '' !== $this->hook && $hook_suffix === $this->hook ) {
			AxleUi::enqueue();
			wp_enqueue_style( 'axle-trash-admin', plugins_url( 'assets/admin.css', PLUGIN_FILE ), array( AxleUi::HANDLE ), VERSION );
		}
	}

	/**
	 * Runs before the page prints: handles the list's bulk actions, then adds the Help tab.
	 */
	public function load(): void {
		// Whatever the request, only a person who could have deleted something gets any further.
		$this->gate();
		$this->handle_bulk();

		AxleUi::help_tabs(
			array(
				array(
					'id'      => 'overview',
					'title'   => __( 'Overview', 'axle-trash' ),
					'content' => '<p>' . esc_html__( 'WordPress deletes some things for good with no trash: templates, template parts, patterns, navigation menus and fonts in the Site Editor, and a user together with everything they wrote. Axle Trash keeps them here instead, with their original ID, so pages that point at them work again after a restore.', 'axle-trash' ) . '</p>',
				),
				array(
					'id'      => 'restore',
					'title'   => __( 'Restoring', 'axle-trash' ),
					'content' => '<p>' . esc_html__( 'Restore puts an item back as it was. If a newer template or part took its name, you can restore it and move the newer one to the trash. A restored user comes back with the same ID, so their posts belong to them again, unless the username or email now belongs to someone else.', 'axle-trash' ) . '</p>',
				),
				array(
					'id'      => 'permissions',
					'title'   => __( 'Who sees what', 'axle-trash' ),
					'content' => '<p>' . esc_html__( 'You only see items you could have deleted yourself. Templates, parts, menus and fonts need the right to edit the theme. Patterns follow the usual delete rule for patterns. Users need the right to delete users, and restoring one also needs the right to create users.', 'axle-trash' ) . '</p>',
				),
			)
		);
	}

	/**
	 * Stops anyone who could not have deleted anything that ends up in the trash.
	 */
	private function gate(): void {
		if ( ! Items::can_use() ) {
			wp_die( esc_html__( 'You are not allowed to see the trash.', 'axle-trash' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * The list's own form: bulk Restore, bulk Delete permanently (which shows the confirm step
	 * first) and the Empty the trash button (which opens its confirm step). The list's own nonce
	 * is checked before any value is used.
	 */
	private function handle_bulk(): void {
		$empty = isset( $_POST['axle_trash_empty'] );

		if ( ! $empty && ! isset( $_POST['axle_trash_item'] ) ) {
			return;
		}

		check_admin_referer( 'bulk-items' );

		if ( $empty ) {
			// Only a redirect to the confirm step, which changes nothing.
			wp_safe_redirect( self::url( array( 'axle_trash_confirm' => 'empty' ) ) );
			exit;
		}

		$action = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';

		if ( ! in_array( $action, array( 'restore', 'delete' ), true ) && isset( $_POST['action2'] ) ) {
			$action = sanitize_key( wp_unslash( $_POST['action2'] ) );
		}

		$ids = isset( $_POST['axle_trash_item'] ) ? array_values( array_filter( array_map( 'absint', (array) wp_unslash( $_POST['axle_trash_item'] ) ) ) ) : array();

		if ( 'delete' === $action ) {
			// A step before anything is deleted: the confirm card, carrying the IDs.
			$this->confirm_ids = $ids;
			$this->confirming  = 'delete';
			return;
		}

		if ( 'restore' === $action ) {
			$this->finish( 'restored', $this->restore_many( $ids ) );
		}
	}

	/**
	 * Restores one item: the Restore link in the list, the Undo link after Users > Delete,
	 * and the "Restore and move the current one to the trash" button. The nonce is per item.
	 */
	public function handle_restore(): void {
		$id = isset( $_REQUEST['axle_trash_item'] ) ? absint( wp_unslash( $_REQUEST['axle_trash_item'] ) ) : 0;
		check_admin_referer( 'axle_trash_restore_' . $id );
		$this->gate();

		$replace = isset( $_POST['axle_trash_replace'] ) && '1' === sanitize_key( wp_unslash( $_POST['axle_trash_replace'] ) );
		$post    = $this->item( $id );

		if ( null === $post ) {
			$this->finish( 'missing', array() );
			return;
		}

		$users  = new Users();
		$reset  = $users->needs_reset( Status::SNAPSHOT === $post->post_type ? $id : 0 );
		$owner  = Status::SNAPSHOT === $post->post_type ? $users->summary( $id )['id'] : 0;
		$result = $this->trash->restore( $id, $replace );

		if ( is_wp_error( $result ) && 'axle_trash_conflict' === $result->get_error_code() ) {
			// The confirm step: restore and move the newer one to the trash, or cancel.
			wp_safe_redirect(
				self::url(
					array(
						'axle_trash_confirm' => 'conflict',
						'axle_trash_item'    => $id,
					)
				)
			);
			exit;
		}

		if ( ! is_wp_error( $result ) ) {
			$this->remember_reset( $reset );
			$users->queue_returned_notice( $owner );
		}

		$this->finish( is_wp_error( $result ) ? 'failed' : 'restored', array( 1 ), is_wp_error( $result ) ? $result : null );
	}

	/**
	 * Deletes the items of the "Delete for good?" step for good.
	 */
	public function handle_delete(): void {
		check_admin_referer( 'axle_trash_delete' );
		$this->gate();

		$ids = isset( $_POST['axle_trash_item'] ) ? array_values( array_filter( array_map( 'absint', (array) wp_unslash( $_POST['axle_trash_item'] ) ) ) ) : array();

		$this->finish( 'deleted', $this->delete_many( $ids ) );
	}

	/**
	 * Empties the trash: deletes for good every item the person may delete.
	 */
	public function handle_empty(): void {
		check_admin_referer( 'axle_trash_empty' );
		$this->gate();

		$ids = array_map( static fn ( \WP_Post $post ) => $post->ID, Items::visible() );

		$this->finish( 'deleted', $this->delete_many( $ids ) );
	}

	/**
	 * Sends the password reset link to a restored account, when the person presses the button.
	 * Users::send_reset_link() checks `edit_user` for that account.
	 */
	public function handle_send_reset(): void {
		$user_id = isset( $_POST['axle_trash_user'] ) ? absint( wp_unslash( $_POST['axle_trash_user'] ) ) : 0;
		check_admin_referer( 'axle_trash_reset_' . $user_id );
		$this->gate();

		$sent = ( new Users() )->send_reset_link( $user_id );

		$this->finish( is_wp_error( $sent ) ? 'reset_failed' : 'reset_sent', array() );
	}

	/**
	 * A parked item the person may act on, or null. Anything else looks the same as an item that is gone.
	 *
	 * @param int $id Post ID.
	 * @return \WP_Post|null
	 */
	private function item( int $id ): ?\WP_Post {
		$post = $id > 0 ? get_post( $id ) : null;

		return $post instanceof \WP_Post && Status::STATUS === $post->post_status && Items::can( $post ) ? $post : null;
	}

	/**
	 * Restores several items. Conflicts are skipped and counted.
	 *
	 * @param int[] $ids Post IDs.
	 * @return array<int, mixed> `done` and `skipped` counts.
	 */
	private function restore_many( array $ids ): array {
		$done    = 0;
		$skipped = 0;

		foreach ( $ids as $id ) {
			$post  = $this->item( $id );
			$users = new Users();
			$reset = null !== $post && Status::SNAPSHOT === $post->post_type ? $users->needs_reset( $id ) : 0;
			$owner = null !== $post && Status::SNAPSHOT === $post->post_type ? $users->summary( $id )['id'] : 0;

			if ( null !== $post && true === $this->trash->restore( $id ) ) {
				$this->remember_reset( $reset );
				$users->queue_returned_notice( $owner );
				++$done;
			} else {
				++$skipped;
			}
		}

		return array( $done, $skipped );
	}

	/**
	 * Deletes several items for good, in one batch each.
	 *
	 * @param int[] $ids Post IDs.
	 * @return array<int, mixed> `done` and `later` counts.
	 */
	private function delete_many( array $ids ): array {
		$done  = 0;
		$later = 0;

		foreach ( $ids as $id ) {
			if ( null === $this->item( $id ) ) {
				continue;
			}

			$left = $this->trash->purge( $id );

			if ( is_int( $left ) && 0 === $left ) {
				++$done;
			} else {
				++$later;
				wp_schedule_single_event( time() + 30, \AryanX\Axle\Trash\Retention::MORE );
			}
		}

		return array( $done, $later );
	}

	/**
	 * Remembers a restored account so the page after the redirect can offer the reset link.
	 *
	 * @param int $user_id The restored user's ID, or zero when nothing needs a reset.
	 */
	private function remember_reset( int $user_id ): void {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;

		if ( $user instanceof \WP_User ) {
			( new Users() )->queue_reset_notice( $user_id, (string) $user->user_login );
		}
	}

	/**
	 * Redirects back to the list with a result.
	 *
	 * @param string            $result  What happened: restored, deleted, missing, failed or saved.
	 * @param array<int, mixed> $numbers Counts.
	 * @param \WP_Error|null    $error   The reason, for a failure.
	 */
	private function finish( string $result, array $numbers, ?\WP_Error $error = null ): void {
		$args = array(
			'axle_trash_done'  => $result,
			'axle_trash_count' => isset( $numbers[0] ) && is_int( $numbers[0] ) ? $numbers[0] : 0,
			'axle_trash_left'  => isset( $numbers[1] ) && is_int( $numbers[1] ) ? $numbers[1] : 0,
		);

		if ( null !== $error ) {
			$args['axle_trash_why'] = $error->get_error_code();
		}

		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	/**
	 * Saves the settings card.
	 */
	public function save_settings(): void {
		check_admin_referer( 'axle_trash_save_settings' );

		if ( ! current_user_can( self::settings_capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'axle-trash' ), '', array( 'response' => 403 ) );
		}

		Settings::save(
			array(
				'kinds'     => isset( $_POST['axle_trash_kinds'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['axle_trash_kinds'] ) ) : array(),
				'retention' => isset( $_POST['axle_trash_retention'] ) ? absint( wp_unslash( $_POST['axle_trash_retention'] ) ) : Settings::DEFAULT_DAYS,
				'keep'      => isset( $_POST['axle_trash_keep'] ),
			)
		);

		wp_safe_redirect( self::url( array( 'axle_trash_done' => 'saved' ) ) );
		exit;
	}

	/**
	 * The capability that changes the settings.
	 *
	 * @return string
	 */
	public static function settings_capability(): string {
		/**
		 * Filters the capability that changes which kinds the trash keeps and for how long.
		 *
		 * @param string $cap Capability. Default `manage_options`.
		 */
		$cap = (string) apply_filters( 'axle_trash_settings_capability', 'manage_options' );

		return '' !== $cap ? $cap : 'manage_options';
	}

	/**
	 * Ids the confirm step is about.
	 *
	 * @var int[]
	 */
	private array $confirm_ids = array();

	/**
	 * Which confirm step to show: delete, conflict or empty.
	 *
	 * @var string
	 */
	private string $confirming = '';

	/**
	 * Prints the screen.
	 */
	public function render(): void {
		if ( ! Items::can_use() ) {
			wp_die( esc_html__( 'You are not allowed to see the trash.', 'axle-trash' ), '', array( 'response' => 403 ) );
		}

		$this->table = new ItemsTable();
		$this->table->prepare_items();

		echo '<div class="wrap axle-ui">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Trash', 'axle-trash' ) . '</h1><hr class="wp-header-end">';

		$this->notice();

		echo '<p class="axle-intro">' . esc_html__( 'Things WordPress deletes for good wait here: templates, template parts, patterns, navigation menus and fonts from the Site Editor, classic menus, media files (when you turn them on), and users deleted with their content. Restore brings one back with its original ID.', 'axle-trash' ) . '</p>';

		$this->confirm();

		if ( ! $this->table->has_any() ) {
			echo '<div class="axle-empty"><p>' . esc_html__( 'The trash is empty. When something is deleted for good in the Site Editor or on the Users screen, it will wait here until you restore it or it is removed.', 'axle-trash' ) . '</p></div>';
		} else {
			echo '<form method="post" action="' . esc_url( self::url() ) . '">';
			$this->table->views();
			$this->table->display();
			echo '</form>';
		}

		$this->settings_card();
		AxleUi::footer();
		echo '</div>';
	}

	/**
	 * The result notice after an action.
	 */
	private function notice(): void {
		// A message chosen from a fixed list, with counts.
		$done = Request::key( 'axle_trash_done' );
		$n    = Request::int( 'axle_trash_count' );
		$m    = Request::int( 'axle_trash_left' );
		$why  = Request::key( 'axle_trash_why' );

		$type = 'success';
		$text = '';

		switch ( $done ) {
			case 'restored':
				/* translators: %s: number of items. */
				$text = sprintf( _n( 'Restored %s item.', 'Restored %s items.', $n, 'axle-trash' ), number_format_i18n( $n ) );
				if ( $m > 0 ) {
					/* translators: %s: number of items. */
					$text .= ' ' . sprintf( _n( '%s item could not be restored. Open it to see why.', '%s items could not be restored. Open one to see why.', $m, 'axle-trash' ), number_format_i18n( $m ) );
					$type  = 'warning';
				}
				break;
			case 'deleted':
				/* translators: %s: number of items. */
				$text = sprintf( _n( 'Deleted %s item for good.', 'Deleted %s items for good.', $n, 'axle-trash' ), number_format_i18n( $n ) );
				if ( $m > 0 ) {
					/* translators: %s: number of items. */
					$text .= ' ' . sprintf( _n( '%s more is still being removed in the background.', '%s more are still being removed in the background.', $m, 'axle-trash' ), number_format_i18n( $m ) );
					$type  = 'info';
				}
				break;
			case 'saved':
				$text = __( 'Settings saved.', 'axle-trash' );
				break;
			case 'reset_sent':
				$text = __( 'A password reset link was sent.', 'axle-trash' );
				break;
			case 'reset_failed':
				$text = __( 'The password reset link could not be sent. You can send it from the user\'s profile.', 'axle-trash' );
				$type = 'error';
				break;
			case 'missing':
				$text = __( 'That item is not in the trash any more.', 'axle-trash' );
				$type = 'warning';
				break;
			case 'failed':
				$type = 'error';
				$text = $this->failure( $why );
				break;
		}

		if ( 'restored' === $done ) {
			$this->reset_notices();
			$this->returned_notices();
		}

		if ( '' === $text ) {
			return;
		}

		/**
		 * Filters the result notice on the trash screen.
		 *
		 * @param string $text Message.
		 * @param string $done What happened: restored, deleted, saved, missing or failed.
		 */
		$text = (string) apply_filters( 'axle_trash_notice', $text, $done );

		printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $type ), esc_html( $text ) );
	}

	/**
	 * After an account came back with the content that "Attribute all content to" had given away:
	 * says how much went back and how much stayed. Shown once, right after the restore.
	 */
	private function returned_notices(): void {
		foreach ( ( new Users() )->take_returned_notices() as $user_id => $result ) {
			$user = get_userdata( (int) $user_id );

			if ( ! $user instanceof \WP_User || ! current_user_can( 'edit_user', (int) $user_id ) ) {
				continue;
			}

			$text = sprintf(
				/* translators: 1: number of items, 2: a person's name. */
				_n( '%1$s item was handed back to %2$s.', '%1$s items were handed back to %2$s.', (int) $result['moved'], 'axle-trash' ),
				number_format_i18n( (int) $result['moved'] ),
				$user->display_name
			);

			if ( (int) $result['skipped'] > 0 ) {
				$text .= ' ' . sprintf(
					/* translators: %s: number of items. */
					_n( '%s item stayed where it is, because it was edited or moved since.', '%s items stayed where they are, because they were edited or moved since.', (int) $result['skipped'], 'axle-trash' ),
					number_format_i18n( (int) $result['skipped'] )
				);
			}

			printf( '<div class="notice notice-info is-dismissible"><p>%s</p></div>', esc_html( $text ) );
		}
	}

	/**
	 * After a user came back: says the password is new and offers to send a reset link. It never
	 * sends one by itself. Shown once, on this screen, right after the restore.
	 */
	private function reset_notices(): void {
		foreach ( ( new Users() )->take_reset_notices() as $user_id => $login ) {
			if ( ! current_user_can( 'edit_user', (int) $user_id ) ) {
				continue;
			}

			echo '<div class="notice notice-warning is-dismissible"><p>';
			echo esc_html(
				sprintf(
					/* translators: %s: a username. */
					__( '%s is back, with a new random password. The old password was not kept, so they cannot sign in until they set a new one. The link is only sent when you press the button.', 'axle-trash' ),
					(string) $login
				)
			);
			echo '</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'axle_trash_reset_' . (int) $user_id );
			echo '<input type="hidden" name="action" value="axle_trash_send_reset"><input type="hidden" name="axle_trash_user" value="' . (int) $user_id . '">';
			echo '<p><button type="submit" class="button">' . esc_html__( 'Send a password reset link', 'axle-trash' ) . '</button></p>';
			echo '</form></div>';
		}
	}

	/**
	 * Why a restore failed, in plain words.
	 *
	 * @param string $code The error code.
	 * @return string
	 */
	private function failure( string $code ): string {
		$known = array(
			'axle_trash_user_exists'      => __( 'Someone else has this user ID now, so the account cannot come back with it.', 'axle-trash' ),
			'axle_trash_login_taken'      => __( 'The username now belongs to someone else, so the account cannot come back.', 'axle-trash' ),
			'axle_trash_email_taken'      => __( 'The email address now belongs to someone else, so the account cannot come back.', 'axle-trash' ),
			'axle_trash_conflict_denied'  => $this->trash->message( 'conflict_denied' ),
			'axle_trash_parent_parked'    => $this->trash->message( 'parent_parked' ),
			'axle_trash_user_data'        => __( 'This snapshot has no saved account, so it cannot be restored.', 'axle-trash' ),
			'axle_trash_media_file_taken' => __( 'A newer file already uses the name of this file, so it cannot come back. Delete or rename the newer file first.', 'axle-trash' ),
			'axle_trash_media_move'       => __( 'The files could not be moved back.', 'axle-trash' ),
			'axle_trash_media_fs'         => __( 'WordPress is not allowed to write to the uploads folder, so the files could not be moved back.', 'axle-trash' ),
			'axle_trash_menu_data'        => __( 'This snapshot has no saved menu, so it cannot be restored.', 'axle-trash' ),
			'axle_trash_menu_id_taken'    => __( 'Something else has this menu ID now, so the menu cannot come back with it.', 'axle-trash' ),
			'axle_trash_menu_name_taken'  => __( 'A menu with this name exists now. Rename or delete it first, then restore this one.', 'axle-trash' ),
			'axle_trash_widget_data'      => __( 'This snapshot has no saved widget, so it cannot be restored.', 'axle-trash' ),
			'axle_trash_role_not_allowed' => __( 'This account had a role you are not allowed to give, so you cannot restore it.', 'axle-trash' ),
			'axle_trash_cannot_add_user'  => __( 'You are not allowed to add users, so you cannot restore this account.', 'axle-trash' ),
		);

		return $known[ $code ] ?? __( 'The item could not be restored.', 'axle-trash' );
	}

	/**
	 * The step before something is deleted for good or replaced.
	 */
	private function confirm(): void {
		// The bulk Delete permanently sets the step itself. Links and redirects name it in the address.
		if ( '' === $this->confirming ) {
			$this->confirming  = Request::key( 'axle_trash_confirm' );
			$this->confirm_ids = array( Request::int( 'axle_trash_item' ) );
		}

		if ( ! in_array( $this->confirming, array( 'delete', 'conflict', 'empty' ), true ) ) {
			return;
		}

		$posts = array();

		foreach ( $this->confirm_ids as $id ) {
			$post = $this->item( (int) $id );
			if ( null !== $post ) {
				$posts[] = $post;
			}
		}

		if ( 'empty' === $this->confirming ) {
			$posts = Items::visible();
		}

		if ( 'conflict' === $this->confirming && array() !== $posts ) {
			$live = $this->trash->conflict( $posts[0] );

			if ( ! $live instanceof \WP_Post ) {
				// No newer item holds the name (any more), so plain Restore works.
				return;
			}

			if ( ! Items::can_replace( $live ) ) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html( $this->trash->message( 'conflict_denied' ) ) . '</p></div>';
				return;
			}
		}

		if ( array() === $posts ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'There is nothing to do. The item is not in the trash any more.', 'axle-trash' ) . '</p></div>';
			return;
		}

		$names = array_map( static fn ( \WP_Post $post ) => Items::describe( $post )['title'], $posts );

		echo '<div class="axle-confirm axle-confirm--danger" role="group" aria-labelledby="axle-trash-confirm-title">';
		echo '<h2 id="axle-trash-confirm-title">';

		if ( 'conflict' === $this->confirming ) {
			esc_html_e( 'A newer item has the same name', 'axle-trash' );
		} elseif ( 'empty' === $this->confirming ) {
			esc_html_e( 'Empty the trash?', 'axle-trash' );
		} else {
			esc_html_e( 'Delete for good?', 'axle-trash' );
		}

		echo '</h2>';

		if ( 'conflict' === $this->confirming ) {
			$post = $posts[0];
			echo '<p>' . esc_html( $this->trash->message( 'conflict' ) ) . '</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="axle-actions">';
			wp_nonce_field( 'axle_trash_restore_' . $post->ID );
			echo '<input type="hidden" name="action" value="axle_trash_restore"><input type="hidden" name="axle_trash_item" value="' . (int) $post->ID . '"><input type="hidden" name="axle_trash_replace" value="1">';
			echo '<button type="submit" class="button">' . esc_html__( 'Restore and move the current one to the trash', 'axle-trash' ) . '</button> ';
			echo '<a class="button-link" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Cancel', 'axle-trash' ) . '</a>';
			echo '</form></div>';
			return;
		}

		echo '<p>' . esc_html(
			sprintf(
				/* translators: %s: names of the items, separated by commas. */
				__( 'This deletes %s for good. It cannot be undone.', 'axle-trash' ),
				implode( ', ', array_slice( $names, 0, 5 ) ) . ( count( $names ) > 5 ? sprintf( /* translators: %d: number of further items. */ __( ' and %d more', 'axle-trash' ), count( $names ) - 5 ) : '' )
			)
		) . '</p>';

		foreach ( $posts as $post ) {
			if ( 'attachment' === $post->post_type ) {
				echo '<p>' . esc_html__( 'Deleting a media file removes its files from disk.', 'axle-trash' ) . '</p>';
				break;
			}
		}

		foreach ( $posts as $post ) {
			if ( Status::MENU === $post->post_type ) {
				echo '<p>' . esc_html__( 'Deleting a classic menu also deletes its items for good.', 'axle-trash' ) . '</p>';
				break;
			}
		}

		foreach ( $posts as $post ) {
			if ( Status::SNAPSHOT === $post->post_type ) {
				echo '<p>' . esc_html__( 'Deleting a user also deletes the posts, pages and files that were deleted with them. Font files and uploads are removed from disk.', 'axle-trash' ) . '</p>';
				break;
			}
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="axle-actions">';

		if ( 'empty' === $this->confirming ) {
			wp_nonce_field( 'axle_trash_empty' );
			echo '<input type="hidden" name="action" value="axle_trash_empty">';
		} else {
			wp_nonce_field( 'axle_trash_delete' );
			echo '<input type="hidden" name="action" value="axle_trash_delete">';
			foreach ( $posts as $post ) {
				echo '<input type="hidden" name="axle_trash_item[]" value="' . (int) $post->ID . '">';
			}
		}

		echo '<button type="submit" class="button axle-button--danger">' . esc_html__( 'Delete for good', 'axle-trash' ) . '</button> ';
		echo '<a class="button-link" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Cancel', 'axle-trash' ) . '</a>';
		echo '</form></div>';
	}

	/**
	 * Settings: which kinds are kept and how long.
	 */
	private function settings_card(): void {
		if ( ! current_user_can( self::settings_capability() ) ) {
			return;
		}

		$saved = Settings::saved();

		echo '<section class="axle-card"><h2 class="axle-card__title">' . esc_html__( 'Settings', 'axle-trash' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'axle_trash_save_settings' );
		echo '<input type="hidden" name="action" value="axle_trash_save_settings">';
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Keep these', 'axle-trash' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Kinds of item to keep', 'axle-trash' ) . '</legend>';

		foreach ( Kinds::all() as $key => $kind ) {
			printf(
				'<label><input type="checkbox" name="axle_trash_kinds[]" value="%1$s"%2$s> %3$s</label><br>',
				esc_attr( (string) $key ),
				checked( in_array( $key, $saved['kinds'], true ), true, false ),
				esc_html( $kind['plural'] )
			);
		}

		echo '</fieldset><p class="description">' . esc_html__( 'Anything you untick is deleted for good the way WordPress does it. Media files are off by default: their files stay on disk, in the uploads folder, until you restore them or the retention runs out. If your site runs on nginx, see Tools > Site Health for a rule that keeps those files private.', 'axle-trash' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="axle-trash-retention">' . esc_html__( 'Keep for', 'axle-trash' ) . '</label></th><td>';
		printf( '<input type="number" id="axle-trash-retention" name="axle_trash_retention" min="1" max="3650" value="%d" class="small-text"> %s', (int) $saved['retention'], esc_html__( 'days', 'axle-trash' ) );
		echo '<p class="description">' . esc_html__( 'A daily job deletes items older than this for good. Deleted users are kept for the same time.', 'axle-trash' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'When the plugin is deleted', 'axle-trash' ) . '</th><td><label><input type="checkbox" name="axle_trash_keep" value="1"' . checked( $saved['keep'], true, false ) . '> ' . esc_html__( 'Keep the trash', 'axle-trash' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Off by default: deleting the plugin deletes everything waiting here for good. Tick this to keep it all in the database, so it is here again if you install the plugin back. Until then it stays hidden.', 'axle-trash' ) . '</p></td></tr>';
		echo '</tbody></table>';
		submit_button( __( 'Save settings', 'axle-trash' ) );
		echo '</form></section>';
	}
}
