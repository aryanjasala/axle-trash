<?php
/**
 * Base class for unit tests.
 *
 * @package AryanX\Axle\Trash
 */

namespace AryanX\Axle\Trash\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;

/**
 * Sets up Brain Monkey around every test, with translation and escaping
 * functions returning their input.
 */
abstract class TestCase extends \PHPUnit\Framework\TestCase {

	use MockeryPHPUnitIntegration;

	/**
	 * Options returned by get_option(), keyed by name.
	 *
	 * @var array<string, mixed>
	 */
	protected $options = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();

		$this->options     = array();
		\WP_Query::$queue = array();
		\WP_Query::$made  = array();
		Functions\when( 'get_option' )->alias(
			function ( $name, $default = false ) {
				return array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $default;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( $name ) {
				unset( $this->options[ $name ] );
				return true;
			}
		);
		Functions\when( 'add_option' )->alias(
			function ( $name, $value = '' ) {
				if ( array_key_exists( $name, $this->options ) ) {
					return false;
				}
				$this->options[ $name ] = $value;
				return true;
			}
		);
	}

	/**
	 * Post type objects as WordPress registers them: theme types and snapshots map every
	 * capability to one, the rest use the ordinary post capabilities. Anything else is unregistered.
	 *
	 * @param string $type Post type.
	 * @return \WP_Post_Type|null
	 */
	protected function post_type_object( string $type ): ?\WP_Post_Type {
		$theme = array( 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_font_family', 'wp_font_face', 'axle_trash_menu', 'axle_trash_widget' );

		if ( in_array( $type, $theme, true ) || 'axle_trash_user' === $type ) {
			$cap = 'axle_trash_user' === $type ? 'delete_users' : 'edit_theme_options';

			return new \WP_Post_Type( array_fill_keys( array( 'delete_posts', 'delete_others_posts', 'delete_published_posts', 'delete_private_posts' ), $cap ) );
		}

		if ( ! in_array( $type, array( 'wp_block', 'attachment' ), true ) ) {
			return null;
		}

		return new \WP_Post_Type(
			array(
				'delete_posts'           => 'delete_posts',
				'delete_others_posts'    => 'delete_others_posts',
				'delete_published_posts' => 'delete_published_posts',
				'delete_private_posts'   => 'delete_private_posts',
			)
		);
	}

	/**
	 * Makes get_post_type_object() answer with post_type_object().
	 */
	protected function stub_post_types(): void {
		Functions\when( 'get_post_type_object' )->alias( fn ( $type ) => $this->post_type_object( (string) $type ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}
}
