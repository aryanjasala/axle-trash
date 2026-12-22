// Held media files: the folder carries its own deny rules, and Site Health tests it.
const { test, expect, wp, wpEval } = require( './utils' );
const seed = require( './seed' );

test.describe( 'Axle Trash held files stay private', () => {
	test.beforeAll( () => seed.installFixture() );
	test.beforeEach( () => seed.reset() );

	test( 'holding a file writes the deny rules for Apache and IIS', () => {
		wp( 'option', 'update', 'axle_trash_settings', '{"kinds":["media"],"retention":30}', '--format=json' );
		const id = Number( wpEval( '$d = wp_upload_dir(); wp_mkdir_p( $d["path"] ); $f = $d["path"] . "/axle-private-1.txt"; file_put_contents( $f, "secret" ); echo wp_insert_attachment( array( "post_mime_type" => "text/plain", "post_title" => "Private", "post_status" => "inherit" ), $f );' ) );
		wp( 'eval', `wp_delete_attachment( ${ id }, true );` );

		const files = seed.json( '$d = wp_upload_dir(); $b = $d["basedir"] . "/axle-trash"; return array( file_exists( $b . "/.htaccess" ), file_exists( $b . "/web.config" ), file_exists( $b . "/index.php" ) );' );
		expect( files ).toEqual( [ true, true, true ] );
	} );

	test( 'the Site Health test is offered only when media is kept, and names this site\'s own path', () => {
		wp( 'option', 'update', 'axle_trash_settings', '{"kinds":["template"],"retention":30}', '--format=json' );
		expect( seed.json( 'return isset( apply_filters( "site_status_tests", array() )["async"]["axle_trash_media_private"] );' ) ).toBe( false );

		wp( 'option', 'update', 'axle_trash_settings', '{"kinds":["media"],"retention":30}', '--format=json' );
		expect( seed.json( 'return isset( apply_filters( "site_status_tests", array() )["async"]["axle_trash_media_private"] );' ) ).toBe( true );

		const rule = seed.json( 'return ( new AryanX\\Axle\\Trash\\Media() )->nginx_rule();' );
		expect( rule ).toContain( '/axle-trash/ { deny all; return 403; }' );
	} );

	test( 'the Site Health test reports a server that serves the probe, and one that does not', () => {
		wp( 'option', 'update', 'axle_trash_settings', '{"kinds":["media"],"retention":30}', '--format=json' );
		const exposed = seed.json( 'add_filter( "axle_trash_media_exposed", "__return_true" ); return ( new AryanX\\Axle\\Trash\\Health\\SiteHealth() )->run_media_private()["status"];' );
		expect( exposed ).toBe( 'recommended' );
		const hidden = seed.json( 'add_filter( "axle_trash_media_exposed", "__return_false" ); return ( new AryanX\\Axle\\Trash\\Health\\SiteHealth() )->run_media_private()["status"];' );
		expect( hidden ).toBe( 'good' );
	} );
} );
