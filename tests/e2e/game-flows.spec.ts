import { chromium, devices, expect, test, type Page } from '@playwright/test';
import { mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import {
	FX,
	collect_status,
	expect_lookups_answered,
	expect_no_provider_requests,
	game_lookup,
	guard_requests,
	launch_installed,
	library_lookup,
	queued_entries,
	published_post,
	read_manifest,
	reset_server_state,
	share_link,
	writer_state,
	type Guards,
} from './game-flows-helpers';
import { sign_in } from './helpers';

/**
 * OUT-MOBILE: the play, add-to-collection and share flows on a phone-sized
 * touch screen, run from the installed app's start_url under the service
 * worker, through the Web Share Target, and offline from the service
 * worker's cache.
 *
 * Fixtures: FX-A1 (play of FX-W1 linked to FX-C1), FX-W3 (a shared BGG
 * expansion, posted as the FX-A5 wish), FX-K1 (one write key sent twice:
 * the first call creates the draft, the retry returns it) and FX-K2 (a game
 * the catalog already holds, linked instead of copied). Post Kinds and BGG
 * are the double in tests/e2e/post-kinds-for-indieweb/; no request leaves
 * the site.
 */

// Pixel 7: 412x915, touch, mobile viewport. Chromium already runs this file.
const { defaultBrowserType: _browser, ...pixel7 } = devices['Pixel 7'];
test.use({ ...pixel7 });

// Each run reads WordPress back through WP-CLI (about 3 s a call).
test.describe.configure({ timeout: 90_000 });

let guards: Guards;

test.beforeEach(async ({ page, context }) => {
	reset_server_state();
	guards = await guard_requests(context);
	await sign_in(page);
});

test.afterEach(() => {
	expect_no_provider_requests(guards);
});

/**
 * WCAG 1.4.10 Reflow: at 412 CSS px nothing may push the page wider than
 * the screen. Names the text that runs past the right edge.
 */
async function expect_fits_screen(page: Page, where: string): Promise<void> {
	const overflow = await page.evaluate(() => {
		const doc = document.documentElement;
		const edge = doc.clientWidth;
		// Fixed and hidden boxes (and what they hold) don't count.
		const in_flow = (el: Element): boolean => {
			for (let at: Element | null = el; at; at = at.parentElement) {
				const style = getComputedStyle(at);
				if (style.position === 'fixed' || style.visibility === 'hidden' || style.display === 'none') return false;
			}
			return true;
		};
		// Text that can't wrap runs past its own box, so measure text ranges, not element boxes.
		const past: { right: number; where: string }[] = [];
		const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
		for (let node = walker.nextNode(); node; node = walker.nextNode()) {
			const parent = node.parentElement;
			if (!parent || !(node.textContent ?? '').trim() || !in_flow(parent)) continue;
			const range = document.createRange();
			range.selectNodeContents(node);
			const right = range.getBoundingClientRect().right + window.scrollX;
			if (right > edge + 1) {
				past.push({
					right,
					where: `<${parent.tagName.toLowerCase()} class="${parent.getAttribute('class') ?? ''}"> to ${String(Math.round(right))} px: ${(node.textContent ?? '').trim().slice(0, 80)}`,
				});
			}
		}
		past.sort((a, b) => b.right - a.right);
		return { scroll: doc.scrollWidth, edge, culprit: past.slice(0, 3).map((p) => p.where).join(' | ') };
	});
	expect(
		overflow.scroll,
		`${where} fits the ${String(overflow.edge)} px screen without sideways scrolling (WCAG 1.4.10). Widest: ${overflow.culprit}`,
	).toBeLessThanOrEqual(overflow.edge);
}

/** "Review play", check the review fits the phone, then "Post play". */
async function review_and_post(page: Page): Promise<void> {
	await page.getByRole('button', { name: 'Review play' }).tap();
	const review = page.getByRole('region', { name: 'Review before posting' });
	await expect(review).toBeVisible();
	await expect_fits_screen(page, 'The play review');
	await review.getByRole('button', { name: 'Post play' }).tap();
}

test('installed PWA: the composer is installable and the manifest declares the share target', async ({ baseURL }) => {
	// Installability needs a real (non-incognito) profile and full Chromium.
	const profile = mkdtempSync(join(tmpdir(), 'g25-pwa-'));
	const context = await chromium.launchPersistentContext(profile, { channel: 'chromium', baseURL: baseURL ?? 'http://localhost:8888' });
	try {
		const page = context.pages()[0] ?? (await context.newPage());
		await page.goto('/post/');
		await page.evaluate(async () => {
			await navigator.serviceWorker.register('/post/sw', { scope: '/post/' });
			await navigator.serviceWorker.ready;
		});
		await page.reload();
		await page.waitForFunction(() => navigator.serviceWorker.controller !== null);

		const cdp = await context.newCDPSession(page);
		const app = (await cdp.send('Page.getAppManifest')) as { url: string; errors: unknown[] };
		expect(app.url, 'The shell links its manifest.').toMatch(/\/post\/manifest\.json$/);
		expect(app.errors, 'The manifest parses without errors.').toEqual([]);
		const { installabilityErrors } = (await cdp.send('Page.getInstallabilityErrors')) as {
			installabilityErrors: Array<{ errorId: string }>;
		};
		expect(installabilityErrors, 'Chromium can install the composer.').toEqual([]);

		const manifest = await read_manifest(page);
		expect(manifest.start_url).toBe('/post/');
		expect(manifest.share_target).toMatchObject({
			action: '/post/share-target',
			method: 'POST',
			enctype: 'multipart/form-data',
			params: { title: 'title', text: 'text', url: 'url' },
		});
	} finally {
		await context.close();
	}
});

test('play (FX-A1): a play of an owned game, picked from the library, posts with its session', async ({ page }) => {
	await launch_installed(page);
	await page.getByRole('button', { name: /^Doing/ }).tap();
	await page.getByRole('radio', { name: 'Play' }).check();

	const library = library_lookup(page);
	await library.input.fill(FX.W1.title);
	await library.button.tap();
	await page.getByRole('button', { name: new RegExp(`In your library · BGG ${FX.W1.id}$`) }).tap();
	await expect(page.getByText('Linked to your library copy.')).toBeVisible();
	// The library row names BGG 9000001; the composer asks the lookup proxy for that ID.
	expect_lookups_answered(guards);
	await expect(page.locator('#outpost-listen-target')).toHaveValue(FX.W1.url);
	await expect(page.locator('#outpost-listen-watch-title')).toHaveValue(FX.W1.title);

	await page.getByLabel('Date played').fill('2026-12-05');
	await page.getByLabel('Minutes played').fill('50');
	await review_and_post(page);

	const post = await published_post(page);
	expect(post.kinds).toEqual(['play']);
	expect(post.game_ref).toMatchObject({
		ids: [{ provider: 'bgg', type: 'boardgame', id: FX.W1.id }],
		catalog: { plugin: 'games-collector', post_id: FX.C1 },
		match: 'selected',
		snapshot: { title: FX.W1.title, url: `https://boardgamegeek.com/boardgame/${FX.W1.id}`, year: '1998' },
	});
	expect(post.date).toBe('2026-12-05');
	expect(Number(post.minutes)).toBe(50);
	expect(writer_state().calls, 'A play of an owned game writes nothing to the catalog.').toEqual([]);
});

test('play (FX-A2): a play picked from the game lookup posts with its game_ref and no ownership claim', async ({ page }) => {
	await launch_installed(page);
	await page.getByRole('button', { name: /^Doing/ }).tap();
	await page.getByRole('radio', { name: 'Play' }).check();

	const lookup = game_lookup(page);
	await lookup.input.fill(FX.W1.title);
	await lookup.button.tap();
	await page.getByRole('button', { name: /^Harbor Lights \(1998\)/ }).tap();
	await expect(page.locator('#outpost-listen-target')).toHaveValue(FX.W1.url);
	await expect(page.locator('#outpost-listen-watch-title')).toHaveValue(FX.W1.title);

	await page.getByLabel('Date played').fill('2026-12-06');
	await page.getByLabel('Minutes played').fill('45');
	await page.getByRole('button', { name: 'Add player' }).tap();
	await page.getByLabel('Player 1 name', { exact: true }).fill('Fixture Player A');
	await expect_fits_screen(page, 'The play form');
	await page.getByRole('button', { name: 'Review play' }).tap();
	const review = page.getByRole('region', { name: 'Review before posting' });
	await expect(review).toContainText('Fixture Player A');
	await expect_fits_screen(page, 'The play review');
	await review.getByRole('button', { name: 'Post play' }).tap();

	const post = await published_post(page);
	expect(post.kinds).toEqual(['play']);
	expect(post.game_ref).toMatchObject({
		ids: [{ provider: 'bgg', type: 'boardgame', id: FX.W1.id }],
		catalog: null,
		match: 'selected',
		snapshot: { title: FX.W1.title, url: `https://boardgamegeek.com/boardgame/${FX.W1.id}`, year: '1998' },
	});
	expect(post.date).toBe('2026-12-06');
	expect(Number(post.minutes)).toBe(45);
	expect(post.players).toEqual([{ name: 'Fixture Player A', score: '' }]);
	expect(writer_state().calls, 'Posting a play writes nothing to the catalog.').toEqual([]);
	expect_lookups_answered(guards);
});

test('add to collection (FX-K1) offline: the confirmed write queues, survives an offline relaunch from the service worker cache, and its retry returns the first draft', async ({ page, context }) => {
	const manifest = await launch_installed(page);
	await page.getByRole('button', { name: /^Doing/ }).tap();
	await page.getByRole('radio', { name: 'Play' }).check();

	const lookup = game_lookup(page);
	await lookup.input.fill('Lone Keeper');
	await lookup.button.tap();
	await page.getByRole('button', { name: new RegExp(`^${FX.W4.title}`) }).tap();
	await expect(page.locator('#outpost-listen-target')).toHaveValue(FX.W4.url);
	await expect(page.locator('#outpost-listen-watch-title')).toHaveValue(FX.W4.title);

	// The first write reaches WordPress, then the connection drops before
	// the answer arrives: the composer can't know the draft exists.
	const writes: number[] = [];
	await page.route(
		(url) => url.pathname === '/wp-json/outpost/v1/collection',
		async (route) => {
			if (writes.length === 0) {
				const response = await route.fetch();
				writes.push(response.status());
				await context.setOffline(true);
				await route.abort('internetdisconnected');
				return;
			}
			writes.push(-1);
			await route.continue();
		},
	);

	await page.getByRole('button', { name: 'Add to collection' }).tap();
	await expect(collect_status(page)).toHaveText(`Add “${FX.W4.title}” to your collection as a draft?`);
	await page.getByRole('button', { name: 'Confirm' }).tap();
	await expect(collect_status(page)).toHaveText(`Saved. “${FX.W4.title}” will be added when you're back online.`);
	expect(writes[0], 'The first write reached WordPress and created the draft.').toBe(201);
	const first = writer_state();
	expect(first.calls).toHaveLength(1);
	expect(first.calls[0]).toMatchObject({ work: `bgg:boardgameexpansion:${FX.W4.id}`, status: 'created', post_id: FX.FIRST_DRAFT });

	// The write waits in the queue, unclaimed, before the app closes.
	await expect.poll(async () => (await queued_entries(page)).map((e) => e.source)).toEqual(['collect']);
	await expect
		.poll(async () => (await queued_entries(page)).every((e) => (e.claimedUntil ?? 0) <= Date.now()), { timeout: 15_000 })
		.toBe(true);

	// Relaunch offline: the service worker serves the shell from its cache.
	const relaunch = await page.goto(manifest.start_url);
	expect(relaunch?.fromServiceWorker(), 'The offline launch comes from the service worker.').toBe(true);
	await expect(page.locator('#outpost-root')).toHaveCount(1);
	expect(await page.evaluate(() => navigator.onLine)).toBe(false);
	expect((await queued_entries(page)).map((e) => e.source)).toEqual(['collect']);

	// Back online: the queue replays the same key, and the writer returns the first draft.
	await context.setOffline(false);
	await expect.poll(() => writer_state().calls.length, { timeout: 45_000 }).toBe(2);
	const after = writer_state();
	expect(after.calls[1]).toMatchObject({
		source: after.calls[0]?.source,
		work: `bgg:boardgameexpansion:${FX.W4.id}`,
		status: 'existing',
		post_id: FX.FIRST_DRAFT,
	});
	expect(Object.values(after.drafts), 'One write key, one draft.').toEqual([FX.FIRST_DRAFT]);
	await expect.poll(async () => (await queued_entries(page)).length, { timeout: 15_000 }).toBe(0);
});

test('add to collection (FX-K2): a game the catalog holds offers "Link to the existing record", and the play links that record', async ({ page }) => {
	await launch_installed(page);
	await page.getByRole('button', { name: /^Doing/ }).tap();
	await page.getByRole('radio', { name: 'Play' }).check();

	const lookup = game_lookup(page);
	await lookup.input.fill(FX.W2.title);
	await lookup.button.tap();
	await page.getByRole('button', { name: new RegExp(`^${FX.W2.title} \\(2021\\)`) }).tap();
	await expect(page.locator('#outpost-listen-target')).toHaveValue(FX.W2.url);

	await page.getByRole('button', { name: 'Add to collection' }).tap();
	await page.getByRole('button', { name: 'Confirm' }).tap();
	await expect(collect_status(page)).toHaveText(
		`“${FX.W2.title}” is already in your collection as record ${String(FX.C3)}. Nothing was added.`,
	);
	// Linking reads the record back through the lookup proxy by its BGG ID.
	const answered = page.waitForResponse((r) => r.url().includes('outpost/v1/lookup'));
	await page.getByRole('button', { name: 'Link to the existing record' }).tap();
	await answered;
	expect_lookups_answered(guards);
	await expect(page.getByText('Linked to your library copy.')).toBeVisible();

	await review_and_post(page);
	const post = await published_post(page);
	expect(post.kinds).toEqual(['play']);
	expect(post.game_ref).toMatchObject({
		ids: [{ provider: 'bgg', type: 'boardgame', id: FX.W2.id }],
		catalog: { plugin: 'games-collector', post_id: FX.C3 },
		match: 'selected',
	});
	const state = writer_state();
	expect(state.calls.map((c) => c.status)).toEqual(['match']);
	expect(state.drafts, 'A match writes no draft.').toEqual({});
});

test('share (FX-W3): a BoardGameGeek link shared to the installed app opens the wish picker and posts a wish with its game_ref', async ({ page }) => {
	const manifest = await launch_installed(page);
	const navigations: string[] = [];
	page.on('request', (request) => {
		if (request.isNavigationRequest()) navigations.push(request.url());
	});
	await share_link(page, manifest, FX.W3.title, FX.W3.url);

	// The dispatcher's 303 lands on the composer with the game source's wish picker.
	const landed = navigations.map((u) => new URL(u)).find((u) => u.pathname === '/post/' && u.searchParams.has('picker'));
	expect(landed, `The share redirected to the composer picker. Navigations: ${navigations.join(' ')}`).toBeTruthy();
	expect(Object.fromEntries(landed?.searchParams ?? [])).toMatchObject({ picker: 'reply', default: 'wishlist', source: 'bgg', url: FX.W3.url });

	const review = page.getByRole('region', { name: 'Shared content' });
	await expect(review).toContainText(FX.W3.url);
	await review.getByRole('button', { name: 'Use shared content' }).tap();
	await expect(review).toBeHidden();
	await expect(page.getByRole('radio', { name: 'Wishlist' })).toBeChecked();
	await expect(page.locator('#outpost-reply-target')).toHaveValue(FX.W3.url);

	await page.getByRole('button', { name: 'Post wishlist' }).tap();
	const post = await published_post(page);
	expect(post.kinds).toEqual(['wish']);
	expect(post.game_ref).toMatchObject({
		ids: [{ provider: 'bgg', type: 'boardgameexpansion', id: FX.W3.id }],
		catalog: null,
		match: 'id',
		snapshot: { url: `https://boardgamegeek.com/boardgameexpansion/${FX.W3.id}` },
	});
});

test('share, review (#391 R1 handoff): a shared BoardGameGeek link can start a review', async ({ page }) => {
	// Expected red until the share picker offers Review (OUT-SHARE #391 R1
	// follow-up). Red in runs 47753675816, 47754733971 and 47755899805. When
	// Review ships this test reports "expected to fail" and the mark comes off.
	test.fail(true, 'The share picker has no Review choice yet (OUT-SHARE #391 R1 follow-up).');
	const manifest = await launch_installed(page);
	await share_link(page, manifest, FX.W3.title, FX.W3.url);
	await page.getByRole('region', { name: 'Shared content' }).getByRole('button', { name: 'Use shared content' }).tap();

	// The game source offers review (mode_options); the picker must too.
	const review_choice = page.getByRole('radio', { name: 'Review' });
	await expect(review_choice, 'The share picker offers Review for a shared game.').toBeVisible({ timeout: 5_000 });
	await review_choice.check();
	await page.getByRole('button', { name: /^Post review/ }).tap();
	const post = await published_post(page);
	expect(post.kinds).toEqual(['review']);
	expect(post.game_ref).toMatchObject({ ids: [{ provider: 'bgg', type: 'boardgameexpansion', id: FX.W3.id }] });
});
