const { test, expect, newPost, publish, createPost, wpEval } = require( '../../../meta-box/tests/e2e/fixtures' );

// Deleting a post removes its connections only for registered relationships, and the shared cleanup runs without the fixtures.
test.afterAll( () => wpEval( "global $wpdb; $wpdb->delete( $wpdb->mb_relationships, [ 'type' => 'e2e_rel' ] );" ) );

test( 'connects a post to a page', async ( { page } ) => {
	// Unique, since a retry creates another page.
	const title = `E2E Target ${ Date.now() }`;
	createPost( 'page', title );
	await newPost( page );

	await page.locator( '#e2e_rel_to + .select2' ).click();
	await page.locator( '.select2-search__field' ).fill( title );
	await page.locator( '.select2-results__option', { hasText: title } ).click();
	await publish( page );

	await page.reload();
	await expect( page.locator( '#e2e_rel_to + .select2' ) ).toContainText( title );
} );
