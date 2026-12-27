// Uses the Outpost sidebar in a real block editor: opens it, checks that it lists the connected
// platforms, opens a picker, saves the post, reloads, and checks that all of it still works.
//
// Usage: node tests/minimum-editor.mjs <site address> <wordpress version>
import assert from 'node:assert/strict';
import { chromium } from '@playwright/test';

const [ , , site, wanted ] = process.argv;
// WordPress names the first release of a branch X.Y, not X.Y.0.
const release = wanted.replace( /^(\d+\.\d+)\.0$/, '$1' );

const browser = await chromium.launch();
const errors = [];
try {
	const page = await browser.newPage( { viewport: { width: 1440, height: 900 } } );
	page.setDefaultTimeout( 20_000 );
	page.on( 'pageerror', ( error ) => errors.push( error.message ) );

	const openEditor = async ( path ) => {
		await page.goto( site + path );
		await page.waitForFunction( () => window.wp?.data?.select( 'core/editor' )?.getCurrentPostId() );
		await page.waitForFunction( () => window.wp.data.select( 'core/editor' ).__unstableIsEditorReady() );
		await page.locator( '.interface-complementary-area' ).first().waitFor();
	};
	const checkSidebar = async () => {
		// WordPress leaves a script out, without an error, when it doesn't know one of the script's dependencies.
		assert.equal(
			await page.locator( 'script#outpost-sidebar-js' ).count(),
			1,
			'WordPress left the Outpost sidebar script out of the editor'
		);
		const button = page.locator( '.interface-pinned-items' ).getByRole( 'button', { name: 'Outpost' } );
		await button.waitFor();
		if ( ( await button.getAttribute( 'aria-expanded' ) ) !== 'true' ) {
			await button.click();
		}
		await page.getByRole( 'button', { name: 'Add from connected platforms' } ).waitFor();
		await page.locator( '.outpost-fetch-recent-button' ).first().click();
		await page.getByRole( 'dialog', { name: /^Pick a recent item/ } ).waitFor();
		await page.keyboard.press( 'Escape' );
		await page.getByRole( 'dialog' ).waitFor( { state: 'detached' } );
	};

	const front = await ( await page.request.get( site ) ).text();
	const running = front.match( /<meta name="generator" content="WordPress ([^"]+)"/ )?.[ 1 ];
	assert.equal( running, release, "This site doesn't run the declared minimum WordPress" );

	await page.goto( `${ site }/wp-login.php` );
	// Posting the form skips the login page's own script, which moves focus while a test types.
	await page.request.post( `${ site }/wp-login.php`, { form: { log: 'admin', pwd: 'password', testcookie: '1' } } );

	// The welcome guide covers the editor on a first visit, so mark it as seen.
	const nonce = await ( await page.request.get( `${ site }/wp-admin/admin-ajax.php?action=rest-nonce` ) ).text();
	const seen = await page.request.post( `${ site }/?rest_route=/wp/v2/users/me`, {
		headers: { 'X-WP-Nonce': nonce },
		data: {
			meta: {
				persisted_preferences: {
					core: { welcomeGuide: false },
					'core/edit-post': { welcomeGuide: false },
					_modified: new Date().toISOString(),
				},
			},
		},
	} );
	assert.ok( seen.ok(), 'The welcome guide could not be marked as seen' );

	await openEditor( '/wp-admin/post-new.php' );
	await checkSidebar();
	const id = await page.evaluate( async () => {
		const { dispatch, select } = window.wp.data;
		dispatch( 'core/editor' ).editPost( { title: 'Oldest WordPress' } );
		dispatch( 'core/block-editor' ).insertBlocks(
			window.wp.blocks.createBlock( 'core/paragraph', { content: 'Written with the Outpost sidebar open.' } )
		);
		await dispatch( 'core/editor' ).savePost();
		return select( 'core/editor' ).didPostSaveRequestSucceed() && select( 'core/editor' ).getCurrentPostId();
	} );
	assert.ok( id, 'The post did not save' );

	await openEditor( `/wp-admin/post.php?post=${ id }&action=edit` );
	await checkSidebar();
	const invalid = await page.evaluate( () =>
		window.wp.data.select( 'core/block-editor' ).getBlocks().filter( ( { isValid } ) => ! isValid ).length
	);
	assert.equal( invalid, 0, 'Blocks that came back invalid' );
	assert.deepEqual( errors, [], 'JavaScript errors in the editor' );
	console.log( `ok: The Outpost sidebar works on WordPress ${ wanted }` );
} catch ( error ) {
	console.error( `::error::${ error.message }`, '\nJavaScript errors in the editor:', errors );
	process.exitCode = 1;
} finally {
	await browser.close();
}
