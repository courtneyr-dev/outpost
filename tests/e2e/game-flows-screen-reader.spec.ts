import { expect, test, type Page } from '@playwright/test';
import {
	FX,
	expect_lookups_answered,
	expect_no_provider_requests,
	guard_requests,
	launch_installed,
	literal,
	published_post,
	read_manifest,
	reset_server_state,
	share_link,
	spoken,
	spoken_log,
	sr_act,
	sr_move_to,
	sr_type,
	start_screen_reader,
	stop_screen_reader,
	writer_state,
	type Guards,
} from './game-flows-helpers';
import { sign_in } from './helpers';

/**
 * OUT-MOBILE: each game flow completed through a screen reader's virtual
 * cursor. Guidepup's Virtual Screen Reader runs in the page, reads the
 * accessibility tree, and moves, activates and types only through what it
 * announces: a control without an accessible name can't be found by its
 * name. Status changes must reach the spoken log through their live
 * regions.
 *
 * Not a real NVDA, JAWS, VoiceOver or TalkBack run; see the PR body.
 */

// The reader loads from a blob: module; the shell's CSP isn't what's under test.
test.use({ bypassCSP: true });

// Each run reads WordPress back through WP-CLI (about 3 s a call).
test.describe.configure({ timeout: 90_000 });

let guards: Guards;

test.beforeEach(async ({ page, context }) => {
	reset_server_state();
	guards = await guard_requests(context);
	await sign_in(page);
});

test.afterEach(async ({ page }) => {
	await stop_screen_reader(page);
	expect_no_provider_requests(guards);
});

async function activate(page: Page, pattern: RegExp): Promise<void> {
	await sr_move_to(page, pattern);
	await sr_act(page);
}

async function fill(page: Page, pattern: RegExp, text: string): Promise<void> {
	await sr_move_to(page, pattern);
	await sr_act(page);
	await sr_type(page, text);
}

async function heard(page: Page, text: string): Promise<void> {
	await expect
		.poll(async () => (await spoken_log(page)).some((phrase) => phrase.includes(text)), {
			message: `The screen reader announces “${text}”.`,
			timeout: 20_000,
		})
		.toBe(true);
}

async function open_play(page: Page): Promise<void> {
	await activate(page, /^button, Doing\b/);
	await activate(page, /^radio, Play\b/);
	await expect(page.getByRole('radio', { name: 'Play' })).toBeChecked();
}

// The reader's name code (dom-accessibility-api, bundled) trims each child's
// text and joins inline children with no space, so it announces a result as
// "Harbor Lights(1998)"; Chrome names it "Harbor Lights (1998)". The year
// patterns take either.

/** Type a title into a lookup field, then press the "Look it up" button that follows it. */
async function look_up(page: Page, field: RegExp, text: string, input: string): Promise<void> {
	await fill(page, field, text);
	await expect(page.locator(input)).toHaveValue(text);
	await activate(page, spoken('button', 'Look it up'));
	await expect(page.locator('.outpost-media-lookup__results').first(), 'The lookup shows results.').toBeVisible();
}

async function post_play(page: Page): Promise<void> {
	await activate(page, spoken('button', 'Review play'));
	await sr_move_to(page, /^(region, )?Review before posting\b|^heading, Review before posting\b/);
	await activate(page, spoken('button', 'Post play'));
	await heard(page, 'Posted to');
}

