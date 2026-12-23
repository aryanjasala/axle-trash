// Removed widgets: parked when core deletes them for good, restored to the same widget area.
const { test, expect, wp, wpEval } = require( './utils' );
const seed = require( './seed' );

const sidebar = ( id ) => JSON.parse( wpEval( `echo wp_json_encode( array_values( wp_get_sidebars_widgets()['${ id }'] ?? array() ) );` ) );

test.describe( 'removed widgets', () => {
	let theme;

	test.beforeAll( () => {
		seed.installFixture();
		theme = wp( 'option', 'get', 'stylesheet' );
		wp( 'theme', 'install', 'twentytwentyone', '--activate' );
	} );
	test.beforeEach( () => seed.reset() );
	test.afterAll( () => wp( 'theme', 'activate', theme ) );

	test( 'a widget removed for good is restored with its content and place', async ( { rest } ) => {
		const made = ( await rest( 'POST', '/wp/v2/widgets', { id_base: 'block', sidebar: 'sidebar-1', instance: { raw: { content: '<!-- wp:paragraph --><p>WIDGET-MARKER</p><!-- /wp:paragraph -->' } } } ) ).body;
		// Core files a widget added over REST under Inactive widgets while it sends the response, so put it in its area here.
		wpEval( `wp_assign_widget_to_sidebar( '${ made.id }', 'sidebar-1' );` );
		const before = sidebar( 'sidebar-1' );
		expect( before ).toContain( made.id );

		expect( ( await rest( 'DELETE', `/wp/v2/widgets/${ made.id }?force=true` ) ).status ).toBe( 200 );
		expect( sidebar( 'sidebar-1' ) ).not.toContain( made.id );

		const item = wpEval( `echo get_posts( array( 'post_type' => 'axle_trash_widget', 'post_status' => 'axle_trash', 'fields' => 'ids' ) )[0];` );
		expect( ( await rest( 'POST', `/axle-trash/v1/items/${ item }/restore` ) ).status ).toBe( 200 );

		expect( sidebar( 'sidebar-1' ) ).toEqual( before );
		expect( ( await rest( 'GET', `/wp/v2/widgets/${ made.id }` ) ).body.rendered ).toContain( 'WIDGET-MARKER' );
	} );
} );
