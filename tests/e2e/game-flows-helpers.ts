import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { expect, type BrowserContext, type Locator, type Page } from '@playwright/test';
import { session } from './helpers';

/**
 * Shared steps for the game-flow runs (play, add to collection, share).
 *
 * The wp-env site runs Outpost against tests/e2e/post-kinds-for-indieweb/,
 * a Post Kinds double that answers from the Games Collector contract's
 * synthetic fixtures (CONTRACT.md section 9, IDs from 9000001). Server
 * state is read back through WP-CLI by post identity, never from the page.
 */

export const FX = {
	W1: { id: '9000001', title: 'Harbor Lights', url: 'https://boardgamegeek.com/boardgame/9000001/harbor-lights' },
	W2: { id: '9000002', title: 'Harbor Lights', url: 'https://boardgamegeek.com/boardgame/9000002/harbor-lights' },
	W3: {
		id: '9000003',
		title: 'Harbor Lights: Storm Season',
		url: 'https://boardgamegeek.com/boardgameexpansion/9000003/harbor-lights-storm-season',
	},
	W4: {
		id: '9000004',
		title: 'Harbor Lights: Lone Keeper',
		url: 'https://boardgamegeek.com/boardgameexpansion/9000004/harbor-lights-lone-keeper',
	},
	C1: 9000101,
	C3: 9000103,
	FIRST_DRAFT: 9000201,
} as const;

/** Hosts the runs must never reach, from the browser or from WordPress. */
const PROVIDER_HOST = /^https?:\/\/([^/]*\.)?(boardgamegeek\.com|rpggeek\.com|rawg\.io|steampowered\.com|igdb\.com)(\/|$)/;

// --- Server side (WP-CLI on the wp-env dev site) ---------------------------

function wp_eval<T>(php: string): T {
	const out = execFileSync('npx', ['wp-env', 'run', 'cli', '--', 'wp', 'eval', php], {
		encoding: 'utf8',
		stdio: ['ignore', 'pipe', 'inherit'],
	});
	const start = out.indexOf('{"v":');
	if (start === -1) throw new Error('wp eval printed no result: ' + out);
	return (JSON.parse(out.slice(start, out.lastIndexOf('}') + 1)) as { v: T }).v;
}

function php_string(value: string): string {
	return `base64_decode('${Buffer.from(value, 'utf8').toString('base64')}')`;
}

/** Clear the writer ledger, the blocked-request log and the e2e editor's lookup rate limit. */
export function reset_server_state(): void {
	wp_eval<boolean>(`
		delete_option( 'outpost_e2e_pkiw_writer' );
		delete_option( 'outpost_e2e_blocked_requests' );
		$user = get_user_by( 'login', 'outpost_e2e_editor' );
		if ( $user ) { delete_transient( 'outpost_lookup_rl_u_' . $user->ID ); }
		echo wp_json_encode( array( 'v' => true ) );
	`);
}

export interface WriterCall {
	source: string;
	work: string;
	title: string;
	facts: Record<string, number>;
	new_copy: boolean;
	status: 'created' | 'existing' | 'match';
	post_id: number;
}

export interface WriterState {
	drafts: Record<string, number>;
	calls: WriterCall[];
}

export function writer_state(): WriterState {
	return wp_eval<WriterState>(`
		$s = get_option( 'outpost_e2e_pkiw_writer' );
		$s = is_array( $s ) ? $s : array();
		echo wp_json_encode( array( 'v' => array(
			'drafts' => (object) ( $s['drafts'] ?? array() ),
			'calls'  => array_values( $s['calls'] ?? array() ),
		) ) );
	`);
}

/** Outbound requests WordPress tried to send to a game provider (refused by the double). */
export function blocked_requests(): string[] {
	return wp_eval<string[]>(`
		$b = get_option( 'outpost_e2e_blocked_requests' );
		echo wp_json_encode( array( 'v' => is_array( $b ) ? array_values( $b ) : array() ) );
	`);
}

export interface PostRecord {
	id: number;
	status: string | null;
	kinds: string[];
	game_ref: Record<string, unknown> | '';
	date: string;
	minutes: number | string;
	players: unknown;
}