test('screen reader: play (FX-A1) of an owned game, picked from the library', async ({ page }) => {
	await launch_installed(page);
	await start_screen_reader(page);
	await open_play(page);

	await look_up(page, /^searchbox, Search my library\b/, FX.W1.title, '#outpost-listen-library-media-lookup-query');
	await activate(page, new RegExp(`^button, .*In your library · BGG ${FX.W1.id}$`));
	await heard(page, 'Linked to your library copy.');
	expect_lookups_answered(guards);
	await expect(page.locator('#outpost-listen-target')).toHaveValue(FX.W1.url);

	await fill(page, /^textbox, Minutes played\b/, '50');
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

test('screen reader: play (FX-A2) picked from the game lookup', async ({ page }) => {
	await launch_installed(page);
	await start_screen_reader(page);
	await open_play(page);

	await look_up(page, /^searchbox, Look up a game\b/, FX.W1.title, '#outpost-listen-play-media-lookup-query');
	await activate(page, /^button, Harbor Lights ?\(1998\)/);
	await expect(page.locator('#outpost-listen-target')).toHaveValue(FX.W1.url);

	await fill(page, /^textbox, Minutes played\b/, '25');
	await post_play(page);

	const post = await published_post(page);
	expect(post.kinds).toEqual(['play']);
	expect(post.game_ref).toMatchObject({ catalog: null, ids: [{ provider: 'bgg', type: 'boardgame', id: FX.W1.id }], match: 'selected' });
	expect(Number(post.minutes)).toBe(25);
	expect_lookups_answered(guards);
});

test('screen reader: add to collection (FX-K1, online) after a lookup pick', async ({ page }) => {
	await launch_installed(page);
	await start_screen_reader(page);
	await open_play(page);

	await look_up(page, /^searchbox, Look up a game\b/, 'Lone Keeper', '#outpost-listen-play-media-lookup-query');
	await activate(page, new RegExp(`^button, ${literal(FX.W4.title)}`));
	await expect(page.locator('#outpost-listen-target')).toHaveValue(FX.W4.url);

	await expect(page.getByRole('button', { name: 'Add to collection' }), 'The collection gate check has answered.').toBeVisible();
	await activate(page, spoken('button', 'Add to collection'));
	await heard(page, `Add “${FX.W4.title}” to your collection as a draft?`);
	await activate(page, spoken('button', 'Confirm'));
	await heard(page, `Added “${FX.W4.title}” to your collection as draft record ${String(FX.FIRST_DRAFT)}.`);
	expect(writer_state().calls.map((c) => [c.work, c.status])).toEqual([[`bgg:boardgameexpansion:${FX.W4.id}`, 'created']]);
});

test('screen reader: link to the existing record (FX-K2)', async ({ page }) => {
	await launch_installed(page);
	await start_screen_reader(page);
	await open_play(page);

	await look_up(page, /^searchbox, Look up a game\b/, FX.W2.title, '#outpost-listen-play-media-lookup-query');
	await activate(page, new RegExp(`^button, ${literal(FX.W2.title)} ?\\(2021\\)`));
	await expect(page.getByRole('button', { name: 'Add to collection' }), 'The collection gate check has answered.').toBeVisible();
	await activate(page, spoken('button', 'Add to collection'));
	await activate(page, spoken('button', 'Confirm'));
	await heard(page, `is already in your collection as record ${String(FX.C3)}. Nothing was added.`);
	const answered = page.waitForResponse((r) => r.url().includes('outpost/v1/lookup'));
	await activate(page, spoken('button', 'Link to the existing record'));
	await answered;
	expect_lookups_answered(guards);
	await heard(page, 'Linked to your library copy.');

	await post_play(page);
	const post = await published_post(page);
	expect(post.game_ref).toMatchObject({ catalog: { post_id: FX.C3 }, ids: [{ id: FX.W2.id }] });
});

test('screen reader: share (FX-W3) posts a wish', async ({ page }) => {
	await launch_installed(page);
	await share_link(page, await read_manifest(page), FX.W3.title, FX.W3.url);
	await start_screen_reader(page);

	await sr_move_to(page, /^(region, )?Shared content\b/);
	await activate(page, spoken('button', 'Use shared content'));
	await expect(page.locator('#outpost-reply-target')).toHaveValue(FX.W3.url);
	await sr_move_to(page, /^radio, Wishlist\b/);
	await expect(page.getByRole('radio', { name: 'Wishlist' })).toBeChecked();
	await activate(page, spoken('button', 'Post wishlist'));
	await heard(page, 'Posted to');

	const post = await published_post(page);
	expect(post.kinds).toEqual(['wish']);
	expect(post.game_ref).toMatchObject({ ids: [{ provider: 'bgg', type: 'boardgameexpansion', id: FX.W3.id }] });
});
