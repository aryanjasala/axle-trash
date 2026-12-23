// A site rule that denies delete_post on one item is respected for templates, and a restore that
// replaces a newer template needs the right to move that one to the trash.
const { test, expect, wp, wpEval } = require( './utils' );
const seed = require( './seed' );

const deny = ( ...ids ) => wpEval( `update_option( 'axle_trash_test_deny', array( ${ ids.join( ', ' ) } ), false );` );
const allow = () => wpEval( "delete_option( 'axle_trash_test_deny' );" );
const theme = () => wp( 'theme', 'list', '--status=active', '--field=name' );

test.describe( 'per-item permissions', () => {
	test.beforeAll( () => seed.installFixture() );
	test.beforeEach( () => {
		allow();
		seed.reset();
	} );
	test.afterEach( () => allow() );

	test( 'a parked template a site rule denies is hidden and cannot be restored, until the rule goes', async ( { page, rest } ) => {
		const tpl = seed.dbTemplate( 'axle-deny-parked', 'PARKED' );
		await rest( 'DELETE', `/wp/v2/templates/${ theme() }//axle-deny-parked?force=true` );
		expect( seed.status( tpl ) ).toBe( 'axle_trash' );

		await page.goto( '/wp-admin/tools.php?page=axle-trash' );
		expect( await page.locator( '.axle-ui' ).innerText() ).toContain( 'axle-deny-parked' );

		deny( tpl );

		const refused = await rest( 'POST', `/axle-trash/v1/items/${ tpl }/restore` );
		expect( refused.status ).toBe( 403 );
		expect( seed.status( tpl ) ).toBe( 'axle_trash' );

		await page.goto( '/wp-admin/tools.php?page=axle-trash' );
		expect( await page.locator( '.axle-ui' ).innerText() ).not.toContain( 'axle-deny-parked' );

		allow();

		expect( ( await rest( 'POST', `/axle-trash/v1/items/${ tpl }/restore` ) ).status ).toBe( 200 );
		expect( seed.status( tpl ) ).toBe( 'publish' );
	} );

	test( 'a live template the person may not delete is not replaced, with or without the replace flag', async ( { rest } ) => {
		const old = seed.dbTemplate( 'axle-deny-clash', 'OLD' );
		await rest( 'DELETE', `/wp/v2/templates/${ theme() }//axle-deny-clash?force=true` );
		const newer = seed.dbTemplate( 'axle-deny-clash', 'NEWER' );

		deny( newer );

		for ( const data of [ { replace: true }, {} ] ) {
			const refused = await rest( 'POST', `/axle-trash/v1/items/${ old }/restore`, data );
			expect( refused.status ).toBe( 403 );
			expect( refused.body.code ).toBe( 'axle_trash_conflict_denied' );
			expect( JSON.stringify( refused.body ) ).not.toContain( String( newer ) );
			expect( seed.status( old ) ).toBe( 'axle_trash' );
			expect( seed.status( newer ) ).toBe( 'publish' );
		}

		allow();

		expect( ( await rest( 'POST', `/axle-trash/v1/items/${ old }/restore`, { replace: true } ) ).status ).toBe( 200 );
		expect( seed.status( old ) ).toBe( 'publish' );
		expect( seed.status( newer ) ).toBe( 'axle_trash' );
	} );
} );