/** The post a "View published post" link names, with its kind and `_pkiw_` meta. */
export function post_at(url: string): PostRecord {
	return wp_eval<PostRecord>(`
		$id = url_to_postid( ${php_string(url)} );
		$p  = $id ? get_post( $id ) : null;
		$kinds = $id ? wp_get_object_terms( $id, 'kind', array( 'fields' => 'slugs' ) ) : array();
		echo wp_json_encode( array( 'v' => array(
			'id'       => $id,
			'status'   => $p ? $p->post_status : null,
			'kinds'    => is_array( $kinds ) ? array_values( $kinds ) : array(),
			'game_ref' => $id ? get_post_meta( $id, '_pkiw_game_ref', true ) : '',
			'date'     => $id ? get_post_meta( $id, '_pkiw_play_date', true ) : '',
			'minutes'  => $id ? get_post_meta( $id, '_pkiw_play_minutes', true ) : '',
			'players'  => $id ? get_post_meta( $id, '_pkiw_play_players', true ) : '',
		) ) );
	`);
}

// --- Browser side -----------------------------------------------------------

export interface Guards {
	/** Browser requests to a game provider (each was aborted). */
	providerHits: string[];
	/** Requests to Outpost's /preview route, which fetches the shared page server side. */
	previewHits: string[];
	/** Refused answers from Outpost's lookup proxy: status and body. */
	lookupErrors: string[];
}

/**
 * Refuse every browser request to a game provider and stub /preview, so no
 * run reaches BoardGameGeek or RPGGeek even if a flow asks to.
 */
export async function guard_requests(context: BrowserContext): Promise<Guards> {
	const guards: Guards = { providerHits: [], previewHits: [], lookupErrors: [] };
	// Pass every lookup through and keep the refused answers, so a failed
	// pick names the server's reason instead of an empty field.
	await context.route('**/wp-json/outpost/v1/lookup**', async (route) => {
		const response = await route.fetch();
		if (response.status() >= 400) {
			const sent = (route.request().postData() ?? '').replace(/access_token=[^&]*/, 'access_token=…');
			guards.lookupErrors.push(`${String(response.status())} ${sent} → ${await response.text()}`);
		}
		await route.fulfill({ response });
	});
	await context.route(PROVIDER_HOST, async (route) => {
		guards.providerHits.push(route.request().url());
		await route.abort('blockedbyclient');
	});
	await context.route('**/wp-json/outpost/v1/preview**', async (route) => {
		guards.previewHits.push(route.request().url());
		await route.fulfill({ json: { extracted: {} } });
	});
	return guards;
}

/** Every lookup the composer sent was answered. */
export function expect_lookups_answered(guards: Guards): void {
	expect(guards.lookupErrors, 'The lookup proxy answers every lookup the composer sends.').toEqual([]);
}

/**
 * No request reached a game provider, from the browser or from WordPress, and
 * nothing asked /preview. WordPress refuses every provider request before it
 * leaves; core's ping cron also tries the links in earlier tests' published
 * posts, so only requests from the flows count here.
 */
export function expect_no_provider_requests(guards: Guards): void {
	expect(guards.providerHits, 'No browser request goes to a game provider.').toEqual([]);
	expect(guards.previewHits, 'No flow asks /preview to fetch the game page.').toEqual([]);
	expect(
		blocked_requests().filter((entry) => !entry.startsWith('ping ')),
		'No flow made WordPress ask a game provider.',
	).toEqual([]);
}

export interface Manifest {
	start_url: string;
	display: string;
	share_target: {
		action: string;
		method: string;
		enctype: string;
		params: { title: string; text: string; url: string };
	};
}

export async function read_manifest(page: Page): Promise<Manifest> {
	const res = await page.request.get('/post/manifest.json');
	expect(res.status(), 'The manifest loads.').toBe(200);
	return (await res.json()) as Manifest;
}

/**
 * Open the installed app the way the home screen icon does: the manifest's
 * start_url, with the service worker controlling the page. The document must
 * come through the service worker, not straight from the network.
 */
export async function launch_installed(page: Page): Promise<Manifest> {
	const manifest = await read_manifest(page);
	expect(manifest.display, 'The manifest asks for an app window.').toBe('standalone');
	const res = await page.goto(manifest.start_url);
	expect(res?.status(), 'start_url loads.').toBe(200);
	expect(res?.fromServiceWorker(), 'start_url is served through the service worker.').toBe(true);
	expect(await page.evaluate(() => navigator.serviceWorker.controller !== null)).toBe(true);
	await expect(page.locator('#outpost-root')).toHaveCount(1);
	return manifest;
}

/**
 * Send a link to the share target exactly as the manifest declares it, as
 * Android's share sheet does: a multipart POST with the declared field
 * names, the link in `text`. Waits for the dispatcher's redirect.
 */
