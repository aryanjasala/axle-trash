<?php
/**
 * The list is read once per request, with SQL alone where rights cover whole kinds.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash\Tests\Unit;

use AryanX\Axle\Trash\Interceptor;
use AryanX\Axle\Trash\Items;
use AryanX\Axle\Trash\Settings;
use AryanX\Axle\Trash\Status;
use AryanX\Axle\Trash\Trash;
use AryanX\Axle\Trash\Usage;
use AryanX\Axle\Trash\Users;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

/**
 * A database that counts the queries it is asked.
 */
final class ListReadDb {
	public $posts    = 'wp_posts';
	public $postmeta = 'wp_postmeta';
	/** @var int */
	public $scans = 0;
	/** @var int */
	public $grouped = 0;
	/** @var int[] */
	public $ids = array();
	/** @var array */
	public $updates = array();

	/** @var array */
	public $last = array();

	public function prepare( $query, ...$args ) {
		$this->last = isset( $args[0] ) && is_array( $args[0] ) ? $args[0] : $args;
		return $query;
	}

	public function esc_like( $text ) {
		return $text;
	}

	public function get_col( $query ) {
		++$this->scans;
		return $this->ids;
	}

	public function get_results( $query, $output = null ) {
		++$this->grouped;
		$all = array(
			array( 'type' => 'wp_block', 'total' => 3 ),
			array( 'type' => 'wp_template', 'total' => 2 ),
			array( 'type' => 'axle_trash_user', 'total' => 1 ),
		);

		return array_values( array_filter( $all, fn ( $row ) => in_array( $row['type'], $this->last, true ) ) );
	}

	public function update( $table, $data, $where ) {
		$this->updates[] = array( $data, $where );
		return 1;
	}
}

/**
 * Cost and correctness fixes.
 */
final class ListReadTest extends TestCase {

	/** @var ListReadDb */
	private $db;

	/** @var string[] */
	private array $caps = array();

	protected function setUp(): void {
		parent::setUp();

		$this->db         = new ListReadDb();
		$GLOBALS['wpdb'] = $this->db;
		$this->caps      = array();

		// The checked list is kept per request; each test is its own request.
		$memo = new \ReflectionProperty( Items::class, 'memo' );
		$memo->setAccessible( true );
		$memo->setValue( null, array() );

		Functions\when( 'wp_cache_get_last_changed' )->justReturn( '1' );
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'user_can' )->alias( fn ( $user, $cap ) => 'delete_post' === $cap || in_array( $cap, $this->caps, true ) );
		Functions\when( 'current_user_can' )->alias( fn ( $cap ) => in_array( $cap, $this->caps, true ) );
		Functions\when( 'has_filter' )->justReturn( false );
		$this->stub_post_types();
		Functions\when( '_n' )->alias( static fn ( $one, $many, $n ) => 1 === $n ? $one : $many );
		Functions\when( 'number_format_i18n' )->alias( static fn ( $n ) => (string) $n );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	public function test_a_person_who_may_delete_everything_is_read_with_sql_alone(): void {
		$this->caps = array( 'edit_theme_options', 'delete_users', 'delete_posts', 'delete_others_posts', 'delete_published_posts', 'delete_private_posts' );
		Functions\expect( 'get_posts' )->never();

		$counts = Items::counts();

		$this->assertSame( 1, $this->db->grouped );
		$this->assertSame( 6, $counts['all'] );
		$this->assertSame( 5, $counts['site-editor'] );
		$this->assertSame( 1, $counts['users'] );
		$this->assertSame( 0, $counts['fonts'] );
	}

	public function test_kinds_a_person_may_not_delete_are_not_counted(): void {
		$this->caps = array( 'edit_theme_options', 'delete_posts', 'delete_others_posts', 'delete_published_posts', 'delete_private_posts' );

		$counts = Items::counts();

		$this->assertSame( 5, $counts['all'] );
		$this->assertSame( 0, $counts['users'] );
	}

	public function test_an_author_falls_back_to_one_checked_pass_that_runs_once(): void {
		$this->caps = array( 'delete_posts' );
		$calls      = 0;
		Functions\when( 'get_posts' )->alias(
			static function () use ( &$calls ) {
				++$calls;
				return array();
			}
		);

		Items::counts();
		Items::page( '', 1, 20 );
		Items::visible();

		$this->assertSame( 1, $calls );
	}

