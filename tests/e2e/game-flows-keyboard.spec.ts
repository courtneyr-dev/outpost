import { expect, test, type Page } from '@playwright/test';
import {
	FX,
	choose_radio,
	collect_status,
	expect_lookups_answered,
	expect_no_provider_requests,
	game_lookup,
	guard_requests,
	launch_installed,
	library_lookup,
	literal,
	published_post,
	reset_server_state,
	share_link,
	tab_to,
	type_into,
	writer_state,
	type Guards,
} from './game-flows-helpers';
import { sign_in } from './helpers';

/**
 * OUT-MOBILE: each game flow completed with the keyboard alone (Tab,
 * Shift+Tab, arrow keys, Enter, Space and typing). No click, tap or
 * locator action moves focus or activates a control; locators only name
 * the control Tab must reach and read results back.
 *
 * `tab_to` fails on a focus trap (focus held on one control across Tab
 * presses) and when a control can't be reached within its press budget.
 */

// Each run reads WordPress back through WP-CLI (about 3 s a call).
test.describe.configure({ timeout: 90_000 });

let guards: Guards;

test.beforeEach(async ({ page, context }) => {
	reset_server_state();
	guards = await guard_requests(context);
	await sign_in(page);
	await launch_installed(page);
});

test.afterEach(() => {
	expect_no_provider_requests(guards);
});

async function press_on(page: Page, name: string | RegExp, key = 'Enter'): Promise<void> {
	await tab_to(page, page.getByRole('button', { name }));
	await page.keyboard.press(key);
}

async function open_play(page: Page): Promise<void> {
	await press_on(page, /^Doing/);
	await choose_radio(page, 'outpost-listen-variant', 'play');
}

async function post_play(page: Page): Promise<void> {
	await press_on(page, 'Review play');
	const review = page.getByRole('region', { name: 'Review before posting' });
	await expect(review).toBeVisible();
	await tab_to(page, review.getByRole('button', { name: 'Post play' }));
	await page.keyboard.press('Enter');
}

test('keyboard: play (FX-A1) of an owned game, picked from the library', async ({ page }) => {
	await open_play(page);
	const library = library_lookup(page);
	await type_into(page, library.input, FX.W1.title);
	await page.keyboard.press('Enter');
	await press_on(page, new RegExp(`In your library · BGG ${FX.W1.id}$`));
	await expect(page.getByText('Linked to your library copy.')).toBeVisible();
	expect_lookups_answered(guards);
	await expect(page.locator('#outpost-listen-target')).toHaveValue(FX.W1.url);

	await type_into(page, page.getByLabel('Minutes played'), '50');
	await post_play(page);

	const post = await published_post(page);
	expect(post.kinds).toEqual(['play']);
	expect(post.game_ref).toMatchObject({
		ids: [{ provider: 'bgg', type: 'boardgame', id: FX.W1.id }],
		catalog: { plugin: 'games-collector', post_id: FX.C1 },
		match: 'selected',
	});
	expect(Number(post.minutes)).toBe(50);
	expect(writer_state().calls, 'A play of an owned game writes nothing to the catalog.').toEqual([]);
});

test('keyboard: play (FX-A2) picked from the game lookup', async ({ page }) => {
	await open_play(page);
	const lookup = game_lookup(page);
	await type_into(page, lookup.input, FX.W1.title);
	await page.keyboard.press('Enter');
	await press_on(page, /^Harbor Lights \(1998\)/);
	await expect(page.locator('#outpost-listen-target')).toHaveValue(FX.W1.url);

	await type_into(page, page.getByLabel('Minutes played'), '35');
	const date = await page.getByLabel('Date played').inputValue();
	await post_play(page);

	const post = await published_post(page);
	expect(post.kinds).toEqual(['play']);
	expect(post.game_ref).toMatchObject({ catalog: null, ids: [{ provider: 'bgg', type: 'boardgame', id: FX.W1.id }], match: 'selected' });
	expect(post.date).toBe(date);
	expect(Number(post.minutes)).toBe(35);
	expect_lookups_answered(guards);
});

test('keyboard: add to collection (FX-K1, online) after a lookup pick', async ({ page }) => {
	await open_play(page);
	const lookup = game_lookup(page);
	await type_into(page, lookup.input, 'Lone Keeper');
	await page.keyboard.press('Enter');
	await press_on(page, new RegExp(`^${literal(FX.W4.title)}`));
	await expect(page.locator('#outpost-listen-target')).toHaveValue(FX.W4.url);

	await press_on(page, 'Add to collection');
	await press_on(page, 'Confirm', ' ');
	await expect(collect_status(page)).toHaveText(
		`Added “${FX.W4.title}” to your collection as draft record ${String(FX.FIRST_DRAFT)}.`,
	);
	const state = writer_state();
	expect(state.calls.map((c) => [c.work, c.status, c.post_id])).toEqual([
		[`bgg:boardgameexpansion:${FX.W4.id}`, 'created', FX.FIRST_DRAFT],
	]);

	// The play itself still posts from the keyboard after the add.
	await post_play(page);
	const post = await published_post(page);
	expect(post.kinds).toEqual(['play']);
	expect(post.game_ref).toMatchObject({ ids: [{ provider: 'bgg', type: 'boardgameexpansion', id: FX.W4.id }], catalog: null });
});

test('keyboard: link to the existing record (FX-K2)', async ({ page }) => {
	await open_play(page);
	const lookup = game_lookup(page);
	await type_into(page, lookup.input, FX.W2.title);
	await page.keyboard.press('Enter');
	await press_on(page, new RegExp(`^${literal(FX.W2.title)} \\(2021\\)`));

	await press_on(page, 'Add to collection');
	await press_on(page, 'Confirm');
	await expect(collect_status(page)).toContainText(`record ${String(FX.C3)}. Nothing was added.`);
	const answered = page.waitForResponse((r) => r.url().includes('outpost/v1/lookup'));
	await press_on(page, 'Link to the existing record');
	await answered;
	expect_lookups_answered(guards);
	await expect(page.getByText('Linked to your library copy.')).toBeVisible();

	await post_play(page);
	const post = await published_post(page);
	expect(post.game_ref).toMatchObject({ catalog: { post_id: FX.C3 }, ids: [{ id: FX.W2.id }] });
});

test('keyboard: share (FX-W3) posts a wish', async ({ page }) => {
	// The share sheet itself belongs to the OS; from the landing page on, only keys.
	await share_link(page, await (await page.request.get('/post/manifest.json')).json(), FX.W3.title, FX.W3.url);
	await press_on(page, 'Use shared content');
	await expect(page.locator('#outpost-reply-target')).toHaveValue(FX.W3.url);
	await expect(page.getByRole('radio', { name: 'Wishlist' })).toBeChecked();
	await press_on(page, 'Post wishlist');

	const post = await published_post(page);
	expect(post.kinds).toEqual(['wish']);
	expect(post.game_ref).toMatchObject({ ids: [{ provider: 'bgg', type: 'boardgameexpansion', id: FX.W3.id }] });
});