export async function share_link(page: Page, manifest: Manifest, title: string, link: string): Promise<void> {
	const target = manifest.share_target;
	expect(target.method).toBe('POST');
	expect(target.enctype).toBe('multipart/form-data');
	const navigated = page.waitForNavigation({ waitUntil: 'load' });
	await page.evaluate(
		({ action, fields }) => {
			const form = document.createElement('form');
			form.method = 'POST';
			form.action = action;
			form.enctype = 'multipart/form-data';
			for (const [name, value] of Object.entries(fields)) {
				const input = document.createElement('input');
				input.type = 'hidden';
				input.name = name;
				input.value = value;
				form.append(input);
			}
			document.body.append(form);
			form.submit();
		},
		{ action: target.action, fields: { [target.params.title]: title, [target.params.text]: link } },
	);
	await navigated;
}

/** The link the composer shows after posting, and the post it names. */
export async function published_post(scope: Page | Locator): Promise<PostRecord> {
	const link = scope.getByRole('link', { name: 'View published post' });
	await expect(link).toBeVisible({ timeout: 20_000 });
	const href = await link.getAttribute('href');
	expect(href, 'The posted status links the new post.').toBeTruthy();
	const record = post_at(href ?? '');
	expect(record.id, `The link ${href ?? ''} names a post on this site.`).toBeGreaterThan(0);
	return record;
}

/** Entries waiting in the offline queue (IndexedDB `outpost-queue`). */
export async function queued_entries(page: Page): Promise<Array<{ source: string; claimedUntil?: number; attempts: number }>> {
	return page.evaluate(
		() =>
			new Promise((res, rej) => {
				const open = indexedDB.open('outpost-queue');
				open.onerror = (): void => rej(open.error);
				open.onsuccess = (): void => {
					const db = open.result;
					if (!db.objectStoreNames.contains('queue')) {
						db.close();
						res([]);
						return;
					}
					const req = db.transaction('queue', 'readonly').objectStore('queue').getAll();
					req.onsuccess = (): void => {
						db.close();
						res(req.result as Array<{ source: string; claimedUntil?: number; attempts: number }>);
					};
					req.onerror = (): void => rej(req.error);
				};
			}),
	);
}

/** The game lookup ("Look up a game") and its own search button, apart from the library search. */
export function game_lookup(page: Page): { input: Locator; button: Locator } {
	const input = page.locator('#outpost-listen-play-media-lookup-query');
	return {
		input,
		button: page.locator('.outpost-form-inline', { has: input }).getByRole('button', { name: 'Look it up' }),
	};
}

export function library_lookup(page: Page): { input: Locator; button: Locator } {
	const input = page.locator('#outpost-listen-library-media-lookup-query');
	return {
		input,
		button: page.locator('.outpost-form-inline', { has: input }).getByRole('button', { name: 'Look it up' }),
	};
}

export function collect_status(page: Page): Locator {
	return page.locator('.outpost-add-to-collection__status');
}

