<?php
/**
 * Removed widgets in the trash.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash\Tests\Unit;

use AryanX\Axle\Trash\Kinds;
use AryanX\Axle\Trash\Status;
use AryanX\Axle\Trash\Widgets;
use Brain\Monkey\Functions;

/**
 * What is saved before core removes a widget, and where it goes back.
 */
final class Round8WidgetsTest extends TestCase {

	/** @var array<string, mixed> */
	private array $meta = array();

	/** @var array<string, string[]> */
	private array $sidebars = array();

	protected function setUp(): void {
		parent::setUp();

		$this->meta     = array();
		$this->sidebars = array( 'footer' => array( 'block-2', 'block-3', 'block-4' ) );
		$this->options['axle_trash_settings'] = array( 'kinds' => array( 'widget' ), 'retention' => 30 );
		$this->options['widget_block']        = array(
			3              => array( 'content' => '<p>Opening "hours" \\ times</p>' ),
			'_multiwidget' => 1,
		);

		Functions\when( 'get_current_user_id' )->justReturn( 3 );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_slash' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( static fn ( $v, $f = 0 ) => json_encode( $v, $f ) );
		Functions\when( 'maybe_serialize' )->alias( 'serialize' );
		Functions\when( 'maybe_unserialize' )->alias( 'unserialize' );
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		Functions\when( 'wp_html_excerpt' )->returnArg();
		Functions\when( 'wp_insert_post' )->justReturn( 50 );
		Functions\when( 'update_post_meta' )->alias(
			function ( $id, $key, $value ) {
				$this->meta[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'get_post_meta' )->alias( fn ( $id, $key ) => $this->meta[ $key ] ?? '' );
		Functions\when( 'wp_get_sidebars_widgets' )->alias( fn () => $this->sidebars );
		Functions\when( 'wp_set_sidebars_widgets' )->alias(
			function ( $sidebars ) {
				$this->sidebars = $sidebars;
			}
		);
		Functions\when( 'wp_delete_post' )->justReturn( true );
	}

	private function remove(): Widgets {
		$widgets = new Widgets();
		$widgets->keep( 'block-3', 'footer', 'block' );
		unset( $this->options['widget_block'][3] );
		$this->sidebars['footer'] = array( 'block-2', 'block-4' );

		return $widgets;
	}

	public function test_a_removed_widget_comes_back_in_its_place_with_its_settings(): void {
		$content = $this->options['widget_block'][3];
		$widgets = $this->remove();

		$this->assertTrue( $widgets->restore( 50 ) );

		$this->assertSame( $content, $this->options['widget_block'][3] );
		$this->assertSame( array( 'block-2', 'block-3', 'block-4' ), $this->sidebars['footer'] );
	}

	public function test_a_taken_number_and_a_gone_area_do_not_overwrite_anything(): void {
		$widgets = $this->remove();
		$newer                            = array( 'content' => 'newer' );
		$this->options['widget_block'][3] = $newer;
		$this->sidebars                   = array( 'wp_inactive_widgets' => array() );

		$widgets->restore( 50 );

		$this->assertSame( $newer, $this->options['widget_block'][3] );
		$this->assertSame( array( 'block-4' ), $this->sidebars['wp_inactive_widgets'] );
	}

	public function test_nothing_is_kept_when_widgets_are_turned_off(): void {
		$this->options['axle_trash_settings'] = array( 'kinds' => array( 'menu' ), 'retention' => 30 );

		( new Widgets() )->keep( 'block-3', 'footer', 'block' );

		$this->assertSame( array(), $this->meta );
	}

	public function test_widgets_are_their_own_kind_behind_the_theme_capability(): void {
		$this->assertSame( 'edit_theme_options', Kinds::all()['widget']['cap'] );
		$this->assertSame( 'widget', Kinds::for_post_type( Status::WIDGET ) );
	}
}