	/**
	 * Gives the person every capability, denies `delete_post` on template 21 as a site rule would,
	 * and has the checked pass find templates 20 and 21.
	 *
	 * @return int[] The IDs the checked pass was asked about, filled in as it runs.
	 */
	private function templates_with_a_denied_one(): array {
		$this->caps = array( 'edit_theme_options', 'delete_users', 'delete_posts', 'delete_others_posts', 'delete_published_posts', 'delete_private_posts' );
		Functions\when( 'user_can' )->alias( fn ( $user, $cap, $id = 0 ) => 'delete_post' === $cap ? 21 !== $id : in_array( $cap, $this->caps, true ) );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_posts' )->justReturn(
			array(
				new \WP_Post( array( 'ID' => 21, 'post_type' => 'wp_template', 'post_status' => Status::STATUS ) ),
				new \WP_Post( array( 'ID' => 20, 'post_type' => 'wp_template', 'post_status' => Status::STATUS ) ),
			)
		);

		return array();
	}

	public function test_a_map_meta_cap_rule_hides_a_denied_template_from_the_list_and_the_counts(): void {
		Functions\when( 'has_filter' )->alias( static fn ( $hook ) => 'map_meta_cap' === $hook );
		$this->templates_with_a_denied_one();

		$page = Items::page( '', 1, 20 );

		$this->assertSame( array( 20 ), array_map( static fn ( \WP_Post $post ) => $post->ID, $page['posts'] ) );
		$this->assertSame( 1, $page['total'] );
		$this->assertSame( 1, Items::counts()['all'] );
		$this->assertSame( 0, $this->db->scans );
		$this->assertSame( 0, $this->db->grouped );
	}

	public function test_a_site_callback_on_user_has_cap_does_the_same(): void {
		$GLOBALS['wp_filter']['user_has_cap'] = (object) array( 'callbacks' => array( 10 => array( 'some_site_rule' => array( 'function' => 'some_site_rule', 'accepted_args' => 4 ) ) ) );
		$this->templates_with_a_denied_one();

		try {
			$this->assertSame( 1, Items::counts()['all'] );
			$this->assertSame( 0, $this->db->grouped );
		} finally {
			unset( $GLOBALS['wp_filter']['user_has_cap'] );
		}
	}

	public function test_core_own_user_has_cap_callbacks_keep_the_fast_path(): void {
		$core = array();

		foreach ( array( 'wp_maybe_grant_install_languages_cap', 'wp_maybe_grant_resume_extensions_caps', 'wp_maybe_grant_site_health_caps' ) as $name ) {
			$core[ $name ] = array( 'function' => $name, 'accepted_args' => 1 );
		}

		$GLOBALS['wp_filter']['user_has_cap'] = (object) array( 'callbacks' => array( 10 => $core ) );
		$this->templates_with_a_denied_one();
		Functions\expect( 'get_posts' )->never();

		try {
			$this->assertSame( 6, Items::counts()['all'] );
			$this->assertSame( 1, $this->db->grouped );
		} finally {
			unset( $GLOBALS['wp_filter']['user_has_cap'] );
		}
	}

	public function test_wp_cli_stays_on_the_fast_path_with_a_rule_in_place(): void {
		Functions\when( 'has_filter' )->alias( static fn ( $hook ) => 'map_meta_cap' === $hook );
		$this->templates_with_a_denied_one();
		Functions\expect( 'get_posts' )->never();

		$this->assertSame( 6, Items::counts( false )['all'] );
	}

	public function test_a_type_that_is_not_registered_does_not_hide_the_other_types_of_its_kind(): void {
		$this->caps = array( 'edit_theme_options', 'delete_posts', 'delete_others_posts', 'delete_published_posts', 'delete_private_posts' );
		Functions\when( 'get_post_type_object' )->alias( fn ( $type ) => 'wp_font_face' === $type ? null : $this->post_type_object( (string) $type ) );
		$this->db->ids = array( 31 );
		Functions\when( 'get_post' )->justReturn( new \WP_Post( array( 'ID' => 31, 'post_type' => 'wp_font_family' ) ) );

		Items::page( 'fonts', 1, 20 );

		$this->assertSame( array( 'wp_font_family' ), array_slice( $this->db->last, 1, 1 ) );
	}
}