/** Regex-escape a literal for a role name or spoken phrase. */
export function literal(text: string): string {
	return text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

// --- Keyboard ----------------------------------------------------------------

/**
 * Move focus to `target` with Tab alone. Fails when the target isn't
 * reached within `max` presses, or when focus stays on one element for six
 * presses in a row (a focus trap). Six, because Tab walks the month, day and
 * year fields inside one date input.
 */
export async function tab_to(page: Page, target: Locator, max = 120): Promise<void> {
	const handle = await target.elementHandle({ timeout: 15_000 });
	if (!handle) throw new Error(`No element for ${String(target)}`);
	let last = '';
	let same = 0;
	for (let i = 0; i <= max; i++) {
		const at = await page.evaluate((el) => {
			const active = document.activeElement;
			if (active === el) return null;
			if (!active || active === document.body) return 'body';
			return `${active.tagName.toLowerCase()}#${active.id}.${active.className}:${(active.textContent ?? '').trim().slice(0, 40)}`;
		}, handle);
		if (at === null) return;
		if (at !== 'body' && at === last) {
			same++;
			if (same >= 5) throw new Error(`Focus trap: Tab keeps focus on ${at} while moving to ${String(target)}`);
		} else {
			same = 0;
		}
		last = at;
		await page.keyboard.press('Tab');
	}
	throw new Error(`Tab didn't reach ${String(target)} within ${String(max)} presses; focus ended on ${last}`);
}

/** Tab into a radio group and arrow through it until `value` is checked. */
export async function choose_radio(page: Page, name: string, value: string): Promise<void> {
	// Tab stops on a group's checked radio; the arrow keys move within it.
	await tab_to(page, page.locator(`input[name="${name}"]:checked`));
	const wanted = page.locator(`input[name="${name}"][value="${value}"]`);
	for (let i = 0; i < 30; i++) {
		if (await wanted.isChecked()) {
			await expect(wanted).toBeFocused();
			return;
		}
		await page.keyboard.press('ArrowRight');
	}
	throw new Error(`Arrow keys never checked ${name}=${value}`);
}

/** Replace a text field's value from the keyboard. */
export async function type_into(page: Page, field: Locator, text: string): Promise<void> {
	await tab_to(page, field);
	await page.keyboard.press('ControlOrMeta+A');
	await page.keyboard.press('Backspace');
	await page.keyboard.type(text);
	await expect(field).toHaveValue(text);
}

// --- Screen reader (Guidepup Virtual Screen Reader) -------------------------

const VSR_BUNDLE = resolve(process.cwd(), 'node_modules/@guidepup/virtual-screen-reader/lib/esm/index.browser.js');

/**
 * Load Guidepup's Virtual Screen Reader into the page and start it on the
 * document body. It walks the accessibility tree the way a screen reader's
 * virtual cursor does and logs each spoken phrase, live-region
 * announcements included.
 */
export async function start_screen_reader(page: Page): Promise<void> {
	const code = readFileSync(VSR_BUNDLE, 'utf8');
	await page.evaluate(async (source) => {
		const url = URL.createObjectURL(new Blob([source], { type: 'text/javascript' }));
		const mod = (await import(/* @vite-ignore */ url)) as { virtual: unknown };
		URL.revokeObjectURL(url);
		const w = window as unknown as { __vsr: { start: (o: { container: Element }) => Promise<void> } };
		w.__vsr = mod.virtual as typeof w.__vsr;
		await w.__vsr.start({ container: document.body });
	}, code);
}

export async function stop_screen_reader(page: Page): Promise<void> {
	await page.evaluate(async () => {
		const w = window as unknown as { __vsr?: { stop: () => Promise<void> } };
		await w.__vsr?.stop();
	});
}

/**
 * Move the virtual cursor forward (wrapping at the end) until the spoken
 * phrase matches `pattern`. Returns that phrase.
 */
export async function sr_move_to(page: Page, pattern: RegExp, max = 800): Promise<string> {
	return page.evaluate(
		async ({ source, flags, max }) => {
			const v = (window as unknown as { __vsr: { next: () => Promise<void>; lastSpokenPhrase: () => Promise<string> } }).__vsr;
			const re = new RegExp(source, flags);
			let phrase = '';
			for (let i = 0; i < max; i++) {
				await v.next();
				phrase = await v.lastSpokenPhrase();
				if (re.test(phrase)) return phrase;
			}
			const all = await (v as unknown as { spokenPhraseLog: () => Promise<string[]> }).spokenPhraseLog();
			const buttons = [...new Set(all.filter((p) => p.startsWith('button, ')))].slice(-40);
			throw new Error(
				`The screen reader never reached /${source}/ in ${String(max)} moves. Last phrases: ${all.slice(-25).join(' | ')}. Buttons heard: ${buttons.join(' | ')}`,
			);
		},
		{ source: pattern.source, flags: pattern.flags, max },
	);
}

/** Activate the item under the virtual cursor (a click on it). */
export async function sr_act(page: Page): Promise<void> {
	await page.evaluate(async () => {
		await (window as unknown as { __vsr: { act: () => Promise<void> } }).__vsr.act();
	});
}

/** Type into the field under the virtual cursor. */
export async function sr_type(page: Page, text: string): Promise<void> {
	await page.evaluate(async (t) => {
		await (window as unknown as { __vsr: { type: (s: string) => Promise<void> } }).__vsr.type(t);
	}, text);
}

export async function sr_press(page: Page, key: string): Promise<void> {
	await page.evaluate(async (k) => {
		await (window as unknown as { __vsr: { press: (s: string) => Promise<void> } }).__vsr.press(k);
	}, key);
}

export async function spoken_log(page: Page): Promise<string[]> {
	return page.evaluate(async () => (window as unknown as { __vsr: { spokenPhraseLog: () => Promise<string[]> } }).__vsr.spokenPhraseLog());
}

/** A phrase that names a control of `role` called `name` (in either order the reader speaks them). */
export function spoken(role: string, name: string): RegExp {
	const n = literal(name);
	return new RegExp(`^(${role}, ${n}|${n}, ${role})(,|$)`);
}

export { session };
